<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Minesweeper-Tipps mit gemeinsamen Tipp-Marken
 * ============================================================================
 * Prüft:
 *   - 3 kostenlose Hinweise pro Minesweeper-Feld, danach eine Marke aus dem
 *     gemeinsamen Vorrat `hint` (auch für Sudoku),
 *   - Serverantwort (sicheres verdecktes Feld, Zeile/Spalte/Zahl, Zähler),
 *   - Statusabruf, Idempotenz per request_id, Fehlerfälle und Schutz,
 *   - geteilten Vorrat mit Sudoku (eine Marke gilt für beide Spiele),
 *   - Wertung: bezahlte Hinweise markieren Sieg und Niederlage als assisted und
 *     schließen sie von Bestzeit, Rangliste, Profil und Spieleübersicht aus;
 *     kostenlose Hinweise ändern nichts,
 *   - Browser-UI: Knopfbeschriftung, Öffnen sicherer Felder, Markenverbrauch,
 *     Fortsetzen nach Neuladen, Weiterleitung zum Shop ohne Marken, Gastmodus
 *     und schmales Querformat.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/minesweeper-hint-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome laufen die Server-/API-Prüfungen trotzdem; der Browserteil wird
 * übersprungen. In der CI verlangt SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/minesweeper-hint-browser-test.php');

$checks = 0;
$failures = 0;
$createdIds = [];
$proc = null;
$profile = '';
$log = '';
$cdp = null;

function mh_check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? ' – ' . $detail : '') . "\n";
}

function mh_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** HTTP-Client mit eigenem Cookie-Jar und CSRF-Token (Muster store-test.php). */
final class MhClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_mshint_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** @return array{code:int, body:string, location:string} */
    public function request(string $method, string $path, $body = null, bool $jsonBody = false, bool $withCsrf = true): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($withCsrf && $this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 60,
        ]);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }

        if ($body !== null) {
            if ($jsonBody) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        curl_close($ch);

        return ['code' => $code, 'body' => is_string($raw) ? $raw : '', 'location' => $location];
    }

    public function api(string $method, string $path, ?array $payload = null): array
    {
        $res = $this->request($method, $path, $payload, $payload !== null);
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            $this->lastError = 'Ungültige Antwort (HTTP ' . $res['code'] . ')';
            return ['ok' => false, 'error' => $this->lastError, '__status' => $res['code']];
        }
        $json['__status'] = $res['code'];
        return $json;
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            $this->lastError = 'CSRF-Feld auf login.php nicht gefunden (HTTP ' . $page['code'] . ')';
            return false;
        }
        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
        ]);
        $dash = $this->request('GET', '/dashboard.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $dash['body'], $mm)) {
            $this->lastError = 'Login fehlgeschlagen (dashboard.php ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $mm[1];
        return true;
    }
}

function mh_user(string $username, string $password, int $points = 5000): int
{
    global $createdIds;
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, 30)',
        [$id, $points, xp_for_level(30)]
    );
    $createdIds[] = $id;
    return $id;
}

function mh_hint(MhClient $client, string $token, array $revealed, array $flags = [], ?string $requestId = null): array
{
    $payload = [
        'token'    => $token,
        'action'   => 'hint',
        'revealed' => array_values($revealed),
        'flags'    => array_values($flags),
    ];
    if ($requestId !== null) $payload['request_id'] = $requestId;
    return $client->api('POST', '/api/minesweeper-hint.php', $payload);
}

/** Teilt das Board aus der Startantwort in sichere Felder und Minen. */
function mh_board_parts(array $view): array
{
    $map = array_values(array_map('intval', (array)($view['mine_map'] ?? [])));
    $safe = [];
    $mines = [];
    foreach ($map as $i => $mine) {
        if ($mine === 1) $mines[] = (int)$i;
        else $safe[] = (int)$i;
    }
    return ['map' => $map, 'safe' => $safe, 'mines' => $mines];
}

/** Kompletten Sieg einreichen (alle sicheren Felder aufgedeckt, alle Minen geflaggt). */
function mh_submit_win(MhClient $client, array $start, int $backdateSeconds): array
{
    $token = (string)($start['token'] ?? '');
    $parts = mh_board_parts((array)($start['minesweeper'] ?? []));
    dbq(
        'UPDATE game_sessions SET started_at = NOW() - INTERVAL ' . max(1, $backdateSeconds) . ' SECOND WHERE token = ?',
        [$token]
    );
    return $client->api('POST', '/api/submit-score.php', [
        'token'  => $token,
        'result' => ['revealed' => $parts['safe'], 'flags' => $parts['mines']],
    ]);
}

try {
    $game = db_row('SELECT * FROM games WHERE game_key = "minesweeper"');
    if (!$game) throw new RuntimeException('Minesweeper fehlt in der Datenbank.');
    $gameId = (int)$game['id'];
    $suffix = bin2hex(random_bytes(3));
    $nameA = 'mshint_a_' . $suffix;
    $passA = 'MinesHint123!';
    $userA = mh_user($nameA, $passA);
    $clientA = new MhClient($baseUrl);
    $anonymousClient = new MhClient($baseUrl);
    mh_check('Login Testkonto A', $clientA->login($nameA, $passA), $clientA->error());

    echo "\nTipp-Paket und erste Runde\n";
    $buy = store_buy_consumable(db_row('SELECT * FROM users WHERE id = ?', [$userA]), 'hint_3');
    mh_check('Tipp-Paket 3 Tipps gekauft', !empty($buy['ok']) && store_consumable_quantity($userA, 'hint') === 3);
    mh_check('Shop-Beschreibung nennt Sudoku und Minesweeper', str_contains(
        (string)(store_item('hint_1')['description'] ?? ''),
        'Sudoku und Minesweeper'
    ));

    $msStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'minesweeper', 'difficulty' => 'easy']);
    $msToken = (string)($msStart['token'] ?? '');
    $msView = is_array($msStart['minesweeper'] ?? null) ? $msStart['minesweeper'] : [];
    $msParts = mh_board_parts($msView);
    $msMap = $msParts['map'];
    $msRevealed = array_values(array_map('intval', (array)($msView['opening'] ?? [])));
    mh_check('Neue Minesweeper-Runde startet mit 3 freien Hinweisen und 3 Marken',
        $msToken !== '' && count($msMap) === 81
        && (int)($msView['free_hints_used'] ?? -1) === 0
        && (int)($msView['paid_hints'] ?? -1) === 0
        && (int)($msView['free_left'] ?? -1) === 3
        && (int)($msView['hints_left'] ?? -1) === 3,
        json_encode(['error' => $msStart['error'] ?? null, 'view' => array_diff_key($msView, array_flip(['mine_map', 'numbers', 'opening']))], JSON_UNESCAPED_UNICODE));

    $status0 = $clientA->api('POST', '/api/minesweeper-hint.php', ['token' => $msToken, 'action' => 'status']);
    mh_check('Statusabruf liefert Startzähler ohne Verbrauch',
        !empty($status0['ok']) && (int)($status0['free_hints_used'] ?? -1) === 0
        && (int)($status0['paid_hints'] ?? -1) === 0
        && (int)($status0['free_left'] ?? -1) === 3
        && (int)($status0['hints_left'] ?? -1) === 3
        && store_consumable_quantity($userA, 'hint') === 3);

    echo "\nDrei freie Hinweise\n";
    $rid1 = 'mshint-' . bin2hex(random_bytes(4));
    $h1 = mh_hint($clientA, $msToken, $msRevealed, [], $rid1);
    $h1Cell = (int)($h1['cell'] ?? -1);
    mh_check('Erster Hinweis liefert ein sicheres verdecktes Feld',
        !empty($h1['ok']) && $h1Cell >= 0 && $h1Cell < 81
        && (int)($msMap[$h1Cell] ?? 1) === 0 && !in_array($h1Cell, $msRevealed, true),
        json_encode($h1, JSON_UNESCAPED_UNICODE));
    mh_check('Erster Hinweis ist kostenlos und nennt Zeile, Spalte und Zahl',
        empty($h1['paid']) && (int)($h1['free_hints_used'] ?? -1) === 1
        && (int)($h1['free_left'] ?? -1) === 2 && (int)($h1['paid_hints'] ?? -1) === 0
        && (int)($h1['hints_left'] ?? -1) === 3
        && (int)($h1['row'] ?? 0) === intdiv($h1Cell, 9) + 1
        && (int)($h1['col'] ?? 0) === ($h1Cell % 9) + 1
        && (int)($h1['number'] ?? -1) === (int)($msView['numbers'][$h1Cell] ?? -1),
        json_encode($h1, JSON_UNESCAPED_UNICODE));
    if ($h1Cell >= 0) $msRevealed[] = $h1Cell;

    $h2 = mh_hint($clientA, $msToken, $msRevealed);
    $h2Cell = (int)($h2['cell'] ?? -1);
    if ($h2Cell >= 0) $msRevealed[] = $h2Cell;
    $h3 = mh_hint($clientA, $msToken, $msRevealed);
    $h3Cell = (int)($h3['cell'] ?? -1);
    if ($h3Cell >= 0) $msRevealed[] = $h3Cell;
    $hintState = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$msToken]), true) ?: [];
    mh_check('Drei freie Hinweise pro Runde, jeweils anderes sicheres Feld',
        !empty($h2['ok']) && !empty($h3['ok'])
        && $h2Cell >= 0 && $h3Cell >= 0
        && count(array_unique([$h1Cell, $h2Cell, $h3Cell])) === 3
        && (int)($msMap[$h2Cell] ?? 1) === 0 && (int)($msMap[$h3Cell] ?? 1) === 0
        && empty($h2['paid']) && empty($h3['paid'])
        && (int)($h3['free_hints_used'] ?? -1) === 3 && (int)($h3['free_left'] ?? -1) === 0
        && (int)($hintState['free_hints_used'] ?? 0) === 3
        && (int)($hintState['paid_hints'] ?? 0) === 0
        && store_consumable_quantity($userA, 'hint') === 3,
        json_encode(['h2' => $h2, 'h3' => $h3], JSON_UNESCAPED_UNICODE));

    echo "\nBezahlter Hinweis und Idempotenz\n";
    $ridPaid = 'mshint-' . bin2hex(random_bytes(4));
    $h4 = mh_hint($clientA, $msToken, $msRevealed, [], $ridPaid);
    $h4Cell = (int)($h4['cell'] ?? -1);
    mh_check('Vierter Hinweis ist bezahlt und verbraucht genau eine Marke',
        !empty($h4['ok']) && !empty($h4['paid'])
        && $h4Cell >= 0 && (int)($msMap[$h4Cell] ?? 1) === 0
        && !in_array($h4Cell, $msRevealed, true)
        && (int)($h4['free_hints_used'] ?? -1) === 3 && (int)($h4['free_left'] ?? -1) === 0
        && (int)($h4['paid_hints'] ?? -1) === 1 && (int)($h4['hints_left'] ?? -1) === 2
        && store_consumable_quantity($userA, 'hint') === 2,
        json_encode($h4, JSON_UNESCAPED_UNICODE));
    if ($h4Cell >= 0) $msRevealed[] = $h4Cell;

    $h4Repeat = mh_hint($clientA, $msToken, $msRevealed, [], $ridPaid);
    $hintState = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$msToken]), true) ?: [];
    mh_check('Wiederholter Tipp-Request belastet nur einmal und liefert dasselbe Feld',
        !empty($h4Repeat['ok']) && (int)($h4Repeat['cell'] ?? -1) === $h4Cell
        && !empty($h4Repeat['paid']) && (int)($h4Repeat['hints_left'] ?? -1) === 2
        && store_consumable_quantity($userA, 'hint') === 2
        && (int)($hintState['paid_hints'] ?? 0) === 1,
        json_encode($h4Repeat, JSON_UNESCAPED_UNICODE));

    $status1 = $clientA->api('POST', '/api/minesweeper-hint.php', ['token' => $msToken, 'action' => 'status']);
    mh_check('Statusabruf meldet 3 freie und 1 bezahlten Hinweis',
        !empty($status1['ok']) && (int)($status1['free_hints_used'] ?? -1) === 3
        && (int)($status1['free_left'] ?? -1) === 0
        && (int)($status1['paid_hints'] ?? -1) === 1
        && (int)($status1['hints_left'] ?? -1) === 2);

    echo "\nGemeinsamer Vorrat mit Sudoku\n";
    $sdStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'difficulty' => 'easy']);
    $sdToken = (string)($sdStart['token'] ?? '');
    $sdPuzzle = $clientA->api('POST', '/api/sudoku-puzzle.php', ['token' => $sdToken]);
    $sdBoard = array_map('intval', (array)($sdPuzzle['puzzle'] ?? []));
    mh_check('Sudoku sieht denselben Markenvorrat (2 Marken)',
        !empty($sdPuzzle['ok']) && count($sdBoard) === 81 && (int)($sdPuzzle['hints_left'] ?? -1) === 2);
    $sdFreeOk = true;
    for ($i = 0; $i < 3; $i++) {
        $sdHint = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $sdToken, 'board' => $sdBoard]);
        if (empty($sdHint['ok']) || !empty($sdHint['paid']) || (int)($sdHint['hints_left'] ?? -1) !== 2) $sdFreeOk = false;
    }
    mh_check('Sudoku: drei freie Hinweise verbrauchen keine Marke', $sdFreeOk && store_consumable_quantity($userA, 'hint') === 2);
    $sdPaid = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $sdToken, 'board' => $sdBoard]);
    mh_check('Sudoku: bezahlter Hinweis zieht aus demselben Vorrat (2 → 1)',
        !empty($sdPaid['ok']) && !empty($sdPaid['paid'])
        && (int)($sdPaid['hints_left'] ?? -1) === 1
        && store_consumable_quantity($userA, 'hint') === 1);

    $status2 = $clientA->api('POST', '/api/minesweeper-hint.php', ['token' => $msToken, 'action' => 'status']);
    mh_check('Minesweeper-Status sieht die von Sudoku verbrauchte Marke', !empty($status2['ok'])
        && (int)($status2['hints_left'] ?? -1) === 1);
    $h5 = mh_hint($clientA, $msToken, $msRevealed);
    $h5Cell = (int)($h5['cell'] ?? -1);
    if ($h5Cell >= 0) $msRevealed[] = $h5Cell;
    mh_check('Minesweeper zieht die letzte Marke aus demselben Vorrat (1 → 0)',
        !empty($h5['ok']) && !empty($h5['paid'])
        && (int)($h5['paid_hints'] ?? -1) === 2 && (int)($h5['hints_left'] ?? -1) === 0
        && store_consumable_quantity($userA, 'hint') === 0);
    $sdReload = $clientA->api('POST', '/api/sudoku-puzzle.php', ['token' => $sdToken]);
    mh_check('Sudoku meldet den leeren Vorrat', !empty($sdReload['ok'])
        && (int)($sdReload['hints_left'] ?? -1) === 0
        && (int)($sdReload['free_hints_used'] ?? -1) === 3
        && (int)($sdReload['paid_hints'] ?? -1) === 1);
    mh_check('Nur ein gemeinsames Verbrauchsgut vorhanden',
        (int)db_val('SELECT COUNT(*) FROM user_consumables WHERE user_id = ?', [$userA]) === 1
        && (string)db_val('SELECT item_key FROM user_consumables WHERE user_id = ?', [$userA]) === 'hint');

    echo "\nFehlerfälle und Schutz\n";
    $hintStateBefore = (string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$msToken]);
    $noMark = mh_hint($clientA, $msToken, $msRevealed);
    $hintStateAfter = (string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$msToken]);
    mh_check('Ohne Marke kein Tipp (409) und keine Zustandsänderung',
        empty($noMark['ok']) && (int)($noMark['__status'] ?? 0) === 409
        && str_contains((string)($noMark['error'] ?? ''), 'Keine Tipp-Marken')
        && $hintStateBefore === $hintStateAfter
        && store_consumable_quantity($userA, 'hint') === 0,
        json_encode($noMark, JSON_UNESCAPED_UNICODE));

    $badRevealed = $clientA->api('POST', '/api/minesweeper-hint.php', [
        'token' => $msToken, 'action' => 'hint', 'revealed' => ['x'], 'flags' => [],
    ]);
    $dupRevealed = $clientA->api('POST', '/api/minesweeper-hint.php', [
        'token' => $msToken, 'action' => 'hint', 'revealed' => [0, 0], 'flags' => [],
    ]);
    $overlap = $clientA->api('POST', '/api/minesweeper-hint.php', [
        'token' => $msToken, 'action' => 'hint', 'revealed' => [0], 'flags' => [0],
    ]);
    $outOfRange = $clientA->api('POST', '/api/minesweeper-hint.php', [
        'token' => $msToken, 'action' => 'hint', 'revealed' => [9999], 'flags' => [],
    ]);
    $missingRevealed = $clientA->api('POST', '/api/minesweeper-hint.php', [
        'token' => $msToken, 'action' => 'hint', 'flags' => [],
    ]);
    mh_check('Ungültige Aufdeckungs- und Fahnenlisten werden abgelehnt (422)',
        (int)($badRevealed['__status'] ?? 0) === 422
        && (int)($dupRevealed['__status'] ?? 0) === 422
        && (int)($overlap['__status'] ?? 0) === 422
        && (int)($outOfRange['__status'] ?? 0) === 422
        && (int)($missingRevealed['__status'] ?? 0) === 422,
        json_encode([
            $badRevealed['__status'] ?? null, $dupRevealed['__status'] ?? null,
            $overlap['__status'] ?? null, $outOfRange['__status'] ?? null,
            $missingRevealed['__status'] ?? null,
        ]));
    $badAction = $clientA->api('POST', '/api/minesweeper-hint.php', ['token' => $msToken, 'action' => 'foo']);
    mh_check('Unbekannte Aktion wird abgelehnt (400)', (int)($badAction['__status'] ?? 0) === 400);
    $wrongGame = $clientA->api('POST', '/api/minesweeper-hint.php', ['token' => $sdToken, 'action' => 'status']);
    mh_check('Sudoku-Session wird bei Minesweeper-Hinweis abgelehnt (400)',
        (int)($wrongGame['__status'] ?? 0) === 400
        && str_contains((string)($wrongGame['error'] ?? ''), 'nicht zu Minesweeper'));
    $wrongGameSudoku = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $msToken, 'board' => array_fill(0, 81, 0)]);
    mh_check('Minesweeper-Session wird bei Sudoku-Hinweis abgelehnt (400)',
        (int)($wrongGameSudoku['__status'] ?? 0) === 400);

    $nameB = 'mshint_b_' . $suffix;
    $userB = mh_user($nameB, 'MinesHint123!');
    $clientB = new MhClient($baseUrl);
    mh_check('Login Testkonto B', $clientB->login($nameB, 'MinesHint123!'), $clientB->error());
    $foreign = $clientB->api('POST', '/api/minesweeper-hint.php', ['token' => $msToken, 'action' => 'status']);
    mh_check('Fremdes Token wird abgelehnt (404)', (int)($foreign['__status'] ?? 0) === 404);
    $guestClient = new MhClient($baseUrl);
    $guestHint = $guestClient->api('POST', '/api/minesweeper-hint.php', ['token' => $msToken, 'action' => 'status']);
    mh_check('Gast wird abgewiesen (401)', (int)($guestHint['__status'] ?? 0) === 401);

    echo "\nWertung mit bezahltem Hinweis\n";
    $winAssisted = mh_submit_win($clientA, $msStart, 30);
    mh_check('Minesweeper-Sieg mit bezahltem Hinweis wird gewertet',
        !empty($winAssisted['ok']) && !empty($winAssisted['won'])
        && (int)($winAssisted['assisted'] ?? 0) === 1,
        json_encode($winAssisted, JSON_UNESCAPED_UNICODE));
    $rowAssisted = db_row(
        'SELECT score_value, assisted, points_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userA, $gameId]
    );
    $detAssisted = json_decode((string)($rowAssisted['detail'] ?? ''), true) ?: [];
    $assistedTime = (int)($rowAssisted['score_value'] ?? 0);
    mh_check('Runde ist als assisted markiert und nennt paid_hints=2',
        $rowAssisted !== null && (int)$rowAssisted['assisted'] === 1
        && (int)($detAssisted['paid_hints'] ?? -1) === 2
        && (int)$rowAssisted['points_earned'] > 0,
        json_encode($rowAssisted));
    $bestsAssisted = minesweeper_personal_bests($userA);
    mh_check('Bezahlte Hinweise stellen keine Bestzeit',
        (int)($bestsAssisted['easy'] ?? -1) === 0, json_encode($bestsAssisted));
    $lbAssisted = $anonymousClient->request('GET', '/leaderboard.php?board=game&game=minesweeper&difficulty=easy');
    mh_check('Assisted-Lauf fehlt in der unassisted Bestenliste',
        $lbAssisted['code'] === 200 && !str_contains($lbAssisted['body'], $nameA));
    mh_check('Rangliste nennt die Tipp-Regel für Minesweeper',
        str_contains($lbAssisted['body'], 'Läufe mit gekauften Tipps'));
    $profileAssisted = $clientA->request('GET', '/profile.php?u=' . rawurlencode($nameA));
    mh_check('Profil zeigt Tipp-Hilfe, aber noch keine Bestzeit',
        $profileAssisted['code'] === 200
        && str_contains($profileAssisted['body'], 'Tipp-Hilfe')
        && str_contains($profileAssisted['body'], 'Noch keine Partien gespielt.'));
    $gamesAssisted = $clientA->request('GET', '/games.php');
    preg_match('~data-name="Minesweeper".*?</article>~s', $gamesAssisted['body'], $cardMatch);
    $cardAssisted = $cardMatch[0] ?? '';
    mh_check('Spieleübersicht führt den assisted Lauf nicht als Bestwert',
        $gamesAssisted['code'] === 200 && $cardAssisted !== ''
        && !str_contains($cardAssisted, 'Bestwert <strong>'));

    $statusFinished = $clientA->api('POST', '/api/minesweeper-hint.php', ['token' => $msToken, 'action' => 'status']);
    mh_check('Abgeschlossene Session liefert 409',
        (int)($statusFinished['__status'] ?? 0) === 409
        && str_contains((string)($statusFinished['error'] ?? ''), 'abgeschlossen'));

    echo "\nKontrollrunde mit nur kostenlosen Hinweisen\n";
    $ctrlStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'minesweeper', 'difficulty' => 'easy']);
    $ctrlToken = (string)($ctrlStart['token'] ?? '');
    $ctrlView = is_array($ctrlStart['minesweeper'] ?? null) ? $ctrlStart['minesweeper'] : [];
    $ctrlParts = mh_board_parts($ctrlView);
    $ctrlRevealed = array_values(array_map('intval', (array)($ctrlView['opening'] ?? [])));
    mh_check('Neues Feld startet wieder mit 3 freien Hinweisen',
        $ctrlToken !== '' && (int)($ctrlView['free_hints_used'] ?? -1) === 0
        && (int)($ctrlView['free_left'] ?? -1) === 3
        && (int)($ctrlView['paid_hints'] ?? -1) === 0);

    $noHidden = mh_hint($clientA, $ctrlToken, $ctrlParts['safe'], $ctrlParts['mines']);
    $ctrlStateAfterNoHidden = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$ctrlToken]), true) ?: [];
    mh_check('Ohne verdecktes sicheres Feld gibt es keinen Hinweis (409)',
        (int)($noHidden['__status'] ?? 0) === 409
        && str_contains((string)($noHidden['error'] ?? ''), 'Kein verdecktes sicheres Feld')
        && (int)($ctrlStateAfterNoHidden['free_hints_used'] ?? 0) === 0,
        json_encode($noHidden, JSON_UNESCAPED_UNICODE));

    $ctrlHintsOk = true;
    for ($i = 0; $i < 3; $i++) {
        $hint = mh_hint($clientA, $ctrlToken, $ctrlRevealed);
        $cell = (int)($hint['cell'] ?? -1);
        if (empty($hint['ok']) || !empty($hint['paid']) || $cell < 0
            || (int)($ctrlParts['map'][$cell] ?? 1) !== 0 || in_array($cell, $ctrlRevealed, true)) {
            $ctrlHintsOk = false;
            break;
        }
        $ctrlRevealed[] = $cell;
    }
    $ctrlState = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$ctrlToken]), true) ?: [];
    mh_check('Drei kostenlose Hinweise öffnen drei sichere Felder ohne Marke', $ctrlHintsOk
        && store_consumable_quantity($userA, 'hint') === 0
        && (int)($ctrlState['free_hints_used'] ?? 0) === 3
        && (int)($ctrlState['paid_hints'] ?? 0) === 0);

    $winFree = mh_submit_win($clientA, $ctrlStart, 90);
    mh_check('Minesweeper-Sieg mit nur kostenlosen Hinweisen wird gewertet',
        !empty($winFree['ok']) && !empty($winFree['won'])
        && (int)($winFree['assisted'] ?? -1) === 0,
        json_encode($winFree, JSON_UNESCAPED_UNICODE));
    $rowFree = db_row(
        'SELECT score_value, assisted, points_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userA, $gameId]
    );
    $detFree = json_decode((string)($rowFree['detail'] ?? ''), true) ?: [];
    $controlTime = (int)($rowFree['score_value'] ?? 0);
    mh_check('Kostenlose Hinweise lassen assisted=0 und paid_hints=0',
        $rowFree !== null && (int)$rowFree['assisted'] === 0
        && (int)($detFree['paid_hints'] ?? -1) === 0
        && $controlTime >= 85,
        json_encode($rowFree));
    mh_check('Langsamere Kontrollrunde wird zur Bestzeit (nicht die schnellere assisted-Runde)',
        $controlTime > $assistedTime
        && (int)(minesweeper_personal_bests($userA)['easy'] ?? -1) === $controlTime,
        'assisted=' . $assistedTime . ' control=' . $controlTime);
    $lbControl = $anonymousClient->request('GET', '/leaderboard.php?board=game&game=minesweeper&difficulty=easy');
    mh_check('Unassisted Kontrolllauf erscheint in der Bestenliste',
        $lbControl['code'] === 200 && str_contains($lbControl['body'], $nameA));
    $profileControl = $clientA->request('GET', '/profile.php?u=' . rawurlencode($nameA));
    mh_check('Profil zeigt die unassisted Bestzeit',
        $profileControl['code'] === 200
        && str_contains($profileControl['body'], format_time($controlTime))
        && !str_contains($profileControl['body'], 'Noch keine Partien gespielt.'));
    $gamesControl = $clientA->request('GET', '/games.php');
    preg_match('~data-name="Minesweeper".*?</article>~s', $gamesControl['body'], $cardMatch2);
    $cardControl = $cardMatch2[0] ?? '';
    mh_check('Spieleübersicht zeigt die unassisted Bestzeit',
        $gamesControl['code'] === 200
        && str_contains($cardControl, 'Bestwert <strong>' . format_time($controlTime) . '</strong>'));

    echo "\nNiederlage mit bezahltem Hinweis\n";
    $buyLoss = store_buy_consumable(db_row('SELECT * FROM users WHERE id = ?', [$userA]), 'hint_1');
    $lossStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'minesweeper', 'difficulty' => 'easy']);
    $lossToken = (string)($lossStart['token'] ?? '');
    $lossView = is_array($lossStart['minesweeper'] ?? null) ? $lossStart['minesweeper'] : [];
    $lossParts = mh_board_parts($lossView);
    $lossRevealed = array_values(array_map('intval', (array)($lossView['opening'] ?? [])));
    $lossHintsOk = !empty($buyLoss['ok']) && $lossToken !== ''
        && store_consumable_quantity($userA, 'hint') === 1;
    for ($i = 0; $i < 4 && $lossHintsOk; $i++) {
        $lossHint = mh_hint($clientA, $lossToken, $lossRevealed);
        $lossCell = (int)($lossHint['cell'] ?? -1);
        if (empty($lossHint['ok']) || $lossCell < 0 || ($i === 3 && empty($lossHint['paid']))) {
            $lossHintsOk = false;
            break;
        }
        $lossRevealed[] = $lossCell;
    }
    mh_check('Vierter Hinweis in der Niederlagen-Runde kostet die Marke',
        $lossHintsOk && store_consumable_quantity($userA, 'hint') === 0,
        json_encode($lossHint ?? null, JSON_UNESCAPED_UNICODE));
    $lossRevealed[] = (int)($lossParts['mines'][0] ?? -1);
    dbq('UPDATE game_sessions SET started_at = NOW() - INTERVAL 20 SECOND WHERE token = ?', [$lossToken]);
    $lossRes = $clientA->api('POST', '/api/submit-score.php', [
        'token'  => $lossToken,
        'result' => ['revealed' => array_values(array_unique($lossRevealed)), 'flags' => []],
    ]);
    $lossRow = db_row(
        'SELECT score_value, assisted, points_earned, detail FROM game_scores
          WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userA, $gameId]
    );
    $lossDetail = json_decode((string)($lossRow['detail'] ?? ''), true) ?: [];
    mh_check('Niederlage mit bezahltem Hinweis bleibt assisted=1 und gibt Trostpunkte',
        !empty($lossRes['ok']) && empty($lossRes['won'])
        && (int)($lossRes['assisted'] ?? 0) === 1
        && $lossRow !== null && (int)$lossRow['assisted'] === 1
        && (int)($lossDetail['paid_hints'] ?? -1) === 1
        && (int)$lossRow['points_earned'] > 0,
        json_encode(['response' => $lossRes, 'row' => $lossRow], JSON_UNESCAPED_UNICODE));
    mh_check('Niederlage mit bezahltem Hinweis ändert die Bestzeit nicht',
        (int)(minesweeper_personal_bests($userA)['easy'] ?? -1) === $controlTime);

    echo "\nBrowser-Oberfläche\n";
    $chrome = chrome_test_find();
    if ($chrome === null) {
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            mh_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            mh_skip('Minesweeper-Tipp-Browser-Test', 'kein Chrome/Chromium gefunden');
        }
    } else {
        $port = chrome_test_free_port();
        $profile = sys_get_temp_dir() . '/nx_ms_hint_' . bin2hex(random_bytes(4));
        $log = sys_get_temp_dir() . '/nx_ms_hint_' . bin2hex(random_bytes(4)) . '.log';
        $proc = chrome_test_start($chrome, $port, $profile, $log);
        $cdp = new ChromeCdp(chrome_test_target($port, $log));
        $cdp->call('Page.enable');
        $cdp->call('Runtime.enable');

        $readHintUi = function () use ($cdp): array {
            $ui = $cdp->evaluate(
                '(function(){'
                . ' var btn=document.getElementById("ms-hint");'
                . ' var text=document.getElementById("ms-hint-text");'
                . ' var rect=btn?btn.getBoundingClientRect():null;'
                . ' var cells=document.querySelectorAll("#ms-board .ms-cell");'
                . ' return {exists:!!btn,'
                . '  label:text?text.textContent.trim():(btn?btn.textContent.trim():""),'
                . '  disabled:btn?btn.disabled:null,'
                . '  visible:!!btn && !!rect && rect.width>0 && rect.height>0,'
                . '  cells:cells.length,'
                . '  open:document.querySelectorAll("#ms-board .ms-cell.open").length,'
                . '  hintMarks:document.querySelectorAll("#ms-board .ms-cell.is-hint").length,'
                . '  mineHit:document.querySelectorAll("#ms-board .ms-cell.mine-hit").length,'
                . '  hub:!!document.querySelector(".result-hub"),'
                . '  path:location.pathname+location.search,'
                . '  overflow:document.documentElement.scrollWidth-window.innerWidth};'
                . '})()'
            );
            return is_array($ui) ? $ui : [];
        };

        $waitBoard = static function () use ($cdp): bool {
            return chrome_test_wait(
                $cdp,
                '(function(){'
                . ' var cells=document.querySelectorAll("#ms-board .ms-cell").length;'
                . ' var gate=document.querySelector("[data-game-start-gate]");'
                . ' if (cells>0) { if (gate && !gate.hidden) return false; return true; }'
                . ' if (gate && !gate.hidden) { var b=document.querySelector("[data-game-start]"); if (b) b.click(); }'
                . ' return false;'
                . '})()',
                20,
                'Minesweeper-Board'
            );
        };
        $clickHint = static function () use ($cdp): void {
            $cdp->evaluate('(function(){var b=document.getElementById("ms-hint"); if(b) b.click(); return true;})()');
        };
        $waitLabelAndOpen = static function (string $label, int $minOpen) use ($cdp): bool {
            return chrome_test_wait(
                $cdp,
                '(function(){'
                . ' var t=document.getElementById("ms-hint-text");'
                . ' var open=document.querySelectorAll("#ms-board .ms-cell.open").length;'
                . ' var grenze=' . (int)$minOpen . ';'
                . ' return !!t && t.textContent.trim()===' . json_encode($label) . ' && open>grenze;'
                . '})()',
                12,
                'Hinweis ' . $label
            );
        };

        // 1) Gastmodus: 3 lokale Hinweise, danach „Tipp kaufen“.
        $cdp->navigate($baseUrl . '/games/minesweeper/?difficulty=hard', '/games/minesweeper/');
        mh_check('Gast: Minesweeper-Seite ist bereit', $waitBoard());
        $guestUi0 = $readHintUi();
        mh_check('Gast sieht Hinweis-Knopf mit „Hinweis (3)“',
            ($guestUi0['exists'] ?? false) && ($guestUi0['visible'] ?? false)
            && ($guestUi0['label'] ?? '') === 'Hinweis (3)'
            && ($guestUi0['disabled'] ?? true) === false
            && (int)($guestUi0['cells'] ?? 0) === 256
            && (int)($guestUi0['open'] ?? 0) > 0,
            json_encode($guestUi0, JSON_UNESCAPED_UNICODE));
        $guestOpen = (int)($guestUi0['open'] ?? 0);
        foreach ([['Hinweis (2)', 1], ['Hinweis (1)', 2], ['Tipp kaufen', 3]] as [$label, $round]) {
            $clickHint();
            $ok = $waitLabelAndOpen($label, $guestOpen);
            $ui = $readHintUi();
            mh_check('Gast: ' . $round . '. Hinweis öffnet ein sicheres Feld (' . $label . ')',
                $ok && (int)($ui['mineHit'] ?? 1) === 0 && ($ui['hub'] ?? true) === false,
                json_encode($ui, JSON_UNESCAPED_UNICODE));
            $guestOpen = (int)($ui['open'] ?? $guestOpen);
            if ($round === 1) {
                // Neuladen: Der Gast behält Feld und verbrauchten freien Hinweis lokal.
                $cdp->navigate($baseUrl . '/games/minesweeper/?difficulty=hard', '/games/minesweeper/');
                $guestRestored = chrome_test_wait(
                    $cdp,
                    '(function(){var t=document.getElementById("ms-hint-text");'
                    . ' var cells=document.querySelectorAll("#ms-board .ms-cell").length;'
                    . ' return cells>0 && !!t && t.textContent.trim()==="Hinweis (2)";})()',
                    20,
                    'Gast-Fortsetzen mit lokalem Hinweiszähler'
                );
                $guestReloadUi = $readHintUi();
                mh_check('Gast: Neuladen behält Feld und verbrauchten Hinweis („Hinweis (2)“)',
                    $guestRestored && (int)($guestReloadUi['open'] ?? 0) === $guestOpen
                    && ($guestReloadUi['disabled'] ?? true) === false
                    && ($guestReloadUi['hub'] ?? true) === false,
                    json_encode($guestReloadUi, JSON_UNESCAPED_UNICODE));
                $guestOpen = (int)($guestReloadUi['open'] ?? $guestOpen);
            }
        }
        $cdp->call('Emulation.setDeviceMetricsOverride', ['width' => 640, 'height' => 360, 'deviceScaleFactor' => 1, 'mobile' => true]);
        $mobileUi = $readHintUi();
        mh_check('Schmales Querformat: Hinweis-Knopf sichtbar, kein waagerechter Überlauf',
            ($mobileUi['visible'] ?? false) && (int)($mobileUi['overflow'] ?? 99) <= 1,
            json_encode(['visible' => $mobileUi['visible'] ?? null, 'overflow' => $mobileUi['overflow'] ?? null]));
        $cdp->call('Emulation.clearDeviceMetricsOverride');
        $clickHint();
        $guestShopReached = chrome_test_wait(
            $cdp,
            '(function(){var path=location.pathname; var decoded="";'
            . ' try { decoded=decodeURIComponent(location.search); } catch(e) { decoded=location.search; }'
            . ' var shop=path.indexOf("/shop.php")!==-1 && location.search.indexOf("tab=hints")!==-1;'
            . ' var login=path.indexOf("/login.php")!==-1 && decoded.indexOf("shop.php?tab=hints")!==-1;'
            . ' return shop || login;})()',
            15,
            'Gast Tipp kaufen führt zu Shop oder Anmeldung'
        );
        mh_check('Gast: „Tipp kaufen“ führt zu Shop bzw. Anmeldung mit Rückkehr zum Tipp-Tab', $guestShopReached);

        // 2) Angemeldetes Konto mit 2 Marken: 3 frei, dann 2 bezahlt, dann Shop.
        $nameC = 'mshint_c_' . $suffix;
        $passC = 'MinesHint123!';
        $userC = mh_user($nameC, $passC);
        for ($i = 0; $i < 2; $i++) {
            store_buy_consumable(db_row('SELECT * FROM users WHERE id = ?', [$userC]), 'hint_1');
        }
        mh_check('Browser-Konto hat 2 Tipp-Marken', store_consumable_quantity($userC, 'hint') === 2);

        $cdp->navigate($baseUrl . '/login.php', '/login.php');
        $loginFill = $cdp->evaluate(
            '(function(){var i=document.getElementById("identity"),p=document.getElementById("password");'
            . ' if(!i||!p||!i.form) return "missing";'
            . ' i.value=' . json_encode($nameC) . '; p.value=' . json_encode($passC) . ';'
            . ' i.form.submit(); return "ok";})()'
        );
        mh_check('Login-Formular ist bedienbar', $loginFill === 'ok', (string)$loginFill);
        $logged = chrome_test_wait(
            $cdp,
            '(function(){return String(location.pathname)!=="/login.php" && !!(window.Platform&&Platform.user);})()',
            15,
            'Login Browser-Konto'
        );
        mh_check('Browser ist mit dem Minesweeper-Testkonto angemeldet', $logged);
        if (!$logged) throw new RuntimeException('Login fehlgeschlagen.');

        $cdp->navigate($baseUrl . '/games/minesweeper/?difficulty=hard', '/games/minesweeper/');
        mh_check('Angemeldet: Minesweeper-Seite ist bereit', $waitBoard());
        $userUi0 = $readHintUi();
        mh_check('Angemeldet: Hinweis-Knopf startet mit „Hinweis (3)“',
            ($userUi0['label'] ?? '') === 'Hinweis (3)' && ($userUi0['disabled'] ?? true) === false,
            json_encode($userUi0, JSON_UNESCAPED_UNICODE));
        $userOpen = (int)($userUi0['open'] ?? 0);
        foreach ([['Hinweis (2)', 1], ['Hinweis (1)', 2], ['Tipp (2)', 3], ['Tipp (1)', 4]] as [$label, $round]) {
            $clickHint();
            $ok = $waitLabelAndOpen($label, $userOpen);
            $ui = $readHintUi();
            mh_check('Angemeldet: ' . $round . '. Hinweis nutzt Serverzähler (' . $label . ')',
                $ok && (int)($ui['mineHit'] ?? 1) === 0 && ($ui['hub'] ?? true) === false,
                json_encode($ui, JSON_UNESCAPED_UNICODE));
            if ($round === 4) {
                mh_check('Vom Tipp geöffnetes Feld ist kurz markiert', (int)($ui['hintMarks'] ?? 0) >= 1,
                    json_encode(['hintMarks' => $ui['hintMarks'] ?? null]));
            }
            $userOpen = (int)($ui['open'] ?? $userOpen);
        }
        $activeSession = db_row(
            'SELECT token, state_json FROM game_sessions WHERE user_id = ? AND status = "active" ORDER BY id DESC LIMIT 1',
            [$userC]
        );
        $activeState = json_decode((string)($activeSession['state_json'] ?? ''), true) ?: [];
        mh_check('Server speichert 3 freie und 1 bezahlten Hinweis, Marke verbraucht',
            store_consumable_quantity($userC, 'hint') === 1
            && (int)($activeState['free_hints_used'] ?? -1) === 3
            && (int)($activeState['paid_hints'] ?? -1) === 1,
            json_encode(['marks' => store_consumable_quantity($userC, 'hint'), 'free' => $activeState['free_hints_used'] ?? null, 'paid' => $activeState['paid_hints'] ?? null]));

        // Neuladen: gespeichertes Feld wird fortgesetzt, Status liefert die Zähler.
        $cdp->navigate($baseUrl . '/games/minesweeper/?difficulty=hard', '/games/minesweeper/');
        $restored = chrome_test_wait(
            $cdp,
            '(function(){var t=document.getElementById("ms-hint-text");'
            . ' var cells=document.querySelectorAll("#ms-board .ms-cell").length;'
            . ' return cells>0 && !!t && t.textContent.trim()==="Tipp (1)";})()',
            20,
            'Fortsetzen mit Serverzählern'
        );
        $restoredUi = $readHintUi();
        mh_check('Nach Neuladen bleiben Feld und Zähler erhalten („Tipp (1)“)',
            $restored && (int)($restoredUi['open'] ?? 0) === $userOpen
            && ($restoredUi['disabled'] ?? true) === false
            && ($restoredUi['hub'] ?? true) === false,
            json_encode($restoredUi, JSON_UNESCAPED_UNICODE));
        $clickHint();
        $fifthOk = $waitLabelAndOpen('Tipp kaufen', $userOpen);
        $fifthUi = $readHintUi();
        mh_check('Fünfter Hinweis verbraucht die letzte Marke und öffnet ein sicheres Feld',
            $fifthOk && (int)($fifthUi['mineHit'] ?? 1) === 0 && ($fifthUi['hub'] ?? true) === false,
            json_encode($fifthUi, JSON_UNESCAPED_UNICODE));
        $activeState2 = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [(string)($activeSession['token'] ?? '')]), true) ?: [];
        mh_check('Letzte Marke verbraucht, paid_hints=2',
            store_consumable_quantity($userC, 'hint') === 0
            && (int)($activeState2['paid_hints'] ?? -1) === 2);

        $clickHint();
        $shopReached = chrome_test_wait(
            $cdp,
            '(function(){return location.pathname.indexOf("/shop.php")!==-1 && location.search.indexOf("tab=hints")!==-1'
            . ' && document.body.innerText.indexOf("gemeinsame Tipp-Marke")!==-1'
            . ' && document.body.innerText.indexOf("Minesweeper")!==-1;})()',
            15,
            'Weiterleitung zum Tipp-Shop'
        );
        mh_check('Ohne Marke führt „Tipp kaufen“ zum Shop-Tab Tipps mit gemeinsamer Regel', $shopReached);
        $stateAfterRedirect = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [(string)($activeSession['token'] ?? '')]), true) ?: [];
        mh_check('Fehlgeschlagener Tipp ohne Marke ändert den Serverzustand nicht',
            (int)($stateAfterRedirect['paid_hints'] ?? -1) === 2
            && store_consumable_quantity($userC, 'hint') === 0);
    }
} catch (Throwable $e) {
    mh_check('Minesweeper-Tipp-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) {
        try { $cdp->call('Browser.close'); } catch (Throwable $e) {}
        $cdp->close();
    }
    if ($proc !== null) chrome_test_stop($proc, $profile, $log);
    foreach ($createdIds as $id) {
        foreach (['game_scores', 'game_sessions', 'daily_attempts', 'user_achievements', 'user_entitlements', 'user_stats', 'user_consumables'] as $table) {
            try { dbq('DELETE FROM ' . $table . ' WHERE user_id = ?', [$id]); } catch (Throwable $e) {}
        }
        try { dbq('DELETE FROM users WHERE id = ?', [$id]); } catch (Throwable $e) {}
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Minesweeper-Tipp-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Minesweeper-Tipp-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
