<?php
/**
 * Shop-Ablauftest
 * ============================================================
 * Prüft Guthaben, Kosmetik, Tipp-Marken und die serverseitigen Gates für
 * Premium-Spiele und Boss-Modi. Der HTTP-Testserver muss laufen; test-all.php
 * startet ihn automatisch.
 *
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/store-test.php [URL]
 *
 * Es werden ausschließlich Wegwerfkonten angelegt und am Ende gelöscht.
 * Die Premium-/Boss-Flags von 2048 und Sudoku werden für die Dauer des Tests
 * gesetzt und im finally-Block wiederhergestellt.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('STORE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/store-test.php');

const STORE_TEST_PASSWORD = 'StoreTest123!';

$checks = 0;
$failures = 0;

function st_check(string $label, bool $ok, string $detail = ''): void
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

/** HTTP-Client mit eigenem Cookie-Jar und CSRF-Token. */
final class StoreClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_store_');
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
    public function request(string $method, string $path, $body = null, bool $jsonBody = false, bool $follow = true, bool $withCsrf = true): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($withCsrf && $this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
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

    /** JSON-API; __status bleibt für gezielte 403/409-Prüfungen erhalten. */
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

    public function postForm(string $path, array $fields, bool $follow = true, bool $withCsrf = true): array
    {
        return $this->request('POST', $path, $fields, false, $follow, $withCsrf);
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            $this->lastError = 'CSRF-Feld auf login.php nicht gefunden (HTTP ' . $page['code'] . ')';
            return false;
        }

        $this->postForm('/login.php', [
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

// ------------------------------------------------------------------ Testdaten

/** @return array{id:int, username:string, password:string} */
function st_user(string $tag, int $points, int $level): array
{
    $username = 'st_' . substr(hash('sha256', $tag . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(STORE_TEST_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$id, $points, xp_for_level($level), $level]
    );
    return ['id' => $id, 'username' => $username, 'password' => STORE_TEST_PASSWORD];
}

function st_fetch(int $id): array
{
    store_clear_cache();
    $user = db_row(
        'SELECT u.*, s.total_points, s.points_spent, s.total_xp, s.level
           FROM users u JOIN user_stats s ON s.user_id = u.id WHERE u.id = ?',
        [$id]
    );
    if (!$user) throw new RuntimeException('Testkonto fehlt: ' . $id);
    $user['cosmetics'] = store_equipped($id);
    return $user;
}

function st_spent(int $id): int
{
    return (int)db_val('SELECT points_spent FROM user_stats WHERE user_id = ?', [$id]);
}

function st_balance(int $id): int
{
    return (int)db_val('SELECT total_points - points_spent FROM user_stats WHERE user_id = ?', [$id]);
}

function st_count(string $table, int $id): int
{
    return (int)db_val("SELECT COUNT(*) FROM {$table} WHERE user_id = ?", [$id]);
}

function st_value(int $id, string $table, string $column, string $key): string
{
    return (string)db_val(
        "SELECT {$column} FROM {$table} WHERE user_id = ? AND item_key = ?",
        [$id, $key]
    );
}

$createdIds = [];
$g2048 = db_row('SELECT * FROM games WHERE game_key = "g2048"');
$sudoku = db_row('SELECT * FROM games WHERE game_key = "sudoku"');
$connectFour = db_row('SELECT * FROM games WHERE game_key = "connect-four"');
if (!$g2048 || !$sudoku || !$connectFour) {
    fwrite(STDERR, "g2048 oder Sudoku fehlt in der Datenbank.\n");
    exit(2);
}

try {
    // -------------------------------------------------------------- 1. Katalog & Migration
    $static = store_static_catalog();
    $keys = array_keys($static);
    st_check('Katalogschlüssel sind eindeutig', count($keys) === count(array_unique($keys)));
    st_check('Katalog enthält alle 6 Style-Slots', array_values(array_unique(array_column(
        array_filter($static, fn($i) => $i['kind'] === 'cosmetic'),
        'slot'
    ))) === ['avatar_color', 'avatar_frame', 'profile_theme', 'title', 'name_effect', 'showcase']);
    $slots = ['avatar_color', 'avatar_frame', 'profile_theme', 'title', 'name_effect', 'showcase'];
    $slotOk = true;
    foreach ($static as $item) {
        if ($item['kind'] === 'cosmetic' && !in_array($item['slot'] ?? '', $slots, true)) $slotOk = false;
        if ((int)($item['price'] ?? 0) <= 0 || (int)($item['min_level'] ?? 0) < 1) $slotOk = false;
    }
    st_check('Preise positiv, Level gültig, Slots bekannt', $slotOk);
    st_check('Profilbild-Farbe Level 5 kostet 200', store_item('avatar_polar')['min_level'] === 5 && store_item('avatar_polar')['price'] === 200);
    st_check('Sechs freie Avatar-Farben bleiben frei', count(store_free_avatar_presets()) === 6);
    st_check('Kein XP-/Level-/Daily-Kauf im Katalog', !array_filter($static, fn($i) => in_array($i['kind'] ?? '', ['xp', 'level', 'daily'], true)));
    st_check('Shop-Migration aktiv (points_spent + Tabellen)', db_table_has_column('user_stats', 'points_spent')
        && db_table_exists('user_entitlements') && db_table_exists('user_consumables'));

    // -------------------------------------------------------------- 2./3./4. Kaufregeln
    $a = st_user('a', 10000, 30);
    $createdIds[] = $a['id'];
    st_check('Startguthaben = Lebenszeitpunkte', user_points_balance($a['id']) === 10000);

    st_check('Freie Avatarfarbe wählbar, ungekaufte Premiumfarbe nicht',
        store_avatar_allowed($a['id'], 'a1') && !store_avatar_allowed($a['id'], 'c2'));

    $low = st_user('low', 10000, 1);
    $createdIds[] = $low['id'];
    $r = store_buy_entitlement(st_fetch($low['id']), 'avatar_polar');
    st_check('Kauf unter Mindestlevel abgelehnt', empty($r['ok']) && st_spent($low['id']) === 0);

    $poor = st_user('poor', 99, 3);
    $createdIds[] = $poor['id'];
    $r = store_buy_entitlement(st_fetch($poor['id']), 'title_tinkerer');
    st_check('Kauf mit zu wenig Guthaben abgelehnt', empty($r['ok']) && st_spent($poor['id']) === 0);
    dbq('UPDATE user_stats SET total_points = 100 WHERE user_id = ?', [$poor['id']]);
    $r = store_buy_entitlement(st_fetch($poor['id']), 'title_tinkerer');
    st_check('Kauf mit exaktem Guthaben erlaubt', !empty($r['ok']) && st_spent($poor['id']) === 100 && st_balance($poor['id']) === 0);

    $r = store_equip_cosmetic(st_fetch($a['id']), 'frame_silver');
    st_check('Ausrüsten ohne Besitz abgelehnt', empty($r['ok']));

    $r = store_buy_entitlement(st_fetch($a['id']), 'avatar_polar');
    st_check('Kauf erzeugt negative Punktebuchung', (int)db_val(
        'SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND delta = -200',
        [$a['id']]
    ) === 1);
    st_check('Avatar-Farbe gekauft und automatisch ausgerüstet', !empty($r['ok'])
        && st_value($a['id'], 'user_entitlements', 'item_key', 'avatar_polar') === 'avatar_polar'
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$a['id']]) === 'c1'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_color"', [$a['id']]) === 'avatar_polar');

    $spentAfterFirst = st_spent($a['id']);
    $r = store_buy_entitlement(st_fetch($a['id']), 'avatar_polar');
    st_check('Doppelkauf bucht nicht doppelt ab', empty($r['ok']) && st_spent($a['id']) === $spentAfterFirst);

    $r = store_buy_entitlement(st_fetch($a['id']), 'frame_gold');
    $r2 = store_buy_entitlement(st_fetch($a['id']), 'theme_cosmos');
    $r3 = store_buy_entitlement(st_fetch($a['id']), 'title_legend');
    $r4 = store_buy_entitlement(st_fetch($a['id']), 'effect_prism');
    st_check('Rahmen, Theme, Titel und Namenseffekt gekauft', !empty($r['ok']) && !empty($r2['ok']) && !empty($r3['ok']) && !empty($r4['ok']));

    // -------------------------------------------------------------- 6. Profil-HTML
    $clientA = new StoreClient($baseUrl);
    st_check('Login Testkonto A', $clientA->login($a['username'], $a['password']), $clientA->error());
    $profile = $clientA->request('GET', '/profile.php')['body'];
    st_check('Rahmen im Profil-HTML', str_contains($profile, 'frame-gold'));
    st_check('Theme im Profil-HTML', str_contains($profile, 'theme-cosmos'));
    st_check('Titel im Profil-HTML', str_contains($profile, 'Nexus-Legende'));
    st_check('Namenseffekt im Profil-HTML', str_contains($profile, 'name-effect-prism'));
    st_check('Verfügbares Guthaben im Profil-HTML', str_contains($profile, 'Verfügbar'));
    $shopHtml = $clientA->request('GET', '/shop.php?tab=hints')['body'];
    st_check('Shop zeigt Tipp-Pakete', str_contains($shopHtml, '1 Tipp') && str_contains($shopHtml, 'Tipp-Marken'));
    st_check('Lebenszeitpunkte bleiben nach Ausgaben unverändert', (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$a['id']]) === 10000);
    $unownedAvatar = $clientA->postForm('/profile.php', ['action' => 'avatar', 'preset' => 'c2']);
    st_check('Profilformular weist ungekaufte Avatarfarbe ab',
        str_contains($unownedAvatar['body'], 'besitzt du noch nicht')
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$a['id']]) === 'c1');

    // -------------------------------------------------------------- 7. Sudoku-Tipp
    $r = store_buy_consumable(st_fetch($a['id']), 'hint_3');
    st_check('Tipp-Paket gekauft', !empty($r['ok']) && store_consumable_quantity($a['id'], 'hint') === 3);

    $start = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'difficulty' => 'easy']);
    $token = (string)($start['token'] ?? '');
    st_check('Sudoku-Session gestartet', !empty($start['ok']) && preg_match('/^[a-f0-9]{64}$/', $token) === 1, (string)($start['error'] ?? ''));
    $puzzleResponse = $clientA->api('POST', '/api/sudoku-puzzle.php', ['token' => $token]);
    st_check('Serverseitiges Sudoku-Rätsel geladen', !empty($puzzleResponse['ok']) && count($puzzleResponse['puzzle'] ?? []) === 81, (string)($puzzleResponse['error'] ?? ''));
    $sessionState = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]), true);
    $puzzle = array_map('intval', $sessionState['puzzle'] ?? []);
    $solution = array_map('intval', $sessionState['solution'] ?? []);
    st_check('Sudoku-Rätsel liegt serverseitig vor', count($puzzle) === 81 && count($solution) === 81);

    $hint = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $token, 'board' => $puzzle]);
    $cell = (int)($hint['cell'] ?? -1);
    st_check('Tipp liefert Zelle und Lösungswert', !empty($hint['ok']) && $cell >= 0 && $cell < 81 && (int)$hint['value'] === $solution[$cell]);
    st_check('Erster Hinweis ist kostenlos', empty($hint['paid']) && (int)($hint['free_hints_used'] ?? -1) === 1);
    st_check('Kostenloser Hinweis verbraucht keine Marke', store_consumable_quantity($a['id'], 'hint') === 3);

    $hint2 = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $token, 'board' => $puzzle]);
    $hint3 = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $token, 'board' => $puzzle]);
    $hintState = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]), true);
    st_check('Drei freie Hinweise pro Runde', !empty($hint2['ok']) && !empty($hint3['ok'])
        && (int)($hint3['free_left'] ?? -1) === 0
        && (int)($hintState['free_hints_used'] ?? 0) === 3
        && (int)($hintState['paid_hints'] ?? 0) === 0
        && store_consumable_quantity($a['id'], 'hint') === 3);
    $puzzleReload = $clientA->api('POST', '/api/sudoku-puzzle.php', ['token' => $token]);
    st_check('Server meldet verbrauchte freie Hinweise beim Neuladen',
        !empty($puzzleReload['ok'])
        && (int)($puzzleReload['free_hints_used'] ?? -1) === 3
        && (int)($puzzleReload['paid_hints'] ?? -1) === 0);

    $paidHint = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $token, 'board' => $puzzle]);
    st_check('Vierter Hinweis ist ein bezahlter Tipp', !empty($paidHint['ok'])
        && !empty($paidHint['paid'])
        && (int)($paidHint['paid_hints'] ?? 0) === 1);
    st_check('Bezahlter Tipp verbraucht genau eine Marke', store_consumable_quantity($a['id'], 'hint') === 2);
    $hintState = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]), true);
    st_check('Gekaufter Tipp wird als paid_hints markiert', (int)($hintState['paid_hints'] ?? 0) === 1);

    $idemId = 'idem-' . bin2hex(random_bytes(6));
    $idemOne = $clientA->api('POST', '/api/sudoku-hint.php', [
        'token' => $token, 'board' => $puzzle, 'request_id' => $idemId,
    ]);
    $idemMarks = store_consumable_quantity($a['id'], 'hint');
    $idemTwo = $clientA->api('POST', '/api/sudoku-hint.php', [
        'token' => $token, 'board' => $puzzle, 'request_id' => $idemId,
    ]);
    st_check('Wiederholter Tipp-Request belastet nur einmal',
        !empty($idemOne['ok']) && !empty($idemTwo['ok'])
        && (int)$idemOne['cell'] === (int)$idemTwo['cell']
        && (int)$idemOne['value'] === (int)$idemTwo['value']
        && $idemMarks === 1
        && store_consumable_quantity($a['id'], 'hint') === 1);

    dbq('UPDATE user_consumables SET quantity = 0 WHERE user_id = ? AND item_key = "hint"', [$a['id']]);
    $noMark = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $token, 'board' => $puzzle]);
    st_check('Ohne Marke kein Tipp', empty($noMark['ok']) && (int)($noMark['__status'] ?? 0) === 409);

    // End-to-End: Die mit Tipp gelöste Runde landet als assisted in der Wertung
    // und wird von der unassisted Sudoku-Bestenliste ausgeschlossen.
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$token]);
    $assistedSubmit = $clientA->api('POST', '/api/submit-score.php', ['token' => $token, 'result' => ['grid' => $solution]]);
    st_check('Sudoku mit gekauftem Tipp gewertet', !empty($assistedSubmit['ok']), (string)($assistedSubmit['error'] ?? ''));
    $assistedScore = db_row(
        'SELECT assisted, score_value FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$a['id'], $sudoku['id']]
    );
    st_check('Wertung ist als assisted markiert', (int)($assistedScore['assisted'] ?? 0) === 1);
    // Positivkontrolle: Ein normaler Lauf bleibt sichtbar, der assisted-Lauf nicht.
    $leader = st_user('leader', 0, 1);
    $createdIds[] = $leader['id'];
    $clientL = new StoreClient($baseUrl);
    st_check('Login unassisted Kontrollkonto', $clientL->login($leader['username'], $leader['password']), $clientL->error());
    $leaderStart = $clientL->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'difficulty' => 'easy']);
    $leaderToken = (string)($leaderStart['token'] ?? '');
    $clientL->api('POST', '/api/sudoku-puzzle.php', ['token' => $leaderToken]);
    $leaderState = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$leaderToken]), true);
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$leaderToken]);
    $leaderSubmit = $clientL->api('POST', '/api/submit-score.php', [
        'token' => $leaderToken,
        'result' => ['grid' => array_map('intval', $leaderState['solution'] ?? [])],
    ]);
    st_check('Unassisted Kontrolllauf gewertet', !empty($leaderSubmit['ok']), (string)($leaderSubmit['error'] ?? ''));
    $anonymousBoard = new StoreClient($baseUrl);
    $boardHtml = $anonymousBoard->request('GET', '/leaderboard.php?board=game&game=sudoku')['body'];
    st_check('Unassisted Lauf bleibt in der Bestenliste', str_contains($boardHtml, $leader['username']));
    st_check('Assisted-Lauf fehlt in der unassisted Bestenliste',
        $boardHtml !== '' && !str_contains($boardHtml, $a['username']));

    // -------------------------------------------------------------- 7b. Daily + assisted
    // Ein bezahlter Tipp in der Tages-Challenge wird in daily_attempts markiert
    // und aus Rang/Tagesliste ausgeschlossen.
    dbq('UPDATE user_consumables SET quantity = 1 WHERE user_id = ? AND item_key = "hint"', [$a['id']]);
    $dailyStartA = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'daily' => true]);
    $dailyTokenA = (string)($dailyStartA['token'] ?? '');
    st_check('Daily-Sudoku gestartet', !empty($dailyStartA['ok']) && preg_match('/^[a-f0-9]{64}$/', $dailyTokenA) === 1, (string)($dailyStartA['error'] ?? ''));
    $dailyPuzzleA = $clientA->api('POST', '/api/sudoku-puzzle.php', ['token' => $dailyTokenA]);
    $dailyStateA = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$dailyTokenA]), true);
    $dailyHintA = null;
    for ($i = 0; $i < 4; $i++) {
        $dailyHintA = $clientA->api('POST', '/api/sudoku-hint.php', ['token' => $dailyTokenA, 'board' => $dailyStateA['puzzle'] ?? []]);
    }
    st_check('Daily-Tipp liefert Lösungswert', !empty($dailyPuzzleA['ok']) && !empty($dailyHintA['ok']));
    st_check('Daily-Tipp ist nach drei freien Hinweisen bezahlt', !empty($dailyHintA['paid']));
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$dailyTokenA]);
    $dailySubmitA = $clientA->api('POST', '/api/submit-score.php', [
        'token' => $dailyTokenA,
        'result' => ['grid' => array_map('intval', $dailyStateA['solution'] ?? [])],
    ]);
    st_check('Daily mit Tipp gewertet', !empty($dailySubmitA['ok']), (string)($dailySubmitA['error'] ?? ''));
    $dailyAttemptA = db_row(
        'SELECT assisted, points FROM daily_attempts WHERE challenge_date = ? AND game_key = "sudoku" AND user_id = ?',
        [daily_today(), $a['id']]
    );
    st_check('Daily-Versuch ist als assisted markiert', (int)($dailyAttemptA['assisted'] ?? 0) === 1);
    $dailyApiA = $clientA->api('GET', '/api/daily.php?game_key=sudoku');
    $dailyEntryA = null;
    foreach (($dailyApiA['games'] ?? []) as $entry) {
        if (($entry['game_key'] ?? '') === 'sudoku') $dailyEntryA = $entry;
    }
    st_check('Daily-API kennzeichnet assisted ohne Rang', !empty($dailyEntryA['assisted']) && ($dailyEntryA['rank'] ?? null) === null);
    $dailyPageA = $clientA->request('GET', '/daily.php?game=sudoku')['body'];
    st_check('Daily-Seite zeigt Tipp-Hilfe', str_contains($dailyPageA, 'Tipp-Hilfe'));
    $dailyBoardA = daily_leaderboard('sudoku', daily_today(), 50);
    st_check('Assisted-Daily fehlt in der Tagesrangliste', !array_filter($dailyBoardA, fn($row) => (int)$row['user_id'] === (int)$a['id']));

    // Positivkontrolle: ein unassisted Daily-Lauf bleibt sichtbar und hat einen Rang.
    $leaderDailyStart = $clientL->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'daily' => true]);
    $leaderDailyToken = (string)($leaderDailyStart['token'] ?? '');
    $clientL->api('POST', '/api/sudoku-puzzle.php', ['token' => $leaderDailyToken]);
    $leaderDailyState = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$leaderDailyToken]), true);
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$leaderDailyToken]);
    $leaderDailySubmit = $clientL->api('POST', '/api/submit-score.php', [
        'token' => $leaderDailyToken,
        'result' => ['grid' => array_map('intval', $leaderDailyState['solution'] ?? [])],
    ]);
    st_check('Unassisted Daily gewertet', !empty($leaderDailySubmit['ok']), (string)($leaderDailySubmit['error'] ?? ''));
    $dailyBoard = daily_leaderboard('sudoku', daily_today(), 50);
    st_check('Unassisted Daily bleibt in der Tagesrangliste', (bool)array_filter($dailyBoard, fn($row) => (int)$row['user_id'] === (int)$leader['id']));

    // -------------------------------------------------------------- 8. Premium-Spiel
    dbq('UPDATE games SET is_premium = 1, unlock_price = 1200, unlock_min_level = 1 WHERE id = ?', [$g2048['id']]);
    $b = st_user('b', 5000, 1);
    $createdIds[] = $b['id'];
    $clientB = new StoreClient($baseUrl);
    st_check('Login Testkonto B', $clientB->login($b['username'], $b['password']), $clientB->error());

    // Premium-Spiele dürfen in keiner Daily-Oberfläche auftauchen oder eine
    // Tages-Challenge anlegen; der API-Start bleibt zusätzlich gesperrt.
    dbq('UPDATE games SET is_premium = 1, unlock_price = 100, unlock_min_level = 1 WHERE id = ?', [$sudoku['id']]);
    dbq('DELETE FROM daily_challenges WHERE challenge_date = ? AND game_key = "sudoku"', [daily_today()]);
    $premiumDailyPage = $clientA->request('GET', '/daily.php')['body'];
    $premiumDailyApi = $clientA->api('GET', '/api/daily.php');
    $premiumDailyKeys = array_column($premiumDailyApi['games'] ?? [], 'game_key');
    st_check('Premium-Spiel fehlt in Daily-Tabs', !str_contains($premiumDailyPage, 'daily.php?game=sudoku'));
    st_check('Premium-Spiel fehlt in Daily-API', !in_array('sudoku', $premiumDailyKeys, true));
    st_check('Premium-Spiel legt keine Tages-Challenge an', (int)db_val(
        'SELECT COUNT(*) FROM daily_challenges WHERE challenge_date = ? AND game_key = "sudoku"', [daily_today()]
    ) === 0 && !isset(daily_games()['sudoku']));

    $premiumPage = $clientB->request('GET', '/games/2048/index.php')['body'];
    st_check('Premium-Spielseite zeigt Paywall', str_contains($premiumPage, 'Premium-Spiel') && str_contains($premiumPage, 'freischalten'));
    st_check('Premium-Spiel lädt keine Spiel-JS', !str_contains($premiumPage, 'games/2048/game.js'));
    $blocked = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'easy']);
    st_check('Direkter Start ohne Kauf ist gesperrt', empty($blocked['ok']) && (int)($blocked['__status'] ?? 0) === 403);
    $saveBlocked = $clientB->api('POST', '/api/save-game.php', ['game_key' => 'g2048', 'state' => ['x' => 1]]);
    $loadBlocked = $clientB->api('GET', '/api/load-game.php?game_key=g2048');
    st_check('Save/Load ohne Kauf ist gesperrt', empty($saveBlocked['ok']) && empty($loadBlocked['ok'])
        && (int)($saveBlocked['__status'] ?? 0) === 403 && (int)($loadBlocked['__status'] ?? 0) === 403);

    $balanceBefore = st_balance($b['id']);
    $noCsrf = $clientB->postForm('/shop.php', [
        'action' => 'buy',
        'item'   => 'game:' . $g2048['id'],
    ], false, false);
    st_check('Shop-POST ohne CSRF abgelehnt', (int)$noCsrf['code'] === 302 && st_balance($b['id']) === $balanceBefore
        && !user_owns($b['id'], 'game:' . $g2048['id']));

    $buy = $clientB->postForm('/shop.php', [
        'action' => 'buy',
        'item'   => 'game:' . $g2048['id'],
        'next'   => 'game',
    ], false);
    st_check('Premium-Kauf über Shop leitet zum Spiel', (int)$buy['code'] === 302
        && str_contains($buy['location'], '/games/2048/')
        && user_owns($b['id'], 'game:' . $g2048['id']));
    st_check('Premium-Kauf bucht Preis ab', st_balance($b['id']) === $balanceBefore - 1200);

    $openPage = $clientB->request('GET', '/games/2048/index.php')['body'];
    st_check('Premium-Spielseite nach Kauf geöffnet', !str_contains($openPage, 'Premium-Spiel') && str_contains($openPage, 'games/2048/game.js'));
    $started = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'easy']);
    st_check('Start nach Kauf erlaubt', !empty($started['ok']) && strlen((string)($started['token'] ?? '')) === 64);

    // Tages-Challenge schließt Premium-Spiele aus (auch für Besitzer).
    dbq('UPDATE games SET is_premium = 1, unlock_price = 100, unlock_min_level = 1 WHERE id = ?', [$sudoku['id']]);
    $daily = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'daily' => true]);
    st_check('Daily schließt Premium-Spiel aus', empty($daily['ok']) && (int)($daily['__status'] ?? 0) === 403);
    dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ? WHERE id = ?', [
        (int)$sudoku['is_premium'], (int)$sudoku['unlock_price'], (int)$sudoku['unlock_min_level'], $sudoku['id'],
    ]);

    // Premium-Gates gelten auch für 1v1-Einladungen: Sender und Empfänger
    // müssen das Spiel besitzen, bevor eine Herausforderung entsteht.
    dbq('UPDATE games SET is_premium = 1, unlock_price = 100, unlock_min_level = 1 WHERE id = ?', [$connectFour['id']]);
    $connectFourBuy = store_buy_entitlement(st_fetch($b['id']), 'game:' . $connectFour['id']);
    st_check('Premium-1v1-Spiel für Empfänger-Test gekauft', !empty($connectFourBuy['ok']));
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, created_at) VALUES (?, ?, "accepted", NOW())', [$a['id'], $b['id']]);
    $inviteSender = $clientA->api('POST', '/api/invites.php', ['action' => 'send', 'user_id' => $b['id'], 'game_key' => 'connect-four']);
    $inviteTarget = $clientB->api('POST', '/api/invites.php', ['action' => 'send', 'user_id' => $a['id'], 'game_key' => 'connect-four']);
    st_check('Premium-Einladung: Sender ohne Kauf gesperrt', empty($inviteSender['ok']) && (int)($inviteSender['__status'] ?? 0) === 403);
    st_check('Premium-Einladung: Empfänger ohne Kauf gesperrt', empty($inviteTarget['ok']) && (int)($inviteTarget['__status'] ?? 0) === 409);
    dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ? WHERE id = ?', [
        (int)$connectFour['is_premium'], (int)$connectFour['unlock_price'], (int)$connectFour['unlock_min_level'], $connectFour['id'],
    ]);

    // -------------------------------------------------------------- 9. Boss-Modus
    // Nur Spiele mit einem echten Boss-UI dürfen einen Boss verkaufen.
    dbq('UPDATE games SET boss_enabled = 1, boss_price = 500, boss_min_level = 1 WHERE id = ?', [$g2048['id']]);
    $unsupportedKey = 'boss:' . $g2048['id'];
    $unsupportedBuy = store_buy_entitlement(st_fetch($b['id']), $unsupportedKey);
    $unsupportedStart = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'boss']);
    st_check('Kein Boss-Verkauf ohne spielbaren Boss', store_item($unsupportedKey) === null
        && empty($unsupportedBuy['ok']) && empty($unsupportedStart['ok'])
        && (int)($unsupportedStart['__status'] ?? 0) === 403);

    // Sudoku ist der erste vollständige Boss-Pfad: Kauf, sichtbarer Button,
    // Start über dieselbe API und eigene Schwierigkeit.
    dbq('UPDATE games SET boss_enabled = 1, boss_price = 500, boss_min_level = 1 WHERE id = ?', [$sudoku['id']]);
    $sudokuBossKey = 'boss:' . $sudoku['id'];
    $sudokuBossBuy = store_buy_entitlement(st_fetch($a['id']), $sudokuBossKey);
    $sudokuPage = $clientA->request('GET', '/games/sudoku/index.php')['body'];
    st_check('Boss-Button erscheint nach Freischaltung', !empty($sudokuBossBuy['ok'])
        && user_owns($a['id'], $sudokuBossKey) && str_contains($sudokuPage, 'data-diff="boss"'));
    $bossStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'difficulty' => 'boss']);
    st_check('Boss-Start nach Freischaltung erlaubt', !empty($bossStart['ok']) && strlen((string)($bossStart['token'] ?? '')) === 64);
    st_check('Boss-Session hat eigene Schwierigkeit', (string)db_val(
        'SELECT difficulty FROM game_sessions WHERE token = ?', [(string)($bossStart['token'] ?? '')]
    ) === 'boss');
    $bossLink = $clientA->request('GET', '/shop.php?tab=boss')['body'];
    st_check('Shop verlinkt freigeschalteten Boss ins Spiel', str_contains($bossLink, '?boss=1'));

    // -------------------------------------------------------------- 10. Login und Kaskade
    $anonymous = new StoreClient($baseUrl);
    $anonymousStart = $anonymous->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'easy']);
    st_check('API ohne Login gesperrt', empty($anonymousStart['ok']) && (int)($anonymousStart['__status'] ?? 0) === 401);

    $deleteIds = $createdIds;
    foreach ($deleteIds as $id) {
        dbq('DELETE FROM users WHERE id = ?', [$id]);
    }
    $left = 0;
    foreach ($deleteIds as $id) {
        $left += st_count('user_entitlements', $id);
        $left += st_count('user_cosmetic_equipment', $id);
        $left += st_count('user_consumables', $id);
        $left += st_count('game_sessions', $id);
    }
    st_check('Konto-Löschung räumt Shopdaten per Cascade ab', $left === 0);
    $createdIds = [];
} finally {
    // Premium-/Boss-Flags der echten Spiele zurücksetzen.
    dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ?, boss_enabled = ?, boss_price = ?, boss_min_level = ? WHERE id = ?', [
        (int)$g2048['is_premium'], (int)$g2048['unlock_price'], (int)$g2048['unlock_min_level'],
        (int)$g2048['boss_enabled'], (int)$g2048['boss_price'], (int)$g2048['boss_min_level'], $g2048['id'],
    ]);
    dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ?, boss_enabled = ?, boss_price = ?, boss_min_level = ? WHERE id = ?', [
        (int)$sudoku['is_premium'], (int)$sudoku['unlock_price'], (int)$sudoku['unlock_min_level'],
        (int)$sudoku['boss_enabled'], (int)$sudoku['boss_price'], (int)$sudoku['boss_min_level'], $sudoku['id'],
    ]);
    if (isset($connectFour)) {
        dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ? WHERE id = ?', [
            (int)$connectFour['is_premium'], (int)$connectFour['unlock_price'], (int)$connectFour['unlock_min_level'], $connectFour['id'],
        ]);
    }
    foreach ($createdIds as $id) {
        dbq('DELETE FROM users WHERE id = ?', [$id]);
    }
}

echo "\n";
echo $failures === 0
    ? "Shop-Test: alle {$checks} Prüfungen bestanden.\n"
    : "Shop-Test: {$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
