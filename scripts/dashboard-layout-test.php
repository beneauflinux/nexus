<?php
/**
 * NEXUS Arcade – Dashboard selbst wählen (Kartenreihenfolge auf dem eigenen Profil)
 * ============================================================================
 * Prüft Helfer und HTTP-Ablauf:
 *   - Migration ist wiederholbar und legt user_dashboard_layout an,
 *   - Standardreihenfolge: Tages-Challenge, Quests, Lieblingsspiele, Freunde,
 *   - Normalisierung verwirft Unbekanntes, Doppeltes und Leeres,
 *   - eigenes Profil zeigt alle vier Karten in gespeicherter Reihenfolge,
 *     das Anordnen-Panel mit vier Zeilen und Grenzknöpfen,
 *   - Verschieben speichert (CSRF, Weiterleitung mit offenem Panel und
 *     Meldung im Panel), Reihenfolge bleibt nach neuem Laden erhalten,
 *   - Grenzverschiebung, unbekannte Karte/Richtung und fehlendes CSRF-Token
 *     ändern nichts und melden den Fehler,
 *   - Lieblingsspiele: ausgerüsteter Pin zuerst mit Abzeichen, danach eigene
 *     Runden absteigend; ohne ausgerüsteten Pin kein Abzeichen; leerer Zustand,
 *   - Freunde: bestätigte Freunde, offene Anfrage, leere Freundesliste,
 *   - fremde Profile und Gäste sehen weder die Karten noch das Panel, und ein
 *     POST auf ein fremdes Profil ändert keine Reihenfolge.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/dashboard-layout-test.php [URL]
 *
 * Es werden ausschließlich Wegwerfkonten angelegt und am Ende gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/dashboard-layout-test.php');

const DSL_PASSWORD = 'DashboardLayout123!';

$checks = 0;
$failures = 0;

function dsl_check(string $label, bool $ok, string $detail = ''): void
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

/** HTTP-Client mit eigenem Cookie-Jar. */
final class DslClient
{
    private string $base;
    private string $jar;
    private string $lastError = '';
    public string $lastLocation = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_dash_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** @return array{code:int, body:string, url:string, location:string} */
    public function request(string $method, string $path, $body = null, bool $follow = true): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HEADER         => true,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        $rawStr = is_string($raw) ? $raw : '';
        $headers = $headerSize > 0 ? substr($rawStr, 0, $headerSize) : '';
        $responseBody = $headerSize > 0 ? substr($rawStr, $headerSize) : $rawStr;
        $this->lastLocation = '';
        if (preg_match_all('/^Location:\s*(.+)$/mi', $headers, $m) && $m[1]) {
            $this->lastLocation = trim((string)end($m[1]));
        }
        curl_close($ch);
        return ['code' => $code, 'body' => $responseBody, 'url' => $finalUrl, 'location' => $this->lastLocation];
    }

    public function postForm(string $path, array $fields, bool $follow = true): array
    {
        return $this->request('POST', $path, $fields, $follow);
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            $this->lastError = 'CSRF-Feld auf login.php fehlt (HTTP ' . $page['code'] . ')';
            return false;
        }
        $this->postForm('/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
            'redirect'   => '',
        ]);
        $profile = $this->request('GET', '/profile.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'], $meta)) {
            $this->lastError = 'Login fehlgeschlagen (Profil ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $meta[1];
        return true;
    }

    public string $csrf = '';
}

/** @return array{id:int, username:string, password:string} */
function dsl_user(string $tag): array
{
    $username = 'dsl_' . substr(hash('sha256', $tag . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(DSL_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$id]);
    return ['id' => $id, 'username' => $username, 'password' => DSL_PASSWORD];
}

/** @return array{id:int, name:string} */
function dsl_game(string $key): array
{
    $row = db_row('SELECT id, name FROM games WHERE game_key = ? AND is_active = 1', [$key]);
    if (!$row) throw new RuntimeException('Spiel fehlt oder ist inaktiv: ' . $key);
    return ['id' => (int)$row['id'], 'name' => (string)$row['name']];
}

function dsl_add_rounds(int $userId, int $gameId, int $rounds): void
{
    for ($i = 0; $i < $rounds; $i++) {
        dbq(
            'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, points_earned, xp_earned, created_at)
             VALUES (?, ?, "easy", 1, 0, 0, NOW())',
            [$userId, $gameId]
        );
    }
}

function dsl_equip_pin(int $userId, int $gameId): void
{
    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid)
         VALUES (?, "showcase_pin", "cosmetic", 0)
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
        [$userId]
    );
    dbq(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key)
         VALUES (?, "showcase", "showcase_pin")
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
        [$userId]
    );
    dbq(
        'INSERT INTO user_showcase (user_id, game_id) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE game_id = VALUES(game_id)',
        [$userId, $gameId]
    );
}

function dsl_xpath(string $html): DOMXPath
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($doc);
}

/** Kartenfolge im HTML (nur die vier Dashboard-Karten). @return array<int,string> */
function dsl_card_order(string $html): array
{
    $xp = dsl_xpath($html);
    $map = [
        'dashboard-daily'     => 'daily',
        'quests'              => 'quests',
        'dashboard-favorites' => 'favorites',
        'dashboard-friends'   => 'friends',
    ];
    $out = [];
    $sections = $xp->query('//section[contains(concat(" ", normalize-space(@class), " "), " card ")]');
    foreach ($sections as $section) {
        /** @var DOMElement $section */
        $id = $section->getAttribute('id');
        if (isset($map[$id])) $out[] = $map[$id];
    }
    return $out;
}

/** Zeilen des Anordnen-Panels. @return array<int, array{card:string, text:string, upDisabled:bool, downDisabled:bool, upLabel:string, downLabel:string}> */
function dsl_order_rows(string $html): array
{
    $xp = dsl_xpath($html);
    $out = [];
    $rows = $xp->query('//*[@id="dashboard-order"]//li[contains(concat(" ", normalize-space(@class), " "), " dashboard-order-row ")]');
    foreach ($rows as $row) {
        /** @var DOMElement $row */
        $buttons = $xp->query('.//button', $row);
        $up = $buttons->item(0);
        $down = $buttons->item(1);
        $name = $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " dashboard-order-name ")]', $row)->item(0);
        $out[] = [
            'card' => $row->getAttribute('data-card'),
            'text' => $name instanceof DOMElement ? trim((string)preg_replace('/\s+/u', ' ', $name->textContent)) : '',
            'upDisabled' => $up instanceof DOMElement ? $up->hasAttribute('disabled') : true,
            'downDisabled' => $down instanceof DOMElement ? $down->hasAttribute('disabled') : true,
            'upLabel' => $up instanceof DOMElement ? $up->getAttribute('aria-label') : '',
            'downLabel' => $down instanceof DOMElement ? $down->getAttribute('aria-label') : '',
        ];
    }
    return $out;
}

/** @return array<int, array{name:string, favorite:bool, badge:string, meta:string}> */
function dsl_favorites(string $html): array
{
    $xp = dsl_xpath($html);
    $out = [];
    $rows = $xp->query('//*[@id="dashboard-favorites"]//div[contains(concat(" ", normalize-space(@class), " "), " dashboard-favorite ")]');
    foreach ($rows as $row) {
        /** @var DOMElement $row */
        $name = $xp->query('.//a//strong', $row)->item(0);
        $badge = $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " badge ")]', $row)->item(0);
        $meta = $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " dashboard-favorite-meta ")]', $row)->item(0);
        $out[] = [
            'name' => $name instanceof DOMElement ? trim((string)$name->textContent) : '',
            'favorite' => str_contains(' ' . $row->getAttribute('class') . ' ', ' is-favorite '),
            'badge' => $badge instanceof DOMElement ? trim((string)preg_replace('/\s+/u', ' ', $badge->textContent)) : '',
            'meta' => $meta instanceof DOMElement ? trim((string)preg_replace('/\s+/u', ' ', $meta->textContent)) : '',
        ];
    }
    return $out;
}

/** @return array<int,string> */
function dsl_friend_names(string $html): array
{
    $xp = dsl_xpath($html);
    $out = [];
    foreach ($xp->query('//*[@id="dashboard-friends"]//li[contains(concat(" ", normalize-space(@class), " "), " dashboard-friend ")]') as $item) {
        /** @var DOMElement $item */
        $name = $xp->query('.//a[contains(concat(" ", normalize-space(@class), " "), " dashboard-friend-name ")]', $item)->item(0);
        $out[] = $name instanceof DOMElement ? trim((string)$name->textContent) : '';
    }
    return $out;
}

function dsl_card_text(string $html, string $id): string
{
    $xp = dsl_xpath($html);
    $node = $xp->query('//*[@id="' . $id . '"]')->item(0);
    return $node instanceof DOMElement ? trim((string)preg_replace('/\s+/u', ' ', $node->textContent)) : '';
}

/** Karte und Richtung des Pfeilknopfs mit autofocus ("card:dir"). */
function dsl_focus_move(string $html): string
{
    $xp = dsl_xpath($html);
    $btn = $xp->query('//*[@id="dashboard-order"]//button[@autofocus]')->item(0);
    if (!$btn instanceof DOMElement || !$btn->parentNode instanceof DOMElement) return '';
    $form = $btn->parentNode;
    $li = $xp->query('ancestor::li[contains(concat(" ", normalize-space(@class), " "), " dashboard-order-row ")][1]', $btn)->item(0);
    $dirInput = $xp->query('.//input[@name="dir"]', $form)->item(0);
    $card = $li instanceof DOMElement ? $li->getAttribute('data-card') : '';
    $dir = $dirInput instanceof DOMElement ? $dirInput->getAttribute('value') : '';
    return $card . ':' . $dir;
}

$createdIds = [];
register_shutdown_function(static function () use (&$createdIds): void {
    try {
        foreach ($createdIds as $id) {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        }
    } catch (Throwable $e) {
        // Nächster Lauf räumt Reste über das Muster auf.
    }
});

$staleWhere = 'username LIKE "dsl\\\\_%" AND email LIKE "dsl\\\\_%@example.invalid"';
$staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);
echo "  ℹ {$staleRemoved} Reste abgebrochener Läufe entfernt.\n";

try {
    echo "\nMigration und Helfer\n";
    migration_run_file('migrate-dashboard-layout.sql');
    migration_run_file('migrate-dashboard-layout.sql');
    dsl_check('Migration ist wiederholbar und Tabelle existiert', db_table_exists('user_dashboard_layout'));

    $defs = dashboard_card_definitions();
    dsl_check('Vier Karten in Standardreihenfolge mit Beschriftungen',
        array_keys($defs) === ['daily', 'quests', 'favorites', 'friends']
        && array_column($defs, 'label') === ['Tages-Challenge', 'Quests', 'Lieblingsspiele', 'Freunde']);
    dsl_check('Normalisierung: leer und Unbekanntes ergeben die Standardreihenfolge',
        dashboard_layout_normalize('') === ['daily', 'quests', 'favorites', 'friends']
        && dashboard_layout_normalize('quatsch') === ['daily', 'quests', 'favorites', 'friends']);
    dsl_check('Normalisierung: Doppeltes und Leeres fallen weg, Fehlendes kommt hinten dazu',
        dashboard_layout_normalize('friends,bogus,friends,,admin') === ['friends', 'daily', 'quests', 'favorites']
        && dashboard_layout_normalize(['quests', 'daily']) === ['quests', 'daily', 'favorites', 'friends']);

    $connectFour = dsl_game('connect-four');
    $wordle = dsl_game('wordle');
    $sudoku = dsl_game('sudoku');
    $snake = dsl_game('snake');

    $userA = dsl_user('a');
    $userB = dsl_user('b');
    $userC = dsl_user('c');
    $userD = dsl_user('d');
    $createdIds = [$userA['id'], $userB['id'], $userC['id'], $userD['id']];

    dsl_add_rounds($userA['id'], $connectFour['id'], 5);
    dsl_add_rounds($userA['id'], $wordle['id'], 3);
    dsl_add_rounds($userA['id'], $sudoku['id'], 2);
    dsl_add_rounds($userA['id'], $snake['id'], 1);
    dsl_equip_pin($userA['id'], $snake['id']);

    // B hat Runden und eine Auswahl in user_showcase, aber keinen ausgerüsteten Pin.
    dsl_add_rounds($userB['id'], $wordle['id'], 2);
    dbq('INSERT INTO user_showcase (user_id, game_id) VALUES (?, ?)', [$userB['id'], $snake['id']]);

    // A und C sind Freunde, D hat eine offene Anfrage an A geschickt.
    dbq('UPDATE users SET last_seen = NOW() WHERE id = ?', [$userC['id']]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$userA['id'], $userC['id']]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status) VALUES (?, ?, "pending")', [$userD['id'], $userA['id']]);

    dsl_check('Ohne Eintrag gilt die Standardreihenfolge', dashboard_layout($userC['id']) === ['daily', 'quests', 'favorites', 'friends']);
    $saved = dashboard_layout_save($userC['id'], 'friends,bogus,quests');
    dsl_check('Speichern normalisiert und liefert die gespeicherte Reihenfolge',
        !empty($saved['ok']) && ($saved['order'] ?? null) === ['friends', 'quests', 'daily', 'favorites']
        && dashboard_layout($userC['id']) === ['friends', 'quests', 'daily', 'favorites']);
    migration_run_file('migrate-dashboard-layout.sql');
    dsl_check('Erneuter Migrationslauf erhält die gespeicherte Reihenfolge',
        dashboard_layout($userC['id']) === ['friends', 'quests', 'daily', 'favorites']);
    dbq('DELETE FROM user_dashboard_layout WHERE user_id = ?', [$userC['id']]);
    dsl_check('Gelöschter Eintrag fällt auf die Standardreihenfolge zurück',
        dashboard_layout($userC['id']) === ['daily', 'quests', 'favorites', 'friends']);

    dsl_check('Verschieben tauscht Nachbarn und speichert',
        !empty(dashboard_layout_move($userA['id'], 'friends', 'up')['ok'])
        && dashboard_layout($userA['id']) === ['daily', 'quests', 'friends', 'favorites']);
    dbq('DELETE FROM user_dashboard_layout WHERE user_id = ?', [$userA['id']]);

    dsl_check('Unbekannte Karte und Richtung werden abgelehnt',
        empty(dashboard_layout_move($userA['id'], 'quatsch', 'up')['ok'])
        && empty(dashboard_layout_move($userA['id'], 'daily', 'links')['ok']));

    $clientA = new DslClient($baseUrl);
    $clientB = new DslClient($baseUrl);
    $clientC = new DslClient($baseUrl);
    $guest = new DslClient($baseUrl);
    dsl_check('Testkonto A meldet sich an', $clientA->login($userA['username'], DSL_PASSWORD), $clientA->error());
    dsl_check('Testkonto B meldet sich an', $clientB->login($userB['username'], DSL_PASSWORD), $clientB->error());
    dsl_check('Testkonto C meldet sich an', $clientC->login($userC['username'], DSL_PASSWORD), $clientC->error());

    echo "\nEigenes Profil: Standardaufbau\n";
    $pageA = $clientA->request('GET', '/profile.php');
    dsl_check('Eigenes Profil lädt', $pageA['code'] === 200);
    dsl_check('Vier Karten stehen in der Standardreihenfolge',
        dsl_card_order($pageA['body']) === ['daily', 'quests', 'favorites', 'friends'],
        json_encode(dsl_card_order($pageA['body'])));
    dsl_check('Dashboard-Block steht vor der Scoreline und vor Spielzeit/Inventar',
        ($posDash = strpos($pageA['body'], 'id="dashboard"')) !== false
        && ($posScore = strpos($pageA['body'], 'profile-scoreline')) !== false
        && ($posPlay = strpos($pageA['body'], 'id="playtime-title"')) !== false
        && ($posInv = strpos($pageA['body'], 'id="mein-inventar"')) !== false
        && $posDash < $posScore && $posScore < $posInv && $posInv < $posPlay);
    dsl_check('Karten tragen die erwarteten Überschriften und Anker',
        str_contains($pageA['body'], 'id="dashboard-daily"')
        && str_contains($pageA['body'], 'id="quests"')
        && str_contains($pageA['body'], 'id="dashboard-favorites"')
        && str_contains($pageA['body'], 'id="dashboard-friends"')
        && str_contains(dsl_card_text($pageA['body'], 'dashboard-daily'), 'Tägliche Challenges')
        && str_contains(dsl_card_text($pageA['body'], 'quests'), 'Quests')
        && str_contains(dsl_card_text($pageA['body'], 'dashboard-favorites'), 'Lieblingsspiele')
        && str_contains(dsl_card_text($pageA['body'], 'dashboard-friends'), 'Freunde'));

    $xpA = dsl_xpath($pageA['body']);
    $orderPanel = $xpA->query('//details[@id="dashboard-order"]')->item(0);
    dsl_check('Anordnen-Panel ist vorhanden und standardmäßig geschlossen',
        $orderPanel instanceof DOMElement && !$orderPanel->hasAttribute('open')
        && str_contains($pageA['body'], 'Dein Dashboard')
        && str_contains($pageA['body'], 'Karten anordnen'));
    $summaryToggle = $xpA->query('//*[@id="dashboard-order"]//summary//*[contains(concat(" ", normalize-space(@class), " "), " dashboard-order-toggle ")]')->item(0);
    dsl_check('Zusammenfassung trägt „Karten anordnen“ auch für Screenreader',
        $summaryToggle instanceof DOMElement && !$summaryToggle->hasAttribute('aria-hidden')
        && str_contains($summaryToggle->textContent, 'Karten anordnen'));
    $rowsA = dsl_order_rows($pageA['body']);
    dsl_check('Panel listet die vier Karten in gespeicherter Reihenfolge',
        array_column($rowsA, 'card') === ['daily', 'quests', 'favorites', 'friends']
        && array_column($rowsA, 'text') === ['Tages-Challenge', 'Quests', 'Lieblingsspiele', 'Freunde'],
        json_encode($rowsA, JSON_UNESCAPED_UNICODE));
    dsl_check('Grenzknöpfe sind deaktiviert, die übrigen beschriftet',
        $rowsA[0]['upDisabled'] === true && $rowsA[0]['downDisabled'] === false
        && $rowsA[0]['upLabel'] === 'Tages-Challenge nach oben' && $rowsA[0]['downLabel'] === 'Tages-Challenge nach unten'
        && $rowsA[3]['upDisabled'] === false && $rowsA[3]['downDisabled'] === true
        && $rowsA[3]['upLabel'] === 'Freunde nach oben' && $rowsA[3]['downLabel'] === 'Freunde nach unten',
        json_encode($rowsA, JSON_UNESCAPED_UNICODE));

    echo "\nEigenes Profil: Lieblingsspiele und Freunde\n";
    $favA = dsl_favorites($pageA['body']);
    dsl_check('Lieblingsspiele: Pin zuerst, danach eigene Runden absteigend, höchstens vier',
        array_column($favA, 'name') === [$snake['name'], $connectFour['name'], $wordle['name'], $sudoku['name']],
        json_encode($favA, JSON_UNESCAPED_UNICODE));
    dsl_check('Nur das angeheftete Spiel trägt Lieblingsspiel-Abzeichen und is-favorite',
        $favA[0]['favorite'] === true && $favA[0]['badge'] === 'Lieblingsspiel'
        && $favA[0]['meta'] === '1 Runde gespielt'
        && $favA[1]['favorite'] === false && $favA[1]['badge'] === ''
        && $favA[1]['meta'] === '5 Runden gespielt'
        && count(array_filter($favA, static fn(array $f): bool => $f['favorite'])) === 1);
    dsl_check('Spiele ohne eigene Runden fehlen in der Karte',
        !str_contains(dsl_card_text($pageA['body'], 'dashboard-favorites'), 'Schach'));
    dsl_check('Fremdes Profil wird nicht als Freund gelistet, bestätigter Freund schon',
        dsl_friend_names($pageA['body']) === [$userC['username']]
        && !str_contains(dsl_card_text($pageA['body'], 'dashboard-friends'), $userB['username']));
    dsl_check('Offene Anfrage wird genannt und verlinkt',
        str_contains(dsl_card_text($pageA['body'], 'dashboard-friends'), '1 offene Anfrage')
        && str_contains($pageA['body'], 'dashboard-friends-inbox')
        && str_contains($pageA['body'], 'jetzt beantworten'));

    echo "\nReihenfolge ändern\n";
    $post = $clientA->postForm('/profile.php', [
        'csrf_token' => $clientA->csrf,
        'action'     => 'dashboard_order',
        'card'       => 'friends',
        'dir'        => 'up',
    ]);
    dsl_check('Verschieben leitet auf das offene Panel um',
        $post['code'] === 200
        && str_contains($post['url'], '/profile.php?anordnen=1')
        && str_contains($post['body'], 'Dashboard-Reihenfolge gespeichert.'));
    dsl_check('Panel ist nach dem Speichern offen und meldet den Erfolg im Panel',
        preg_match('/<details[^>]*id="dashboard-order"[^>]*\bopen\b/', $post['body']) === 1
        && preg_match('/class="dashboard-order-alert"[^>]*>.*?Dashboard-Reihenfolge gespeichert\./su', $post['body']) === 1);
    dsl_check('Nach dem Verschieben liegt der Fokus auf dem nächsten Pfeil der verschobenen Karte',
        dsl_focus_move($post['body']) === 'friends:up', dsl_focus_move($post['body']));
    dsl_check('Karten stehen in der neuen Reihenfolge',
        dsl_card_order($post['body']) === ['daily', 'quests', 'friends', 'favorites'],
        json_encode(dsl_card_order($post['body'])));
    dsl_check('Datenbank speichert die neue Reihenfolge',
        (string)db_val('SELECT card_order FROM user_dashboard_layout WHERE user_id = ?', [$userA['id']]) === 'daily,quests,friends,favorites');

    foreach (['up', 'up'] as $dir) {
        $clientA->postForm('/profile.php', [
            'csrf_token' => $clientA->csrf,
            'action'     => 'dashboard_order',
            'card'       => 'friends',
            'dir'        => $dir,
        ]);
    }
    $pageAfter = $clientA->request('GET', '/profile.php');
    dsl_check('Weitere Schritte verschieben „Freunde“ ganz nach oben und bleiben gespeichert',
        dsl_card_order($pageAfter['body']) === ['friends', 'daily', 'quests', 'favorites']
        && array_column(dsl_order_rows($pageAfter['body']), 'card') === ['friends', 'daily', 'quests', 'favorites']);
    $rowsAfter = dsl_order_rows($pageAfter['body']);
    dsl_check('Grenzknöpfe folgen der neuen Reihenfolge',
        $rowsAfter[0]['card'] === 'friends' && $rowsAfter[0]['upDisabled'] === true && $rowsAfter[0]['downDisabled'] === false
        && $rowsAfter[3]['card'] === 'favorites' && $rowsAfter[3]['downDisabled'] === true);
    $xpAfter = dsl_xpath($pageAfter['body']);
    $panelAfter = $xpAfter->query('//details[@id="dashboard-order"]')->item(0);
    dsl_check('Nach neuem Laden ist das Panel wieder geschlossen',
        $panelAfter instanceof DOMElement && !$panelAfter->hasAttribute('open'));
    dsl_check('Erfolgsmeldung erscheint nach neuem Laden nicht erneut',
        !str_contains($pageAfter['body'], 'Dashboard-Reihenfolge gespeichert.'));

    echo "\nFehlerfälle\n";
    $noCsrf = $clientA->postForm('/profile.php', [
        'action' => 'dashboard_order',
        'card'   => 'favorites',
        'dir'    => 'up',
    ], false);
    dsl_check('Fehlendes CSRF-Token wird abgelehnt und ändert nichts',
        $noCsrf['code'] === 403
        && str_contains($noCsrf['body'], 'CSRF')
        && (string)db_val('SELECT card_order FROM user_dashboard_layout WHERE user_id = ?', [$userA['id']]) === 'friends,daily,quests,favorites');
    $badCard = $clientA->postForm('/profile.php', [
        'csrf_token' => $clientA->csrf,
        'action'     => 'dashboard_order',
        'card'       => 'quatsch',
        'dir'        => 'up',
    ]);
    dsl_check('Unbekannte Karte meldet einen Fehler im offenen Panel und ändert nichts',
        $badCard['code'] === 200
        && preg_match('/class="dashboard-order-alert"[^>]*>.*?Unbekannte Dashboard-Karte\./su', $badCard['body']) === 1
        && (string)db_val('SELECT card_order FROM user_dashboard_layout WHERE user_id = ?', [$userA['id']]) === 'friends,daily,quests,favorites');
    $badDir = $clientA->postForm('/profile.php', [
        'csrf_token' => $clientA->csrf,
        'action'     => 'dashboard_order',
        'card'       => 'quests',
        'dir'        => 'links',
    ]);
    dsl_check('Unbekannte Richtung meldet einen Fehler und ändert nichts',
        $badDir['code'] === 200
        && preg_match('/class="dashboard-order-alert"[^>]*>.*?Unbekannte Richtung\./su', $badDir['body']) === 1
        && (string)db_val('SELECT card_order FROM user_dashboard_layout WHERE user_id = ?', [$userA['id']]) === 'friends,daily,quests,favorites');
    $edge = $clientA->postForm('/profile.php', [
        'csrf_token' => $clientA->csrf,
        'action'     => 'dashboard_order',
        'card'       => 'friends',
        'dir'        => 'up',
    ]);
    dsl_check('Karte ganz oben lässt sich nicht weiter nach oben schieben',
        $edge['code'] === 200
        && preg_match('/class="dashboard-order-alert"[^>]*>.*?Freunde steht schon oben\./su', $edge['body']) === 1
        && (string)db_val('SELECT card_order FROM user_dashboard_layout WHERE user_id = ?', [$userA['id']]) === 'friends,daily,quests,favorites');
    dsl_check('Bei gesperrtem Pfeil liegt der Fokus auf dem anderen Pfeil derselben Karte',
        dsl_focus_move($edge['body']) === 'friends:down', dsl_focus_move($edge['body']));

    echo "\nKonto ohne Pin und Konto ohne Daten\n";
    $pageB = $clientB->request('GET', '/profile.php');
    $favB = dsl_favorites($pageB['body']);
    dsl_check('Ohne ausgerüsteten Pin steht das meistgespielte Spiel ohne Lieblingsspiel-Abzeichen oben',
        $pageB['code'] === 200
        && array_column($favB, 'name') === [$wordle['name']]
        && $favB[0]['favorite'] === false && $favB[0]['badge'] === ''
        && $favB[0]['meta'] === '2 Runden gespielt',
        json_encode($favB, JSON_UNESCAPED_UNICODE));
    dsl_check('Ohne Freunde zeigt die Karte den Hinweis mit Link zur Freundessuche',
        dsl_friend_names($pageB['body']) === []
        && str_contains(dsl_card_text($pageB['body'], 'dashboard-friends'), 'Noch keine Freunde.')
        && str_contains($pageB['body'], 'Spieler suchen und anfragen'));
    dsl_check('Konto ohne Pin nutzt weiterhin die Standardreihenfolge',
        dsl_card_order($pageB['body']) === ['daily', 'quests', 'favorites', 'friends']);

    $pageC = $clientC->request('GET', '/profile.php');
    dsl_check('Konto ohne Runden und ohne Pin sieht den leeren Lieblingsspiele-Hinweis',
        $pageC['code'] === 200
        && dsl_favorites($pageC['body']) === []
        && str_contains(dsl_card_text($pageC['body'], 'dashboard-favorites'), 'Noch keine Lieblingsspiele.')
        && dsl_card_order($pageC['body']) === ['daily', 'quests', 'favorites', 'friends']);
    dsl_check('Konto ohne Pin sieht auch bei eigener Freundschaft keine offene Anfrage',
        dsl_friend_names($pageC['body']) === [$userA['username']]
        && !str_contains($pageC['body'], 'dashboard-friends-inbox'));

    echo "\nGast und fremdes Profil\n";
    $guestPage = $guest->request('GET', '/profile.php?u=' . rawurlencode($userA['username']));
    dsl_check('Gast sieht auf fremdem Profil keine Dashboard-Karten und kein Panel',
        $guestPage['code'] === 200
        && dsl_card_order($guestPage['body']) === []
        && !str_contains($guestPage['body'], 'id="dashboard-order"')
        && !str_contains($guestPage['body'], 'Lieblingsspiele')
        && !str_contains($guestPage['body'], 'dashboard-friends'));

    $foreign = $clientB->request('GET', '/profile.php?u=' . rawurlencode($userA['username']));
    dsl_check('Angemeldeter Nutzer sieht auf fremdem Profil keine Dashboard-Karten und kein Panel',
        $foreign['code'] === 200
        && dsl_card_order($foreign['body']) === []
        && !str_contains($foreign['body'], 'id="dashboard-order"')
        && !str_contains($foreign['body'], 'Dein Dashboard'));

    $foreignPost = $clientB->postForm('/profile.php?u=' . rawurlencode($userA['username']), [
        'csrf_token' => $clientB->csrf,
        'action'     => 'dashboard_order',
        'card'       => 'favorites',
        'dir'        => 'up',
    ]);
    dsl_check('POST auf ein fremdes Profil ändert weder fremde noch eigene Reihenfolge',
        $foreignPost['code'] === 200
        && (string)db_val('SELECT card_order FROM user_dashboard_layout WHERE user_id = ?', [$userA['id']]) === 'friends,daily,quests,favorites'
        && db_val('SELECT card_order FROM user_dashboard_layout WHERE user_id = ?', [$userB['id']]) === null
        && dsl_card_order($clientB->request('GET', '/profile.php')['body']) === ['daily', 'quests', 'favorites', 'friends']);

    echo "\nGrenzen der Karten\n";
    $limitGames = dbq('SELECT id, name FROM games WHERE is_active = 1 ORDER BY sort_order LIMIT 7')->fetchAll();
    if (count($limitGames) < 7) throw new RuntimeException('Zu wenige aktive Spiele für den Grenztest.');
    $userE = dsl_user('e');
    $createdIds[] = $userE['id'];
    foreach ([6, 5, 4, 3, 2, 1] as $index => $rounds) {
        dsl_add_rounds($userE['id'], (int)$limitGames[$index]['id'], $rounds);
    }
    dsl_equip_pin($userE['id'], (int)$limitGames[6]['id']);
    $favE = dashboard_favorite_games($userE['id'], 4);
    dsl_check('Angeheftetes Spiel ohne eigene Runde steht zuerst, danach drei meistgespielte (Grenze 4)',
        count($favE) === 4
        && $favE[0]['id'] === (int)$limitGames[6]['id']
        && $favE[0]['name'] === (string)$limitGames[6]['name']
        && $favE[0]['rounds'] === 0 && $favE[0]['favorite'] === true
        && array_column(array_slice($favE, 1), 'id') === [(int)$limitGames[0]['id'], (int)$limitGames[1]['id'], (int)$limitGames[2]['id']]
        && array_column(array_slice($favE, 1), 'rounds') === [6, 5, 4],
        json_encode($favE, JSON_UNESCAPED_UNICODE));
    $friendNames = [];
    for ($i = 0; $i < 7; $i++) {
        $extra = dsl_user('f' . $i);
        $createdIds[] = $extra['id'];
        $friendNames[] = $extra['username'];
        dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$userE['id'], $extra['id']]);
    }
    $overviewE = dashboard_friends_overview($userE['id'], 6);
    $listedE = array_column($overviewE['friends'], 'username');
    sort($friendNames);
    dsl_check('Freunde-Karte liefert höchstens sechs von sieben bestätigten Freunden und die Gesamtzahl',
        count($listedE) === 6 && $overviewE['total'] === 7 && $overviewE['incoming'] === 0
        && $listedE === array_slice($friendNames, 0, 6),
        json_encode(['listed' => $listedE, 'total' => $overviewE['total']], JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    dsl_check('Test ohne Ausnahme', false, $e->getMessage());
} finally {
    foreach ($createdIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        } catch (Throwable $e) {
            // Shutdown-Funktion versucht es erneut.
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Dashboard-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Dashboard-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
