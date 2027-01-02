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
 * gesetzt und im finally-Block wiederhergestellt; Blockfill wird nur für den
 * Daily-Premiumtest kurz umgestellt und sofort danach zurückgesetzt. Flattervogel ist dagegen
 * dauerhaft Premium (Level 5, 1.000 Punkte); diese Produktkonfiguration wird
 * geprüft und absichtlich nicht zurückgesetzt.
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
function st_user(string $tag, int $points, int $level, string $role = 'user'): array
{
    $username = 'st_' . substr(hash('sha256', $tag . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, ?, NOW())',
        [$username, $username . '@example.invalid', password_hash(STORE_TEST_PASSWORD, PASSWORD_DEFAULT), $role]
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

/**
 * Abstand zwischen Punkte-Historie und Guthaben (total_points - points_spent).
 *
 * Das Startguthaben der Testkonten wird direkt in user_stats angelegt und hat
 * keine Buchung; entscheidend ist, dass sich dieser Abstand durch echte
 * Buchungen nicht verändert. Für Konten ohne Startguthaben ist er 0.
 */
function st_ledger_gap(int $id): int
{
    return (int)db_val('SELECT COALESCE(SUM(delta), 0) FROM point_transactions WHERE user_id = ?', [$id])
        - st_balance($id);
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

/** HTML einer einzelnen Shop-Karte für gezielte Zustandsprüfungen. */
function st_shop_card(string $html, string $key, string $prefix = 'item-'): string
{
    $anchor = strpos($html, 'id="' . $prefix . $key . '"');
    if ($anchor === false) return '';
    $start = strrpos(substr($html, 0, $anchor), '<article');
    if ($start === false) return '';
    $end = strpos($html, '</article>', $start);
    return $end === false ? '' : substr($html, $start, $end - $start + 10);
}

/**
 * Wegwerfkonten eines abgebrochenen Laufs entfernen.
 *
 * Der finally-Block löscht nur die Konten des aktuellen Laufs. Wird der
 * Prozess hart beendet (Timeout, Strg+C, Fatal Error), läuft er nicht; die
 * Konten bleiben liegen. Sie tragen immer den Präfix st_ und eine
 * example.invalid-Adresse, deshalb ist das Muster eindeutig. Die Funktion
 * läuft nur im Testlauf (test_guard oben) und räumt vor dem ersten neuen
 * Konto auf.
 */
function st_purge_stale_users(): int
{
    $where = 'username LIKE "st\\_%" AND email LIKE "st\\_%@example.invalid"';
    $count = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $where);
    if ($count > 0) dbq('DELETE FROM users WHERE ' . $where);
    return $count;
}

/** Löscht die übergebenen Wegwerfkonten (Cascade räumt die Daten mit ab). */
function st_delete_users(array $ids): void
{
    foreach ($ids as $id) {
        dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
    }
}

$createdIds = [];
// Fängt Fatals ab, die den finally-Block überspringen. Nur ein hart beendeter
// Prozess (SIGKILL/Timeout) kann noch Reste hinterlassen; die räumt der
// nächste Start über st_purge_stale_users() ab.
register_shutdown_function(static function () use (&$createdIds): void {
    try {
        st_delete_users($createdIds);
    } catch (Throwable $e) {
        // Datenbank evtl. schon geschlossen – der nächste Lauf räumt auf.
    }
});

$staleRemoved = st_purge_stale_users();
if ($staleRemoved > 0) {
    echo "  ℹ {$staleRemoved} Reste abgebrochener Läufe entfernt.\n";
}

// Der Purge muss nur echte Wegwerfkonten treffen. Zwei Kontrollkonten
// unterscheiden sich je in einer Bedingung (Name bzw. E-Mail).
$probeInsert = 'INSERT INTO users
    (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
    VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())';
dbq($probeInsert, ['st_purge_probe', 'st_purge_probe@example.invalid', password_hash(STORE_TEST_PASSWORD, PASSWORD_DEFAULT)]);
$probeId = (int)db()->lastInsertId();
dbq($probeInsert, ['stx_purge_keep', 'stx_purge_keep@example.invalid', password_hash(STORE_TEST_PASSWORD, PASSWORD_DEFAULT)]);
$keepNameId = (int)db()->lastInsertId();
dbq($probeInsert, ['st_purge_org', 'st_purge_org@example.org', password_hash(STORE_TEST_PASSWORD, PASSWORD_DEFAULT)]);
$keepMailId = (int)db()->lastInsertId();
$probePurged = st_purge_stale_users();
st_check('Aufräumen entfernt nur Wegwerfkonten',
    $probePurged >= 1
    && (int)db_val('SELECT COUNT(*) FROM users WHERE id = ?', [$probeId]) === 0
    && (int)db_val('SELECT COUNT(*) FROM users WHERE id = ?', [$keepNameId]) === 1
    && (int)db_val('SELECT COUNT(*) FROM users WHERE id = ?', [$keepMailId]) === 1,
    'entfernt=' . $probePurged);
dbq('DELETE FROM users WHERE id IN (?, ?)', [$keepNameId, $keepMailId]);

$g2048 = db_row('SELECT * FROM games WHERE game_key = "g2048"');
$sudoku = db_row('SELECT * FROM games WHERE game_key = "sudoku"');
$connectFour = db_row('SELECT * FROM games WHERE game_key = "connect-four"');
$flappy = db_row('SELECT * FROM games WHERE game_key = "flappy"');
$snake = db_row('SELECT * FROM games WHERE game_key = "snake"');
if (!$g2048 || !$sudoku || !$connectFour || !$flappy || !$snake) {
    fwrite(STDERR, "g2048, Sudoku, Vier gewinnt, Flattervogel oder Snake fehlt in der Datenbank.\n");
    exit(2);
}

    st_check('Filter-Looks haben Vorschaufarben',
        str_contains(game_cosmetic_preview(store_item('g2048_tiles_candy')), '--p1:#')
        && str_contains(game_cosmetic_preview(store_item('chess_pieces_marble')), '--p1:#'));
    st_check('Neue Block-Looks haben Vorschaufarben',
        str_contains(game_cosmetic_preview(store_item('stack_blocks_master')), '--p1:#')
        && str_contains(game_cosmetic_preview(store_item('stack_blocks_neon')), '--p1:#'));

    $migrationFiles = migration_files();
$storeMigrationPos = array_search('migrate-store.sql', $migrationFiles, true);
$flappyMigrationPos = array_search('migrate-store_1-flappy-premium.sql', $migrationFiles, true);
$closeDailyPos = array_search('migrate-store_2-close-premium-dailies.sql', $migrationFiles, true);
$level5Pos = array_search('migrate-store_3-flappy-level5.sql', $migrationFiles, true);
$catalogSettingsPos = array_search('migrate-store_4-catalog-settings.sql', $migrationFiles, true);
$usernameChangePos = array_search('migrate-store_5-username-change.sql', $migrationFiles, true);

/** Einfache SQL-Migration aus database/ zeilenweise ausführen (nur für Tests). */
$runMigrationFile = static function (string $filename): void {
    $sql = (string)file_get_contents(APP_ROOT . '/database/' . $filename);
    $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        db()->exec($statement);
    }
};

try {
    // -------------------------------------------------------------- 1. Katalog & Migration
    $stackRewardsMigration = 'migrate-store_104-stack-rewards.sql';
    $lookGapsMigration = 'migrate-store_109-look-gaps.sql';
    $effectLookMigration = 'migrate-store_110-effect-looks.sql';
    $runMigrationFile($stackRewardsMigration);
    $runMigrationFile($stackRewardsMigration);
    $runMigrationFile('migrate-store_106-vitrine-achievements.sql');
    $runMigrationFile('migrate-store_106-vitrine-achievements.sql');
    $runMigrationFile('migrate-store_108-profile-banners.sql');
    $runMigrationFile('migrate-store_108-profile-banners.sql');
    $runMigrationFile($lookGapsMigration);
    $runMigrationFile($lookGapsMigration);
    // Die Flattervogel-Migration setzt Spalten aus migrate-store.sql voraus.
    // Der Dateiname muss deshalb alphabetisch danach einsortieren.
    st_check('Flattervogel-Migration läuft nach der Shop-Migration',
        $storeMigrationPos !== false && $flappyMigrationPos !== false
        && $storeMigrationPos < $flappyMigrationPos);
    st_check('Premium-Daily-Aufräumung läuft nach der Premium-Migration',
        $flappyMigrationPos !== false && $closeDailyPos !== false
        && $flappyMigrationPos < $closeDailyPos);
    st_check('Level-5-Migration läuft nach der Aufräum-Migration',
        $closeDailyPos !== false && $level5Pos !== false
        && $closeDailyPos < $level5Pos);
    st_check('Shop-Einstellungen-Migration läuft nach Level 5',
        $level5Pos !== false && $catalogSettingsPos !== false
        && $level5Pos < $catalogSettingsPos);
    st_check('Benutzername-Migration läuft nach den Shop-Einstellungen',
        $catalogSettingsPos !== false && $usernameChangePos !== false
        && $catalogSettingsPos < $usernameChangePos);
    $stackRewardRows = dbq(
        'SELECT ach_key, condition_type, condition_value FROM achievements
          WHERE ach_key IN (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        ['stack_50', 'stack_100', 'stack_wins_10', 'stack_hard_10', 'stack_grow_10',
         'stack_streak12', 'stack_streak15', 'stack_expert_100', 'stack_expert_1000']
    )->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $dumpForStack = (string)file_get_contents(APP_ROOT . '/database/database.sql');
    $missingStackDump = array_values(array_filter(array_keys($stackRewardRows), static fn(string $key): bool => !str_contains($dumpForStack, "('" . $key . "'")));
    st_check('database.sql enthält alle neun neuen Stack-Erfolge',
        $missingStackDump === [], implode(', ', $missingStackDump));
    st_check('Stack-Reward-Migration legt neun Erfolge idempotent an',
        count($stackRewardRows) === 9
        && ($stackRewardRows['stack_50']['condition_type'] ?? '') === 'gamemaxscore:stack'
        && (int)($stackRewardRows['stack_50']['condition_value'] ?? 0) === 50
        && ($stackRewardRows['stack_100']['condition_type'] ?? '') === 'gamemaxscore:stack'
        && (int)($stackRewardRows['stack_100']['condition_value'] ?? 0) === 100
        && ($stackRewardRows['stack_wins_10']['condition_type'] ?? '') === 'gamecount:stack'
        && (int)($stackRewardRows['stack_wins_10']['condition_value'] ?? 0) === 10
        && ($stackRewardRows['stack_hard_10']['condition_type'] ?? '') === 'gamecount_hard:stack'
        && (int)($stackRewardRows['stack_hard_10']['condition_value'] ?? 0) === 10
        && ($stackRewardRows['stack_grow_10']['condition_type'] ?? '') === 'flagcount:stack:8'
        && (int)($stackRewardRows['stack_grow_10']['condition_value'] ?? 0) === 10
        && ($stackRewardRows['stack_streak12']['condition_type'] ?? '') === 'flagcount:stack:64'
        && ($stackRewardRows['stack_streak15']['condition_type'] ?? '') === 'flagcount:stack:128'
        && ($stackRewardRows['stack_expert_100']['condition_type'] ?? '') === 'flagcount:stack:256'
        && ($stackRewardRows['stack_expert_1000']['condition_type'] ?? '') === 'flagcount:stack:512',
        json_encode($stackRewardRows));
    st_check('Shop-Einstellungen-Tabelle existiert', db_table_exists('store_catalog_overrides'));
    st_check('Keine offenen Tagesversuche für Premium-Spiele', (int)db_val(
        'SELECT COUNT(*) FROM daily_attempts da JOIN games g ON g.game_key = da.game_key
          WHERE g.is_premium = 1 AND da.finished_at IS NULL'
    ) === 0);
    $static = store_static_catalog();
    $globalStatic = array_filter($static, fn($i) => !store_is_game_cosmetic($i));
    $keys = array_keys($static);
    st_check('Katalogschlüssel sind eindeutig', count($keys) === count(array_unique($keys)));
    st_check('Globaler Katalog enthält alle 10 Style-Slots', array_values(array_unique(array_column(
        array_filter($globalStatic, fn($i) => $i['kind'] === 'cosmetic'),
        'slot'
    ))) === ['avatar_color', 'avatar_frame', 'profile_theme', 'profile_banner', 'profile_decor', 'title', 'name_effect', 'showcase', 'trophy_showcase', 'trophy_style']);
    $slots = ['avatar_color', 'avatar_frame', 'profile_theme', 'profile_banner', 'profile_decor', 'title', 'name_effect', 'showcase', 'trophy_showcase', 'trophy_style'];
    $slotRegistry = store_profile_slots();
    st_check('Slot-Registry führt zehn Profil-Slots in fester Reihenfolge',
        array_keys($slotRegistry) === $slots
        && $slotRegistry['profile_banner']['label'] === 'Profil-Banner'
        && $slotRegistry['profile_banner']['shop_label'] === 'Profil-Banner'
        && $slotRegistry['profile_banner']['icon'] === 'flag'
        && $slotRegistry['profile_banner']['empty'] === 'Kein Banner'
        && $slotRegistry['profile_banner']['editor'] === true
        && $slotRegistry['profile_banner']['reward_type'] === 'banner'
        && $slotRegistry['profile_banner']['reward_label'] === 'Profil-Banner'
        && $slotRegistry['profile_decor']['label'] === 'Profil-Deko'
        && $slotRegistry['profile_decor']['shop_label'] === 'Profil-Deko'
        && $slotRegistry['trophy_showcase']['shop_label'] === 'Trophäen-Vitrine'
        && $slotRegistry['trophy_showcase']['editor'] === false
        && $slotRegistry['trophy_showcase']['reward_type'] === 'trophy'
        && $slotRegistry['trophy_style']['label'] === 'Vitrinen-Stil'
        && $slotRegistry['trophy_style']['shop_label'] === 'Vitrinen-Stile'
        && $slotRegistry['trophy_style']['editor'] === true
        && $slotRegistry['trophy_style']['empty'] === 'Standard'
        && $slotRegistry['trophy_style']['reward_type'] === 'vitrine');
    st_check('Trophäen-Vitrine und Plätze haben Preis, Level und Voraussetzung',
        store_item('trophy_showcase')['price'] === 250 && store_item('trophy_showcase')['min_level'] === 6
        && store_item('trophy_slot_2')['price'] === 600 && store_item('trophy_slot_2')['min_level'] === 12
        && store_item('trophy_slot_3')['price'] === 1100 && store_item('trophy_slot_3')['min_level'] === 20
        && store_item('trophy_slot_2')['requires'] === 'trophy_showcase'
        && store_item('trophy_slot_3')['requires'] === 'trophy_slot_2'
        && !empty(store_item('trophy_showcase')['no_equip'])
        && !empty(store_item('trophy_slot_2')['no_equip'])
        && !empty(store_item('trophy_slot_3')['no_equip']));
    $vitrineSingles = [
        'vitrine_glass' => [450, 8, 'vitrine-glass'],
        'vitrine_gold' => [1400, 22, 'vitrine-gold'],
        'vitrine_crystal' => [1900, 27, 'vitrine-crystal'],
        'vitrine_sakura' => [2000, 29, 'vitrine-sakura'],
        'vitrine_neon' => [2400, 32, 'vitrine-neon'],
        'vitrine_aurora' => [2800, 34, 'vitrine-aurora'],
        'vitrine_royal' => [3000, 36, 'vitrine-royal'],
        'vitrine_triumph' => [4200, 46, 'vitrine-triumph'],
    ];
    $vitrineSinglesOk = true;
    foreach ($vitrineSingles as $vKey => $vExpected) {
        $vItem = store_item($vKey);
        if ($vItem === null
            || (int)$vItem['price'] !== $vExpected[0]
            || (int)$vItem['min_level'] !== $vExpected[1]
            || ($vItem['css_class'] ?? '') !== $vExpected[2]
            || ($vItem['slot'] ?? '') !== 'trophy_style'
            || ($vItem['requires'] ?? '') !== 'trophy_showcase'
            || !empty($vItem['earned_only'])
            || !empty($vItem['set_only'])
            || (array_key_exists('is_active', $vItem) && empty($vItem['is_active']))) {
            $vitrineSinglesOk = false;
        }
    }
    st_check('Vitrinen-Stile: acht kaufbare Stile mit Preis, Level, Voraussetzung und CSS-Klasse', $vitrineSinglesOk);
    st_check('Vitrinen-Stile: Kristall, Königs- und Triumph-Vitrine sind keine Erfolgsbelohnungen mehr',
        empty(store_item('vitrine_crystal')['earned_only']) && empty(store_item('vitrine_royal')['earned_only'])
        && empty(store_item('vitrine_triumph')['earned_only'])
        && (store_item('vitrine_crystal')['is_active'] ?? true) && (store_item('vitrine_royal')['is_active'] ?? true)
        && (store_item('vitrine_triumph')['is_active'] ?? true)
        && achievement_reward_item_keys('level_25') === []
        && achievement_reward_item_keys('wins_100') === []
        && achievement_reward_item_keys('showcase_full') === []
        && str_contains(store_cosmetic_preview(store_item('vitrine_triumph')), 'class="vitrine-preview vitrine-triumph"'));
    $vitrineSetStyles = [
        'vitrine_deepsea' => [2200, 35, 'vitrine-deepsea'],
        'vitrine_clockwork' => [2800, 40, 'vitrine-clockwork'],
        'vitrine_fable' => [3400, 50, 'vitrine-fable'],
    ];
    $vitrineSetOk = true;
    foreach ($vitrineSetStyles as $vKey => $vExpected) {
        $vItem = store_item($vKey);
        if ($vItem === null
            || (int)$vItem['price'] !== $vExpected[0]
            || (int)$vItem['min_level'] !== $vExpected[1]
            || ($vItem['css_class'] ?? '') !== $vExpected[2]
            || ($vItem['slot'] ?? '') !== 'trophy_style'
            || !empty($vItem['requires'])
            || empty($vItem['set_only'])
            || !empty($vItem['earned_only'])
            || (array_key_exists('is_active', $vItem) && empty($vItem['is_active']))) {
            $vitrineSetOk = false;
        }
    }
    st_check('Vitrinen-Stile: drei exklusive Set-Stile ohne Einzelvoraussetzung für Tiefsee, Uhrwerk und Märchenwald',
        $vitrineSetOk
        && str_contains(store_cosmetic_preview(store_item('vitrine_deepsea')), 'class="vitrine-preview vitrine-deepsea"'));
    $vitrineCss = (string)file_get_contents(APP_ROOT . '/assets/css/style.css');
    $vitrineCssOk = true;
    foreach (array_keys($vitrineSingles + $vitrineSetStyles) as $vKey) {
        $vClass = 'vitrine-' . substr((string)$vKey, strlen('vitrine_'));
        if (!str_contains($vitrineCss, '.vitrine-preview.' . $vClass . ' {')
            || !str_contains($vitrineCss, '.profile-trophies.' . $vClass . ' {')) {
            $vitrineCssOk = false;
        }
    }
    st_check('Alle elf Vitrinen-Stile gestalten Vorschau und Profilkopf', $vitrineCssOk);
    $vitrinePreview = store_cosmetic_preview(store_item('vitrine_gold'));
    st_check('Vitrinen-Stil-Vorschau zeigt drei Mini-Kacheln im Stil',
        str_contains($vitrinePreview, 'class="vitrine-preview vitrine-gold"')
        && substr_count($vitrinePreview, 'vitrine-preview-tile') === 3
        && str_contains($vitrinePreview, 'aria-hidden="true"'),
        $vitrinePreview);
    $vitrineUser = st_user('vitrine', 25000, 46);
    $createdIds[] = $vitrineUser['id'];
    $r = store_buy_entitlement(st_fetch($vitrineUser['id']), 'vitrine_glass');
    st_check('Vitrinen-Stil braucht zuerst die Trophäen-Vitrine',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Dafür brauchst du zuerst: Trophäen-Vitrine.')
        && st_balance($vitrineUser['id']) === 25000 && !user_owns($vitrineUser['id'], 'vitrine_glass'),
        json_encode($r, JSON_UNESCAPED_UNICODE));
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "trophy_showcase", "cosmetic", 0, NOW())', [$vitrineUser['id']]);
    store_clear_cache();
    $r = store_buy_entitlement(st_fetch($vitrineUser['id']), 'vitrine_gold');
    st_check('Vitrinen-Stil wird gekauft und im Slot trophy_style ausgerüstet',
        !empty($r['ok']) && st_spent($vitrineUser['id']) === 1400 && st_balance($vitrineUser['id']) === 23600
        && user_owns($vitrineUser['id'], 'vitrine_gold')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineUser['id']]) === 'vitrine_gold',
        json_encode($r, JSON_UNESCAPED_UNICODE));
    $r = store_unequip_cosmetic(st_fetch($vitrineUser['id']), 'trophy_style');
    $vitrineOff = (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineUser['id']]);
    $r2 = store_equip_cosmetic(st_fetch($vitrineUser['id']), 'vitrine_gold');
    st_check('Vitrinen-Stil lässt sich ablegen und wieder ausrüsten',
        !empty($r['ok']) && $vitrineOff === '' && !empty($r2['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineUser['id']]) === 'vitrine_gold');
    $vitrineMore = [
        'vitrine_crystal' => 1900,
        'vitrine_sakura' => 2000,
        'vitrine_neon' => 2400,
        'vitrine_aurora' => 2800,
        'vitrine_royal' => 3000,
        'vitrine_triumph' => 4200,
    ];
    $vitrineMoreOk = true;
    $vitrineSpent = 1400;
    foreach ($vitrineMore as $vKey => $vPrice) {
        $r = store_buy_entitlement(st_fetch($vitrineUser['id']), (string)$vKey);
        $vitrineSpent += (int)$vPrice;
        if (empty($r['ok']) || !user_owns($vitrineUser['id'], (string)$vKey)
            || st_spent($vitrineUser['id']) !== $vitrineSpent) {
            $vitrineMoreOk = false;
        }
    }
    st_check('Kristall-, Blüten-, Neon-, Nordlicht-, Königs- und Triumph-Vitrine lassen sich nacheinander kaufen',
        $vitrineMoreOk && $vitrineSpent === 17700 && st_balance($vitrineUser['id']) === 7300
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineUser['id']]) === 'vitrine_triumph');
    $rSetStyle = store_buy_entitlement(st_fetch($vitrineUser['id']), 'vitrine_deepsea');
    st_check('Set-exklusiver Vitrinen-Stil lässt sich nicht einzeln kaufen',
        empty($rSetStyle['ok']) && str_contains((string)($rSetStyle['error'] ?? ''), 'nur im Set')
        && !user_owns($vitrineUser['id'], 'vitrine_deepsea'));
    $lowVitrine = st_user('vitrinelow', 10000, 20);
    $createdIds[] = $lowVitrine['id'];
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "trophy_showcase", "cosmetic", 0, NOW())', [$lowVitrine['id']]);
    store_clear_cache();
    $rLowStyle = store_buy_entitlement(st_fetch($lowVitrine['id']), 'vitrine_crystal');
    st_check('Hochstufiger Vitrinen-Stil prüft das Mindestlevel',
        empty($rLowStyle['ok']) && str_contains((string)($rLowStyle['error'] ?? ''), 'Level 27')
        && st_spent($lowVitrine['id']) === 0);
    $vitrineAchUser = st_user('vitrineach', 0, 25);
    $createdIds[] = $vitrineAchUser['id'];
    dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$vitrineAchUser['id']]);
    unlock_achievement(db(), $vitrineAchUser['id'], 'level_25', 'Test');
    unlock_achievement(db(), $vitrineAchUser['id'], 'wins_100', 'Test');
    unlock_achievement(db(), $vitrineAchUser['id'], 'showcase_full', 'Test');
    st_check('Erfolge „Veteran“, „Serien-Sieger“ und „Volle Vitrine“ vergeben keine Vitrinen-Stile mehr',
        !user_owns($vitrineAchUser['id'], 'vitrine_crystal') && !user_owns($vitrineAchUser['id'], 'vitrine_royal')
        && !user_owns($vitrineAchUser['id'], 'vitrine_triumph')
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineAchUser['id']]) === 0);
    $vitrineOld = st_user('vitrineold', 0, 25);
    $createdIds[] = $vitrineOld['id'];
    dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$vitrineOld['id']]);
    dbq('DELETE FROM user_achievements WHERE user_id = ?', [$vitrineOld['id']]);
    dbq('INSERT INTO user_achievements (user_id, achievement_id) SELECT ?, id FROM achievements WHERE ach_key IN ("level_25", "wins_100")', [$vitrineOld['id']]);
    $runMigrationFile('migrate-store_105-vitrine-styles.sql');
    $runMigrationFile('migrate-store_105-vitrine-styles.sql');
    st_check('Migration trägt verdiente Vitrinen-Stile nach, ohne sie auszurüsten',
        user_owns($vitrineOld['id'], 'vitrine_crystal') && user_owns($vitrineOld['id'], 'vitrine_royal')
        && (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key IN ("vitrine_crystal", "vitrine_royal")', [$vitrineOld['id']]) === 2
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineOld['id']]) === 0);
    $vitrineTriumphBefore = user_owns($vitrineOld['id'], 'vitrine_triumph');
    dbq('INSERT INTO user_achievements (user_id, achievement_id) SELECT ?, id FROM achievements WHERE ach_key = "showcase_full"', [$vitrineOld['id']]);
    $runMigrationFile('migrate-store_106-vitrine-achievements.sql');
    $runMigrationFile('migrate-store_106-vitrine-achievements.sql');
    st_check('Migration 106 legt drei Vitrine-Erfolge an und trägt die Triumph-Vitrine nach, ohne sie auszurüsten',
        !$vitrineTriumphBefore
        && user_owns($vitrineOld['id'], 'vitrine_triumph')
        && !user_owns($lowVitrine['id'], 'vitrine_triumph')
        && (int)db_val('SELECT COUNT(*) FROM achievements WHERE ach_key IN ("showcase_first", "showcase_second", "showcase_full")') === 3
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineOld['id']]) === 0);
    $oldStyleEquip = store_equip_cosmetic(st_fetch($vitrineOld['id']), 'vitrine_crystal');
    $oldStyleOn = (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineOld['id']]);
    $oldStyleOff = store_unequip_cosmetic(st_fetch($vitrineOld['id']), 'trophy_style');
    st_check('Bestehende Vitrinen-Stile aus alten Erfolgen bleiben ausrüstbar',
        !empty($oldStyleEquip['ok']) && $oldStyleOn === 'vitrine_crystal'
        && !empty($oldStyleOff['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$vitrineOld['id']]) === '');
    st_check('Kontextlabel nutzt die Slot-Registry',
        store_cosmetic_context_label(store_static_item('decor_bonsai')) === 'Profil-Deko'
        && store_cosmetic_context_label(store_static_item('avatar_deepsea')) === 'Avatarfarbe');
    $editorSlots = array_keys(array_filter($slotRegistry, static fn(array $slot): bool => !empty($slot['editor'])));
    $rewardLabels = [];
    foreach ($slotRegistry as $slotDef) {
        $rewardLabels[(string)$slotDef['reward_type']] = (string)$slotDef['reward_label'];
    }
    st_check('Profil-Editor und Shop-Belohnungsarten kommen aus der Registry',
        $editorSlots === ['avatar_frame', 'profile_theme', 'profile_banner', 'profile_decor', 'title', 'name_effect', 'trophy_style']
        && ($rewardLabels['banner'] ?? '') === 'Profil-Banner'
        && ($rewardLabels['decor'] ?? '') === 'Profil-Deko'
        && ($rewardLabels['effect'] ?? '') === 'Namenseffekt'
        && ($rewardLabels['color'] ?? '') === 'Avatarfarbe'
        && ($rewardLabels['vitrine'] ?? '') === 'Vitrinen-Stil');
    $slotOk = true;
    foreach ($globalStatic as $item) {
        if ($item['kind'] === 'cosmetic' && !in_array($item['slot'] ?? '', $slots, true)) $slotOk = false;
        if ((int)($item['price'] ?? 0) <= 0 || (int)($item['min_level'] ?? 0) < 1) $slotOk = false;
    }
    st_check('Preise positiv, Level gültig, Slots bekannt', $slotOk);
    st_check('Profilbild-Farbe Level 5 kostet 200', store_item('avatar_polar')['min_level'] === 5 && store_item('avatar_polar')['price'] === 200);
    st_check('Sechs freie Avatar-Farben bleiben frei', count(store_free_avatar_presets()) === 6);
    st_check('Kein XP-/Level-/Daily-Kauf im Katalog', !array_filter($static, fn($i) => in_array($i['kind'] ?? '', ['xp', 'level', 'daily'], true)));
    st_check('Shop-Migration aktiv (points_spent + Tabellen)', db_table_has_column('user_stats', 'points_spent')
        && db_table_exists('user_entitlements') && db_table_exists('user_consumables'));
    st_check('Benutzername-Änderungszähler existiert', db_table_has_column('users', 'username_changes'));
    st_check('Benutzername-Änderung hat Standardpreis 500',
        (int)(store_service_catalog()['username_change']['price'] ?? 0) === 500);
    st_check('Benutzername-Änderung ist kein Shop-Artikel', store_item('username_change') === null);

    // -------------------------------------------------------------- 1b. Sets & Boss-Belohnungen
    $copperSet = store_set_item('set_copper');
    st_check('Kupfer-Set bündelt die vier Kupfer-Teile',
        $copperSet !== null
        && array_column($copperSet['items'], 'key') === ['avatar_copper', 'frame_copper', 'theme_copper', 'effect_copper']);
    st_check('Kupfer-Set kostet 1.700 statt 2.050 Punkte',
        (int)$copperSet['price'] === 1700
        && (int)$copperSet['value'] === 2050
        && (int)$copperSet['savings'] === 350
        && (int)$copperSet['min_level'] === 14);
    $cosmosSet = store_set_item('set_cosmos');
    st_check('Kosmos-Set ist ebenfalls vollständig und günstiger',
        $cosmosSet !== null && (int)$cosmosSet['savings'] === 1200 && (int)$cosmosSet['min_level'] === 30);
    $glacierSet = store_set_item('set_glacier');
    $emberSet = store_set_item('set_ember');
    st_check('Neue Profil-Sets bündeln ihre Teile und sparen mindestens 15 %',
        $glacierSet !== null && $emberSet !== null
        && array_column($glacierSet['items'], 'key') === ['avatar_ice', 'frame_ice', 'theme_ice', 'effect_ice']
        && array_column($emberSet['items'], 'key') === ['avatar_ember', 'frame_ember', 'theme_ember', 'effect_ember']
        && (int)$glacierSet['savings'] / (int)$glacierSet['value'] >= .15
        && (int)$emberSet['savings'] / (int)$emberSet['value'] >= .15);

    // Regression: Ein Admin kann einzelne Preise stark senken. Der Setpreis
    // muss dann mitgehen und darf nie über dem aktuellen Einzelwert liegen.
    $pdoSet = db();
    $pdoSet->beginTransaction();
    try {
        foreach (['avatar_copper', 'frame_copper', 'theme_copper', 'effect_copper'] as $copperKey) {
            dbq(
                'INSERT INTO store_catalog_overrides (item_key, price, min_level, is_active, updated_by, updated_at)
                 VALUES (?, 1, 1, 1, NULL, NOW())
                 ON DUPLICATE KEY UPDATE price = VALUES(price), min_level = VALUES(min_level),
                    is_active = VALUES(is_active), updated_by = NULL, updated_at = NOW()',
                [$copperKey]
            );
        }
        store_clear_cache();
        $cheapSet = store_set_item('set_copper');
        st_check('Admin-Preise machen das Set nicht teurer',
            $cheapSet !== null
            && (int)$cheapSet['value'] === 4
            && (int)$cheapSet['price'] === 1
            && (int)$cheapSet['savings'] === 3
            && !empty($cheapSet['is_active']));
    } finally {
        if ($pdoSet->inTransaction()) $pdoSet->rollBack();
        store_clear_cache();
    }

    // Auch der tatsächliche Kauf muss mit aktiven Admin-Preisen funktionieren.
    $copperKeys = ['avatar_copper', 'frame_copper', 'theme_copper', 'effect_copper'];
    $copperOverrideBackup = [];
    foreach ($copperKeys as $copperKey) {
        $copperOverrideBackup[$copperKey] = db_row(
            'SELECT item_key, price, min_level, is_active, updated_by, updated_at
               FROM store_catalog_overrides WHERE item_key = ?',
            [$copperKey]
        );
    }
    $cheapBuyer = st_user('setcheap', 10000, 30);
    $createdIds[] = $cheapBuyer['id'];
    try {
        foreach ($copperKeys as $copperKey) {
            dbq(
                'INSERT INTO store_catalog_overrides (item_key, price, min_level, is_active, updated_by, updated_at)
                 VALUES (?, 100, 1, 1, NULL, NOW())
                 ON DUPLICATE KEY UPDATE price = VALUES(price), min_level = VALUES(min_level),
                    is_active = VALUES(is_active), updated_by = NULL, updated_at = NOW()',
                [$copperKey]
            );
        }
        store_clear_cache();
        $r = store_buy_set(st_fetch($cheapBuyer['id']), 'set_copper');
        st_check('Set-Kauf mit Admin-Preisen bucht den berechneten Preis',
            !empty($r['ok']) && (int)($r['price'] ?? 0) === 50 && (int)($r['saved'] ?? 0) === 350
            && st_spent($cheapBuyer['id']) === 50 && st_balance($cheapBuyer['id']) === 9950);
        st_check('Set-Kauf mit Admin-Preisen schaltet alle vier Teile frei',
            count(store_owned($cheapBuyer['id'], 'cosmetic')) === 4
            && (int)db_val(
                'SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND item_key IN (?, ?, ?, ?)',
                array_merge([$cheapBuyer['id']], $copperKeys)
            ) === 4);
    } finally {
        foreach ($copperKeys as $copperKey) {
            dbq('DELETE FROM store_catalog_overrides WHERE item_key = ?', [$copperKey]);
            $row = $copperOverrideBackup[$copperKey];
            if ($row) {
                dbq(
                    'INSERT INTO store_catalog_overrides (item_key, price, min_level, is_active, updated_by, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [$row['item_key'], $row['price'], $row['min_level'], $row['is_active'], $row['updated_by'], $row['updated_at']]
                );
            }
        }
        store_clear_cache();
    }

    $setBuyer = st_user('set', 10000, 30);
    $createdIds[] = $setBuyer['id'];
    $r = store_buy_set(st_fetch($setBuyer['id']), 'set_copper');
    st_check('Kupfer-Set wird zum Setpreis gekauft',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 1700
        && st_spent($setBuyer['id']) === 1700 && st_balance($setBuyer['id']) === 8300);
    st_check('Kupfer-Set schaltet alle vier Teile frei und rüstet sie aus',
        (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_color"', [$setBuyer['id']]) === 'avatar_copper'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_frame"', [$setBuyer['id']]) === 'frame_copper'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_theme"', [$setBuyer['id']]) === 'theme_copper'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "name_effect"', [$setBuyer['id']]) === 'effect_copper'
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$setBuyer['id']]) === 'c7');
    st_check('Set-Kauf erzeugt genau eine Set-Buchung',
        (int)db_val('SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND delta = -1700 AND reason = "Shop: Set: Kupfer-Set"', [$setBuyer['id']]) === 1);

    $partialBuyer = st_user('setpart', 10000, 30);
    $createdIds[] = $partialBuyer['id'];
    $r = store_buy_entitlement(st_fetch($partialBuyer['id']), 'avatar_copper');
    st_check('Einzelnes Kupfer-Teil vor dem Set gekauft', !empty($r['ok']) && st_spent($partialBuyer['id']) === 300);
    $r = store_buy_set(st_fetch($partialBuyer['id']), 'set_copper');
    st_check('Vervollständigung rechnet das vorhandene Teil an',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 1400
        && (int)($r['saved'] ?? 0) === 350
        && st_spent($partialBuyer['id']) === 1700);
    st_check('Vervollständigtes Set lässt sich erneut anlegen',
        !empty(store_equip_set(st_fetch($partialBuyer['id']), 'set_copper')['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_frame"', [$partialBuyer['id']]) === 'frame_copper');

    // Angelegtes Set zeigt einen Zustand statt des grünen Anlege-Knopfs.
    $setShopClient = new StoreClient($baseUrl);
    st_check('Login für den Set-Zustand',
        $setShopClient->login($setBuyer['username'], $setBuyer['password']), $setShopClient->error());
    $setStyleHtml = $setShopClient->request('GET', '/shop.php?tab=style')['body'];
    st_check('Neun Profil-Sets nutzen die kompakte Set-Leiste',
        str_contains($setStyleHtml, 'class="set-shelf"')
        && str_contains($setStyleHtml, 'data-set-step="1"')
        && substr_count($setStyleHtml, 'shop-set-card') >= 9);
    $copperCard = st_shop_card($setStyleHtml, 'set_copper', 'set-');
    st_check('Angelegtes Profil-Set zeigt „Angelegt“ statt des Anlege-Knopfs',
        $copperCard !== ''
        && str_contains($copperCard, 'shop-set-state')
        && str_contains($copperCard, 'Angelegt')
        && str_contains($copperCard, 'Teile sind angelegt')
        && str_contains($copperCard, 'value="unequip_set"')
        && str_contains($copperCard, 'Set entfernen')
        && str_contains($copperCard, 'tabindex="-1"')
        && str_contains($copperCard, 'aria-labelledby="set-title-set_copper"')
        && !str_contains($copperCard, 'Set anlegen'));

    store_unequip_cosmetic(st_fetch($setBuyer['id']), 'avatar_frame');
    $setStyleAfter = $setShopClient->request('GET', '/shop.php?tab=style')['body'];
    $copperCardAfter = st_shop_card($setStyleAfter, 'set_copper', 'set-');
    st_check('Teilweise abgelegtes Set bietet wieder „Set anlegen“',
        $copperCardAfter !== ''
        && str_contains($copperCardAfter, 'Set anlegen')
        && !str_contains($copperCardAfter, 'shop-set-state')
        && !str_contains($copperCardAfter, 'unequip_set'));

    // Ein anderes Teil im gleichen Slot bleibt beim Set-Entfernen erhalten.
    dbq('INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "frame_neon", "cosmetic", 0, NOW())', [$setBuyer['id']]);
    store_equip_cosmetic(st_fetch($setBuyer['id']), 'frame_neon');
    $removeForeign = store_unequip_set(st_fetch($setBuyer['id']), 'set_copper');
    st_check('Set entfernen lässt ein anderes Teil im Slot stehen',
        !empty($removeForeign['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_frame"', [$setBuyer['id']]) === 'frame_neon'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_theme"', [$setBuyer['id']]) === '');
    store_unequip_cosmetic(st_fetch($setBuyer['id']), 'avatar_frame');
    store_equip_set(st_fetch($setBuyer['id']), 'set_copper');

    $removeCopper = store_unequip_set(st_fetch($setBuyer['id']), 'set_copper');
    st_check('Set entfernen legt alle Profil-Teile in einem Schritt ab',
        !empty($removeCopper['ok'])
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ?', [$setBuyer['id']]) === 0
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$setBuyer['id']]) === '');
    st_check('Erneutes Set entfernen meldet „nicht angelegt“',
        empty(store_unequip_set(st_fetch($setBuyer['id']), 'set_copper')['ok']));

    // Rosé-Set: Die vier Teile tragen set_only und sind nicht einzeln käuflich.
    $roseSet = store_set_item('set_rose');
    st_check('Rosé-Set bündelt vier exklusive Teile',
        $roseSet !== null
        && !empty($roseSet['exclusive'])
        && array_column($roseSet['items'], 'key') === ['avatar_rose', 'frame_rose', 'theme_rose', 'effect_rose']);
    st_check('Rosé-Set kostet 3.550 statt 3.950 Punkte',
        (int)$roseSet['price'] === 3550 && (int)$roseSet['value'] === 3950
        && (int)$roseSet['savings'] === 400 && (int)$roseSet['min_level'] === 15);
    $roseOnly = true;
    foreach (['avatar_rose', 'frame_rose', 'theme_rose', 'effect_rose'] as $roseKey) {
        $roseItem = store_static_item($roseKey);
        if ($roseItem === null || empty($roseItem['set_only'])) $roseOnly = false;
    }
    st_check('Rosé-Teile sind als nur im Set markiert', $roseOnly);

    // Hochstufige Sets mit Profil-Deko und Vitrinen-Stil: alle Teile set_only,
    // sechs Teile pro Set.
    $highSets = [
        'set_deepsea' => [
            'name' => 'Tiefsee-Set', 'price' => 8700, 'value' => 9700, 'savings' => 1000, 'min_level' => 35,
            'items' => ['avatar_deepsea', 'frame_deepsea', 'theme_deepsea', 'decor_deepsea', 'effect_deepsea', 'vitrine_deepsea'],
            'decor' => 'decor_deepsea',
        ],
        'set_clockwork' => [
            'name' => 'Uhrwerk-Set', 'price' => 11300, 'value' => 12300, 'savings' => 1000, 'min_level' => 40,
            'items' => ['avatar_clockwork', 'frame_clockwork', 'theme_clockwork', 'decor_clockwork', 'effect_clockwork', 'vitrine_clockwork'],
            'decor' => 'decor_clockwork',
        ],
        'set_fable' => [
            'name' => 'Märchenwald-Set', 'price' => 14400, 'value' => 15600, 'savings' => 1200, 'min_level' => 50,
            'items' => ['avatar_fable', 'frame_fable', 'theme_fable', 'decor_fable', 'effect_fable', 'vitrine_fable'],
            'decor' => 'decor_fable',
        ],
    ];
    foreach ($highSets as $highKey => $highExpected) {
        $highSet = store_set_item($highKey);
        st_check($highExpected['name'] . ' bündelt sechs exklusive Teile zum Setpreis',
            $highSet !== null
            && !empty($highSet['exclusive'])
            && (string)$highSet['name'] === $highExpected['name']
            && array_column($highSet['items'], 'key') === $highExpected['items']
            && (int)$highSet['price'] === $highExpected['price']
            && (int)$highSet['value'] === $highExpected['value']
            && (int)$highSet['savings'] === $highExpected['savings']
            && (int)$highSet['min_level'] === $highExpected['min_level']);
        $partsOnly = true;
        foreach ($highExpected['items'] as $highPartKey) {
            $highPart = store_static_item($highPartKey);
            if ($highPart === null || empty($highPart['set_only']) || (int)$highPart['min_level'] !== $highExpected['min_level']) {
                $partsOnly = false;
            }
        }
        st_check($highExpected['name'] . ': alle Teile sind nur im Set erhältlich', $partsOnly);
    }

    // Einzelteile ab hohem Level: Preise, Level, Slots und CSS-Klassen.
    $highSingles = [
        'frame_compass' => [2600, 32, 'avatar_frame', 'frame-compass'],
        'frame_coral' => [3200, 38, 'avatar_frame', 'frame-coral'],
        'frame_crystal' => [3800, 44, 'avatar_frame', 'frame-crystal'],
        'theme_aurora' => [2800, 34, 'profile_theme', 'theme-aurora'],
        'theme_lagoon' => [3200, 40, 'profile_theme', 'theme-lagoon'],
        'theme_autumn' => [3800, 46, 'profile_theme', 'theme-autumn'],
        'decor_bonsai' => [2600, 36, 'profile_decor', 'decor-bonsai'],
        'decor_telescope' => [3200, 42, 'profile_decor', 'decor-telescope'],
        'decor_gramophone' => [4000, 48, 'profile_decor', 'decor-gramophone'],
        'effect_golddust' => [2500, 33, 'name_effect', 'name-effect-golddust'],
        'effect_oil' => [2900, 39, 'name_effect', 'name-effect-oil'],
        'effect_embers' => [3600, 47, 'name_effect', 'name-effect-embers'],
    ];
    $singlesOk = true;
    foreach ($highSingles as $singleKey => $singleExpected) {
        $single = store_static_item($singleKey);
        if ($single === null
            || (int)$single['price'] !== $singleExpected[0]
            || (int)$single['min_level'] !== $singleExpected[1]
            || (string)($single['slot'] ?? '') !== $singleExpected[2]
            || (string)($single['css_class'] ?? '') !== $singleExpected[3]
            || !empty($single['set_only'])) {
            $singlesOk = false;
        }
    }
    st_check('Zwölf neue Einzelteile haben Preis, Level, Slot und CSS-Klasse', $singlesOk);

    // Weitere gemalte Themes und Profil-Dekos: sechs neue Motive, je einzeln
    // kaufbar, dazu drei Begleit-Themes für Teleskop, Bonsai und Grammophon.
    $paintedThemeSingles = [
        'theme_vulcan' => ['Vulkan', 4200, 48, 'theme-vulcan'],
        'theme_station' => ['Raumstation', 4600, 50, 'theme-station'],
        'theme_arcade' => ['Retro-Arcade', 5000, 52, 'theme-arcade'],
        'theme_winter' => ['Winterhütte', 5400, 54, 'theme-winter'],
        'theme_canyon' => ['Wüstenschlucht', 5800, 56, 'theme-canyon'],
        'theme_library' => ['Bibliothek', 6200, 58, 'theme-library'],
    ];
    $paintedDecorSingles = [
        'decor_vulcan' => ['Vulkan', 4400, 49, 'decor-vulcan'],
        'decor_station' => ['Raumstation', 4800, 51, 'decor-station'],
        'decor_arcade' => ['Retro-Arcade', 5200, 53, 'decor-arcade'],
        'decor_winter' => ['Winterhütte', 5600, 55, 'decor-winter'],
        'decor_canyon' => ['Wüstenschlucht', 6000, 57, 'decor-canyon'],
        'decor_library' => ['Bibliothek', 6400, 59, 'decor-library'],
    ];
    $paintedSinglesOk = true;
    foreach (['profile_theme' => $paintedThemeSingles, 'profile_decor' => $paintedDecorSingles] as $paintedSlot => $paintedItems) {
        foreach ($paintedItems as $paintedKey => $paintedExpected) {
            $painted = store_static_item($paintedKey);
            if ($painted === null
                || (string)$painted['name'] !== $paintedExpected[0]
                || (int)$painted['price'] !== $paintedExpected[1]
                || (int)$painted['min_level'] !== $paintedExpected[2]
                || (string)($painted['slot'] ?? '') !== $paintedSlot
                || (string)($painted['css_class'] ?? '') !== $paintedExpected[3]
                || !empty($painted['set_only']) || !empty($painted['earned_only'])
                || (array_key_exists('is_active', $painted) && empty($painted['is_active']))) {
                $paintedSinglesOk = false;
            }
        }
    }
    st_check('Sechs neue gemalte Themes und sechs neue Profil-Dekos sind einzeln kaufbar', $paintedSinglesOk);

    $companionThemes = [
        'theme_observatory' => ['Sternwarte', 3400, 42, 'theme-observatory'],
        'theme_greenhouse' => ['Gewächshaus', 2800, 36, 'theme-greenhouse'],
        'theme_recordshop' => ['Plattenladen', 4200, 48, 'theme-recordshop'],
    ];
    $companionThemesOk = true;
    foreach ($companionThemes as $companionKey => $companionExpected) {
        $companion = store_static_item($companionKey);
        if ($companion === null
            || (string)$companion['name'] !== $companionExpected[0]
            || (int)$companion['price'] !== $companionExpected[1]
            || (int)$companion['min_level'] !== $companionExpected[2]
            || (string)($companion['slot'] ?? '') !== 'profile_theme'
            || (string)($companion['css_class'] ?? '') !== $companionExpected[3]
            || !empty($companion['set_only']) || !empty($companion['earned_only'])) {
            $companionThemesOk = false;
        }
    }
    st_check('Sternwarte-, Gewächshaus- und Plattenladen-Theme sind einzeln kaufbar', $companionThemesOk);

    $companionSets = [
        'set_observatory' => ['Sternwarte-Set', 5900, 6600, 700, 42, ['theme_observatory', 'decor_telescope']],
        'set_greenhouse' => ['Gewächshaus-Set', 4800, 5400, 600, 36, ['theme_greenhouse', 'decor_bonsai']],
        'set_recordshop' => ['Plattenladen-Set', 7300, 8200, 900, 48, ['theme_recordshop', 'decor_gramophone']],
    ];
    $companionSetsOk = true;
    foreach ($companionSets as $companionSetKey => $companionExpected) {
        $companionSet = store_set_item($companionSetKey);
        if ($companionSet === null
            || (string)$companionSet['name'] !== $companionExpected[0]
            || (int)$companionSet['price'] !== $companionExpected[1]
            || (int)$companionSet['value'] !== $companionExpected[2]
            || (int)$companionSet['savings'] !== $companionExpected[3]
            || (int)$companionSet['min_level'] !== $companionExpected[4]
            || array_column($companionSet['items'], 'key') !== $companionExpected[5]
            || !empty($companionSet['exclusive']) || empty($companionSet['is_active'])) {
            $companionSetsOk = false;
        }
    }
    st_check('Drei Begleit-Sets bündeln Theme und vorhandenes Einzelstück mit Rabatt', $companionSetsOk);

    $cosmeticsCss = (string)file_get_contents(APP_ROOT . '/assets/css/cosmetics.css');
    $paintedCssOk = true;
    foreach (array_keys($paintedThemeSingles + $companionThemes) as $paintedCssKey) {
        $paintedSlug = substr((string)$paintedCssKey, strlen('theme_'));
        $paintedSlug = str_replace('_', '', $paintedSlug);
        if (!str_contains($cosmeticsCss, '.theme-preview.theme-' . $paintedSlug . ' {')
            || !str_contains($cosmeticsCss, "url('../img/cosmetics/{$paintedSlug}/bg-1280.webp')")
            || !str_contains($cosmeticsCss, "url('../img/cosmetics/{$paintedSlug}/overlay-1280.webp')")
            || !str_contains($cosmeticsCss, "url('../img/cosmetics/{$paintedSlug}/thumb-320.webp')")) {
            $paintedCssOk = false;
        }
    }
    foreach (array_keys($paintedDecorSingles) as $paintedCssKey) {
        $paintedSlug = substr((string)$paintedCssKey, strlen('decor_'));
        if (!str_contains($cosmeticsCss, '.profile-decor.decor-' . $paintedSlug . ' {')
            || !str_contains($cosmeticsCss, '.decor-preview.decor-' . $paintedSlug . ' .decor-preview-art')) {
            $paintedCssOk = false;
        }
    }
    foreach (['observatory', 'greenhouse', 'recordshop'] as $paintedSetSlug) {
        if (!str_contains($cosmeticsCss, '.shop-set-' . $paintedSetSlug . ' .shop-set-visual')) $paintedCssOk = false;
    }
    st_check('Neue gemalte Themes, Dekos und Begleit-Sets sind in cosmetics.css verlinkt', $paintedCssOk);

    $paintSingleBuyer = st_user('paintsingle', 30000, 60);
    $createdIds[] = $paintSingleBuyer['id'];
    $r = store_buy_entitlement(st_fetch($paintSingleBuyer['id']), 'theme_library');
    st_check('Neues gemaltes Theme ist einzeln kaufbar und wird ausgerüstet',
        !empty($r['ok']) && st_spent($paintSingleBuyer['id']) === 6200
        && user_owns($paintSingleBuyer['id'], 'theme_library')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_theme"', [$paintSingleBuyer['id']]) === 'theme_library');
    $r = store_buy_entitlement(st_fetch($paintSingleBuyer['id']), 'decor_library');
    st_check('Neue Profil-Deko ist einzeln kaufbar und wird ausgerüstet',
        !empty($r['ok']) && st_spent($paintSingleBuyer['id']) === 12600
        && user_owns($paintSingleBuyer['id'], 'decor_library')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_decor"', [$paintSingleBuyer['id']]) === 'decor_library');
    $r = store_buy_set(st_fetch($paintSingleBuyer['id']), 'set_greenhouse');
    st_check('Gewächshaus-Set kostet 4.800 Punkte und schaltet Theme und Bonsai frei',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 4800
        && st_spent($paintSingleBuyer['id']) === 17400 && st_balance($paintSingleBuyer['id']) === 12600
        && user_owns($paintSingleBuyer['id'], 'theme_greenhouse') && user_owns($paintSingleBuyer['id'], 'decor_bonsai')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_theme"', [$paintSingleBuyer['id']]) === 'theme_greenhouse'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_decor"', [$paintSingleBuyer['id']]) === 'decor_bonsai');

    $companionBuyer = st_user('companion', 12000, 48);
    $createdIds[] = $companionBuyer['id'];
    $r = store_buy_entitlement(st_fetch($companionBuyer['id']), 'decor_telescope');
    st_check('Teleskop lässt sich weiterhin einzeln kaufen',
        !empty($r['ok']) && st_spent($companionBuyer['id']) === 3200
        && user_owns($companionBuyer['id'], 'decor_telescope'));
    $r = store_buy_set(st_fetch($companionBuyer['id']), 'set_observatory');
    st_check('Sternwarte-Set kostet mit vorhandenem Teleskop nur den Rest und rüstet Theme und Deko aus',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 2700
        && st_spent($companionBuyer['id']) === 5900 && st_balance($companionBuyer['id']) === 6100
        && user_owns($companionBuyer['id'], 'theme_observatory') && user_owns($companionBuyer['id'], 'decor_telescope')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_theme"', [$companionBuyer['id']]) === 'theme_observatory'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_decor"', [$companionBuyer['id']]) === 'decor_telescope');
    $decorPreview = store_cosmetic_preview(store_static_item('decor_deepsea'));
    st_check('Profil-Deko liefert eine dekorative Vorschau',
        str_contains($decorPreview, 'decor-preview decor-deepsea')
        && str_contains($decorPreview, 'aria-hidden="true"'));
    st_check('Avatarfarben umfassen c12 bis c14',
        in_array('c12', store_free_avatar_presets(), true) === false
        && store_static_item('avatar_deepsea')['avatar_value'] === 'c12'
        && store_static_item('avatar_clockwork')['avatar_value'] === 'c13'
        && store_static_item('avatar_fable')['avatar_value'] === 'c14');

    // Kauf des Tiefsee-Sets rüstet alle sechs Teile inklusive Deko und Vitrine aus.
    $deepseaBuyer = st_user('deepseabuyer', 15000, 36);
    $createdIds[] = $deepseaBuyer['id'];
    $r = store_buy_set(st_fetch($deepseaBuyer['id']), 'set_deepsea');
    st_check('Tiefsee-Set kostet 8.700 Punkte und schaltet sechs Teile frei',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 8700
        && st_spent($deepseaBuyer['id']) === 8700 && st_balance($deepseaBuyer['id']) === 6300
        && count(store_owned($deepseaBuyer['id'], 'cosmetic')) === 6);
    st_check('Tiefsee-Set rüstet auch Profil-Deko und Tiefsee-Vitrine aus',
        (string)db_val('SELECT avatar FROM users WHERE id = ?', [$deepseaBuyer['id']]) === 'c12'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_frame"', [$deepseaBuyer['id']]) === 'frame_deepsea'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_theme"', [$deepseaBuyer['id']]) === 'theme_deepsea'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_decor"', [$deepseaBuyer['id']]) === 'decor_deepsea'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "name_effect"', [$deepseaBuyer['id']]) === 'effect_deepsea'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$deepseaBuyer['id']]) === 'vitrine_deepsea');
    $deepseaClient = new StoreClient($baseUrl);
    st_check('Login für den Tiefsee-Client',
        $deepseaClient->login($deepseaBuyer['username'], $deepseaBuyer['password']), $deepseaClient->error());
    $deepseaPreview = $deepseaClient->request('GET', '/profile.php?u=' . urlencode($deepseaBuyer['username']))['body'];
    st_check('Profil zeigt Theme und Deko-Ebenen des Tiefsee-Sets',
        str_contains($deepseaPreview, 'theme-deepsea')
        && str_contains($deepseaPreview, 'profile-decor decor-deepsea')
        && str_contains($deepseaPreview, 'pd-mid') && str_contains($deepseaPreview, 'pd-front')
        && str_contains($deepseaPreview, 'aria-hidden="true"')
        && str_contains($deepseaPreview, 'assets/css/cosmetics.css'));
    $deepseaRemove = store_unequip_cosmetic(st_fetch($deepseaBuyer['id']), 'profile_decor');
    st_check('Profil-Deko lässt sich über die Registry entfernen',
        !empty($deepseaRemove['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_decor"', [$deepseaBuyer['id']]) === '');
    $r = store_buy_entitlement(st_fetch($deepseaBuyer['id']), 'decor_bonsai');
    st_check('Neue Profil-Deko ist einzeln kaufbar',
        !empty($r['ok']) && user_owns($deepseaBuyer['id'], 'decor_bonsai') && st_spent($deepseaBuyer['id']) === 11300);
    $r = store_buy_entitlement(st_fetch($deepseaBuyer['id']), 'decor_clockwork');
    st_check('Uhrwerk-Deko lässt sich nicht einzeln kaufen',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur im Set')
        && !user_owns($deepseaBuyer['id'], 'decor_clockwork'));
    $shopStyleCheck = $deepseaClient->request('GET', '/shop.php?tab=style')['body'];
    st_check('Shop zeigt Profil-Deko als eigene Gruppe und lädt Kosmetik-CSS',
        str_contains($shopStyleCheck, 'assets/css/cosmetics.css')
        && str_contains($shopStyleCheck, 'Profil-Deko')
        && str_contains($shopStyleCheck, 'decor-preview decor-bonsai')
        && str_contains($shopStyleCheck, 'set_deepsea')
        && str_contains($shopStyleCheck, 'Tiefsee-Vitrine')
        && str_contains($shopStyleCheck, 'id="item-vitrine_sakura"')
        && str_contains($shopStyleCheck, 'id="item-vitrine_aurora"')
        && str_contains($shopStyleCheck, 'id="item-vitrine_triumph"')
        && !str_contains($shopStyleCheck, 'id="item-vitrine_deepsea"'));

    st_check('Shop zeigt die neuen gemalten Themes, Profil-Dekos und Begleit-Sets',
        str_contains($shopStyleCheck, 'id="item-theme_vulcan"')
        && str_contains($shopStyleCheck, 'id="item-theme_library"')
        && str_contains($shopStyleCheck, 'id="item-decor_arcade"')
        && str_contains($shopStyleCheck, 'id="item-decor_library"')
        && str_contains($shopStyleCheck, 'id="item-theme_observatory"')
        && str_contains($shopStyleCheck, 'theme-preview theme-library')
        && str_contains($shopStyleCheck, 'decor-preview decor-library')
        && str_contains($shopStyleCheck, 'id="set-set_observatory"')
        && str_contains($shopStyleCheck, 'id="set-set_greenhouse"')
        && str_contains($shopStyleCheck, 'id="set-set_recordshop"'));

    // -------------------------------------------------------------- 1b. Profil-Banner
    // Sieben verdiente Boss-Banner: nicht kaufbar, nicht über Admin-Override
    // aktivierbar, über den Boss-Erfolg freigeschaltet, im Profil über der
    // Karte und im Shop als eigene Belohnungsart filterbar.
    $bannerSpecs = [
        'banner_sudoku_boss'      => ['Zahlenwächter', 1800, 'banner-sudoku-boss', 'boss_sudoku', '🧩'],
        'banner_flappy_boss'      => ['Röhrenwächter', 1800, 'banner-flappy-boss', 'boss_flappy', '🟢'],
        'banner_stack_boss'       => ['Turmkoloss', 1800, 'banner-stack-boss', 'boss_stack', '🧱'],
        'banner_snake_boss'       => ['Schlangenthron', 1800, 'banner-snake-boss', 'boss_snake', '🐍'],
        'banner_minesweeper_boss' => ['Minenwächter', 1800, 'banner-minesweeper-boss', 'boss_minesweeper', '💣'],
        'banner_pong_boss'        => ['Arena-Herrscher', 1800, 'banner-pong-boss', 'boss_pong', '🏓'],
        'banner_boss'             => ['Thron des Bezwingers', 2500, 'banner-boss', 'boss_all', '👹'],
    ];
    $bannersOk = true;
    $bannerDetail = [];
    foreach ($bannerSpecs as $bKey => $bSpec) {
        $bItem = store_item($bKey);
        if ($bItem === null
            || ($bItem['name'] ?? '') !== $bSpec[0]
            || (int)($bItem['price'] ?? 0) !== $bSpec[1]
            || ($bItem['css_class'] ?? '') !== $bSpec[2]
            || ($bItem['slot'] ?? '') !== 'profile_banner'
            || ($bItem['kind'] ?? '') !== 'cosmetic'
            || ($bItem['icon'] ?? '') !== $bSpec[4]
            || empty($bItem['earned_only'])
            || !empty($bItem['is_active'])
            || !empty($bItem['set_only'])
            || (int)($bItem['min_level'] ?? 0) !== 1
            || ($bItem['unlock_achievement'] ?? '') !== $bSpec[3]
            || trim((string)($bItem['reward_hint'] ?? '')) === ''
            || !str_starts_with((string)($bItem['description'] ?? ''), 'Breites')) {
            $bannersOk = false;
            $bannerDetail[] = $bKey;
        }
    }
    st_check('Sieben verdiente Boss-Banner mit eigenem Motiv, Erfolg und Hinweis', $bannersOk, implode(', ', $bannerDetail));
    $bannerRewardsOk = true;
    foreach ($bannerSpecs as $bKey => $bSpec) {
        $achKey = $bSpec[3];
        $keysForAch = achievement_reward_item_keys($achKey);
        $legacyItem = (string)(achievement_reward_items()[$achKey] ?? '');
        if (!in_array($bKey, $keysForAch, true)
            || ($legacyItem !== '' && !in_array($legacyItem, $keysForAch, true))) {
            $bannerRewardsOk = false;
        }
        if (!in_array($bKey, array_column(achievement_reward_catalog_items($achKey), 'key'), true)) {
            $bannerRewardsOk = false;
        }
    }
    st_check('Boss-Erfolge vergeben ihr bisheriges Item und das Banner, auch in der Erfolgsliste', $bannerRewardsOk);
    $bannerPreviewOk = true;
    foreach ($bannerSpecs as $bKey => $bSpec) {
        $bPreview = store_cosmetic_preview(store_item($bKey));
        if (!str_contains($bPreview, 'class="banner-preview ' . $bSpec[2] . '"')
            || !str_contains($bPreview, 'banner-preview-art')) {
            $bannerPreviewOk = false;
        }
    }
    st_check('Banner liefern eine breite Vorschau mit eigenem Motiv', $bannerPreviewOk);

    $bannerBuyer = st_user('banners', 10000, 30);
    $createdIds[] = $bannerBuyer['id'];
    $r = store_buy_entitlement(st_fetch($bannerBuyer['id']), 'banner_boss');
    st_check('Boss-Banner lassen sich nicht kaufen',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Boss-Sieg')
        && st_spent($bannerBuyer['id']) === 0 && !user_owns($bannerBuyer['id'], 'banner_boss'));
    $bannerOverrideOk = false;
    try {
        dbq(
            'INSERT INTO store_catalog_overrides (item_key, price, min_level, is_active, updated_by, updated_at)
             VALUES (?, 1, 1, 1, NULL, NOW())
             ON DUPLICATE KEY UPDATE price = 1, min_level = 1, is_active = 1, updated_at = NOW()',
            ['banner_boss']
        );
        store_clear_cache();
        $bannerOverridden = store_item('banner_boss');
        $rOverride = store_buy_entitlement(st_fetch($bannerBuyer['id']), 'banner_boss');
        $bannerOverrideOk = is_array($bannerOverridden)
            && empty($bannerOverridden['is_active'])
            && (int)($bannerOverridden['price'] ?? 0) === 2500
            && empty($rOverride['ok'])
            && st_spent($bannerBuyer['id']) === 0
            && !user_owns($bannerBuyer['id'], 'banner_boss');
    } finally {
        dbq('DELETE FROM store_catalog_overrides WHERE item_key = ?', ['banner_boss']);
        store_clear_cache();
    }
    st_check('Admin-Override macht ein Boss-Banner weder aktiv noch kaufbar', $bannerOverrideOk);

    // Freischaltung über den Boss-Erfolg: altes Item und Banner gemeinsam.
    $bannerUnlock = st_user('bannerunlock', 0, 30);
    $createdIds[] = $bannerUnlock['id'];
    dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$bannerUnlock['id']]);
    dbq('DELETE FROM user_achievements WHERE user_id = ?', [$bannerUnlock['id']]);
    unlock_achievement(db(), $bannerUnlock['id'], 'boss_snake', 'Profil-Banner-Test');
    store_clear_cache();
    st_check('Boss-Erfolg schaltet altes Item und Banner gemeinsam frei',
        user_owns($bannerUnlock['id'], 'effect_snake_boss')
        && user_owns($bannerUnlock['id'], 'banner_snake_boss'));
    $r = store_equip_cosmetic(st_fetch($bannerUnlock['id']), 'banner_snake_boss');
    st_check('Freigeschaltetes Banner lässt sich ausrüsten',
        !empty($r['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_banner"', [$bannerUnlock['id']]) === 'banner_snake_boss');

    // Profil zeigt den Streifen direkt über der Karte, getrennt vom Theme.
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "theme_cosmos", "cosmetic", 0, NOW())',
        [$bannerUnlock['id']]
    );
    store_clear_cache();
    $r = store_equip_cosmetic(st_fetch($bannerUnlock['id']), 'theme_cosmos');
    $bannerClient = new StoreClient($baseUrl);
    $bannerLogin = $bannerClient->login($bannerUnlock['username'], $bannerUnlock['password']);
    $bannerPage = $bannerLogin ? $bannerClient->request('GET', '/profile.php?u=' . urlencode($bannerUnlock['username']))['body'] : '';
    $bannerPos = $bannerPage !== '' ? strpos($bannerPage, 'class="profile-banner banner-snake-boss"') : false;
    $cardPos = $bannerPage !== '' ? strpos($bannerPage, 'class="card profile-card') : false;
    st_check('Profil zeigt das Banner über der Karte, getrennt vom Theme',
        $bannerLogin && !empty($r['ok'])
        && $bannerPos !== false && $cardPos !== false && $bannerPos < $cardPos
        && str_contains($bannerPage, 'role="img" aria-label="Profil-Banner: Schlangenthron"')
        && str_contains($bannerPage, 'class="pb-art"')
        && str_contains($bannerPage, 'has-banner')
        && str_contains($bannerPage, 'has-theme theme-cosmos'),
        $bannerPos === false ? 'Banner fehlt' : ($cardPos === false ? 'Karte fehlt' : 'Reihenfolge'));
    $r = store_unequip_cosmetic(st_fetch($bannerUnlock['id']), 'profile_banner');
    $bannerPageRemoved = $bannerLogin ? $bannerClient->request('GET', '/profile.php?u=' . urlencode($bannerUnlock['username']))['body'] : '';
    st_check('Banner entfernen lässt das Theme unverändert',
        !empty($r['ok'])
        && $bannerPageRemoved !== ''
        && !str_contains($bannerPageRemoved, 'class="profile-banner banner-')
        && !str_contains($bannerPageRemoved, 'aria-label="Profil-Banner:')
        && !str_contains($bannerPageRemoved, 'has-banner')
        && str_contains($bannerPageRemoved, 'has-theme theme-cosmos'),
        'Banner noch auf der Seite');

    // Rosen-Set (Blume): ab Level 30, nur komplett, mit Blüten-Dekor.
    $rosesSet = store_set_item('set_roses');
    st_check('Rosen-Set bündelt vier exklusive Blumen-Teile',
        $rosesSet !== null
        && !empty($rosesSet['exclusive'])
        && array_column($rosesSet['items'], 'key') === ['avatar_roses', 'frame_roses', 'theme_roses', 'effect_roses']);
    st_check('Rosen-Set startet ab Level 30 und kostet 5.500 Punkte',
        $rosesSet !== null
        && (int)$rosesSet['price'] === 5500 && (int)$rosesSet['value'] === 6200
        && (int)$rosesSet['savings'] === 700 && (int)$rosesSet['min_level'] === 30);
    $rosesOnly = true;
    foreach (['avatar_roses', 'frame_roses', 'theme_roses', 'effect_roses'] as $rosesKey) {
        $rosesItem = store_static_item($rosesKey);
        if ($rosesItem === null || empty($rosesItem['set_only']) || (int)$rosesItem['min_level'] !== 30) {
            $rosesOnly = false;
        }
    }
    st_check('Rosen-Teile gibt es nur im Set ab Level 30', $rosesOnly);
    $styleCss = (string)file_get_contents(APP_ROOT . '/assets/css/style.css');
    st_check('Rosen-Set bringt Blüten-Dekor an Rahmen, Profil und Karte',
        str_contains($styleCss, '.avatar.frame-roses::before')
        && str_contains($styleCss, 'content: "🌹"')
        && str_contains($styleCss, '.profile-view.theme-roses .profile-card::before')
        && str_contains($styleCss, '.name-effect-roses')
        && str_contains($styleCss, '.shop-set-roses .shop-set-visual'));

    $roseSingleBuyer = st_user('rosesingle', 10000, 30);
    $createdIds[] = $roseSingleBuyer['id'];
    $r = store_buy_entitlement(st_fetch($roseSingleBuyer['id']), 'avatar_rose');
    st_check('Rosé-Teil lässt sich nicht einzeln kaufen',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur im Set')
        && st_spent($roseSingleBuyer['id']) === 0
        && !user_owns($roseSingleBuyer['id'], 'avatar_rose'));

    $rosePostClient = new StoreClient($baseUrl);
    st_check('Login für den Rosé-POST',
        $rosePostClient->login($roseSingleBuyer['username'], $roseSingleBuyer['password']), $rosePostClient->error());
    $rosePost = $rosePostClient->postForm('/shop.php', ['action' => 'buy', 'item' => 'avatar_rose']);
    st_check('Shop-POST für ein Set-Teil abgelehnt',
        str_contains($rosePost['body'], 'nur im Set')
        && !user_owns($roseSingleBuyer['id'], 'avatar_rose')
        && st_spent($roseSingleBuyer['id']) === 0);

    $roseBuyer = st_user('rose', 10000, 30);
    $createdIds[] = $roseBuyer['id'];
    $r = store_buy_set(st_fetch($roseBuyer['id']), 'set_rose');
    st_check('Rosé-Set wird komplett gekauft',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 3550
        && st_spent($roseBuyer['id']) === 3550 && st_balance($roseBuyer['id']) === 6450);
    st_check('Rosé-Set meldet keinen erfundenen Rabatt',
        !str_contains((string)($r['message'] ?? ''), 'gespart')
        && str_contains((string)($r['message'] ?? ''), 'freigeschaltet'));
    st_check('Rosé-Set schaltet alle vier Teile frei und rüstet sie aus',
        count(store_owned($roseBuyer['id'], 'cosmetic')) === 4
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$roseBuyer['id']]) === 'c8'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_frame"', [$roseBuyer['id']]) === 'frame_rose'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_theme"', [$roseBuyer['id']]) === 'theme_rose'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "name_effect"', [$roseBuyer['id']]) === 'effect_rose');

    $earnedKeys = ['title_boss', 'title_sudoku_boss', 'frame_flappy_boss', 'frame_stack_boss', 'effect_snake_boss'];
    $earnedOk = true;
    foreach ($earnedKeys as $earnedKey) {
        $earnedItem = store_static_item($earnedKey);
        if ($earnedItem === null || empty($earnedItem['earned_only']) || !empty($earnedItem['is_active'])) $earnedOk = false;
    }
    st_check('Boss-Kosmetik ist verdient und grundsätzlich nicht aktiv', $earnedOk);
    $r = store_buy_entitlement(st_fetch($setBuyer['id']), 'frame_flappy_boss');
    st_check('Boss-Kosmetik lässt sich nicht kaufen',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Boss-Sieg'));
    st_check('Spiel-Cosmetic-Erkennung filtert den Profil-Katalog',
        store_is_game_cosmetic(['kind' => 'cosmetic', 'game_key' => 'snake'])
        && !store_is_game_cosmetic(['kind' => 'cosmetic', 'game_key' => ''])
        && count(store_global_catalog()) < count($static));

    // -------------------------------------------------------------- 1c. Spiel-Looks
    $gameCosmetics = game_cosmetic_items();
    $gameKeysWithLooks = array_values(array_unique(array_column($gameCosmetics, 'game_key')));
    st_check('Alle 18 aktiven Spiele haben Looks',
        count(game_cosmetic_games()) === 18
        && count($gameKeysWithLooks) === 18
        && !array_diff(array_keys(game_cosmetic_games()), $gameKeysWithLooks));
    st_check('Flattervogel hat genau Vogel, Röhren und Himmel',
        array_keys(game_cosmetic_games()['flappy']['slots']) === ['bird', 'pipes', 'sky']
        && count(array_filter(game_cosmetic_items_for_game('flappy'), fn($i) => ($i['slot'] ?? '') === 'bird')) >= 1
        && count(array_filter(game_cosmetic_items_for_game('flappy'), fn($i) => ($i['slot'] ?? '') === 'pipes')) >= 1
        && count(array_filter(game_cosmetic_items_for_game('flappy'), fn($i) => ($i['slot'] ?? '') === 'sky')) >= 1);
    $lookPricesOk = true;
    $lookSlotsOk = true;
    $lookSetOk = true;
    foreach (game_cosmetic_games() as $gameKey => $gameInfo) {
        // Mehrere kaufbare Looks und mehrere Sets pro Spiel sind erlaubt,
        // solange jeder Look einzeln bleibt und jedes Set 15–20 % spart.
        $buyable = array_filter(game_cosmetic_items_for_game($gameKey), fn($i) => empty($i['earned_only']));
        if (count($buyable) < 2 || count($buyable) > 12) $lookSlotsOk = false;
        $buyableSlots = array_values(array_unique(array_column($buyable, 'slot')));
        // Seit den Look-Effekten dürfen 2–3 Farb-Slots und optional ein Effekt-Slot vorkommen.
        $colorSlots = array_values(array_diff($buyableSlots, ['effect']));
        if (count($colorSlots) < 2 || count($colorSlots) > 3 || count($buyableSlots) > 4) $lookSlotsOk = false;
        foreach ($buyable as $item) {
            if ((int)$item['price'] < 150 || (int)$item['price'] > 800) $lookPricesOk = false;
            if ((int)$item['min_level'] < 3 || (int)$item['min_level'] > 30) $lookPricesOk = false;
            if ((string)($item['slot'] ?? '') === 'effect' && game_cosmetic_effect_id($item) === '') $lookSlotsOk = false;
        }
        $sets = game_cosmetic_sets_for_game($gameKey);
        if (count($sets) < 1 || count($sets) > 4) {
            $lookSetOk = false;
            continue;
        }
        $setItemsSeen = [];
        foreach ($sets as $set) {
            if ((string)($set['game_key'] ?? '') !== $gameKey) $lookSetOk = false;
            if ((int)$set['value'] > 0
                && ((int)$set['savings'] / (int)$set['value'] < .15 || (int)$set['savings'] / (int)$set['value'] > .20)) {
                $lookSetOk = false;
            }
            foreach ($set['items'] as $setItem) {
                if (!empty($setItem['earned_only']) || (string)($setItem['game_key'] ?? '') !== $gameKey) $lookSetOk = false;
                // Ein Teil darf nicht in zwei Sets desselben Spiels stecken.
                $setItemKey = (string)$setItem['key'];
                if (isset($setItemsSeen[$setItemKey])) $lookSetOk = false;
                $setItemsSeen[$setItemKey] = true;
            }
        }
    }
    st_check('Jedes Spiel hat 2–12 kaufbare Looks, Preise 150–800, Level 3–30',
        $lookSlotsOk && $lookPricesOk);
    st_check('Jedes Spiel hat 1–4 Sets mit 15–20 % Rabatt und ohne verdiente Teile',
        $lookSetOk);
    $slotCoverageOk = true;
    $slotEarnedOk = true;
    $setCountOk = true;
    foreach (game_cosmetic_games() as $gameKey => $gameInfo) {
        $gameItems = game_cosmetic_items_for_game($gameKey);
        foreach (array_keys($gameInfo['slots']) as $slotKey) {
            $slotItems = array_filter($gameItems, static fn(array $item): bool => (string)($item['slot'] ?? '') === $slotKey);
            $slotBuyable = array_filter($slotItems, static fn(array $item): bool => empty($item['earned_only']));
            $slotEarned = array_filter($slotItems, static fn(array $item): bool => !empty($item['earned_only']));
            if (count($slotBuyable) < 2) $slotCoverageOk = false;
            if (count($slotEarned) < 1) $slotEarnedOk = false;
        }
        if (count(game_cosmetic_sets_for_game($gameKey)) < 2) $setCountOk = false;
    }
    st_check('Jeder Slot hat mindestens zwei kaufbare Looks', $slotCoverageOk);
    st_check('Jeder Slot hat mindestens einen verdienten Look', $slotEarnedOk);
    st_check('Jedes Spiel hat mindestens zwei Sets', $setCountOk);
    $gapSetPrices = [
        'set_g2048_ocean' => 460,
        'set_blockblast_ember' => 460,
        'set_blockfill_ocean' => 460,
        'set_maze_forest' => 460,
        'set_meowdoku_sakura' => 540,
        'set_connect_tracks_forest' => 460,
        'set_chess_midnight' => 590,
        'set_connect_four_ember' => 460,
        'set_reversi_wine' => 540,
        'set_memory_garden' => 460,
        'set_tic_tac_toe_dusk' => 460,
        'set_wordle_forest' => 460,
    ];
    $gapSetsOk = true;
    foreach ($gapSetPrices as $setKey => $price) {
        $gapSet = store_set_item($setKey);
        if ($gapSet === null || (int)($gapSet['price'] ?? 0) !== $price) $gapSetsOk = false;
    }
    st_check('Zwölf neue Sets ergänzen die Spiele mit nur einem Set', $gapSetsOk);
    $gapRewards = [
        't2048_1024' => 'g2048_board_1024',
        'blast_win' => 'blockblast_board_veteran',
        'blockfill_5' => 'blockfill_board_tinkerer',
        'maze_5' => 'maze_walls_gold',
        'meowdoku_25' => 'meowdoku_crowns_royal',
        'connect_tracks_25' => 'connect_tracks_board_switchyard',
        'connect_four_win' => 'connect_four_board_victory',
        'reversi_10' => 'reversi_board_master',
        'memory_10' => 'memory_table_velvet',
        'ttt_wins_10' => 'tic_tac_toe_board_ten',
        'wordle_10' => 'wordle_keyboard_smith',
        'minesweeper_flags' => 'minesweeper_flags_gold',
    ];
    $gapRewardsOk = true;
    foreach ($gapRewards as $achKey => $itemKey) {
        $rewardItem = store_item($itemKey);
        if (!in_array($itemKey, game_cosmetic_reward_keys($achKey), true)
            || $rewardItem === null
            || empty($rewardItem['earned_only'])
            || (string)($rewardItem['unlock_achievement'] ?? '') !== $achKey
            || db_row('SELECT id FROM achievements WHERE ach_key = ?', [$achKey]) === null) {
            $gapRewardsOk = false;
        }
    }
    st_check('Neue verdiente Slot-Looks hängen an bestehenden Erfolgen', $gapRewardsOk);
    $styleSignatures = [];
    $duplicateStyles = [];
    foreach ($gameCosmetics as $itemKey => $catalogItem) {
        $signature = json_encode([
            (string)($catalogItem['game_key'] ?? ''),
            (string)($catalogItem['slot'] ?? ''),
            $catalogItem['css'] ?? null,
            $catalogItem['palette'] ?? null,
        ]);
        if (isset($styleSignatures[$signature])) {
            $duplicateStyles[] = $styleSignatures[$signature] . '/' . $itemKey;
        }
        $styleSignatures[$signature] = (string)$itemKey;
    }
    st_check('Keine zwei Looks desselben Slots haben dieselben Farben',
        $duplicateStyles === [], implode(', ', $duplicateStyles));

    // Feste Zuordnung aller Meister-Erfolge. Der Test nennt die Erwartung
    // ausdrücklich, damit ein falscher Katalogschlüssel auffällt.
    $meisterRewards = [
        'sudoku_hard'      => 'sudoku_numbers_master',
        'maze_perfect'     => 'maze_path_stars',
        'chess_castle'     => 'chess_board_castle',
        'connect_four_10'  => 'connect_four_tokens_master',
        'boss100_flappy'   => 'flappy_sky_boss',
        'boss100_stack'    => 'stack_blocks_master',
        'boss100_snake'    => 'snake_board_master',
    ];
    $meisterRewardOk = true;
    foreach ($meisterRewards as $achKey => $itemKey) {
        $rewardItem = store_item($itemKey);
        if (!in_array($itemKey, achievement_reward_item_keys($achKey), true)
            || $rewardItem === null
            || empty($rewardItem['earned_only'])) {
            $meisterRewardOk = false;
        }
    }
    st_check('Jeder Meister-Erfolg vergibt seinen festen Look', $meisterRewardOk);
    $meisterNoReward = [];
    foreach (dbq('SELECT ach_key FROM achievements WHERE name LIKE "%Meister%"')->fetchAll(PDO::FETCH_COLUMN) as $meisterKey) {
        if (achievement_reward_item_keys((string)$meisterKey) === []) $meisterNoReward[] = (string)$meisterKey;
    }
    st_check('Kein Meister-Erfolg geht leer aus', $meisterNoReward === [], implode(', ', $meisterNoReward));
    $stackLooks = array_values(array_filter($gameCosmetics, static fn(array $item): bool => ($item['game_key'] ?? '') === 'stack'));
    $stackBuyable = array_filter($stackLooks, static fn(array $item): bool => empty($item['earned_only']));
    $stackEarned = array_filter($stackLooks, static fn(array $item): bool => !empty($item['earned_only']));
    $stackSets = game_cosmetic_sets_for_game('stack');
    st_check('Stack Tower hat 18 Looks: 10 kaufbar, 8 verdient',
        count($stackLooks) === 18 && count($stackBuyable) === 10 && count($stackEarned) === 8,
        count($stackLooks) . '/' . count($stackBuyable) . '/' . count($stackEarned));
    st_check('Stack Tower hat vier Sets mit Wald und Eis',
        count($stackSets) === 4
        && isset($stackSets['set_stack_forest'], $stackSets['set_stack_ice'])
        && (int)$stackSets['set_stack_forest']['price'] === 590
        && (int)$stackSets['set_stack_forest']['savings'] === 110
        && (int)$stackSets['set_stack_ice']['price'] === 670
        && (int)$stackSets['set_stack_ice']['savings'] === 130,
        json_encode(array_map(static fn(array $set): array => [$set['price'] ?? null, $set['savings'] ?? null], $stackSets)));
    $newStackRewards = [
        'stack_50' => 'stack_blocks_aurora',
        'stack_100' => 'stack_sky_storm',
        'stack_streak15' => 'stack_blocks_phoenix',
        'stack_expert_1000' => 'stack_sky_expert',
    ];
    $newStackRewardOk = true;
    foreach ($newStackRewards as $achKey => $itemKey) {
        if (!in_array($itemKey, game_cosmetic_reward_keys($achKey), true)
            || empty(store_item($itemKey)['earned_only'])) {
            $newStackRewardOk = false;
        }
    }
    st_check('Neue Stack-Erfolge vergeben ihre vier Looks', $newStackRewardOk);
    st_check('Sets mischen keine Spiele',
        store_set_item('set_flappy_night') !== null
        && array_column(store_set_item('set_flappy_night')['items'], 'game_key') === ['flappy', 'flappy', 'flappy']);
    $packageSpecs = [
        'set_winter' => [
            'name' => 'Winter-Paket',
            'games' => ['snake', 'stack', 'sudoku', 'chess', 'reversi'],
            'items' => ['snake_skin_ice', 'stack_blocks_ice', 'sudoku_numbers_ice', 'chess_pieces_ice', 'reversi_board_ice'],
            'value' => 1550, 'price' => 1250, 'savings' => 300, 'min_level' => 14,
        ],
        'set_night' => [
            'name' => 'Nacht-Paket',
            'games' => ['sudoku', 'minesweeper', 'chess', 'wordle', 'memory'],
            'items' => ['sudoku_grid_midnight', 'minesweeper_board_night', 'chess_board_midnight', 'wordle_tiles_night', 'memory_table_night'],
            'value' => 1200, 'price' => 950, 'savings' => 250, 'min_level' => 9,
        ],
        'set_paper' => [
            'name' => 'Papier-Paket',
            'games' => ['sudoku', 'minesweeper', 'blockfill', 'tic-tac-toe', 'wordle'],
            'items' => ['sudoku_grid_parchment', 'minesweeper_board_paper', 'blockfill_blocks_paper', 'tic_tac_toe_marks_chalk', 'wordle_keyboard_cream'],
            'value' => 1100, 'price' => 850, 'savings' => 250, 'min_level' => 6,
        ],
        'set_neon' => [
            'name' => 'Neon-Paket',
            'games' => ['flappy', 'snake', 'stack', 'minesweeper', 'maze'],
            'items' => ['flappy_bird_neon', 'snake_skin_neon', 'stack_blocks_neon', 'minesweeper_tiles_neon', 'maze_walls_neon'],
            'value' => 1350, 'price' => 1100, 'savings' => 250, 'min_level' => 8,
        ],
        'set_glut' => [
            'name' => 'Glut-Paket',
            'games' => ['stack', 'blockblast', 'connect-four', 'reversi', 'tic-tac-toe'],
            'items' => ['stack_blocks_sunset', 'blockblast_blocks_ember', 'connect_four_tokens_ember', 'reversi_discs_ember', 'tic_tac_toe_marks_ember'],
            'value' => 1350, 'price' => 1100, 'savings' => 250, 'min_level' => 8,
        ],
    ];
    $winterGames = $packageSpecs['set_winter']['games'];
    $nightGames = $packageSpecs['set_night']['games'];
    $paperGames = $packageSpecs['set_paper']['games'];
    foreach ($packageSpecs as $packageKey => $packageSpec) {
        $package = store_set_item($packageKey);
        st_check($packageSpec['name'] . ' bündelt fünf Looks aus fünf Spielen mit Rabatt',
            $package !== null
            && !empty($package['is_package'])
            && (string)($package['game_key'] ?? '') === ''
            && (string)$package['name'] === $packageSpec['name']
            && array_column($package['items'], 'key') === $packageSpec['items']
            && array_column($package['items'], 'game_key') === $packageSpec['games']
            && ($package['game_keys'] ?? []) === $packageSpec['games']
            && (int)$package['value'] === $packageSpec['value']
            && (int)$package['price'] === $packageSpec['price']
            && (int)$package['savings'] === $packageSpec['savings']
            && (int)$package['min_level'] === $packageSpec['min_level']
            && !empty($package['is_active']),
            $package === null ? 'fehlt' : json_encode([
                'value' => $package['value'] ?? null, 'price' => $package['price'] ?? null,
                'savings' => $package['savings'] ?? null, 'min_level' => $package['min_level'] ?? null,
            ]));
        $packageAsGameSet = false;
        foreach (array_keys(game_cosmetic_games()) as $gameKey) {
            if (isset(game_cosmetic_sets_for_game((string)$gameKey)[$packageKey])) $packageAsGameSet = true;
        }
        st_check($packageSpec['name'] . ' erscheint nicht als Spiel-Set oder Profil-Set',
            !$packageAsGameSet
            && !isset(store_active_game_sets()[$packageKey])
            && !isset(store_active_sets()[$packageKey])
            && isset(store_active_game_packages()[$packageKey]));
    }
    $mixedSetProblems = [];
    foreach (game_cosmetic_sets() as $setKey => $setDef) {
        $isPackageDef = isset($setDef['games']);
        $setGame = (string)($setDef['game_key'] ?? '');
        $gamesInSet = [];
        foreach ((array)($setDef['items'] ?? []) as $partKey) {
            $partGame = (string)($gameCosmetics[$partKey]['game_key'] ?? '');
            if (!$isPackageDef && $partGame !== $setGame) $mixedSetProblems[] = $setKey;
            if ($partGame !== '') $gamesInSet[$partGame] = true;
        }
        $foundGames = array_keys($gamesInSet);
        $listedGames = array_values(array_unique((array)$setDef['games']));
        sort($foundGames);
        sort($listedGames);
        if ($isPackageDef && $foundGames !== $listedGames) {
            $mixedSetProblems[] = $setKey;
        }
    }
    st_check('Nur Pakete mischen Spiele und führen genau ihre gelisteten Spiele',
        $mixedSetProblems === [], implode(', ', $mixedSetProblems));
    // Allgemeine Paketregeln für jedes Paket im Katalog: So prüfen neue Pakete
    // automatisch mit, ohne nur auf die festen Spezifikationen zu bauen.
    $packageCatalogKeys = [];
    foreach (game_cosmetic_sets() as $setKey => $setDef) {
        if (isset($setDef['games'])) $packageCatalogKeys[] = (string)$setKey;
    }
    $activePackageKeys = array_keys(store_active_game_packages());
    sort($packageCatalogKeys);
    sort($activePackageKeys);
    $genericPackageProblems = [];
    if ($packageCatalogKeys !== $activePackageKeys) {
        $genericPackageProblems[] = 'aktiv: ' . implode(',', $activePackageKeys);
    }
    foreach (store_active_game_packages() as $pkgKey => $pkgSet) {
        $games = (array)($pkgSet['game_keys'] ?? []);
        $items = (array)($pkgSet['items'] ?? []);
        $usedGames = [];
        $itemLevel = 1;
        $itemValue = 0;
        if (count($games) < 2 || count(array_unique($games)) !== count($games)) {
            $genericPackageProblems[] = $pkgKey . ': Spiele';
        }
        foreach ($items as $pkgItem) {
            $itemKey = (string)($pkgItem['key'] ?? '');
            $itemGame = (string)($pkgItem['game_key'] ?? '');
            if (($pkgItem['kind'] ?? '') !== 'cosmetic' || !empty($pkgItem['earned_only']) || !store_is_game_cosmetic($pkgItem)) {
                $genericPackageProblems[] = $pkgKey . ': Teil ' . $itemKey;
            }
            if (!in_array($itemGame, $games, true)) $genericPackageProblems[] = $pkgKey . ': fremdes Spiel ' . $itemGame;
            $usedGames[$itemGame] = true;
            $itemLevel = max($itemLevel, (int)($pkgItem['min_level'] ?? 1));
            $itemValue += (int)($pkgItem['price'] ?? 0);
        }
        $usedGameKeys = array_keys($usedGames);
        $sortedGames = $games;
        sort($usedGameKeys);
        sort($sortedGames);
        if ($usedGameKeys !== $sortedGames) $genericPackageProblems[] = $pkgKey . ': Spiele nicht gedeckt';
        if ($itemValue !== (int)$pkgSet['value'] || (int)$pkgSet['value'] - (int)$pkgSet['price'] !== (int)$pkgSet['savings']) {
            $genericPackageProblems[] = $pkgKey . ': Preis';
        }
        if ((int)$pkgSet['savings'] <= 0 || (int)$pkgSet['value'] <= 0
            || (int)$pkgSet['savings'] / (int)$pkgSet['value'] < .15
            || (int)$pkgSet['savings'] / (int)$pkgSet['value'] > .25) {
            $genericPackageProblems[] = $pkgKey . ': Rabatt';
        }
        if ((int)$pkgSet['min_level'] !== $itemLevel) $genericPackageProblems[] = $pkgKey . ': Level';
        if ((string)($pkgSet['icon'] ?? '') === '' || (string)($pkgSet['description'] ?? '') === '') {
            $genericPackageProblems[] = $pkgKey . ': Text';
        }
    }
    st_check('Jedes Paket erfüllt die allgemeinen Paketregeln', $genericPackageProblems === [], implode('; ', $genericPackageProblems));
    $gameMigrationPos = array_search('migrate-store_999999-game-cosmetics.sql', $migrationFiles, true);
    $bossMigrationPos = array_search('migrate-store_99999-boss-cosmetics.sql', $migrationFiles, true);
    $meisterMigrationPos = array_search('migrate-store_9999999-meister-cosmetics.sql', $migrationFiles, true);
    st_check('Spiel-Looks-Migration läuft nach der Boss-Kosmetik-Migration',
        $gameMigrationPos !== false && $bossMigrationPos !== false && $bossMigrationPos < $gameMigrationPos);
    st_check('Meister-Kosmetik-Migration läuft zuletzt',
        $meisterMigrationPos !== false && $gameMigrationPos !== false && $gameMigrationPos < $meisterMigrationPos);
    $bannerMigrationPos = array_search('migrate-store_108-profile-banners.sql', $migrationFiles, true);
    $lookGapsMigrationPos = array_search($lookGapsMigration, $migrationFiles, true);
    st_check('Look-Lücken-Migration läuft nach der Banner-Migration',
        $bannerMigrationPos !== false && $lookGapsMigrationPos !== false && $bannerMigrationPos < $lookGapsMigrationPos);
    $slotLength = (int)db_val(
        "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_cosmetic_equipment' AND COLUMN_NAME = 'slot'"
    );
    st_check('Ausrüstungs-Slot ist 48 Zeichen breit', $slotLength === 48);

    // Nachzahlung: Ein alter Erfolg ohne Look-Besitz wird von der Migration
    // nachgetragen – wiederholbar und ohne automatisches Ausrüsten.
    $oldAchiever = st_user('oldlook', 0, 30);
    $createdIds[] = $oldAchiever['id'];
    dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$oldAchiever['id']]);
    dbq('DELETE FROM user_achievements WHERE user_id = ?', [$oldAchiever['id']]);
    dbq(
        'INSERT INTO user_achievements (user_id, achievement_id)
         SELECT ?, id FROM achievements WHERE ach_key = "boss_flappy"',
        [$oldAchiever['id']]
    );
    $runMigrationFile('migrate-store_999999-game-cosmetics.sql');
    $runMigrationFile('migrate-store_999999-game-cosmetics.sql');
    st_check('Migration trägt verdiente Looks für alte Erfolge nach',
        (string)db_val('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = "flappy_pipes_gold"', [$oldAchiever['id']]) === 'flappy_pipes_gold');
    st_check('Nachgetragene Looks werden nicht automatisch ausgerüstet',
        (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.pipes"', [$oldAchiever['id']]) === '');

    // Alle verdienten Looks müssen für alte Erfolge nachgetragen werden,
    // nicht nur die Flattervogel-Beispiele. Dafür laufen alle Backfill-Migrationen.
    $allEarnedByAchievement = [];
    foreach ($gameCosmetics as $earnedKey => $earnedItem) {
        if (empty($earnedItem['earned_only'])) continue;
        $achKey = (string)($earnedItem['unlock_achievement'] ?? '');
        if ($achKey === '') continue;
        $allEarnedByAchievement[$achKey][] = (string)$earnedKey;
    }
    $oldAll = st_user('oldalllooks', 0, 30);
    $createdIds[] = $oldAll['id'];
    dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$oldAll['id']]);
    dbq('DELETE FROM user_achievements WHERE user_id = ?', [$oldAll['id']]);
    foreach (array_keys($allEarnedByAchievement) as $achKey) {
        dbq(
            'INSERT INTO user_achievements (user_id, achievement_id)
             SELECT ?, id FROM achievements WHERE ach_key = ?',
            [$oldAll['id'], $achKey]
        );
    }
    $runMigrationFile('migrate-store_999999-game-cosmetics.sql');
    $runMigrationFile('migrate-store_9999999-meister-cosmetics.sql');
    $runMigrationFile('migrate-store_100-minesweeper.sql');
    $runMigrationFile('migrate-store_101-pong.sql');
    $runMigrationFile($stackRewardsMigration);
    $runMigrationFile($lookGapsMigration);
    $runMigrationFile($lookGapsMigration);
    $runMigrationFile($effectLookMigration);
    $runMigrationFile($effectLookMigration);
    $missingBackfill = [];
    foreach ($allEarnedByAchievement as $achKey => $earnedKeys) {
        foreach ($earnedKeys as $earnedKey) {
            if ((string)db_val('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = ?', [$oldAll['id'], $earnedKey]) !== $earnedKey) {
                $missingBackfill[] = $earnedKey;
            }
        }
    }
    st_check('Migration trägt alle verdienten Looks nach', $missingBackfill === [], implode(', ', $missingBackfill));
    st_check('Look-Lücken-Migration trägt die neuen Slot-Looks nach',
        (string)db_val('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = "g2048_board_1024"', [$oldAll['id']]) === 'g2048_board_1024'
        && (string)db_val('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = "minesweeper_flags_gold"', [$oldAll['id']]) === 'minesweeper_flags_gold');
    st_check('Effekt-Migration trägt die sechs verdienten Effekte nach',
        (string)db_val('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = "pong_effect_aurora"', [$oldAll['id']]) === 'pong_effect_aurora'
        && (string)db_val('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = "blockfill_effect_gold"', [$oldAll['id']]) === 'blockfill_effect_gold'
        && (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key IN ("pong_effect_aurora","snake_effect_stars","g2048_effect_gold","stack_effect_perfect","blockblast_effect_gold","blockfill_effect_gold")', [$oldAll['id']]) === 6);

    // Banner-Nachzahlung: alte Boss-Erfolge bekommen ihre sieben Banner,
    // wiederholbar und ohne automatisches Ausrüsten.
    $oldBanner = st_user('oldbanners', 0, 30);
    $createdIds[] = $oldBanner['id'];
    dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$oldBanner['id']]);
    dbq('DELETE FROM user_achievements WHERE user_id = ?', [$oldBanner['id']]);
    foreach ($bannerSpecs as $bSpec) {
        dbq(
            'INSERT INTO user_achievements (user_id, achievement_id)
             SELECT ?, id FROM achievements WHERE ach_key = ?',
            [$oldBanner['id'], $bSpec[3]]
        );
    }
    $runMigrationFile('migrate-store_108-profile-banners.sql');
    $runMigrationFile('migrate-store_108-profile-banners.sql');
    $missingBackfillBanners = [];
    foreach (array_keys($bannerSpecs) as $bKey) {
        if ((string)db_val('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = ?', [$oldBanner['id'], $bKey]) !== $bKey) {
            $missingBackfillBanners[] = $bKey;
        }
    }
    st_check('Banner-Migration trägt alle sieben Banner für alte Boss-Erfolge nach',
        $missingBackfillBanners === [], implode(', ', $missingBackfillBanners));
    st_check('Nachgetragene Banner werden nicht automatisch ausgerüstet',
        (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "profile_banner"', [$oldBanner['id']]) === '');

    $lookUser = st_user('looks', 10000, 30);
    $createdIds[] = $lookUser['id'];
    $lookClient = new StoreClient($baseUrl);
    st_check('Login Look-Testkonto', $lookClient->login($lookUser['username'], $lookUser['password']), $lookClient->error());
    $r = store_buy_entitlement(st_fetch($lookUser['id']), 'flappy_bird_neon');
    st_check('Look ohne Spiel-Freischaltung abgelehnt', empty($r['ok'])
        && str_contains((string)($r['error'] ?? ''), 'Schalte zuerst das Spiel frei'));
    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
        [$lookUser['id'], 'game:' . $flappy['id']]
    );
    $r = store_buy_entitlement(st_fetch($lookUser['id']), 'flappy_bird_neon');
    st_check('Einzelner Spiel-Look wird gekauft und im Spiel-Slot ausgerüstet',
        !empty($r['ok']) && st_spent($lookUser['id']) === 250
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.bird"', [$lookUser['id']]) === 'flappy_bird_neon');
    $r = store_unequip_cosmetic(st_fetch($lookUser['id']), 'flappy.bird');
    st_check('Spiel-Look lässt sich wieder ablegen', !empty($r['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.bird"', [$lookUser['id']]) === '');
    $r = store_equip_cosmetic(st_fetch($lookUser['id']), 'flappy_bird_neon');
    st_check('Gekaufter Spiel-Look lässt sich erneut ausrüsten', !empty($r['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.bird"', [$lookUser['id']]) === 'flappy_bird_neon');
    $r = store_unequip_cosmetic(st_fetch($lookUser['id']), 'flappy.unknown');
    st_check('Unbekannter Spiel-Slot wird abgelehnt', empty($r['ok']));

    $stackLookUser = st_user('stacklook', 10000, 30);
    $createdIds[] = $stackLookUser['id'];
    $r = store_buy_set(st_fetch($stackLookUser['id']), 'set_stack_forest');
    st_check('Wald-Set für Stack Tower wird gekauft und ausgerüstet',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 590
        && st_spent($stackLookUser['id']) === 590
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "stack.blocks"', [$stackLookUser['id']]) === 'stack_blocks_forest'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "stack.sky"', [$stackLookUser['id']]) === 'stack_sky_forest',
        json_encode($r));

    // Spiele-übergreifendes Paket: Ein gesperrtes Spiel blockiert Kauf und
    // Anlegen; mit allen fünf Spielen wird das Paket in allen Spielen angelegt.
    $winterGameRows = [];
    foreach ($winterGames as $winterGameKey) {
        $winterGameRow = db_row('SELECT * FROM games WHERE game_key = ?', [$winterGameKey]);
        if ($winterGameRow !== null) $winterGameRows[$winterGameKey] = $winterGameRow;
    }
    $winterUser = st_user('winterpkg', 10000, 30);
    $createdIds[] = $winterUser['id'];
    $chessRow = $winterGameRows['chess'] ?? null;
    try {
        if ($chessRow === null) throw new RuntimeException('Schach fehlt in der Datenbank.');
        dbq('UPDATE games SET is_premium = 1, unlock_price = 500, unlock_min_level = 1 WHERE id = ?', [(int)$chessRow['id']]);
        $r = store_buy_set(st_fetch($winterUser['id']), 'set_winter');
        st_check('Paket-Kauf mit einem gesperrten Spiel abgelehnt',
            empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Schalte zuerst das Spiel frei')
            && st_spent($winterUser['id']) === 0);
        foreach (['snake', 'stack', 'sudoku', 'reversi'] as $freeKey) {
            dbq(
                'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
                [$winterUser['id'], 'game:' . (int)$winterGameRows[$freeKey]['id']]
            );
        }
        $r = store_buy_set(st_fetch($winterUser['id']), 'set_winter');
        st_check('Paket-Kauf prüft jedes Spiel im Paket',
            empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Schalte zuerst das Spiel frei')
            && st_spent($winterUser['id']) === 0);
        dbq(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
            [$winterUser['id'], 'game:' . (int)$chessRow['id']]
        );
        $r = store_buy_set(st_fetch($winterUser['id']), 'set_winter');
        st_check('Winter-Paket wird gekauft und in fünf Spielen angelegt',
            !empty($r['ok']) && (int)($r['price'] ?? 0) === 1250
            && (int)($r['saved'] ?? 0) === 300 && st_spent($winterUser['id']) === 1250
            && count(store_owned($winterUser['id'], 'cosmetic')) === 5
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "snake.skin"', [$winterUser['id']]) === 'snake_skin_ice'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "stack.blocks"', [$winterUser['id']]) === 'stack_blocks_ice'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "sudoku.numbers"', [$winterUser['id']]) === 'sudoku_numbers_ice'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "chess.pieces"', [$winterUser['id']]) === 'chess_pieces_ice'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "reversi.board"', [$winterUser['id']]) === 'reversi_board_ice',
            json_encode($r));
        $r = store_unequip_set(st_fetch($winterUser['id']), 'set_winter');
        st_check('Winter-Paket lässt sich in einem Schritt ablegen',
            !empty($r['ok']) && count(store_equipped($winterUser['id'])) === 0);
        $r = store_equip_set(st_fetch($winterUser['id']), 'set_winter');
        st_check('Winter-Paket lässt sich erneut anlegen',
            !empty($r['ok'])
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "snake.skin"', [$winterUser['id']]) === 'snake_skin_ice'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "reversi.board"', [$winterUser['id']]) === 'reversi_board_ice');

        $winterClient = new StoreClient($baseUrl);
        st_check('Login Winter-Paket-Konto', $winterClient->login($winterUser['username'], $winterUser['password']), $winterClient->error());
        $winterOverview = $winterClient->request('GET', '/shop.php?tab=looks')['body'];
        $winterCard = st_shop_card($winterOverview, 'set_winter', 'set-');
        st_check('Angelegtes Winter-Paket steht in der Looks-Übersicht',
            $winterCard !== ''
            && str_contains($winterCard, 'Winter-Paket')
            && str_contains($winterCard, 'Paket · 5 Spiele')
            && str_contains($winterCard, 'Eis-Schlange (Schlange)')
            && str_contains($winterCard, 'Eisbrett (Reversi)')
            && str_contains($winterCard, 'Alle 5 Teile sind angelegt')
            && str_contains($winterCard, 'value="unequip_set"'));
        $winterUnequip = $winterClient->request('POST', '/shop.php', ['action' => 'unequip_set', 'item' => 'set_winter'], false, false);
        st_check('Paket-Aktion bleibt in der Looks-Übersicht',
            str_contains((string)$winterUnequip['location'], 'tab=looks&focus=set#set-set_winter')
            && !str_contains((string)$winterUnequip['location'], 'game='),
            (string)$winterUnequip['location']);
        $winterAfterUnequip = $winterClient->request('GET', '/shop.php?tab=looks')['body'];
        $winterCardAfter = st_shop_card($winterAfterUnequip, 'set_winter', 'set-');
        st_check('Paket-Karte bietet nach dem Ablegen wieder „Set anlegen“',
            $winterCardAfter !== '' && str_contains($winterCardAfter, 'Set anlegen')
            && !str_contains($winterCardAfter, 'shop-set-state'));
    } finally {
        if ($chessRow !== null) {
            dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ? WHERE id = ?', [
                (int)$chessRow['is_premium'], (int)$chessRow['unlock_price'], (int)$chessRow['unlock_min_level'], (int)$chessRow['id'],
            ]);
        }
        store_clear_cache();
    }
    $winterPartUser = st_user('winterpart', 10000, 30);
    $createdIds[] = $winterPartUser['id'];
    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
        [$winterPartUser['id'], 'game:' . (int)($winterGameRows['chess']['id'] ?? 0)]
    );
    $r = store_buy_entitlement(st_fetch($winterPartUser['id']), 'reversi_board_ice');
    st_check('Einzelnes Paket-Teil vorher gekauft', !empty($r['ok']) && st_spent($winterPartUser['id']) === 250);
    $r = store_buy_set(st_fetch($winterPartUser['id']), 'set_winter');
    st_check('Paket-Kauf rechnet das vorhandene Teil an',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 1000
        && (int)($r['saved'] ?? 0) === 300 && st_spent($winterPartUser['id']) === 1250,
        json_encode($r));

    // Nacht- und Papier-Paket: Ein gesperrtes Spiel blockiert den Kauf;
    // mit allen Spielen werden beide Pakete gekauft, angelegt und angezeigt.
    $themeGames = array_values(array_unique(array_merge($nightGames, $paperGames)));
    $themeGameRows = [];
    foreach ($themeGames as $themeGameKey) {
        $themeGameRow = db_row('SELECT * FROM games WHERE game_key = ?', [$themeGameKey]);
        if ($themeGameRow !== null) $themeGameRows[$themeGameKey] = $themeGameRow;
    }
    $themeUser = st_user('themepkg', 10000, 30);
    $createdIds[] = $themeUser['id'];
    $memoryRow = $themeGameRows['memory'] ?? null;
    try {
        if ($memoryRow === null) throw new RuntimeException('Memory fehlt in der Datenbank.');
        dbq('UPDATE games SET is_premium = 1, unlock_price = 500, unlock_min_level = 1 WHERE id = ?', [(int)$memoryRow['id']]);
        foreach ($nightGames as $nightGameKey) {
            if ($nightGameKey === 'memory') continue;
            dbq(
                'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
                [$themeUser['id'], 'game:' . (int)$themeGameRows[$nightGameKey]['id']]
            );
        }
        $themeLackClient = new StoreClient($baseUrl);
        st_check('Login Themen-Paket-Konto ohne Memory', $themeLackClient->login($themeUser['username'], $themeUser['password']), $themeLackClient->error());
        $themeLackOverview = $themeLackClient->request('GET', '/shop.php?tab=looks')['body'];
        $nightLackCard = st_shop_card($themeLackOverview, 'set_night', 'set-');
        st_check('Gesperrtes Paket nennt das fehlende Spiel mit Link',
            $nightLackCard !== ''
            && str_contains($nightLackCard, 'Fehlt noch:')
            && str_contains($nightLackCard, 'freischalten.')
            && preg_match('/Fehlt noch: <a href="[^"]*memory[^"]*"[^>]*>Memory<\/a> freischalten\./u', $nightLackCard) === 1,
            $nightLackCard === '' ? 'Karte fehlt' : 'Hinweis fehlt');
        $r = store_buy_set(st_fetch($themeUser['id']), 'set_night');
        st_check('Nacht-Paket verlangt jedes enthaltene Spiel',
            empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Schalte zuerst das Spiel frei')
            && st_spent($themeUser['id']) === 0);
        dbq(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
            [$themeUser['id'], 'game:' . (int)$memoryRow['id']]
        );
        $r = store_buy_set(st_fetch($themeUser['id']), 'set_night');
        st_check('Nacht-Paket wird gekauft und in fünf Spielen angelegt',
            !empty($r['ok']) && (int)($r['price'] ?? 0) === 950
            && (int)($r['saved'] ?? 0) === 250 && st_spent($themeUser['id']) === 950
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "sudoku.grid"', [$themeUser['id']]) === 'sudoku_grid_midnight'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "minesweeper.board"', [$themeUser['id']]) === 'minesweeper_board_night'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "chess.board"', [$themeUser['id']]) === 'chess_board_midnight'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "wordle.tiles"', [$themeUser['id']]) === 'wordle_tiles_night'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "memory.table"', [$themeUser['id']]) === 'memory_table_night',
            json_encode($r));
        foreach (['blockfill', 'tic-tac-toe'] as $paperGameKey) {
            dbq(
                'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
                [$themeUser['id'], 'game:' . (int)$themeGameRows[$paperGameKey]['id']]
            );
        }
        $r = store_buy_set(st_fetch($themeUser['id']), 'set_paper');
        st_check('Papier-Paket wird gekauft und in fünf Spielen angelegt',
            !empty($r['ok']) && (int)($r['price'] ?? 0) === 850
            && (int)($r['saved'] ?? 0) === 250 && st_spent($themeUser['id']) === 1800
            && !empty($r['ok'])
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "sudoku.grid"', [$themeUser['id']]) === 'sudoku_grid_parchment'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "minesweeper.board"', [$themeUser['id']]) === 'minesweeper_board_paper'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "blockfill.blocks"', [$themeUser['id']]) === 'blockfill_blocks_paper'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "tic-tac-toe.marks"', [$themeUser['id']]) === 'tic_tac_toe_marks_chalk'
            && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "wordle.keyboard"', [$themeUser['id']]) === 'wordle_keyboard_cream',
            json_encode($r));

        $themeClient = new StoreClient($baseUrl);
        st_check('Login Themen-Paket-Konto', $themeClient->login($themeUser['username'], $themeUser['password']), $themeClient->error());
        $themeOverview = $themeClient->request('GET', '/shop.php?tab=looks')['body'];
        $nightCard = st_shop_card($themeOverview, 'set_night', 'set-');
        $paperCard = st_shop_card($themeOverview, 'set_paper', 'set-');
        st_check('Nacht- und Papier-Paket stehen in der Looks-Übersicht',
            $nightCard !== '' && str_contains($nightCard, 'Nacht-Paket')
            && str_contains($nightCard, 'Paket · 5 Spiele')
            && str_contains($nightCard, 'Mitternachts-Gitter (Sudoku)')
            && str_contains($nightCard, 'Nachttisch (Memory)')
            && str_contains($nightCard, 'Alle 5 Teile freigeschaltet')
            && $paperCard !== '' && str_contains($paperCard, 'Papier-Paket')
            && str_contains($paperCard, 'Paket · 5 Spiele')
            && str_contains($paperCard, 'Papier-Gitter (Sudoku)')
            && str_contains($paperCard, 'Creme-Tastatur (Wörtle)')
            && str_contains($paperCard, 'Alle 5 Teile sind angelegt'));
        $nightUnequip = $themeClient->request('POST', '/shop.php', ['action' => 'unequip_set', 'item' => 'set_night'], false, false);
        st_check('Nacht-Paket-Aktion bleibt in der Looks-Übersicht',
            str_contains((string)$nightUnequip['location'], 'tab=looks&focus=set#set-set_night')
            && !str_contains((string)$nightUnequip['location'], 'game='),
            (string)$nightUnequip['location']);
        st_check('Teilweise geändertes Paket zählt die angelegten Teile',
            $nightCard !== '' && str_contains($nightCard, 'Alle 5 Teile freigeschaltet. 3 von 5 Teilen sind angelegt.'));
        $sudokuTab = $themeClient->request('GET', '/shop.php?tab=looks&game=sudoku')['body'];
        $sudokuWinterCard = st_shop_card($sudokuTab, 'set_winter', 'set-');
        $sudokuNightCard = st_shop_card($sudokuTab, 'set_night', 'set-');
        $sudokuPaperCard = st_shop_card($sudokuTab, 'set_paper', 'set-');
        $sudokuSetCard = st_shop_card($sudokuTab, 'set_sudoku_paper', 'set-');
        $sudokuGridCard = st_shop_card($sudokuTab, 'sudoku_grid_parchment');
        st_check('Spielseite zeigt die passenden Pakete unter „Pakete mit …“',
            str_contains($sudokuTab, 'Pakete mit Sudoku')
            && $sudokuWinterCard !== '' && $sudokuNightCard !== '' && $sudokuPaperCard !== ''
            && st_shop_card($sudokuTab, 'set_neon', 'set-') === ''
            && st_shop_card($sudokuTab, 'set_glut', 'set-') === ''
            && str_contains($sudokuTab, 'aria-label="Vorherige Pakete"')
            && str_contains($sudokuTab, 'aria-label="Nächste Pakete"')
            && str_contains($sudokuTab, 'role="group" aria-label="Pakete"')
            && $sudokuNightCard !== '' && str_contains($sudokuNightCard, 'name="return_game" value="sudoku"')
            && !isset(store_active_game_sets('sudoku')['set_paper'])
            && !isset(store_active_game_sets('sudoku')['set_night'])
            && !isset(store_active_game_sets('sudoku')['set_winter']),
            'Paket-Abschnitt auf der Spielseite fehlt');
        st_check('Paket-Teile, Set-Karte und Look-Karte verweisen auf das Paket',
            $sudokuPaperCard !== '' && str_contains($sudokuPaperCard, 'shop-set-part-try')
            && str_contains($sudokuPaperCard, 'game=sudoku&amp;try_grid=sudoku_grid_parchment#anprobe')
            && str_contains($sudokuPaperCard, 'aria-label="Anprobe: Papier-Gitter"')
            && $sudokuSetCard !== '' && str_contains($sudokuSetCard, 'shop-set-in-package')
            && str_contains($sudokuSetCard, '1 Teil auch im <a href="#set-set_paper">Papier-Paket</a>')
            && !str_contains($sudokuSetCard, 'Im Paket: Papier-Paket')
            && $sudokuGridCard !== '' && str_contains($sudokuGridCard, 'looks-package-link')
            && str_contains($sudokuGridCard, 'href="#set-set_paper"')
            && str_contains($sudokuGridCard, '>Im Papier-Paket</a>')
            && !str_contains($sudokuGridCard, 'aria-label="Im Paket'),
            'Paket-Verweis fehlt');
        $returnEquip = $themeClient->request('POST', '/shop.php', ['action' => 'equip_set', 'item' => 'set_night', 'return_game' => 'sudoku'], false, false);
        st_check('Paket-Aktion von der Spielseite kehrt zur Spielseite zurück',
            str_contains((string)$returnEquip['location'], 'tab=looks&game=sudoku&focus=set#set-set_night'),
            (string)$returnEquip['location']);
        $returnForeign = $themeClient->request('POST', '/shop.php', ['action' => 'unequip_set', 'item' => 'set_night', 'return_game' => 'flappy'], false, false);
        st_check('Fremdes Rückkehr-Spiel wird bei Paket-Aktionen verworfen',
            str_contains((string)$returnForeign['location'], 'tab=looks&focus=set#set-set_night')
            && !str_contains((string)$returnForeign['location'], 'game='),
            (string)$returnForeign['location']);
    } finally {
        if ($memoryRow !== null) {
            dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ? WHERE id = ?', [
                (int)$memoryRow['is_premium'], (int)$memoryRow['unlock_price'], (int)$memoryRow['unlock_min_level'], (int)$memoryRow['id'],
            ]);
        }
        store_clear_cache();
    }

    // Neon- und Glut-Paket: kaufen, anlegen, ablegen, erneut anlegen.
    $newPkgUser = st_user('newpkg', 10000, 30);
    $createdIds[] = $newPkgUser['id'];
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         SELECT ?, CONCAT("game:", id), "game", 0, NOW() FROM games',
        [$newPkgUser['id']]
    );
    $pkgBuyProblems = [];
    foreach (['set_neon' => 1100, 'set_glut' => 1100] as $pkgKey => $pkgExpectedPrice) {
        $pkgDef = store_set_item($pkgKey);
        if ($pkgDef === null) { $pkgBuyProblems[] = $pkgKey . ': fehlt'; continue; }
        $r = store_buy_set(st_fetch($newPkgUser['id']), $pkgKey);
        if (empty($r['ok']) || (int)($r['price'] ?? 0) !== $pkgExpectedPrice || (int)($r['saved'] ?? 0) !== 250) {
            $pkgBuyProblems[] = $pkgKey . ': Kauf ' . json_encode($r);
            continue;
        }
        foreach ($pkgDef['items'] as $pkgItem) {
            $pkgItemKey = (string)$pkgItem['key'];
            if (!user_owns((int)$newPkgUser['id'], $pkgItemKey)) $pkgBuyProblems[] = $pkgKey . ': Besitz ' . $pkgItemKey;
            $equippedNow = (string)db_val(
                'SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ?',
                [$newPkgUser['id'], game_cosmetic_slot_key($pkgItem)]
            );
            if ($equippedNow !== $pkgItemKey) $pkgBuyProblems[] = $pkgKey . ': angelegt ' . $pkgItemKey;
        }
        $r = store_unequip_set(st_fetch($newPkgUser['id']), $pkgKey);
        if (empty($r['ok'])) $pkgBuyProblems[] = $pkgKey . ': ablegen ' . json_encode($r);
        $r = store_equip_set(st_fetch($newPkgUser['id']), $pkgKey);
        if (empty($r['ok'])) $pkgBuyProblems[] = $pkgKey . ': anlegen ' . json_encode($r);
    }
    st_check('Neon- und Glut-Paket werden gekauft, angelegt und abgelegt', $pkgBuyProblems === [], implode('; ', $pkgBuyProblems));

    // Schmal-Konto: fehlendes Level und fehlende Punkte stehen an der Karte.
    $poorPkgUser = st_user('poorpkg', 0, 1);
    $createdIds[] = $poorPkgUser['id'];
    $poorPkgClient = new StoreClient($baseUrl);
    st_check('Login Schmal-Konto', $poorPkgClient->login($poorPkgUser['username'], $poorPkgUser['password']), $poorPkgClient->error());
    $poorOverview = $poorPkgClient->request('GET', '/shop.php?tab=looks')['body'];
    $poorWinterCard = st_shop_card($poorOverview, 'set_winter', 'set-');
    st_check('Gesperrte Paket-Karte nennt fehlendes Level und fehlende Punkte',
        $poorWinterCard !== ''
        && str_contains($poorWinterCard, 'shop-set-note is-locked')
        && str_contains($poorWinterCard, 'Du brauchst Level 14, du hast Level 1.')
        && str_contains($poorWinterCard, 'Dir fehlen noch ' . nf(1250) . ' Punkte.'),
        $poorWinterCard === '' ? 'Karte fehlt' : 'Hinweis fehlt');

    // Anprobe für Stack Tower: echte Vorschau vor dem Kauf samt Warnmatrix.
    $stackClient = new StoreClient($baseUrl);
    st_check('Login Stack-Anprobe-Konto', $stackClient->login($stackLookUser['username'], $stackLookUser['password']), $stackClient->error());
    $stackShop = $stackClient->request('GET', '/shop.php?tab=looks&game=stack')['body'];
    $anprobePos = strpos($stackShop, 'id="anprobe"');
    $looksGridPos = strpos($stackShop, 'class="looks-grid"');
    st_check('Stack-Looks zeigen die Anprobe vor den Karten',
        $anprobePos !== false && $looksGridPos !== false && $anprobePos < $looksGridPos
        && str_contains($stackShop, 'data-look-preview="')
        && str_contains($stackShop, 'id="look-try-canvas"')
        && str_contains($stackShop, 'data-try-blocks')
        && str_contains($stackShop, 'data-try-sky')
        && str_contains($stackShop, 'assets/js/look-preview.js')
        && str_contains($stackShop, '<noscript>'),
        'Anprobe unvollständig');
    st_check('Anprobe startet mit dem angelegten Wald-Set und „Gut lesbar“',
        preg_match('/<option value="stack_blocks_forest" selected>Wald-Blöcke<\/option>/u', $stackShop) === 1
        && preg_match('/<option value="stack_sky_forest" selected>Waldhimmel<\/option>/u', $stackShop) === 1
        && str_contains($stackShop, 'look-try-status is-ok')
        && str_contains($stackShop, '>Gut lesbar</span>')
        && str_contains($stackShop, 'Alle Blockfarben heben sich klar ab.')
        && str_contains($stackShop, 'Die Kontrastwarnung prüft alle 46 Blockfarben des Turms, nicht nur das gezeigte Bild.')
        && str_contains($stackShop, 'aria-label="Anprobe: Wald-Blöcke mit Waldhimmel"'),
        'Startzustand der Anprobe falsch');

    $stackConfig = [];
    if (preg_match('/data-look-preview="([^"]*)"/', $stackShop, $configMatch) === 1) {
        $decodedConfig = json_decode(html_entity_decode($configMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        if (is_array($decodedConfig)) $stackConfig = $decodedConfig;
    }
    $stackPalettes = ['blocks' => ['' => []], 'sky' => ['' => []]];
    foreach ($gameCosmetics as $itemKey => $item) {
        if (($item['game_key'] ?? '') !== 'stack') continue;
        $itemSlot = (string)($item['slot'] ?? '');
        if (isset($stackPalettes[$itemSlot])) $stackPalettes[$itemSlot][(string)$itemKey] = (array)($item['palette'] ?? []);
    }
    $expectedStackWarnings = [];
    $matrixMatches = true;
    foreach ($stackPalettes['blocks'] as $blocksKey => $blocksPalette) {
        foreach ($stackPalettes['sky'] as $skyKey => $skyPalette) {
            $warn = game_stack_combination_warning($blocksPalette, $skyPalette) !== null;
            if ($warn) $expectedStackWarnings[] = $blocksKey . '|' . $skyKey;
            if ($warn !== in_array([$blocksKey, $skyKey], $stackConfig['warnings'] ?? [], true)) $matrixMatches = false;
        }
    }
    st_check('Anprobe-Matrix deckt alle 9×8 Kombinationen und warnt vor den drei schwächsten Paaren',
        $matrixMatches
        && count($stackConfig['blocks'] ?? []) === 9 && count($stackConfig['sky'] ?? []) === 8
        && ($stackConfig['game'] ?? '') === 'stack'
        && ($stackConfig['blocks']['']['palette'] ?? null) === []
        && ($stackConfig['sky']['']['palette'] ?? null) === []
        && ($stackConfig['blocks']['stack_blocks_boss']['palette']['block_hue_shift'] ?? null) === 300
        && ($stackConfig['sky']['stack_sky_ice']['palette']['sky_inner'] ?? '') === '#38bdf8'
        && ($stackConfig['texts']['warn_badge'] ?? '') === 'Kontrast gering'
        && str_contains((string)($stackConfig['texts']['warn_text'] ?? ''), 'alle 46')
        && str_contains((string)($stackConfig['texts']['warn_text'] ?? ''), 'nur einen Ausschnitt')
        && count($stackConfig['warnings'] ?? []) === 3
        && in_array(['stack_blocks_boss', 'stack_sky_ice'], $stackConfig['warnings'], true)
        && in_array(['stack_blocks_ice', 'stack_sky_ice'], $stackConfig['warnings'], true)
        && in_array(['stack_blocks_phoenix', 'stack_sky_sunset'], $stackConfig['warnings'], true)
        && !in_array(['stack_blocks_forest', 'stack_sky_forest'], $stackConfig['warnings'], true)
        && !in_array(['', ''], $stackConfig['warnings'], true),
        json_encode($expectedStackWarnings));

    $tryWarn = $stackClient->request('GET', '/shop.php?tab=looks&game=stack&try_blocks=stack_blocks_boss&try_sky=stack_sky_ice')['body'];
    st_check('Anprobe warnt mit GET-Auswahl vor schlechter Kombination',
        preg_match('/<option value="stack_blocks_boss" selected>Boss-Blöcke<\/option>/u', $tryWarn) === 1
        && preg_match('/<option value="stack_sky_ice" selected>Polarhimmel<\/option>/u', $tryWarn) === 1
        && str_contains($tryWarn, 'look-try-status is-warn')
        && str_contains($tryWarn, 'data-warn="1"')
        && str_contains($tryWarn, '>Kontrast gering</span>')
        && str_contains($tryWarn, 'Manche Blockfarben liegen zu nah am Himmel.')
        && str_contains($tryWarn, 'nur einen Ausschnitt')
        && str_contains($tryWarn, 'aria-label="Anprobe: Boss-Blöcke mit Polarhimmel"')
        && !str_contains($tryWarn, '>Gut lesbar</span>'),
        'Warnzustand fehlt');
    $tryStandard = $stackClient->request('GET', '/shop.php?tab=looks&game=stack&try_blocks=&try_sky=')['body'];
    st_check('Leere GET-Auswahl überschreibt das Angelegte mit Standard-Looks',
        substr_count($tryStandard, '<option value="" selected>Standard</option>') === 2
        && str_contains($tryStandard, 'look-try-status is-ok')
        && str_contains($tryStandard, 'aria-label="Anprobe: Standard-Blöcke mit Standard-Himmel"')
        && !str_contains($tryStandard, '<option value="stack_blocks_forest" selected>'),
        'Standard-Auswahl fehlt');
    $tryForeign = $stackClient->request('GET', '/shop.php?tab=looks&game=stack&try_blocks=stack_blocks_neon&try_sky=flappy_sky_night')['body'];
    st_check('Fremder Himmel-Schlüssel in der Anprobe wird ignoriert',
        preg_match('/<option value="stack_blocks_neon" selected>Neon-Blöcke<\/option>/u', $tryForeign) === 1
        && preg_match('/<option value="stack_sky_forest" selected>Waldhimmel<\/option>/u', $tryForeign) === 1
        && str_contains($tryForeign, 'look-try-status is-ok')
        && !str_contains($tryForeign, 'flappy_sky_night'),
        'Fallback auf den angelegten Look fehlt');

    $bossCard = st_shop_card($stackShop, 'stack_blocks_boss');
    st_check('Stack-Karte bietet Anprobe mit aktuellem Himmel',
        $bossCard !== ''
        && str_contains($bossCard, 'data-try-slot="blocks"')
        && str_contains($bossCard, 'data-try-item="stack_blocks_boss"')
        && str_contains($bossCard, 'try_blocks=stack_blocks_boss&amp;try_sky=stack_sky_forest#anprobe')
        && str_contains($bossCard, 'aria-label="Anprobe: Boss-Blöcke"'),
        'Anprobe-Link auf Block-Karte fehlt');
    $iceSkyCard = st_shop_card($stackShop, 'stack_sky_ice');
    st_check('Himmel-Karte bietet Anprobe mit aktuellem Block-Look',
        $iceSkyCard !== ''
        && str_contains($iceSkyCard, 'data-try-slot="sky"')
        && str_contains($iceSkyCard, 'data-try-item="stack_sky_ice"')
        && str_contains($iceSkyCard, 'try_blocks=stack_blocks_forest&amp;try_sky=stack_sky_ice#anprobe')
        && str_contains($iceSkyCard, 'aria-label="Anprobe: Polarhimmel"'),
        'Anprobe-Link auf Himmel-Karte fehlt');
    $masterCard = st_shop_card($stackShop, 'stack_blocks_master');
    st_check('Auch gesperrte verdiente Stack-Looks lassen sich anproben',
        $masterCard !== ''
        && str_contains($masterCard, 'data-try-slot="blocks"')
        && str_contains($masterCard, 'try_blocks=stack_blocks_master&amp;try_sky=stack_sky_forest#anprobe')
        && !user_owns((int)$stackLookUser['id'], 'stack_blocks_master'),
        'Anprobe-Link auf verdienter Karte fehlt');
    $forestSetCard = st_shop_card($stackShop, 'set_stack_forest', 'set-');
    st_check('Stack-Set-Karte bietet Anprobe des ganzen Sets',
        $forestSetCard !== ''
        && str_contains($forestSetCard, 'data-try-slot="set"')
        && str_contains($forestSetCard, 'data-try-blocks="stack_blocks_forest"')
        && str_contains($forestSetCard, 'data-try-sky="stack_sky_forest"')
        && str_contains($forestSetCard, 'try_blocks=stack_blocks_forest&amp;try_sky=stack_sky_forest#anprobe')
        && str_contains($forestSetCard, 'aria-label="Anprobe: Wald-Set"'),
        'Anprobe-Link auf Set-Karte fehlt');
    st_check('Anprobe kauft und rüstet nichts aus',
        !user_owns((int)$stackLookUser['id'], 'stack_blocks_boss')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "stack.blocks"', [$stackLookUser['id']]) === 'stack_blocks_forest'
        && st_spent($stackLookUser['id']) === 590);
    $flappyShop = $stackClient->request('GET', '/shop.php?tab=looks&game=flappy')['body'];
    st_check('Flappy hat eine eigene Anprobe ohne Stack-Slots',
        str_contains($flappyShop, 'id="anprobe"')
        && str_contains($flappyShop, 'look-try--flappy')
        && str_contains($flappyShop, 'data-try-bird')
        && str_contains($flappyShop, 'data-try-pipes')
        && str_contains($flappyShop, 'data-try-sky')
        && str_contains($flappyShop, 'id="look-try-canvas"')
        && str_contains($flappyShop, 'assets/js/look-preview.js')
        && !str_contains($flappyShop, 'data-try-blocks')
        && !str_contains($flappyShop, 'Anprobe: Wald-Blöcke'),
        'Flappy-Anprobe fehlt');

    $noGameLookUser = st_user('looknogame', 0, 30);
    $createdIds[] = $noGameLookUser['id'];
    foreach (['flappy_bird_neon', 'flappy_pipes_neon', 'flappy_sky_night'] as $blockedLookKey) {
        dbq(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
            [$noGameLookUser['id'], $blockedLookKey]
        );
    }
    $r = store_equip_cosmetic(st_fetch($noGameLookUser['id']), 'flappy_bird_neon');
    st_check('Ausrüsten ohne Premium-Freischaltung abgelehnt',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Schalte zuerst das Spiel frei')
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ?', [$noGameLookUser['id']]) === 0);
    $r = store_equip_set(st_fetch($noGameLookUser['id']), 'set_flappy_night');
    st_check('Set-Anlegen ohne Premium-Freischaltung abgelehnt',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Schalte zuerst das Spiel frei')
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ?', [$noGameLookUser['id']]) === 0);

    $r = store_buy_entitlement(st_fetch($lookUser['id']), 'flappy_sky_night');
    st_check('Zweites Einzelteil vor dem Set gekauft', !empty($r['ok']) && st_spent($lookUser['id']) === 550);
    $r = store_buy_set(st_fetch($lookUser['id']), 'set_flappy_night');
    st_check('Set-Kauf rechnet vorhandene Spiel-Teile an',
        !empty($r['ok']) && (int)($r['price'] ?? 0) === 150
        && (int)($r['saved'] ?? 0) === 150 && st_spent($lookUser['id']) === 700);
    st_check('Set-Kauf rüstet alle drei Flattervogel-Slots aus',
        (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.bird"', [$lookUser['id']]) === 'flappy_bird_neon'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.pipes"', [$lookUser['id']]) === 'flappy_pipes_neon'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.sky"', [$lookUser['id']]) === 'flappy_sky_night');
    $r = store_buy_set(st_fetch($lookUser['id']), 'set_flappy_night');
    st_check('Bereits vollständiges Set wird nicht erneut abgebucht',
        empty($r['ok']) && st_spent($lookUser['id']) === 700);

    $r = store_buy_entitlement(st_fetch($lookUser['id']), 'flappy_pipes_gold');
    st_check('Verdienter Look bleibt nicht kaufbar',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Boss-Sieg'));
    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
        [$lookUser['id'], 'flappy_pipes_gold']
    );
    $state = game_cosmetic_state('flappy', (int)$lookUser['id']);
    st_check('Palette enthält nur ausgerüstete Look-Farben',
        ($state['palette']['bird_body'] ?? '') === '#67e8f9'
        && ($state['palette']['pipe_body'] ?? '') === '#c4b5fd'
        && ($state['palette']['sky_top'] ?? '') === '#020617');

    // Nach einer Palettenänderung können gespeicherte Mischungen unter 3:1
    // liegen. Das Laden des Looks legt dann nur die unlesbaren Teile ab.
    $staleLookUser = st_user('stalelook', 0, 30);
    $createdIds[] = $staleLookUser['id'];
    foreach (['flappy_bird_violet', 'flappy_pipes_rose', 'flappy_sky_rose'] as $staleKey) {
        dbq(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
            [$staleLookUser['id'], $staleKey]
        );
    }
    foreach (['flappy.bird' => 'flappy_bird_violet', 'flappy.pipes' => 'flappy_pipes_rose', 'flappy.sky' => 'flappy_sky_rose'] as $staleSlot => $staleKey) {
        dbq(
            'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key, updated_at) VALUES (?, ?, ?, NOW())',
            [$staleLookUser['id'], $staleSlot, $staleKey]
        );
    }
    $staleState = game_cosmetic_state('flappy', (int)$staleLookUser['id']);
    st_check('Unlesbar gespeicherter Flattervogel-Look wird lesbar bereinigt',
        !isset($staleState['palette']['bird_body'])
        && ($staleState['palette']['pipe_body'] ?? '') === '#f472b6'
        && ($staleState['palette']['sky_top'] ?? '') === '#2a0714'
        && game_flappy_visibility($staleState['palette'])['ok']
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.bird"', [$staleLookUser['id']]) === ''
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.pipes"', [$staleLookUser['id']]) === 'flappy_pipes_rose'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.sky"', [$staleLookUser['id']]) === 'flappy_sky_rose',
        json_encode($staleState['palette']));

    // Gemischte Looks: Der Wüsten-Vogel verschwindet auf dem Nacht-Himmel.
    foreach (['flappy_bird_desert', 'flappy_bird_rose', 'flappy_sky_desert'] as $extraLook) {
        dbq(
            'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
            [$lookUser['id'], $extraLook]
        );
    }
    $r = store_equip_cosmetic(st_fetch($lookUser['id']), 'flappy_bird_desert');
    st_check('Unlesbarer Vogel auf Nacht-Himmel wird abgelehnt',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'unter 3:1')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.bird"', [$lookUser['id']]) === 'flappy_bird_neon',
        (string)($r['error'] ?? ''));
    $r = store_equip_cosmetic(st_fetch($lookUser['id']), 'flappy_bird_rose');
    st_check('Lesbarer Vogel auf Nacht-Himmel wird angelegt',
        !empty($r['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.bird"', [$lookUser['id']]) === 'flappy_bird_rose',
        (string)($r['error'] ?? ''));
    store_equip_cosmetic(st_fetch($lookUser['id']), 'flappy_bird_neon');
    $r = store_equip_cosmetic(st_fetch($lookUser['id']), 'flappy_sky_desert');
    st_check('Unlesbarer Himmel auf Nacht-Look wird abgelehnt',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'unter 3:1')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.sky"', [$lookUser['id']]) === 'flappy_sky_night',
        (string)($r['error'] ?? ''));

    // Kauf legt einzelne Looks direkt an. Bei einer unlesbaren Kombination
    // muss der Kauf trotzdem klappen, aber ohne Ausrüsten.
    $r = store_buy_entitlement(st_fetch($lookUser['id']), 'flappy_pipes_sandstone');
    st_check('Unlesbarer Look wird gekauft, aber nicht angelegt',
        !empty($r['ok']) && str_contains((string)($r['message'] ?? ''), 'bleibt abgelegt')
        && user_owns((int)$lookUser['id'], 'flappy_pipes_sandstone')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.pipes"', [$lookUser['id']]) === 'flappy_pipes_neon',
        (string)($r['message'] ?? $r['error'] ?? ''));
    $r = store_equip_cosmetic(st_fetch($lookUser['id']), 'flappy_pipes_sandstone');
    st_check('Unlesbare Röhren auf Nacht-Himmel werden abgelehnt',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'unter 3:1')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "flappy.pipes"', [$lookUser['id']]) === 'flappy_pipes_neon',
        (string)($r['error'] ?? ''));

    $mixedLooks = $lookClient->request('GET', '/shop.php?tab=looks&game=flappy')['body'];
    $desertCard = st_shop_card($mixedLooks, 'flappy_bird_desert');
    st_check('Look-Karte markiert die unlesbare Kombination',
        $desertCard !== ''
        && str_contains($desertCard, 'Zu wenig Kontrast')
        && str_contains($desertCard, 'looks-warning')
        && str_contains($desertCard, 'disabled')
        && str_contains($desertCard, '#set-set_flappy_desert'),
        'Karte unvollständig');
    $goldCard = st_shop_card($mixedLooks, 'flappy_pipes_gold');
    st_check('Verdiente Look-Karte markiert die unlesbare Kombination',
        $goldCard !== ''
        && str_contains($goldCard, 'Zu wenig Kontrast')
        && str_contains($goldCard, 'looks-warning')
        && str_contains($goldCard, 'disabled'),
        $goldCard === '' ? 'Karte fehlt' : 'badge=' . (int)str_contains($goldCard, 'Zu wenig Kontrast')
            . ' warning=' . (int)str_contains($goldCard, 'looks-warning')
            . ' disabled=' . (int)str_contains($goldCard, 'disabled')
            . ' equipped=' . (int)str_contains($goldCard, 'Angelegt'));

    $lookOverview = $lookClient->request('GET', '/shop.php?tab=looks')['body'];
    st_check('Looks-Tab zeigt zuerst eine Übersicht aller Spiele',
        substr_count($lookOverview, 'class="looks-overview-card"') === 18
        && str_contains($lookOverview, 'Spiel wählen')
        && !str_contains($lookOverview, 'class="looks-game"')
        && !str_contains($lookOverview, 'id="look-flappy"'));
    $lookOverviewPackage = st_shop_card($lookOverview, 'set_winter', 'set-');
    st_check('Looks-Übersicht zeigt das Winter-Paket mit fünf Spielen',
        $lookOverviewPackage !== ''
        && str_contains($lookOverviewPackage, 'Winter-Paket')
        && str_contains($lookOverviewPackage, 'Paket · 5 Spiele')
        && str_contains($lookOverviewPackage, 'value="buy_set"')
        && str_contains($lookOverviewPackage, 'value="set_winter"')
        && str_contains($lookOverviewPackage, 'Eis-Schlange (Schlange)')
        && str_contains($lookOverviewPackage, 'Eis-Figuren (Schach)'),
        $lookOverviewPackage === '' ? 'Paket-Karte fehlt' : 'Paket-Karte unvollständig');
    st_check('Paket-Teile in der Übersicht bieten eine Anprobe',
        $lookOverviewPackage !== ''
        && str_contains($lookOverviewPackage, 'shop-set-part-try')
        && str_contains($lookOverviewPackage, 'game=snake&amp;try_skin=snake_skin_ice#anprobe')
        && str_contains($lookOverviewPackage, 'aria-label="Anprobe: Eis-Schlange"')
        && str_contains($lookOverviewPackage, 'aria-label="Anprobe: Eis-Figuren"'),
        'Anprobe-Link an Paket-Teilen fehlt');
    $lookFiltered = $lookClient->request('GET', '/shop.php?tab=looks&game=flappy')['body'];
    $flappyNeonLook = st_shop_card($lookFiltered, 'flappy_bird_neon');
    st_check('Winter-Paket erscheint nicht auf einer Spielseite',
        !str_contains($lookFiltered, 'id="set-set_winter"'));
    st_check('Flappy-Seite zeigt das Neon-Paket und verlinkt es auf der Karte',
        str_contains($lookFiltered, 'Pakete mit Flattervogel')
        && st_shop_card($lookFiltered, 'set_neon', 'set-') !== ''
        && str_contains(st_shop_card($lookFiltered, 'set_neon', 'set-'), 'name="return_game" value="flappy"')
        && $flappyNeonLook !== ''
        && str_contains($flappyNeonLook, 'looks-package-link')
        && str_contains($flappyNeonLook, 'href="#set-set_neon"')
        && str_contains($flappyNeonLook, '>Im Neon-Paket</a>')
        && !str_contains($flappyNeonLook, 'aria-label="Im Paket'),
        'Neon-Paket fehlt auf der Flappy-Seite');
    st_check('Looks-Filter zeigt genau ein Spiel',
        substr_count($lookFiltered, 'class="looks-game"') === 1
        && str_contains($lookFiltered, 'id="look-flappy"')
        && str_contains($lookFiltered, 'aria-current="page"')
        && !str_contains($lookFiltered, 'class="looks-overview-card"'));
    $lookInvalid = $lookClient->request('GET', '/shop.php?tab=looks&game=unbekannt')['body'];
    st_check('Unbekanntes Spiel fällt auf die Übersicht zurück',
        substr_count($lookInvalid, 'class="looks-overview-card"') === 18
        && !str_contains($lookInvalid, 'class="looks-game"'));

    $rewardsByGame = $lookClient->request('GET', '/shop.php?tab=style&reward_game=flappy')['body'];
    st_check('Belohnungen lassen sich nach Spiel filtern',
        substr_count($rewardsByGame, 'class="shop-reward-filters"') === 1
        && str_contains($rewardsByGame, 'id="item-flappy_bird_ember"')
        && !str_contains($rewardsByGame, 'id="item-title_boss"'),
        'Filter fehlt oder zeigt fremde Belohnungen');
    $rewardsByType = $lookClient->request('GET', '/shop.php?tab=style&reward_type=title')['body'];
    st_check('Belohnungen lassen sich nach Art filtern',
        str_contains($rewardsByType, 'id="item-title_boss"')
        && !str_contains($rewardsByType, 'id="item-flappy_bird_ember"'));
    $rewardsVitrine = $lookClient->request('GET', '/shop.php?tab=style&reward_type=vitrine')['body'];
    st_check('Verdiente Belohnungen enthalten keine Vitrinen-Stile mehr',
        preg_match('/class="card shop-reward-card[^"]*" id="item-vitrine_(?:crystal|royal|triumph)"/', $rewardsVitrine) === 0
        && !str_contains($rewardsVitrine, 'value="vitrine"')
        && str_contains($rewardsVitrine, 'id="item-title_boss"')
        && str_contains($rewardsVitrine, 'Verdiente Belohnungen'),
        $rewardsVitrine);
    $rewardsBanner = $lookClient->request('GET', '/shop.php?tab=style&reward_type=banner')['body'];
    $bannerRewardCards = 0;
    foreach (array_keys($bannerSpecs) as $bKey) {
        if (st_shop_card($rewardsBanner, $bKey) !== '') $bannerRewardCards++;
    }
    $bannerRewardCard = st_shop_card($rewardsBanner, 'banner_boss');
    st_check('Shop filtert Profil-Banner als eigene Belohnungsart',
        $bannerRewardCards === 7
        && str_contains($rewardsBanner, 'value="banner"')
        && str_contains($rewardsBanner, 'Profil-Banner')
        && str_contains($bannerRewardCard, 'banner-preview banner-boss')
        && str_contains($bannerRewardCard, 'Thron des Bezwingers')
        && str_contains($bannerRewardCard, 'Gesperrt')
        && !str_contains($rewardsBanner, 'id="item-title_boss"')
        && !str_contains($rewardsBanner, 'id="item-frame_flappy_boss"'),
        'Karten=' . $bannerRewardCards);
    $lookStyleHtml = $lookClient->request('GET', '/shop.php?tab=style')['body'];
    st_check('Style-Tab listet die Profil-Banner unter den verdienten Belohnungen',
        str_contains(st_shop_card($lookStyleHtml, 'banner_pong_boss'), 'banner-preview banner-pong-boss')
        && str_contains($lookStyleHtml, 'id="item-banner_sudoku_boss"'));
    $lookVitrineGold = st_shop_card($lookStyleHtml, 'vitrine_gold');
    st_check('Vitrinen-Stil-Karte ohne Vitrine nennt die Voraussetzung',
        !user_owns((int)$lookUser['id'], 'trophy_showcase')
        && $lookVitrineGold !== ''
        && str_contains($lookVitrineGold, 'Braucht Trophäen-Vitrine')
        && str_contains($lookVitrineGold, 'disabled')
        && str_contains($lookVitrineGold, 'vitrine-preview vitrine-gold'),
        $lookVitrineGold === '' ? 'Karte fehlt' : $lookVitrineGold);
    $rewardsEmpty = $lookClient->request('GET', '/shop.php?tab=style&reward_game=flappy&reward_type=title')['body'];
    st_check('Leere Belohnungsauswahl zeigt einen Hinweis',
        str_contains($rewardsEmpty, 'Keine Belohnungen für diese Auswahl.')
        && str_contains($rewardsEmpty, 'class="shop-reward-filters"'));

    $lookShop = $lookClient->request('GET', '/shop.php?tab=looks&game=flappy')['body'];
    $flappyRoseSet = store_set_item('set_flappy_rose');
    $flappyVioletSet = store_set_item('set_flappy_violet');
    st_check('Flattervogel hat ein Rosé-Set und ein Dunkellila-Set',
        $flappyRoseSet !== null && (int)$flappyRoseSet['min_level'] === 12
        && array_column($flappyRoseSet['items'], 'key') === ['flappy_bird_rose', 'flappy_pipes_rose', 'flappy_sky_rose']
        && $flappyVioletSet !== null && (int)$flappyVioletSet['min_level'] === 16
        && array_column($flappyVioletSet['items'], 'key') === ['flappy_bird_violet', 'flappy_pipes_violet', 'flappy_sky_violet']);
    st_check('Rosé-Set liefert Vogel-, Röhren- und Himmelsfarben',
        (store_static_item('flappy_bird_rose')['palette']['bird_body'] ?? '') === '#f9a8d4'
        && (store_static_item('flappy_pipes_rose')['palette']['pipe_body'] ?? '') === '#f472b6'
        && (store_static_item('flappy_sky_rose')['palette']['sky_top'] ?? '') === '#2a0714');
    st_check('Dunkellila-Set liefert Vogel-, Röhren- und Himmelsfarben',
        (store_static_item('flappy_bird_violet')['palette']['bird_body'] ?? '') === '#6d28d9'
        && (store_static_item('flappy_pipes_violet')['palette']['pipe_body'] ?? '') === '#581c87'
        && (store_static_item('flappy_pipes_violet')['palette']['pipe_cap'] ?? '') === '#7c3aed'
        && (store_static_item('flappy_sky_violet')['palette']['sky_top'] ?? '') === '#c7d2fe');
    st_check('Vier Flattervogel-Sets nutzen die Set-Leiste',
        str_contains($lookShop, 'class="set-shelf"')
        && substr_count($lookShop, 'shop-set-card') >= 4
        && str_contains($lookShop, 'id="set-set_flappy_rose"')
        && str_contains($lookShop, 'id="set-set_flappy_violet"')
        && str_contains($lookShop, 'Rosé-Set')
        && str_contains($lookShop, 'Dunkellila-Set'));
    $styleCss = (string)file_get_contents(APP_ROOT . '/assets/css/style.css');
    st_check('Set-Leiste nutzt eine dunkle Scrollbar',
        str_contains($styleCss, 'scrollbar-color: var(--surface-3) var(--bg-soft)')
        && str_contains($styleCss, '.set-shelf-track::-webkit-scrollbar-thumb'));
    $setRedirect = $lookClient->request('POST', '/shop.php', ['action' => 'buy_set', 'item' => 'set_flappy_night'], false, false);
    st_check('Set-Aktion bleibt im gewählten Spiel und fokussiert die Karte',
        str_contains((string)$setRedirect['location'], 'tab=looks&game=flappy')
        && str_contains((string)$setRedirect['location'], 'focus=set#set-set_flappy_night'),
        (string)$setRedirect['location']);
    $lookShopAfterSet = $lookClient->request('GET', '/shop.php?tab=looks&game=flappy')['body'];
    $nightCard = st_shop_card($lookShopAfterSet, 'set_flappy_night', 'set-');
    st_check('Angelegtes Spiel-Set zeigt „Angelegt“ und „Set entfernen“',
        $nightCard !== ''
        && str_contains($nightCard, 'shop-set-state')
        && str_contains($nightCard, 'Angelegt')
        && str_contains($nightCard, 'value="unequip_set"')
        && str_contains($nightCard, 'Set entfernen')
        && str_contains($nightCard, 'tabindex="-1"')
        && str_contains($nightCard, 'aria-labelledby="set-title-set_flappy_night"')
        && !str_contains($nightCard, 'Set anlegen'));

    // Echter Knopfpfad: Ein Teil abwerfen, dann „Set anlegen“ abschicken.
    $lookClient->postForm('/shop.php', ['action' => 'unequip', 'slot' => 'flappy.pipes']);
    $afterUnequip = $lookClient->request('GET', '/shop.php?tab=looks&game=flappy')['body'];
    $nightCardAfterUnequip = st_shop_card($afterUnequip, 'set_flappy_night', 'set-');
    st_check('Spiel-Set ohne ein Teil bietet wieder „Set anlegen“',
        $nightCardAfterUnequip !== ''
        && str_contains($nightCardAfterUnequip, 'Set anlegen')
        && !str_contains($nightCardAfterUnequip, 'shop-set-state'));

    $equipPost = $lookClient->postForm('/shop.php', ['action' => 'equip_set', 'item' => 'set_flappy_night']);
    $nightCardAfterEquip = st_shop_card($equipPost['body'], 'set_flappy_night', 'set-');
    st_check('Set-anlegen-Knopf legt das Set an und zeigt „Angelegt“',
        str_contains($equipPost['body'], 'Nachtflug-Set angelegt.')
        && $nightCardAfterEquip !== ''
        && str_contains($nightCardAfterEquip, 'Angelegt')
        && str_contains($equipPost['body'], 'id="set-focus"')
        && str_contains($equipPost['body'], 'id="shop-flash"')
        && str_contains($nightCardAfterEquip, 'aria-describedby="shop-flash"')
        && !str_contains($nightCardAfterEquip, 'Set anlegen'));

    st_check('Shop-Tab zeigt Spiel-Abschnitte, Sets und verdiente Looks',
        str_contains($lookShop, 'id="look-flappy"')
        && str_contains($lookShop, 'id="set-set_flappy_night"')
        && str_contains($lookShop, 'Nachtflug-Set')
        && str_contains($lookShop, 'Verdient')
        && str_contains($lookShop, 'Gold-Röhren'));
    st_check('Shop-Tab zeigt nur den Looks-Bereich statt globaler Karten',
        !str_contains($lookShop, 'id="item-avatar_polar"')
        && str_contains($lookShop, 'Spiel-Looks')
        && !str_contains($lookShop, 'id="set-focus"'));

    // Admin-Deaktivierung: Für Nicht-Besitzer verschwindet der Look, Besitzer
    // sehen und behalten ihn. Das entspricht dem Verhalten der globalen Karten.
    try {
        dbq('DELETE FROM store_catalog_overrides WHERE item_key = ?', ['flappy_bird_neon']);
        dbq(
            'INSERT INTO store_catalog_overrides (item_key, is_active, updated_at) VALUES (?, 0, NOW())',
            ['flappy_bird_neon']
        );
        store_clear_cache();
        $ownerShop = $lookClient->request('GET', '/shop.php?tab=looks&game=flappy')['body'];
        $nonOwnerClient = new StoreClient($baseUrl);
        st_check('Login Nicht-Besitzer für deaktivierten Spiel-Look',
            $nonOwnerClient->login($partialBuyer['username'], $partialBuyer['password']), $nonOwnerClient->error());
        $nonOwnerShop = $nonOwnerClient->request('GET', '/shop.php?tab=looks&game=flappy')['body'];
        st_check('Deaktivierter Spiel-Look bleibt für Besitzer sichtbar',
            str_contains($ownerShop, 'id="item-flappy_bird_neon"')
            && str_contains($ownerShop, 'Nicht im Verkauf'));
        st_check('Deaktivierter Spiel-Look verschwindet für Nicht-Besitzer',
            !str_contains($nonOwnerShop, 'id="item-flappy_bird_neon"'));
    } finally {
        dbq('DELETE FROM store_catalog_overrides WHERE item_key = ?', ['flappy_bird_neon']);
        store_clear_cache();
    }

    $equipRedirect = $lookClient->request('POST', '/shop.php', ['action' => 'equip', 'item' => 'flappy_pipes_gold'], false, false);
    st_check('Ausrüsten bleibt im gewählten Spiel',
        str_contains((string)$equipRedirect['location'], 'tab=looks&game=flappy#item-flappy_pipes_gold'),
        (string)$equipRedirect['location']);
    $lookClient->request('POST', '/shop.php', ['action' => 'unequip', 'slot' => 'flappy.pipes']);

    $flappyHtml = $lookClient->request('GET', '/games/flappy/index.php')['body'];
    st_check('Flattervogel-Seite liefert Palette und Looks-Link',
        str_contains($flappyHtml, 'data-look-game="flappy"')
        && str_contains($flappyHtml, 'sky_top')
        && str_contains($flappyHtml, 'shop.php?tab=looks&amp;game=flappy'));

    $unequipPost = $lookClient->postForm('/shop.php', ['action' => 'unequip_set', 'item' => 'set_flappy_night']);
    $nightCardAfterRemove = st_shop_card($unequipPost['body'], 'set_flappy_night', 'set-');
    st_check('Set-entfernen-Knopf legt alle Spiel-Teile in einem Schritt ab',
        str_contains($unequipPost['body'], 'Nachtflug-Set abgelegt.')
        && $nightCardAfterRemove !== ''
        && str_contains($nightCardAfterRemove, 'Set anlegen')
        && str_contains($unequipPost['body'], 'id="set-focus"')
        && str_contains($nightCardAfterRemove, 'aria-describedby="shop-flash"')
        && !str_contains($nightCardAfterRemove, 'shop-set-state')
        && !str_contains($nightCardAfterRemove, 'unequip_set')
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot LIKE "flappy.%"', [$lookUser['id']]) === 0);

    $r = store_buy_entitlement(st_fetch($lookUser['id']), 'sudoku_grid_parchment');
    st_check('DOM-Spiel-Look wird gekauft', !empty($r['ok']));
    $sudokuHtml = $lookClient->request('GET', '/games/sudoku/index.php')['body'];
    st_check('DOM-Spielseite erhält CSS-Variablen',
        str_contains($sudokuHtml, 'data-look-game="sudoku"')
        && str_contains($sudokuHtml, 'data-look-tone="light"')
        && str_contains($sudokuHtml, '--look-board-bg:#f5f0e1')
        && str_contains($sudokuHtml, 'assets/css/game-looks.css'));
    // Spieleliste aus der games-Tabelle statt aus einer festen Liste: neue
    // Spiele werden automatisch mitgeprüft. game_path() löst abweichende
    // Ordnernamen auf (z. B. g2048 → games/2048/).
    $pageMap = [];
    $premiumGames = [];
    $gameRows = dbq('SELECT game_key, is_premium FROM games WHERE is_active = 1 ORDER BY sort_order, game_key')
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($gameRows as $gameRow) {
        $gameKey = (string)$gameRow['game_key'];
        $pageMap[$gameKey] = '/' . game_path($gameKey) . 'index.php';
        if ((int)$gameRow['is_premium'] === 1) $premiumGames[$gameKey] = true;
    }

    // Gegenprobe gegen die Ordnernamen: Die Datenbankliste darf weder schrumpfen
    // noch eine Spielseite übersehen oder doppelt auf sie zeigen.
    $pageDirs = [];
    foreach (glob(__DIR__ . '/../games/*/index.php') ?: [] as $gameFile) {
        $pageDirs[] = basename(dirname($gameFile));
    }
    $mappedDirs = array_map(static fn(string $path): string => basename(dirname($path)), $pageMap);
    sort($pageDirs);
    sort($mappedDirs);
    st_check('Die Spieleliste aus der Datenbank deckt alle Spielseiten ab',
        $pageMap !== [] && $pageDirs === $mappedDirs,
        count($pageDirs) . ' Ordner, ' . count($mappedDirs) . ' Einträge');
    $missingAttrs = [];
    $missingHelp = [];
    foreach ($pageMap as $gameKey => $path) {
        $html = $lookClient->request('GET', $path)['body'];
        if (!str_contains($html, 'data-look-game="' . $gameKey . '"')) $missingAttrs[] = $gameKey;
        // Echte Erklärung: sichtbare Karte mit der Überschrift "So funktioniert's"
        // und mindestens drei Regeln mit echtem Text. Ein beliebiges <aside>,
        // eine leere Liste oder eine versteckte Karte genügt nicht.
        $hasHelp = false;
        if (preg_match_all('#<aside\b([^>]*)>(.*?)</aside>#si', $html, $asides, PREG_SET_ORDER)) {
            foreach ($asides as $aside) {
                if (preg_match('#\bhidden\b|aria-hidden\s*=\s*["\']?true|display\s*:\s*none#i', $aside[1])) continue;

                $helpHtml = $aside[2];
                // Die Seitenleiste enthält oft mehrere Karten (z. B. Sitzung,
                // Züge). Erst die passende Überschrift suchen, dann nur die
                // Regeln darunter zählen.
                $helpStart = null;
                if (preg_match_all('#<h2\b[^>]*>(.*?)</h2>#si', $helpHtml, $headings, PREG_OFFSET_CAPTURE)) {
                    foreach ($headings[1] as $i => $heading) {
                        $helpTitle = trim(html_entity_decode(strip_tags($heading[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                        if ($helpTitle === "So funktioniert's") {
                            $helpStart = $headings[0][$i][1];
                            break;
                        }
                    }
                }
                if ($helpStart === null) continue;

                preg_match_all('#<li\b[^>]*>(.*?)</li>#si', substr($helpHtml, $helpStart), $items);
                $rules = array_map(
                    static fn(string $item): string => trim(html_entity_decode(strip_tags($item), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                    $items[1]
                );
                if (count($rules) < 3) continue;
                foreach ($rules as $rule) {
                    if (mb_strlen($rule) < 20) continue 2;
                }
                if (mb_strlen(implode(' ', $rules)) < 150) continue;

                $hasHelp = true;
                break;
            }
        }
        if (!$hasHelp) $missingHelp[] = $gameKey;
    }
    st_check('Alle ' . count($pageMap) . ' Spielseiten tragen das Look-Attribut', $missingAttrs === [], implode(', ', $missingAttrs));
    st_check('Jede Spielseite erklärt "So funktioniert\'s" mit mindestens drei sichtbaren Regeln',
        $missingHelp === [], implode(', ', $missingHelp));

    // Gäste sehen den Looks-Link auf allen frei zugänglichen Spielseiten.
    $guestLookClient = new StoreClient($baseUrl);
    $missingGuestLinks = [];
    foreach ($pageMap as $gameKey => $path) {
        if (isset($premiumGames[$gameKey])) continue; // Premium-Paywall zeigt keinen Spiel-Shell.
        $html = $guestLookClient->request('GET', $path)['body'];
        if (!str_contains($html, 'class="game-looks-bar"')) $missingGuestLinks[] = $gameKey;
    }
    st_check('Gäste sehen den Looks-Link auf jeder freien Spielseite', $missingGuestLinks === [], implode(', ', $missingGuestLinks));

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

    $gapBeforePurchase = st_ledger_gap($a['id']);
    $r = store_buy_entitlement(st_fetch($a['id']), 'avatar_polar');
    st_check('Kauf erzeugt negative Punktebuchung', (int)db_val(
        'SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND delta = -200',
        [$a['id']]
    ) === 1);
    st_check('Shop-Buchung ohne Spielbezug', (int)db_val(
        'SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND delta = -200 AND game_id IS NULL AND reason = ?',
        [$a['id'], 'Shop: Polarlicht']
    ) === 1);
    st_check('Ausgaben entsprechen der negativen Punkte-Historie', (int)db_val(
        'SELECT COALESCE(-SUM(delta), 0) FROM point_transactions WHERE user_id = ? AND delta < 0',
        [$a['id']]
    ) === st_spent($a['id']));
    st_check('Punkte-Historie passt nach dem Kauf zum Guthaben', st_ledger_gap($a['id']) === $gapBeforePurchase);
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
    st_check('Punkte-Historie passt nach mehreren Käufen zum Guthaben', st_ledger_gap($a['id']) === $gapBeforePurchase);

    // -------------------------------------------------------------- 6. Profil-HTML
    $clientA = new StoreClient($baseUrl);
    st_check('Login Testkonto A', $clientA->login($a['username'], $a['password']), $clientA->error());
    $profile = $clientA->request('GET', '/profile.php')['body'];
    st_check('Rahmen im Profil-HTML', str_contains($profile, 'frame-gold'));
    st_check('Theme im Profil-HTML', str_contains($profile, 'theme-cosmos'));
    st_check('Titel im Profil-HTML', str_contains($profile, 'Nexus-Legende'));
    st_check('Namenseffekt im Profil-HTML', str_contains($profile, 'name-effect-prism'));
    st_check('Verfügbares Guthaben im Profil-HTML', str_contains($profile, 'Verfügbar'));
    st_check('Profil-Editor zeigt gekaufte Kosmetik', str_contains($profile, 'id="profile-edit"')
        && str_contains($profile, 'id="profile-edit-open"')
        && str_contains($profile, 'Avatar-Rahmen')
        && str_contains($profile, 'Nameneffekt')
        && str_contains($profile, 'pe-tile is-active'));
    st_check('Einstellungen sind vom Profil verlinkt', str_contains($profile, 'settings.php')
        && str_contains($profile, 'Einstellungen'));
    st_check('Profil-Editor zeigt keine ungekauften Extras',
        !str_contains($profile, 'value="frame_neon"')
        && !str_contains($profile, 'value="theme_sakura"'));
    $previewStart = strpos($profile, '<section class="pe-preview-profile"');
    $previewEnd = $previewStart !== false ? strpos($profile, '</section>', $previewStart) : false;
    $previewHtml = ($previewStart !== false && $previewEnd !== false) ? substr($profile, $previewStart, $previewEnd - $previewStart + 10) : '';
    st_check('Profil-Editor enthält die Vorschau mit Theme, Rahmen, Titel und Namenseffekt',
        $previewHtml !== ''
        && str_contains($previewHtml, 'data-profile-preview')
        && str_contains($previewHtml, 'data-preview-view')
        && str_contains($previewHtml, 'profile-view pe-preview-view has-theme theme-cosmos')
        && str_contains($previewHtml, 'avatar c1 frame-gold pe-pv-avatar')
        && str_contains($previewHtml, 'name-effect-prism pe-pv-name')
        && str_contains($previewHtml, 'profile-title pe-pv-title')
        && str_contains($previewHtml, 'Nexus-Legende')
        && str_contains($previewHtml, 'data-preview-trophies hidden')
        && str_contains($previewHtml, 'data-preview-pin-row hidden')
        && !str_contains($previewHtml, '<a ')
        && !str_contains($previewHtml, '<button')
        && str_contains($profile, 'assets/js/profile-preview.js'),
        $previewHtml);

    // Reiter im Profil-Editor: Look ist Standard, Vitrine und Konto sind verborgen.
    $editDefault = $clientA->request('GET', '/profile.php?edit=1')['body'];
    $tabsPos = [
        'tabs' => strpos($editDefault, 'data-pe-tabs'),
        'preview' => strpos($editDefault, 'id="profile-preview"'),
        'look' => strpos($editDefault, 'id="pe-panel-look"'),
        'vitrine' => strpos($editDefault, 'id="pe-panel-vitrine"'),
        'konto' => strpos($editDefault, 'id="pe-panel-konto"'),
    ];
    st_check('Profil-Editor hat die Reiter Look, Vitrine und Konto in dieser Reihenfolge um die Vorschau',
        !in_array(false, $tabsPos, true)
        && $tabsPos['tabs'] < $tabsPos['preview']
        && $tabsPos['preview'] < $tabsPos['look']
        && $tabsPos['look'] < $tabsPos['vitrine']
        && $tabsPos['vitrine'] < $tabsPos['konto']
        && preg_match('/<div class="pe-tabs" role="tablist" aria-label="Profil-Editor" data-pe-tab-keys="look,vitrine,konto" data-pe-tabs>/', $editDefault) === 1
        && preg_match('/id="pe-tab-look"[^>]*role="tab"[^>]*href="[^"]*profile\.php\?edit=1&amp;tab=look"[^>]*data-pe-tab="look"[^>]*aria-controls="pe-panel-look"[^>]*aria-selected="true"[^>]*tabindex="0"/', $editDefault) === 1
        && preg_match('/id="pe-tab-vitrine"[^>]*role="tab"[^>]*href="[^"]*profile\.php\?edit=1&amp;tab=vitrine"[^>]*data-pe-tab="vitrine"[^>]*aria-controls="pe-panel-vitrine"[^>]*aria-selected="false"[^>]*tabindex="-1"/', $editDefault) === 1
        && preg_match('/id="pe-tab-konto"[^>]*role="tab"[^>]*href="[^"]*profile\.php\?edit=1&amp;tab=konto"[^>]*data-pe-tab="konto"[^>]*aria-controls="pe-panel-konto"[^>]*aria-selected="false"[^>]*tabindex="-1"/', $editDefault) === 1
        && preg_match('/id="pe-panel-look"[^>]*role="tabpanel"[^>]*aria-labelledby="pe-tab-look"[^>]*data-pe-panel="look"[^>]*tabindex="0">/', $editDefault) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*role="tabpanel"[^>]*aria-labelledby="pe-tab-vitrine"[^>]*data-pe-panel="vitrine"[^>]*tabindex="0" hidden>/', $editDefault) === 1
        && preg_match('/id="pe-panel-konto"[^>]*role="tabpanel"[^>]*aria-labelledby="pe-tab-konto"[^>]*data-pe-panel="konto"[^>]*tabindex="0" hidden>/', $editDefault) === 1
        && str_contains($editDefault, 'assets/js/profile-editor-tabs.js'),
        substr($editDefault, max(0, (int)$tabsPos['tabs'] - 20), 900));
    $lookPanelHtml = ($tabsPos['look'] !== false && $tabsPos['vitrine'] !== false)
        ? substr($editDefault, $tabsPos['look'], $tabsPos['vitrine'] - $tabsPos['look']) : '';
    $vitrinePanelHtml = ($tabsPos['vitrine'] !== false && $tabsPos['konto'] !== false)
        ? substr($editDefault, $tabsPos['vitrine'], $tabsPos['konto'] - $tabsPos['vitrine']) : '';
    $kontoEnd = strpos($editDefault, 'class="modal-actions profile-edit-actions"');
    $kontoPanelHtml = ($tabsPos['konto'] !== false && $kontoEnd !== false && $kontoEnd > $tabsPos['konto'])
        ? substr($editDefault, $tabsPos['konto'], $kontoEnd - $tabsPos['konto']) : '';
    st_check('Reiter Look enthält Avatarfarben und Kosmetik, aber nicht die Vitrine',
        $lookPanelHtml !== ''
        && str_contains($lookPanelHtml, '<h4>Avatarfarbe</h4>')
        && str_contains($lookPanelHtml, 'Avatar-Rahmen')
        && str_contains($lookPanelHtml, 'Nameneffekt')
        && !str_contains($lookPanelHtml, 'id="trophy-vitrine"')
        && !str_contains($lookPanelHtml, 'Vitrinen-Stil'),
        substr($lookPanelHtml, 0, 400));
    st_check('Reiter Vitrine enthält die Trophäen-Vitrine, Reiter Konto verlinkt die Einstellungen',
        $vitrinePanelHtml !== '' && $kontoPanelHtml !== ''
        && str_contains($vitrinePanelHtml, 'id="trophy-vitrine"')
        && !str_contains($vitrinePanelHtml, 'id="showcase-game"')
        && str_contains($kontoPanelHtml, 'href="' . e(url('settings.php')) . '"')
        && str_contains($kontoPanelHtml, 'href="' . e(url('settings.php#inventar-sichtbarkeit')) . '"')
        && str_contains($kontoPanelHtml, 'Einstellungen')
        && !str_contains($kontoPanelHtml, 'id="trophy-vitrine"')
        && !str_contains($kontoPanelHtml, 'id="showcase-game"'),
        substr($kontoPanelHtml, 0, 500));
    $editVitrine = $clientA->request('GET', '/profile.php?edit=1&tab=vitrine')['body'];
    $editKonto = $clientA->request('GET', '/profile.php?edit=1&tab=konto')['body'];
    $editBadTab = $clientA->request('GET', '/profile.php?edit=1&tab=shop')['body'];
    st_check('?tab=vitrine und ?tab=konto wählen den Reiter schon auf dem Server',
        preg_match('/id="pe-tab-vitrine"[^>]*aria-selected="true"[^>]*tabindex="0"/', $editVitrine) === 1
        && preg_match('/id="pe-tab-look"[^>]*aria-selected="false"[^>]*tabindex="-1"/', $editVitrine) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*tabindex="0">/', $editVitrine) === 1
        && preg_match('/id="pe-panel-look"[^>]*tabindex="0" hidden>/', $editVitrine) === 1
        && preg_match('/id="pe-panel-konto"[^>]*tabindex="0" hidden>/', $editVitrine) === 1
        && preg_match('/id="pe-tab-konto"[^>]*aria-selected="true"[^>]*tabindex="0"/', $editKonto) === 1
        && preg_match('/id="pe-panel-konto"[^>]*tabindex="0">/', $editKonto) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*tabindex="0" hidden>/', $editKonto) === 1
        && preg_match('/id="pe-panel-look"[^>]*tabindex="0" hidden>/', $editKonto) === 1);
    st_check('Unbekannter Reiter fällt auf Look zurück',
        preg_match('/id="pe-tab-look"[^>]*aria-selected="true"[^>]*tabindex="0"/', $editBadTab) === 1
        && preg_match('/id="pe-panel-look"[^>]*tabindex="0">/', $editBadTab) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*tabindex="0" hidden>/', $editBadTab) === 1);
    $avatarKeepTab = $clientA->postForm('/profile.php', ['action' => 'avatar', 'preset' => 'c1', 'editor_tab' => 'vitrine']);
    $avatarBadTab = $clientA->postForm('/profile.php', ['action' => 'avatar', 'preset' => 'c1', 'editor_tab' => 'shop']);
    st_check('Formular im Reiter Vitrine leitet dorthin zurück, ungültiger Reiter auf Look',
        $avatarKeepTab['code'] === 200
        && preg_match('/id="pe-tab-vitrine"[^>]*aria-selected="true"[^>]*tabindex="0"/', $avatarKeepTab['body']) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*tabindex="0">/', $avatarKeepTab['body']) === 1
        && $avatarBadTab['code'] === 200
        && preg_match('/id="pe-tab-look"[^>]*aria-selected="true"[^>]*tabindex="0"/', $avatarBadTab['body']) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*tabindex="0" hidden>/', $avatarBadTab['body']) === 1);
    st_check('Einstellungsformulare sind nicht mehr im Profil',
        !str_contains($profile, 'value="delete_account"')
        && !str_contains($profile, 'value="newsletter"')
        && !str_contains($profile, 'value="password"'));
    $shopHtml = $clientA->request('GET', '/shop.php?tab=hints')['body'];
    st_check('Shop zeigt Tipp-Pakete', str_contains($shopHtml, '1 Tipp') && str_contains($shopHtml, 'Tipp-Marken'));
    $styleHtml = $clientA->request('GET', '/shop.php?tab=style')['body'];
    $vitrineShopCard = st_shop_card($styleHtml, 'vitrine_gold');
    st_check('Shop zeigt die Vitrinen-Stile mit Vorschau und Preis',
        str_contains($styleHtml, 'Vitrinen-Stile')
        && str_contains($styleHtml, 'id="item-vitrine_glass"') && $vitrineShopCard !== ''
        && str_contains($styleHtml, 'id="item-vitrine_neon"')
        && str_contains($vitrineShopCard, 'vitrine-preview vitrine-gold')
        && substr_count($vitrineShopCard, 'vitrine-preview-tile') === 3
        && str_contains($vitrineShopCard, 'Gold-Vitrine')
        && str_contains($vitrineShopCard, 'ab Level 22'),
        $vitrineShopCard === '' ? 'Karte fehlt' : $vitrineShopCard);
    st_check('Shop zeigt Set-Karten mit Ersparnis',
        str_contains($styleHtml, 'id="set-set_copper"')
        && str_contains($styleHtml, 'Kupfer-Set')
        && str_contains($styleHtml, 'Du sparst'));
    st_check('Shop zeigt das Rosé-Set ohne Einzelkarten seiner Teile',
        str_contains($styleHtml, 'id="set-set_rose"')
        && str_contains($styleHtml, 'Rosé-Set')
        && str_contains($styleHtml, 'nur im Set')
        && str_contains($styleHtml, 'Nur im Set')
        && !str_contains($styleHtml, 'id="item-avatar_rose"')
        && !str_contains($styleHtml, 'id="item-frame_rose"')
        && !str_contains($styleHtml, 'id="item-theme_rose"')
        && !str_contains($styleHtml, 'id="item-effect_rose"'));
    $roseCardHtml = st_shop_card($styleHtml, 'set_rose', 'set-');
    st_check('Rosé-Set verspricht keinen Rabatt auf unverkäufliche Teile',
        $roseCardHtml !== ''
        && str_contains($roseCardHtml, 'Nur komplett erhältlich')
        && !str_contains($roseCardHtml, 'Du sparst')
        && !str_contains($roseCardHtml, 'günstiger'));
    $rosesCardHtml = st_shop_card($styleHtml, 'set_roses', 'set-');
    st_check('Shop zeigt das Rosen-Set ab Level 30 mit Blumen-Teilen',
        str_contains($styleHtml, 'id="set-set_roses"')
        && str_contains($styleHtml, 'Rosen-Set')
        && $rosesCardHtml !== ''
        && str_contains($rosesCardHtml, 'ab Level 30')
        && str_contains($rosesCardHtml, 'Nur komplett erhältlich')
        && str_contains($rosesCardHtml, 'Rosen-Glanz')
        && str_contains($rosesCardHtml, 'Rosen-Rahmen')
        && str_contains($rosesCardHtml, 'Rosengarten')
        && str_contains($rosesCardHtml, 'Rosenrot')
        && !str_contains($styleHtml, 'id="item-avatar_roses"')
        && !str_contains($styleHtml, 'id="item-frame_roses"')
        && !str_contains($styleHtml, 'id="item-theme_roses"')
        && !str_contains($styleHtml, 'id="item-effect_roses"'));
    st_check('Shop zeigt verdiente Belohnungen getrennt vom Verkauf',
        str_contains($styleHtml, 'Verdiente Belohnungen')
        && str_contains($styleHtml, 'Röhren-Pilot')
        && str_contains($styleHtml, 'id="item-frame_flappy_boss"')
        && !str_contains($styleHtml, 'name="item" value="frame_flappy_boss"'));
    $earnedAll = store_all_earned_cosmetics();
    $missingRewardCards = [];
    foreach ($earnedAll as $earnedKey => $earnedItem) {
        if (!str_contains($styleHtml, 'id="item-' . $earnedKey . '"')) $missingRewardCards[] = (string)$earnedKey;
    }
    st_check('Shop listet jede verdiente Belohnung',
        count($earnedAll) >= 25 && $missingRewardCards === []);
    $missingRewardLinks = [];
    $gameRewardCount = 0;
    foreach ($earnedAll as $earnedKey => $earnedItem) {
        $earnedKey = (string)$earnedKey;
        $earnedGame = (string)($earnedItem['game_key'] ?? '');
        if ($earnedGame === '') continue;
        $gameRewardCount++;
        if (!str_contains($styleHtml, 'shop.php?tab=looks&amp;game=' . $earnedGame . '#item-' . $earnedKey)) {
            $missingRewardLinks[] = $earnedKey;
        }
    }
    st_check('Shop verlinkt jeden verdienten Spiel-Look zur Looks-Seite',
        $gameRewardCount >= 25 && $missingRewardLinks === []
        && str_contains($styleHtml, 'aria-label="Looks ansehen: '));
    $achResponse = $clientA->request('GET', '/achievements.php');
    $achPage = $achResponse['body'];
    $missingAchievementLinks = [];
    $achievementRewardCount = 0;
    $seasonRewardCount = 0;
    foreach ($earnedAll as $earnedKey => $earnedItem) {
        $earnedKey = (string)$earnedKey;
        // Saison-Looks hängen an keiner Erfolgskarte; sie werden über
        // Tages-Serie oder Saison-Aktionen verdient.
        if ((string)($earnedItem['unlock_achievement'] ?? '') === '') {
            if ((string)($earnedItem['season'] ?? '') !== '') $seasonRewardCount++;
            continue;
        }
        $achievementRewardCount++;
        $earnedGame = (string)($earnedItem['game_key'] ?? '');
        $expectedHref = $earnedGame !== ''
            ? 'shop.php?tab=looks&amp;game=' . $earnedGame . '#item-' . $earnedKey
            : 'shop.php?tab=style#item-' . $earnedKey;
        if (!str_contains($achPage, $expectedHref)) $missingAchievementLinks[] = $earnedKey;
    }
    st_check('Erfolgskarten verlinken jede Kosmetik-Belohnung',
        $achResponse['code'] === 200
        && str_contains($achPage, 'id="achievements"')
        && $achievementRewardCount >= 30
        && $missingAchievementLinks === []
        && str_contains($achPage, '<a class="ach-reward"')
        && str_contains($achPage, 'Meister-Blöcke'));
    st_check('Saison-Looks erscheinen nicht als Erfolgsbelohnung',
        $seasonRewardCount === 9 && !str_contains($achPage, 'Frost-Karten') && !str_contains($achPage, 'Strandbrett'));
    st_check('Lebenszeitpunkte bleiben nach Ausgaben unverändert', (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$a['id']]) === 10000);
    $unownedAvatar = $clientA->postForm('/profile.php', ['action' => 'avatar', 'preset' => 'c2']);
    st_check('Profilformular weist ungekaufte Avatarfarbe ab',
        str_contains($unownedAvatar['body'], 'besitzt du noch nicht')
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$a['id']]) === 'c1');

    // -------------------------------------------------------------- 6b. Lieblingsspiel-Pin
    $r = store_buy_entitlement(st_fetch($a['id']), 'showcase_pin');
    st_check('Lieblingsspiel-Pin gekauft und ausgerüstet', !empty($r['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "showcase"', [$a['id']]) === 'showcase_pin');

    $r = store_set_showcase_game((int)$low['id'], (int)$connectFour['id']);
    st_check('Lieblingsspiel ohne Pin abgelehnt', empty($r['ok']));

    $r = store_set_showcase_game((int)$a['id'], 999999);
    st_check('Unbekanntes Lieblingsspiel abgelehnt', empty($r['ok']) && store_showcase_game_id((int)$a['id']) === 0);

    $pick = $clientA->postForm('/profile.php', ['action' => 'showcase', 'game_id' => (int)$connectFour['id']]);
    st_check('Lieblingsspiel im Profil gespeichert', $pick['code'] === 200
        && str_contains($pick['body'], 'Lieblingsspiel gespeichert')
        && store_showcase_game_id((int)$a['id']) === (int)$connectFour['id']);

    $profile = $clientA->request('GET', '/profile.php')['body'];
    st_check('Profil zeigt Pin und Auswahl', str_contains($profile, 'profile-pin')
        && str_contains($profile, 'name="game_id"')
        && str_contains($profile, 'id="showcase-game"')
        && preg_match('/<option value="' . (int)$connectFour['id'] . '" selected/', $profile) === 1);
    $previewStart = strpos($profile, '<section class="pe-preview-profile"');
    $previewEnd = $previewStart !== false ? strpos($profile, '</section>', $previewStart) : false;
    $previewPinHtml = ($previewStart !== false && $previewEnd !== false) ? substr($profile, $previewStart, $previewEnd - $previewStart + 10) : '';
    st_check('Vorschau zeigt den Lieblingsspiel-Pin mit dem gewählten Spiel statt eines Links',
        $previewPinHtml !== ''
        && !str_contains($previewPinHtml, 'data-preview-pin-row hidden')
        && str_contains($previewPinHtml, 'data-preview-pin-name="' . e((string)$connectFour['name']) . '"')
        && str_contains($previewPinHtml, '<span class="profile-pin pe-pv-pin">')
        && str_contains($previewPinHtml, '<span data-preview-pin-text>' . e((string)$connectFour['name']) . '</span>')
        && str_contains($profile, 'id="showcase-game" name="game_id" data-preview-pin-select')
        && preg_match('/<option value="' . (int)$connectFour['id'] . '" selected/', $profile) === 1
        && !str_contains($previewPinHtml, '<a '),
        $previewPinHtml);

    $gamesPage = $clientA->request('GET', '/games.php')['body'];
    st_check('Spiele-Seite zeigt Lieblingsspiel oben', str_contains($gamesPage, 'pinned-game-kicker')
        && str_contains($gamesPage, 'Dein Lieblingsspiel'));

    $auto = $clientA->postForm('/profile.php', ['action' => 'showcase', 'game_id' => 0]);
    st_check('Lieblingsspiel wieder auf automatisch', $auto['code'] === 200
        && store_showcase_game_id((int)$a['id']) === 0);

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

    // -------------------------------------------------------------- 7b. Sudoku nicht mehr in der Daily
    // Sudoku ist aus der Täglichen Challenge entfernt: kein Katalog-Eintrag,
    // kein Start und keine Tagesrangliste mehr.
    st_check('Sudoku ist nicht in der Tages-Challenge',
        !isset(daily_games()['sudoku']) && daily_config('sudoku') === null);
    $dailyStartA = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'daily' => true]);
    st_check('Daily-Start für Sudoku wird abgelehnt', empty($dailyStartA['ok'])
        && (int)($dailyStartA['__status'] ?? 0) === 400
        && str_contains((string)($dailyStartA['error'] ?? ''), 'keine Tages-Challenge'));
    $dailyApiA = $clientA->api('GET', '/api/daily.php?game_key=sudoku');
    st_check('Daily-API kennt Sudoku nicht mehr', empty($dailyApiA['ok'])
        && (int)($dailyApiA['__status'] ?? 0) === 400);
    $dailyPageA = $clientA->request('GET', '/daily.php')['body'];
    st_check('Daily-Übersicht führt Sudoku nicht mehr', !str_contains($dailyPageA, 'daily.php?game=sudoku'));
    $dailyRedirect = $clientA->request('GET', '/daily.php?game=sudoku', null, false, false);
    st_check('Daily-Adresse für Sudoku leitet zur Spielseite', (int)$dailyRedirect['code'] === 302
        && str_contains((string)$dailyRedirect['location'], 'games/sudoku/'));
    $dailyListA = $clientA->api('GET', '/api/daily.php');
    st_check('Daily-Liste enthält Sudoku nicht',
        !in_array('sudoku', array_column((array)($dailyListA['games'] ?? []), 'game_key'), true));

    // -------------------------------------------------------------- 8. Premium-Spiel
    dbq('UPDATE games SET is_premium = 1, unlock_price = 1200, unlock_min_level = 1 WHERE id = ?', [$g2048['id']]);
    $b = st_user('b', 5000, 1);
    $createdIds[] = $b['id'];
    $clientB = new StoreClient($baseUrl);
    st_check('Login Testkonto B', $clientB->login($b['username'], $b['password']), $clientB->error());

    // Premium-Spiele bleiben in allen Daily-Oberflächen sichtbar. Nur der
    // Start ist ohne Freischaltung gesperrt; Besitzer spielen normal mit.
    $blockfill = db_row('SELECT * FROM games WHERE game_key = "blockfill"');
    st_check('Blockfill-Zeile für Daily-Premiumtest vorhanden', $blockfill !== null);
    dbq('UPDATE games SET is_premium = 1, unlock_price = 100, unlock_min_level = 1 WHERE id = ?', [(int)$blockfill['id']]);
    dbq('DELETE FROM daily_challenges WHERE challenge_date = ? AND game_key = "blockfill"', [daily_today()]);
    $premiumDailyPage = $clientA->request('GET', '/daily.php')['body'];
    $premiumDailyApi = $clientB->api('GET', '/api/daily.php?game_key=blockfill');
    $premiumDailyEntry = null;
    foreach (($premiumDailyApi['games'] ?? []) as $entry) {
        if (($entry['game_key'] ?? '') === 'blockfill') $premiumDailyEntry = $entry;
    }
    st_check('Premium-Spiel bleibt in Daily-Tabs', str_contains($premiumDailyPage, 'daily.php?game=blockfill'));
    st_check('Premium-Spiel bleibt in Daily-API', is_array($premiumDailyEntry)
        && !empty($premiumDailyEntry['premium']) && !empty($premiumDailyEntry['locked'])
        && (int)($premiumDailyEntry['unlock_price'] ?? 0) === 100);
    st_check('Premium-Spiel legt Tages-Challenge an', (int)db_val(
        'SELECT COUNT(*) FROM daily_challenges WHERE challenge_date = ? AND game_key = "blockfill"', [daily_today()]
    ) === 1 && isset(daily_games()['blockfill']));

    $premiumDailyLockedPage = $clientB->request('GET', '/daily.php?game=blockfill')['body'];
    st_check('Daily-Seite zeigt Premium-Sperre mit Preis, Level und Guthaben',
        str_contains($premiumDailyLockedPage, 'Premium-Spiel:')
        && str_contains($premiumDailyLockedPage, 'id="daily-unlock"')
        && str_contains($premiumDailyLockedPage, 'name="action" value="buy_daily"')
        && str_contains($premiumDailyLockedPage, '100 Punkte')
        && str_contains($premiumDailyLockedPage, 'Mindestlevel')
        && str_contains($premiumDailyLockedPage, 'Dein Level: 1')
        && str_contains($premiumDailyLockedPage, 'Dein Guthaben')
        && str_contains($premiumDailyLockedPage, '5.000 Punkte')
        && !str_contains($premiumDailyLockedPage, 'Jetzt spielen'));
    $premiumDash = $clientB->request('GET', '/dashboard.php')['body'];
    st_check('Dashboard zeigt Premium-Daily mit Daily-Freischaltung',
        preg_match('~Blockfill.{0,900}?games/blockfill/\?daily=1~su', $premiumDash) === 1);

    $lockedDailyStart = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'blockfill', 'daily' => true]);
    st_check('Daily-Start ohne Freischaltung gesperrt', empty($lockedDailyStart['ok'])
        && (int)($lockedDailyStart['__status'] ?? 0) === 403
        && str_contains((string)($lockedDailyStart['error'] ?? ''), 'freigeschaltet'));

    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "game", 0, NOW())',
        [$b['id'], 'game:' . $blockfill['id']]
    );
    $unlockedDailyPage = $clientB->request('GET', '/daily.php?game=blockfill')['body'];
    st_check('Daily-Seite bietet nach Freischaltung den Start',
        str_contains($unlockedDailyPage, '?daily=1')
        && !str_contains($unlockedDailyPage, 'Jetzt freischalten'));
    $unlockedDailyStart = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'blockfill', 'daily' => true]);
    $unlockedDailyToken = (string)($unlockedDailyStart['token'] ?? '');
    st_check('Daily-Start mit Freischaltung erlaubt', !empty($unlockedDailyStart['ok'])
        && strlen($unlockedDailyToken) === 64, (string)($unlockedDailyStart['error'] ?? ''));
    dbq(
        'DELETE FROM daily_attempts WHERE challenge_date = ? AND game_key = "blockfill" AND user_id = ?',
        [daily_today(), $b['id']]
    );
    if ($unlockedDailyToken !== '') {
        dbq('DELETE FROM game_sessions WHERE token = ?', [$unlockedDailyToken]);
    }
    dbq('DELETE FROM user_entitlements WHERE user_id = ? AND item_key = ?', [$b['id'], 'game:' . $blockfill['id']]);
    dbq('UPDATE games SET is_premium = ?, unlock_price = ?, unlock_min_level = ? WHERE id = ?', [
        (int)$blockfill['is_premium'], (int)$blockfill['unlock_price'], (int)$blockfill['unlock_min_level'], (int)$blockfill['id'],
    ]);

    $premiumPage = $clientB->request('GET', '/games/2048/index.php')['body'];
    st_check('Premium-Spielseite zeigt Paywall', str_contains($premiumPage, 'Premium-Spiel') && str_contains($premiumPage, 'freischalten'));
    st_check('Premium-Spiel lädt keine Spiel-JS', !str_contains($premiumPage, 'games/2048/game.js'));
    $blocked = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'easy']);
    st_check('Direkter Start ohne Kauf ist gesperrt', empty($blocked['ok']) && (int)($blocked['__status'] ?? 0) === 403);
    $saveBlocked = $clientB->api('POST', '/api/save-game.php', ['game_key' => 'g2048', 'state' => ['x' => 1]]);
    $loadBlocked = $clientB->api('GET', '/api/load-game.php?game_key=g2048');
    st_check('Save/Load ohne Kauf ist gesperrt', empty($saveBlocked['ok']) && empty($loadBlocked['ok'])
        && (int)($saveBlocked['__status'] ?? 0) === 403 && (int)($loadBlocked['__status'] ?? 0) === 403);

    // Rücksprungziele: nur projektinterne Pfade, keine fremden Hosts oder Ausbrüche.
    st_check('Rücksprungprüfung erlaubt interne Pfade',
        safe_redirect_path('games/2048/') === 'games/2048/'
        && safe_redirect_path('/profile.php?id=3') === 'profile.php?id=3');
    st_check('Rücksprungprüfung blockt fremde Ziele und Ausbrüche',
        safe_redirect_path('https://evil.example/') === null
        && safe_redirect_path('//evil.example/') === null
        && safe_redirect_path('games/../../login.php') === null
        && safe_redirect_path("games\\flappy") === null
        && safe_redirect_path("games/\x00flappy") === null);
    $_POST['redirect'] = ['games/2048/'];
    $arrayTarget = request_redirect_path();
    unset($_POST['redirect']);
    st_check('Rücksprungprüfung ignoriert Arrays', $arrayTarget === null);

    // Gast-Paywall: Der Anmelden-Button muss das Spiel als Rücksprungziel
    // mitnehmen – und der Login muss nach Erfolg (wie nach einem Fehlversuch)
    // wieder bei der Premium-Paywall des Spiels landen, nicht im Katalog.
    $guest = new StoreClient($baseUrl);
    $guestPaywall = $guest->request('GET', '/games/2048/index.php')['body'];
    st_check('Paywall-Login verlinkt das Spiel als Rücksprungziel',
        str_contains($guestPaywall, 'login.php?redirect=games%2F2048%2F')
        && !str_contains($guestPaywall, 'login.php?redirect=games.php'));
    $guestLogin = $guest->request('GET', '/login.php?redirect=games%2F2048%2F');
    st_check('Loginformular behält das Spiel als Ziel',
        preg_match('~name="redirect" value="games/2048/"~', $guestLogin['body']) === 1);
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $guestLogin['body'], $gm) === 1) {
        $wrongLogin = $guest->postForm('/login.php?redirect=games%2F2048%2F', [
            'csrf_token' => $gm[1],
            'identity'   => $b['username'],
            'password'   => 'FalschesPasswort1!',
        ]);
        st_check('Fehlversuch behält das Rücksprungziel',
            preg_match('~name="redirect" value="games/2048/"~', $wrongLogin['body']) === 1);

        $retryPage = $guest->request('GET', '/login.php?redirect=games%2F2048%2F');
        preg_match('/name="csrf_token" value="([^"]+)"/', $retryPage['body'], $rm);
        $loginBack = $guest->postForm('/login.php?redirect=games%2F2048%2F', [
            'csrf_token' => $rm[1] ?? '',
            'identity'   => $b['username'],
            'password'   => $b['password'],
            'redirect'   => 'games/2048/',
        ], false);
        st_check('Login leitet zum Spiel statt zum Katalog', (int)$loginBack['code'] === 302
            && str_ends_with($loginBack['location'], '/games/2048/'));
        $guestTarget = $guest->request('GET', '/games/2048/');
        st_check('Nach dem Login erscheint die Premium-Paywall des Spiels',
            (int)$guestTarget['code'] === 200
            && str_contains($guestTarget['body'], 'Premium-Spiel')
            && str_contains($guestTarget['body'], 'Dein Level:'));
    } else {
        st_check('Loginformular liefert CSRF-Token', false);
    }

    st_check('Paywall bietet Registrierung mit Spiel als Ziel',
        str_contains($guestPaywall, 'register.php?redirect=games%2F2048%2F'));
    st_check('Login verlinkt die Registrierung mit demselben Ziel',
        str_contains($guestLogin['body'], 'register.php?redirect=games%2F2048%2F'));

    // Registrierung: Das neue Konto muss nach dem Anlegen beim Spiel landen –
    // auch wenn die Validierung vorher einen Fehler zurück aufs Formular wirft.
    $newbie = new StoreClient($baseUrl);
    $regPage = $newbie->request('GET', '/register.php?redirect=games%2F2048%2F');
    st_check('Registrierungsformular behält das Spiel als Ziel',
        preg_match('~name="redirect" value="games/2048/"~', $regPage['body']) === 1
        && str_contains($regPage['body'], 'login.php?redirect=games%2F2048%2F'));
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $regPage['body'], $regm) === 1) {
        $regUsername = 'st_reg_' . substr(hash('sha256', random_bytes(6)), 0, 12);
        $regFields = [
            'csrf_token'       => $regm[1],
            'redirect'         => 'games/2048/',
            'username'         => $regUsername,
            'email'            => $regUsername . '@example.invalid',
            'birthdate'        => '1990-01-01',
            'password'         => STORE_TEST_PASSWORD,
            'password_confirm' => STORE_TEST_PASSWORD,
            'age_confirm'      => '1',
            'terms'            => '1',
        ];
        $badFields = $regFields;
        $badFields['password_confirm'] = 'AnderesPasswort1!';
        $badReg = $newbie->postForm('/register.php?redirect=games%2F2048%2F', $badFields);
        st_check('Fehlerhafte Registrierung behält das Rücksprungziel',
            preg_match('~name="redirect" value="games/2048/"~', $badReg['body']) === 1
            && (int)db_val('SELECT COUNT(*) FROM users WHERE username = ?', [$regUsername]) === 0);

        $regBack = $newbie->postForm('/register.php?redirect=games%2F2048%2F', $regFields, false);
        st_check('Registrierung leitet zum Spiel statt zum Dashboard', (int)$regBack['code'] === 302
            && str_ends_with($regBack['location'], '/games/2048/'));
        $registeredId = (int)db_val('SELECT id FROM users WHERE username = ?', [$regUsername]);
        if ($registeredId > 0) $createdIds[] = $registeredId;
        $regTarget = $newbie->request('GET', '/games/2048/');
        st_check('Nach der Registrierung erscheint die Premium-Paywall des Spiels',
            (int)$regTarget['code'] === 200
            && str_contains($regTarget['body'], 'Premium-Spiel')
            && preg_match('~Dein Level:\s*<strong>1</strong>~', $regTarget['body']) === 1);
    } else {
        st_check('Registrierungsformular liefert CSRF-Token', false);
    }

    $evil = new StoreClient($baseUrl);
    $evilPage = $evil->request('GET', '/login.php?redirect=%2F%2Fevil.example%2F');
    st_check('Externes Rücksprungziel wird verworfen',
        !str_contains($evilPage['body'], 'evil.example')
        && preg_match('~name="redirect" value=""~', $evilPage['body']) === 1);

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
        && substr_count((string)$buy['location'], '://') === 1
        && str_contains($buy['location'], '/games/2048/')
        && user_owns($b['id'], 'game:' . $g2048['id']));
    st_check('Premium-Kauf bucht Preis ab', st_balance($b['id']) === $balanceBefore - 1200);

    $openPage = $clientB->request('GET', '/games/2048/index.php')['body'];
    st_check('Premium-Spielseite nach Kauf geöffnet', !str_contains($openPage, 'Premium-Spiel') && str_contains($openPage, 'games/2048/game.js'));
    $started = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'easy']);
    st_check('Start nach Kauf erlaubt', !empty($started['ok']) && strlen((string)($started['token'] ?? '')) === 64);

    // Auch nach dem vorherigen Freischaltungs-Test bleibt der Daily-Start für
    // einen Nicht-Besitzer gesperrt (Flattervogel ist Premium).
    $daily = $clientB->api('POST', '/api/start-game.php', ['game_key' => 'flappy', 'daily' => true]);
    st_check('Daily-Start ohne Freischaltung bleibt gesperrt', empty($daily['ok'])
        && (int)($daily['__status'] ?? 0) === 403
        && str_contains((string)($daily['error'] ?? ''), 'freigeschaltet'));

    // -------------------------------------------------------------- 8b. Flattervogel
    // Produktentscheidung: Flattervogel ist Premium, kostet 1.000 Punkte und
    // verlangt Level 5. Die Werte kommen aus der Migration, nicht aus dem Test.
    st_check('Flattervogel ist als Premium-Spiel konfiguriert', (int)$flappy['is_premium'] === 1);
    st_check('Flattervogel kostet 1.000 Punkte', (int)$flappy['unlock_price'] === 1000);
    st_check('Flattervogel verlangt Level 5', (int)$flappy['unlock_min_level'] === 5);
    // Bestehende Installationen hatten Level 10: Die neue Migration muss den
    // vorhandenen Wert tatsächlich auf 5 senken.
    dbq('UPDATE games SET unlock_min_level = 10 WHERE id = ?', [$flappy['id']]);
    $runMigrationFile('migrate-store_3-flappy-level5.sql');
    st_check('Level-5-Migration senkt bestehendes Level 10 auf 5', (int)db_val(
        'SELECT unlock_min_level FROM games WHERE id = ?', [$flappy['id']]
    ) === 5);
    // Der Dump ist der Weg für frische Installationen (dev-db.php baselined
    // die Migrationen). Er muss dieselbe Produktkonfiguration enthalten.
    $dump = (string)file_get_contents(APP_ROOT . '/database/database.sql');
    st_check('database.sql setzt Flattervogel ebenfalls auf Premium', preg_match(
        "~UPDATE\\s+games\\s+SET\\s+is_premium\\s*=\\s*1,\\s*unlock_price\\s*=\\s*1000,\\s+unlock_min_level\\s*=\\s*5\\s+WHERE\\s+game_key\\s*=\\s*'flappy'~s",
        $dump
    ) === 1);
    st_check('database.sql enthält die Shop-Override-Tabelle',
        str_contains($dump, 'CREATE TABLE store_catalog_overrides')
        && str_contains($dump, 'fk_store_override_user'));

    $flappyKey = 'game:' . $flappy['id'];
    $flappyItem = store_item($flappyKey);
    st_check('Flattervogel steht mit Preis und Level im Shop', $flappyItem !== null
        && ($flappyItem['kind'] ?? '') === 'game'
        && (int)$flappyItem['price'] === 1000
        && (int)$flappyItem['min_level'] === 5);
    $flappyShop = $clientB->request('GET', '/shop.php?tab=games')['body'];
    st_check('Shop-Spiele-Tab zeigt Flattervogel mit Level-Sperre',
        str_contains($flappyShop, 'Flattervogel')
        && str_contains($flappyShop, '1.000')
        && str_contains($flappyShop, 'ab Level 5'));
    st_check('Shop-Spielkauf leitet zum Spiel', str_contains($flappyShop, 'name="next" value="game"'));
    st_check('Flattervogel bleibt in der Tages-Challenge', isset(daily_games()['flappy']));

    $flappyDailyPage = $clientB->request('GET', '/daily.php?game=flappy');
    st_check('Flattervogel-Daily ist ohne Freischaltung gesperrt',
        (int)$flappyDailyPage['code'] === 200
        && str_contains($flappyDailyPage['body'], 'Flattervogel')
        && str_contains($flappyDailyPage['body'], 'id="daily-unlock"')
        && str_contains($flappyDailyPage['body'], '1.000 Punkte')
        && str_contains($flappyDailyPage['body'], 'Dein Level: 1')
        && str_contains($flappyDailyPage['body'], 'Ab Level 5 freischalten')
        && preg_match('~<button[^>]*disabled[^>]*>\s*Ab Level 5~s', $flappyDailyPage['body']) === 1
        && !str_contains($flappyDailyPage['body'], 'Jetzt spielen'));

    st_check('Snake ist kostenlos und unterstützt den Boss-Modus',
        (int)$snake['is_premium'] === 0 && store_game_supports_boss($snake));
    $snakeBossItem = store_item('boss:' . $snake['id']);
    st_check('Snake-Boss kostet 500 Punkte ab Level 5', $snakeBossItem !== null
        && (int)$snakeBossItem['price'] === 500
        && (int)$snakeBossItem['min_level'] === 5);
    $snakePage = $clientB->request('GET', '/games/snake/')['body'];
    st_check('Snake-Boss ist ohne Kauf gesperrt',
        str_contains($snakePage, 'shop.php?tab=boss')
        && !str_contains($snakePage, 'data-diff="boss"'));
    st_check('Snake bleibt in der Tages-Challenge', isset(daily_games()['snake']));

    // Kompletter Kaufweg aus der Daily: Freischalten -> Paywall -> Kauf -> Daily.
    $flow = st_user('flappy_daily_flow', 5000, 5);
    $createdIds[] = $flow['id'];
    $clientFlow = new StoreClient($baseUrl);
    st_check('Login Testkonto Daily-Kaufweg', $clientFlow->login($flow['username'], $flow['password']), $clientFlow->error());
    $flowDaily = $clientFlow->request('GET', '/daily.php?game=flappy')['body'];
    st_check('Daily-Kaufkarte zeigt Preis, Level und Guthaben',
        str_contains($flowDaily, 'id="daily-unlock"')
        && str_contains($flowDaily, 'name="action" value="buy_daily"')
        && str_contains($flowDaily, '1.000 Punkte')
        && str_contains($flowDaily, 'Dein Level: 5')
        && str_contains($flowDaily, 'Dein Guthaben')
        && str_contains($flowDaily, '5.000 Punkte')
        && str_contains($flowDaily, 'Für 1.000 Punkte freischalten'));
    $flowDash = $clientFlow->request('GET', '/dashboard.php')['body'];
    st_check('Dashboard-Freischalten behält den Daily-Kontext',
        preg_match('~Flattervogel.{0,900}?games/flappy/\?daily=1~su', $flowDash) === 1);
    $flowPaywall = $clientFlow->request('GET', '/games/flappy/index.php?daily=1')['body'];
    st_check('Paywall behält das Daily-Ziel für den Kauf',
        str_contains($flowPaywall, 'name="next" value="daily"')
        && str_contains($flowPaywall, 'shop.php?tab=games&daily=1&game=flappy'));
    $flowShop = $clientFlow->request('GET', '/shop.php?tab=games&daily=1&game=flappy')['body'];
    st_check('Shop-Kauf behält das Daily-Ziel',
        preg_match('~name="item" value="' . preg_quote($flappyKey, '~') . '".{0,300}?name="next" value="daily"~s', $flowShop) === 1);
    $flowBuy = $clientFlow->postForm('/shop.php', [
        'action' => 'buy',
        'item'   => $flappyKey,
        'next'   => 'daily',
    ], false);
    st_check('Kauf leitet zur Tages-Challenge statt zum Spiel',
        (int)$flowBuy['code'] === 302
        && str_contains($flowBuy['location'], '/daily.php?game=flappy&unlocked=1'),
        'HTTP ' . $flowBuy['code'] . ', Ziel: ' . $flowBuy['location']);
    $flowAfter = $clientFlow->request('GET', '/daily.php?game=flappy&unlocked=1')['body'];
    st_check('Nach dem Kauf ist die Tages-Challenge startbar',
        user_owns($flow['id'], $flappyKey)
        && str_contains($flowAfter, 'Freischaltung erfolgreich')
        && str_contains($flowAfter, 'Jetzt spielen')
        && !str_contains($flowAfter, 'Jetzt freischalten'));

    // Direktkauf aus der Daily: kein Umweg über Paywall oder Shop.
    $direct = st_user('flappy_daily_direct', 5000, 5);
    $createdIds[] = $direct['id'];
    $clientDirect = new StoreClient($baseUrl);
    st_check('Login Testkonto Daily-Direktkauf', $clientDirect->login($direct['username'], $direct['password']), $clientDirect->error());
    $directDaily = $clientDirect->request('GET', '/daily.php?game=flappy');
    st_check('Daily-Kaufkarte ist direkt bedienbar',
        (int)$directDaily['code'] === 200
        && str_contains($directDaily['body'], 'id="daily-unlock"')
        && str_contains($directDaily['body'], 'name="action" value="buy_daily"')
        && str_contains($directDaily['body'], 'Dein Level: 5')
        && str_contains($directDaily['body'], 'Dein Guthaben')
        && str_contains($directDaily['body'], 'Für 1.000 Punkte freischalten'));

    $directNoCsrf = $clientDirect->postForm('/daily.php?game=flappy', [
        'action' => 'buy_daily',
        'game'   => 'flappy',
        'item'   => $flappyKey,
    ], false, false);
    st_check('Daily-Direktkauf ohne CSRF abgelehnt',
        (int)$directNoCsrf['code'] === 302
        && !user_owns($direct['id'], $flappyKey)
        && st_balance($direct['id']) === 5000);

    $directBuy = $clientDirect->postForm('/daily.php?game=flappy', [
        'action' => 'buy_daily',
        'game'   => 'flappy',
        'item'   => $flappyKey,
    ], false);
    st_check('Direkter Daily-Kauf leitet zur Daily zurück',
        (int)$directBuy['code'] === 302
        && str_contains($directBuy['location'], '/daily.php?game=flappy&unlocked=1'),
        'HTTP ' . $directBuy['code'] . ', Ziel: ' . $directBuy['location']);
    st_check('Direkter Daily-Kauf bucht genau 1.000 Punkte ab',
        user_owns($direct['id'], $flappyKey) && st_balance($direct['id']) === 4000);
    $directAfter = $clientDirect->request('GET', '/daily.php?game=flappy&unlocked=1')['body'];
    st_check('Nach direktem Kauf ist die Daily sofort startbar',
        str_contains($directAfter, 'freigeschaltet')
        && str_contains($directAfter, 'Jetzt spielen')
        && !str_contains($directAfter, 'id="daily-unlock"')
        && !str_contains($directAfter, 'Jetzt freischalten'));
    $directStart = $clientDirect->api('POST', '/api/flappy-start.php', ['daily' => true]);
    st_check('Nach direktem Kauf startet die Daily auch per API',
        !empty($directStart['ok']) && ($directStart['token'] ?? '') !== '',
        (string)($directStart['error'] ?? ''));

    // Echter neuer Rekord: vorher 2 Röhren gespeichert, jetzt 3 Röhren aus
    // einem deterministischen Seed-Replay. Der Server muss bests erhöhen und
    // personal_best melden.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", 2, 0, 0, 0, 0, 0, "{}", NOW())',
        [$direct['id'], (int)$flappy['id']]
    );
    $recordStart = $clientDirect->api('POST', '/api/flappy-start.php', ['difficulty' => 'medium']);
    $recordToken = (string)($recordStart['token'] ?? '');
    $recordFlaps = [23, 49, 75, 101, 127, 153, 179, 205, 231, 257, 283, 309, 335, 361, 387];
    if ($recordToken !== '') {
        dbq(
            'UPDATE game_sessions SET state_json = ?, started_at = started_at - INTERVAL 10 SECOND WHERE token = ?',
            [json_encode(['seed' => 2]), $recordToken]
        );
    }
    $recordSubmit = $clientDirect->api('POST', '/api/submit-score.php', [
        'token'  => $recordToken,
        'result' => ['flaps' => $recordFlaps],
    ]);
    st_check('Neuer Flattervogel-Rekord erhöht bests und meldet personal_best',
        ($recordSubmit['ok'] ?? false) === true
        && ($recordSubmit['personal_best'] ?? false) === true
        && (int)($recordSubmit['bests']['medium'] ?? 0) === 3,
        (string)($recordSubmit['error'] ?? ''));

    // Ein alter Spielstand darf ohne Freischaltung nicht als "Weiterspielen"
    // angeboten werden – sonst führt der Link nur zur Paywall.
    dbq('INSERT INTO game_saves (user_id, game_id, slot, state, updated_at) VALUES (?, ?, "auto", "{}", NOW())', [$b['id'], $flappy['id']]);
    $gamesPageB = $clientB->request('GET', '/games.php');
    st_check('Gesperrter Premium-Spielstand fehlt in "Weiterspielen"',
        (int)$gamesPageB['code'] === 200
        && str_contains($gamesPageB['body'], 'Spiele-Bibliothek')
        && !str_contains($gamesPageB['body'], 'Weiterspielen'));
    $dashPageB = $clientB->request('GET', '/dashboard.php');
    st_check('Gesperrter Premium-Spielstand fehlt in der Übersicht',
        (int)$dashPageB['code'] === 200
        && str_contains($dashPageB['body'], 'Dein Profil')
        && !str_contains($dashPageB['body'], '💾 Spielstände'));

    // Aufräum-Migration mit einem echten offenen Altversuch prüfen: Die
    // Migration wird als Datei ausgeführt, nicht als nachgebaute SQL-Kopie.
    $legacyToken = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, state_json, token, status, started_at)
         VALUES (?, ?, "medium", ?, ?, "active", NOW() - INTERVAL 10 SECOND)',
        [$b['id'], $flappy['id'], json_encode(['seed' => 123456, 'daily' => daily_today()]), $legacyToken]
    );
    $legacySessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at)
         VALUES (?, "flappy", ?, ?, NOW() - INTERVAL 10 SECOND)',
        [daily_today(), $b['id'], $legacySessionId]
    );

    // Zweiter Altversuch mit bereits vorhandener Wertung: Die Migration darf
    // diese Werte nicht auf 0 zurücksetzen, sondern nur den Versuch schließen.
    $legacyLowToken = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, state_json, token, status, started_at)
         VALUES (?, ?, "medium", ?, ?, "active", NOW() - INTERVAL 10 SECOND)',
        [$low['id'], $flappy['id'], json_encode(['seed' => 654321, 'daily' => daily_today()]), $legacyLowToken]
    );
    $legacyLowSessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at, score_value, points, detail_json)
         VALUES (?, "flappy", ?, ?, NOW() - INTERVAL 10 SECOND, 42, 7, ?)',
        [daily_today(), $low['id'], $legacyLowSessionId, json_encode(['legacy' => true])]
    );

    $runMigrationFile('migrate-store_2-close-premium-dailies.sql');

    $legacyAttempt = db_row(
        'SELECT finished_at, score_value, points, detail_json
           FROM daily_attempts
          WHERE challenge_date = ? AND game_key = "flappy" AND user_id = ?',
        [daily_today(), $b['id']]
    );
    $legacySession = db_row('SELECT status, finished_at FROM game_sessions WHERE id = ?', [$legacySessionId]);
    $legacyDetail = json_decode((string)($legacyAttempt['detail_json'] ?? ''), true);
    st_check('Aufräum-Migration schließt offenen Premium-Tagesversuch',
        !empty($legacyAttempt['finished_at'])
        && (int)($legacyAttempt['score_value'] ?? -1) === 0
        && (int)($legacyAttempt['points'] ?? -1) === 0
        && ($legacyDetail['closed'] ?? null) === 'premium');
    st_check('Aufräum-Migration beendet die zugehörige Session',
        ($legacySession['status'] ?? '') === 'finished' && !empty($legacySession['finished_at']));

    $legacyLowAttempt = db_row(
        'SELECT finished_at, score_value, points, detail_json
           FROM daily_attempts
          WHERE challenge_date = ? AND game_key = "flappy" AND user_id = ?',
        [daily_today(), $low['id']]
    );
    $legacyLowSession = db_row('SELECT status, finished_at FROM game_sessions WHERE id = ?', [$legacyLowSessionId]);
    $legacyLowDetail = json_decode((string)($legacyLowAttempt['detail_json'] ?? ''), true);
    st_check('Aufräum-Migration erhält vorhandene Wertung',
        !empty($legacyLowAttempt['finished_at'])
        && (int)($legacyLowAttempt['score_value'] ?? -1) === 42
        && (int)($legacyLowAttempt['points'] ?? -1) === 7
        && ($legacyLowDetail['legacy'] ?? null) === true);
    st_check('Aufräum-Migration beendet auch die zweite Session',
        ($legacyLowSession['status'] ?? '') === 'finished' && !empty($legacyLowSession['finished_at']));

    $firstFinishedAt = (string)$legacyAttempt['finished_at'];
    $runMigrationFile('migrate-store_2-close-premium-dailies.sql');
    st_check('Aufräum-Migration ist wiederholbar', (string)db_val(
        'SELECT finished_at FROM daily_attempts WHERE challenge_date = ? AND game_key = "flappy" AND user_id = ?',
        [daily_today(), $b['id']]
    ) === $firstFinishedAt);

    $c = st_user('flappy_low', 5000, 4);
    $createdIds[] = $c['id'];
    $clientC = new StoreClient($baseUrl);
    st_check('Login Testkonto Flattervogel (Level 4)', $clientC->login($c['username'], $c['password']), $clientC->error());

    $lowStart = $clientC->api('POST', '/api/flappy-start.php', ['difficulty' => 'medium']);
    st_check('Flattervogel-Start unter Level 5 gesperrt', empty($lowStart['ok'])
        && (int)($lowStart['__status'] ?? 0) === 403);
    $lowDaily = $clientC->api('POST', '/api/flappy-start.php', ['daily' => true]);
    st_check('Flattervogel-Tagesflug ist gesperrt', empty($lowDaily['ok'])
        && (int)($lowDaily['__status'] ?? 0) === 403);

    $lowPage = $clientC->request('GET', '/games/flappy/index.php')['body'];
    st_check('Flattervogel-Paywall nennt Preis und Mindestlevel',
        str_contains($lowPage, 'Premium-Spiel')
        && str_contains($lowPage, '1.000')
        && str_contains($lowPage, 'ab Level 5')
        && str_contains($lowPage, 'Dein Level:')
        && !str_contains($lowPage, 'games/flappy/game.js'));
    st_check('Flattervogel-Paywall sperrt den Kauf unter Level 5',
        str_contains($lowPage, 'Du brauchst <strong>Level 5</strong>')
        && str_contains($lowPage, 'Dir fehlt noch <strong>1 Level</strong>')
        && str_contains($lowPage, 'Ab Level 5 freischalten')
        && preg_match('~<button[^>]*disabled[^>]*>\s*Ab Level 5~s', $lowPage) === 1);

    $lowDailyPage = $clientC->request('GET', '/daily.php?game=flappy')['body'];
    st_check('Daily-Kaufkarte sperrt unter Level 5 mit sichtbarem Grund',
        str_contains($lowDailyPage, 'id="daily-unlock"')
        && str_contains($lowDailyPage, '1.000 Punkte')
        && str_contains($lowDailyPage, 'Dein Level: 4')
        && str_contains($lowDailyPage, 'Dein Guthaben')
        && str_contains($lowDailyPage, '5.000 Punkte')
        && str_contains($lowDailyPage, 'Ab Level 5 freischalten')
        && preg_match('~<button[^>]*disabled[^>]*>\s*Ab Level 5~s', $lowDailyPage) === 1
        && !str_contains($lowDailyPage, 'name="action" value="buy_daily"'));

    // Die Karte ist deaktiviert, aber ein manipulierter POST darf trotzdem
    // nichts kaufen: Level-Gate, kein Abgang, keine Freischaltung.
    $lowDirectBuy = $clientC->postForm('/daily.php?game=flappy', [
        'action' => 'buy_daily',
        'game'   => 'flappy',
        'item'   => $flappyKey,
    ], false);
    st_check('Blockierter Daily-Direktkauf wird serverseitig abgelehnt',
        (int)$lowDirectBuy['code'] === 302
        && str_contains($lowDirectBuy['location'], '/daily.php?game=flappy')
        && !str_contains($lowDirectBuy['location'], 'unlocked=1')
        && !user_owns($c['id'], $flappyKey)
        && st_balance($c['id']) === 5000,
        'HTTP ' . $lowDirectBuy['code'] . ', Ziel: ' . $lowDirectBuy['location']);
    $lowDirectPage = $clientC->request('GET', '/daily.php?game=flappy')['body'];
    st_check('Blockierter Daily-Direktkauf nennt den Level-Grund',
        str_contains($lowDirectPage, 'alert-error')
        && str_contains($lowDirectPage, 'Dafür brauchst du Level 5.')
        && str_contains($lowDirectPage, 'Ab Level 5 freischalten'));

    $lowBuy = store_buy_entitlement(st_fetch($c['id']), $flappyKey);
    st_check('Kauf unter Level 5 wird abgelehnt', empty($lowBuy['ok'])
        && str_contains((string)($lowBuy['error'] ?? ''), 'Level 5'));
    st_check('Kauf unter Level 5 bucht keine Punkte ab', st_spent($c['id']) === 0
        && !user_owns($c['id'], $flappyKey));

    // Level 5, aber zu wenig Guthaben: Der Level-Check darf den Preis-Check nicht ersetzen.
    dbq('UPDATE user_stats SET total_xp = ?, level = 5, total_points = 500 WHERE user_id = ?', [xp_for_level(5), $c['id']]);
    $poorPage = $clientC->request('GET', '/games/flappy/index.php')['body'];
    st_check('Paywall zeigt fehlende Punkte ab Level 5',
        str_contains($poorPage, 'Dir fehlen noch <strong>500 Punkte</strong>')
        && str_contains($poorPage, 'Zu wenig Punkte'));
    $poorDailyPage = $clientC->request('GET', '/daily.php?game=flappy')['body'];
    st_check('Daily-Kaufkarte zeigt fehlende Punkte ab Level 5',
        str_contains($poorDailyPage, 'id="daily-unlock"')
        && str_contains($poorDailyPage, 'Dein Level: 5')
        && str_contains($poorDailyPage, 'Dein Guthaben')
        && str_contains($poorDailyPage, '500 Punkte')
        && str_contains($poorDailyPage, 'Dir fehlen noch <strong>500 Punkte</strong>')
        && str_contains($poorDailyPage, 'Noch 500 Punkte nötig')
        && !str_contains($poorDailyPage, 'name="action" value="buy_daily"'));
    $poorBuy = store_buy_entitlement(st_fetch($c['id']), $flappyKey);
    st_check('Kauf mit zu wenig Punkten wird abgelehnt', empty($poorBuy['ok'])
        && str_contains((string)($poorBuy['error'] ?? ''), 'Nicht genug Punkte'));
    st_check('Fehlgeschlagener Kauf bucht keine Punkte ab', st_spent($c['id']) === 0
        && !user_owns($c['id'], $flappyKey));

    // Exakte Grenze: 999 Punkte reichen nicht, 1.000 schon.
    dbq('UPDATE user_stats SET total_points = 999 WHERE user_id = ?', [$c['id']]);
    $almostPage = $clientC->request('GET', '/games/flappy/index.php')['body'];
    st_check('Paywall nennt den letzten fehlenden Punkt im Singular',
        str_contains($almostPage, 'Dir fehlt noch <strong>1 Punkt</strong>'));
    $almostBuy = store_buy_entitlement(st_fetch($c['id']), $flappyKey);
    st_check('999 Punkte reichen für Flattervogel nicht', empty($almostBuy['ok'])
        && str_contains((string)($almostBuy['error'] ?? ''), 'Nicht genug Punkte'));
    st_check('Kauf mit 999 Punkten bucht nichts ab', st_spent($c['id']) === 0
        && !user_owns($c['id'], $flappyKey));

    dbq('UPDATE user_stats SET total_points = 1000 WHERE user_id = ?', [$c['id']]);
    $goodBuy = store_buy_entitlement(st_fetch($c['id']), $flappyKey);
    st_check('Kauf mit exakt 1.000 Punkten erfolgreich', !empty($goodBuy['ok'])
        && user_owns($c['id'], $flappyKey));
    st_check('Kauf bucht genau 1.000 Punkte ab', st_spent($c['id']) === 1000
        && st_balance($c['id']) === 0);

    $openFlappy = $clientC->request('GET', '/games/flappy/index.php')['body'];
    st_check('Flattervogel nach Kauf ohne Paywall', !str_contains($openFlappy, 'Premium-Spiel')
        && str_contains($openFlappy, 'games/flappy/game.js'));

    // Nach dem Kauf darf der vorhandene Spielstand wieder auftauchen.
    dbq('INSERT INTO game_saves (user_id, game_id, slot, state, updated_at) VALUES (?, ?, "auto", "{}", NOW())', [$c['id'], $flappy['id']]);
    $gamesPageC = $clientC->request('GET', '/games.php');
    st_check('Freigeschalteter Premium-Spielstand erscheint in "Weiterspielen"',
        (int)$gamesPageC['code'] === 200
        && str_contains($gamesPageC['body'], 'Weiterspielen')
        && str_contains($gamesPageC['body'], 'Flattervogel'));
    // Bestwerte kommen aus game_scores, nicht aus dem localStorage des Geräts.
    // Der folgende Wert steht für einen Rekord, der auf einem anderen Gerät
    // aufgestellt wurde und deshalb auch hier auftauchen muss.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "medium", 12, 0, 0, 0, 0, 0, "{}", NOW())',
        [$c['id'], (int)$flappy['id']]
    );
    $flappyBestPage = $clientC->request('GET', '/games/flappy/index.php')['body'];
    $flappyBestJson = [];
    if (preg_match('/data-bests="([^"]*)"/', $flappyBestPage, $bestMatch) === 1) {
        $flappyBestJson = json_decode(html_entity_decode($bestMatch[1], ENT_QUOTES), true) ?: [];
    }
    st_check('Flattervogel-Bestwert wird serverseitig auf die Spielseite geliefert',
        (int)($flappyBestJson['medium'] ?? 0) === 12);
    st_check('Flattervogel-Bestwert nennt die Schwierigkeitsstufe',
        str_contains($flappyBestPage, 'Bestwert · Mittel'));

    $flappyStartedAt = microtime(true);
    $flappyStart = $clientC->api('POST', '/api/flappy-start.php', ['difficulty' => 'medium']);
    $flappyToken = (string)($flappyStart['token'] ?? '');
    st_check('Flattervogel-Start nach Kauf erlaubt', !empty($flappyStart['ok'])
        && strlen($flappyToken) === 64);
    st_check('Flattervogel-Start liefert den Server-Bestwert',
        (int)($flappyStart['bests']['medium'] ?? 0) === 12);

    // Auch die Wertung muss für das bezahlte Premium-Spiel funktionieren.
    $flappyWait = 3.2 - (microtime(true) - $flappyStartedAt);
    if ($flappyWait > 0) usleep((int)ceil($flappyWait * 1000000));
    $flappySubmit = $clientC->api('POST', '/api/submit-score.php', [
        'token' => $flappyToken,
        'result' => ['flaps' => []],
    ]);
    st_check('Bezahlte Flattervogel-Runde wird gewertet', !empty($flappySubmit['ok'])
        && (int)($flappySubmit['points'] ?? 0) >= 1, (string)($flappySubmit['error'] ?? ''));
    st_check('Flattervogel-Wertung behält den serverseitigen Bestwert',
        (int)($flappySubmit['bests']['medium'] ?? 0) === 12
        && empty($flappySubmit['personal_best']));
    st_check('Flattervogel-Session ist abgeschlossen', (string)db_val(
        'SELECT status FROM game_sessions WHERE token = ?', [$flappyToken]
    ) === 'finished');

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
        && in_array((int)($unsupportedStart['__status'] ?? 0), [400, 403], true));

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

    // -------------------------------------------------------------- 10. Admin-Shop-Einstellungen
    $overrideKeys = ['frame_gold', 'hint_3', 'username_change'];
    $overrideBackup = [];
    foreach ($overrideKeys as $overrideKey) {
        $overrideBackup[$overrideKey] = db_row(
            'SELECT item_key, price, min_level, is_active, updated_by, updated_at
               FROM store_catalog_overrides WHERE item_key = ?',
            [$overrideKey]
        );
    }

    $adminUser = st_user('store_admin', 10000, 30, 'admin');
    $createdIds[] = $adminUser['id'];
    $clientAdmin = new StoreClient($baseUrl);
    st_check('Login Testadmin', $clientAdmin->login($adminUser['username'], $adminUser['password']), $clientAdmin->error());

    $adminPage = $clientAdmin->request('GET', '/admin/store.php');
    st_check('Admin-Shop-Seite erreichbar', (int)$adminPage['code'] === 200
        && str_contains($adminPage['body'], 'Shop-Einstellungen')
        && str_contains($adminPage['body'], 'Flattervogel')
        && str_contains($adminPage['body'], 'Polarlicht')
        && str_contains($adminPage['body'], 'Tipp-Pakete')
        && str_contains($adminPage['body'], 'Benutzername ändern')
        && str_contains($adminPage['body'], 'id="sets"')
        && str_contains($adminPage['body'], 'Kupfer-Set')
        && str_contains($adminPage['body'], 'Setpreis'));
    st_check('Admin-Shop kennzeichnet das Winter-Paket',
        str_contains($adminPage['body'], 'set_winter')
        && str_contains($adminPage['body'], 'Winter-Paket')
        && str_contains($adminPage['body'], 'Paket · 5 Spiele'));

    st_check('Admin-Shop zeigt neue Sets und Profil-Deko aus der Registry',
        str_contains($adminPage['body'], 'Profil-Deko')
        && str_contains($adminPage['body'], 'Tiefsee-Set')
        && str_contains($adminPage['body'], 'Uhrwerk-Set')
        && str_contains($adminPage['body'], 'Märchenwald-Set')
        && str_contains($adminPage['body'], 'decor_bonsai')
        && str_contains($adminPage['body'], 'decor_deepsea'));

    $guestAdmin = new StoreClient($baseUrl);
    $guestAdminPage = $guestAdmin->request('GET', '/admin/store.php', null, false, false);
    st_check('Shop-Einstellungen: Gast wird zum Login geleitet', (int)$guestAdminPage['code'] === 302
        && str_contains($guestAdminPage['location'], '/login.php'));

    $normalAdminPage = $clientA->request('GET', '/admin/store.php', null, false, false);
    st_check('Shop-Einstellungen: normaler Nutzer bekommt 403', (int)$normalAdminPage['code'] === 403);

    // Fehlende Migration: Spiele bleiben editierbar, Katalogformulare sind aus.
    if (db_table_exists('store_catalog_overrides')) {
        dbq('DROP TABLE IF EXISTS store_catalog_overrides_missing_test');
        dbq('RENAME TABLE store_catalog_overrides TO store_catalog_overrides_missing_test');
        try {
            $missingPage = $clientAdmin->request('GET', '/admin/store.php');
            st_check('Fehlende Migration zeigt Warnung und sperrt Katalogformulare',
                str_contains($missingPage['body'], 'store_catalog_overrides')
                && str_contains($missingPage['body'], 'fehlt')
                && preg_match('~name="price"[^>]*disabled~', $missingPage['body']) === 1);
            $missingSave = $clientAdmin->postForm('/admin/store.php', [
                'action' => 'save_item', 'item_key' => 'frame_gold',
                'price' => '555', 'min_level' => '9', 'is_active' => '1',
            ]);
            st_check('Katalog-Speichern ohne Migration abgelehnt',
                str_contains($missingSave['body'], 'Tabelle für Shop-Einstellungen fehlt'));
        } finally {
            dbq('RENAME TABLE store_catalog_overrides_missing_test TO store_catalog_overrides');
            store_clear_cache();
        }
    }

    $gameBefore = db_row(
        'SELECT is_premium, unlock_price, unlock_min_level, boss_enabled, boss_price, boss_min_level
           FROM games WHERE id = ?',
        [$g2048['id']]
    );
    $noCsrf = $clientAdmin->postForm('/admin/store.php', [
        'action'         => 'save_game',
        'game_id'        => $g2048['id'],
        'is_premium'     => '1',
        'unlock_price'   => '250',
        'unlock_min_level' => '3',
    ], false, false);
    $gameAfterCsrf = db_row('SELECT is_premium, unlock_price, unlock_min_level FROM games WHERE id = ?', [$g2048['id']]);
    st_check('Shop-Einstellungen: POST ohne CSRF abgelehnt', (int)$noCsrf['code'] === 302
        && (int)$gameAfterCsrf['is_premium'] === (int)$gameBefore['is_premium']
        && (int)$gameAfterCsrf['unlock_price'] === (int)$gameBefore['unlock_price']
        && (int)$gameAfterCsrf['unlock_min_level'] === (int)$gameBefore['unlock_min_level']);

    $badPrice = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => $g2048['id'],
        'is_premium' => '1', 'unlock_price' => '0', 'unlock_min_level' => '3',
    ]);
    st_check('Gesperrtes Spiel ohne Preis abgelehnt', str_contains($badPrice['body'], 'Preis ab 1 Punkt')
        && (int)db_val('SELECT unlock_price FROM games WHERE id = ?', [$g2048['id']]) === (int)$gameBefore['unlock_price']);

    $badLevel = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => $g2048['id'],
        'is_premium' => '1', 'unlock_price' => '250', 'unlock_min_level' => '1000',
    ]);
    st_check('Mindestlevel außerhalb 1–999 abgelehnt', str_contains($badLevel['body'], 'Mindestlevel')
        && (int)db_val('SELECT unlock_price FROM games WHERE id = ?', [$g2048['id']]) === (int)$gameBefore['unlock_price']);

    $unknownGame = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => '999999',
        'is_premium' => '1', 'unlock_price' => '250', 'unlock_min_level' => '3',
    ]);
    st_check('Unbekannte Spiel-ID abgelehnt', str_contains($unknownGame['body'], 'Spiel nicht gefunden')
        && (int)db_val('SELECT COUNT(*) FROM games WHERE id = ?', [999999]) === 0);

    $gameSave = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => $g2048['id'],
        'is_premium' => '1', 'unlock_price' => '250', 'unlock_min_level' => '3',
        'boss_enabled' => '1', 'boss_price' => '999', 'boss_min_level' => '2',
    ]);
    $updatedGame = db_row(
        'SELECT is_premium, unlock_price, unlock_min_level, boss_enabled, boss_price, boss_min_level
           FROM games WHERE id = ?',
        [$g2048['id']]
    );
    st_check('Admin speichert Spiel-Einstellungen', (int)$gameSave['code'] === 200
        && str_contains($gameSave['body'], 'Einstellungen gespeichert')
        && (int)$updatedGame['is_premium'] === 1
        && (int)$updatedGame['unlock_price'] === 250
        && (int)$updatedGame['unlock_min_level'] === 3);
    st_check('Nicht unterstützter Boss wird nicht aktiviert',
        (int)$updatedGame['boss_enabled'] === (int)$gameBefore['boss_enabled']
        && (int)$updatedGame['boss_price'] === (int)$gameBefore['boss_price']
        && (int)$updatedGame['boss_min_level'] === (int)$gameBefore['boss_min_level']);

    store_clear_cache();
    $gameItem = store_item('game:' . $g2048['id']);
    st_check('Spiel-Item nutzt Admin-Werte', $gameItem !== null
        && (int)$gameItem['price'] === 250 && (int)$gameItem['min_level'] === 3);

    $premiumShop = $clientC->request('GET', '/shop.php?tab=games')['body'];
    st_check('Admin-Preis erscheint im Shop', str_contains($premiumShop, '250')
        && str_contains($premiumShop, 'ab Level 3'));
    $premiumPaywall = $clientC->request('GET', '/games/2048/index.php')['body'];
    st_check('Paywall übernimmt Admin-Werte', str_contains($premiumPaywall, '250')
        && str_contains($premiumPaywall, 'ab Level 3'));
    $gameBuy = store_buy_entitlement(st_fetch($c['id']), 'game:' . $g2048['id']);
    st_check('Admin-Preis gilt für den Kauf', empty($gameBuy['ok'])
        && str_contains((string)($gameBuy['error'] ?? ''), 'Nicht genug Punkte')
        && !user_owns($c['id'], 'game:' . $g2048['id']));

    $bossSave = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => $sudoku['id'],
        'is_premium' => (string)(int)$sudoku['is_premium'],
        'unlock_price' => (string)(int)$sudoku['unlock_price'],
        'unlock_min_level' => (string)(int)$sudoku['unlock_min_level'],
        'boss_enabled' => '1', 'boss_price' => '333', 'boss_min_level' => '4',
    ]);
    $updatedBoss = db_row('SELECT boss_enabled, boss_price, boss_min_level FROM games WHERE id = ?', [$sudoku['id']]);
    st_check('Admin aktiviert Boss mit Preis und Level', (int)$bossSave['code'] === 200
        && str_contains($bossSave['body'], 'Einstellungen gespeichert')
        && (int)$updatedBoss['boss_enabled'] === 1
        && (int)$updatedBoss['boss_price'] === 333
        && (int)$updatedBoss['boss_min_level'] === 4);

    $badBossPrice = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => $sudoku['id'],
        'is_premium' => (string)(int)$sudoku['is_premium'],
        'unlock_price' => (string)(int)$sudoku['unlock_price'],
        'unlock_min_level' => (string)(int)$sudoku['unlock_min_level'],
        'boss_enabled' => '1', 'boss_price' => '0', 'boss_min_level' => '4',
    ]);
    st_check('Boss ohne Preis abgelehnt', str_contains($badBossPrice['body'], 'Boss-Preis')
        && (int)db_val('SELECT boss_price FROM games WHERE id = ?', [$sudoku['id']]) === 333);
    $badBossLevel = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => $sudoku['id'],
        'is_premium' => (string)(int)$sudoku['is_premium'],
        'unlock_price' => (string)(int)$sudoku['unlock_price'],
        'unlock_min_level' => (string)(int)$sudoku['unlock_min_level'],
        'boss_enabled' => '1', 'boss_price' => '333', 'boss_min_level' => '1000',
    ]);
    st_check('Boss-Mindestlevel außerhalb 1–999 abgelehnt', str_contains($badBossLevel['body'], 'Boss-Level')
        && (int)db_val('SELECT boss_min_level FROM games WHERE id = ?', [$sudoku['id']]) === 4);

    store_clear_cache();
    $bossItem = store_item('boss:' . $sudoku['id']);
    st_check('Boss-Item nutzt Admin-Werte', $bossItem !== null
        && (int)$bossItem['price'] === 333 && (int)$bossItem['min_level'] === 4);
    $bossShop = $clientC->request('GET', '/shop.php?tab=boss')['body'];
    st_check('Boss erscheint mit Admin-Preis im Shop', str_contains($bossShop, '333')
        && str_contains($bossShop, 'Sudoku'));

    // Ein gekaufter Boss bleibt nutzbar, auch wenn der Verkaufsstatus später
    // deaktiviert oder das Spiel auf Premium umgestellt wird.
    $bossOff = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => $sudoku['id'],
        'is_premium' => (string)(int)$sudoku['is_premium'],
        'unlock_price' => (string)(int)$sudoku['unlock_price'],
        'unlock_min_level' => (string)(int)$sudoku['unlock_min_level'],
        'boss_enabled' => '0', 'boss_price' => '0', 'boss_min_level' => '4',
    ]);
    st_check('Admin deaktiviert den Boss-Verkauf', (int)$bossOff['code'] === 200
        && (int)db_val('SELECT boss_enabled FROM games WHERE id = ?', [$sudoku['id']]) === 0
        && (int)db_val('SELECT boss_price FROM games WHERE id = ?', [$sudoku['id']]) === 0);
    store_clear_cache();
    $sudokuRow = db_row('SELECT * FROM games WHERE id = ?', [$sudoku['id']]);
    st_check('Gekaufter Boss bleibt nach Deaktivierung freigeschaltet',
        store_boss_unlocked((int)$a['id'], $sudokuRow));
    st_check('Nicht-Besitzer bleibt bei deaktiviertem Boss ausgesperrt',
        !store_boss_unlocked((int)$c['id'], $sudokuRow));
    $ownerBossShop = $clientA->request('GET', '/shop.php?tab=boss')['body'];
    st_check('Besitzer sieht deaktivierten Boss weiterhin im Shop',
        str_contains($ownerBossShop, 'id="item-boss:' . $sudoku['id'] . '"')
        && str_contains($ownerBossShop, 'Nicht im Verkauf'));
    $nonOwnerBossShop = $clientC->request('GET', '/shop.php?tab=boss')['body'];
    st_check('Nicht-Besitzer sieht deaktivierten Boss nicht im Shop',
        !str_contains($nonOwnerBossShop, 'id="item-boss:' . $sudoku['id'] . '"'));
    $bossOwnerPage = $clientA->request('GET', '/games/sudoku/index.php')['body'];
    st_check('Boss-Button bleibt für Besitzer sichtbar', str_contains($bossOwnerPage, 'data-diff="boss"'));
    $bossOwnerStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'difficulty' => 'boss']);
    st_check('Boss-Start bleibt für Besitzer erlaubt', !empty($bossOwnerStart['ok']));

    $premiumBoss = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_game', 'game_id' => $sudoku['id'],
        'is_premium' => '1', 'unlock_price' => '100', 'unlock_min_level' => '1',
        'boss_enabled' => '1', 'boss_price' => '333', 'boss_min_level' => '4',
    ]);
    st_check('Admin stellt Sudoku auf Premium um', (int)$premiumBoss['code'] === 200
        && (int)db_val('SELECT is_premium FROM games WHERE id = ?', [$sudoku['id']]) === 1);
    store_clear_cache();
    $sudokuRow = db_row('SELECT * FROM games WHERE id = ?', [$sudoku['id']]);
    st_check('Boss-Besitzer behält Zugang nach Premium-Umstellung',
        store_boss_unlocked((int)$a['id'], $sudokuRow));
    $premiumBossPage = $clientA->request('GET', '/games/sudoku/index.php')['body'];
    st_check('Premium-Umstellung zeigt dem Boss-Besitzer die Spielseite',
        str_contains($premiumBossPage, 'data-diff="boss"'));
    $premiumBossStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'difficulty' => 'boss']);
    $premiumBossToken = (string)($premiumBossStart['token'] ?? '');
    st_check('Boss-Start nach Premium-Umstellung erlaubt', !empty($premiumBossStart['ok'])
        && preg_match('/^[a-f0-9]{64}$/', $premiumBossToken) === 1);
    $premiumPuzzle = $clientA->api('POST', '/api/sudoku-puzzle.php', ['token' => $premiumBossToken]);
    st_check('Boss-Rätsel nach Premium-Umstellung ladbar', !empty($premiumPuzzle['ok'])
        && count($premiumPuzzle['puzzle'] ?? []) === 81, (string)($premiumPuzzle['error'] ?? ''));
    $premiumHint = $clientA->api('POST', '/api/sudoku-hint.php', [
        'token' => $premiumBossToken, 'board' => $premiumPuzzle['puzzle'] ?? [],
    ]);
    st_check('Boss-Tipp nach Premium-Umstellung erlaubt', !empty($premiumHint['ok']),
        (string)($premiumHint['error'] ?? ''));
    $premiumState = json_decode(
        (string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$premiumBossToken]), true
    );
    dbq('UPDATE game_sessions SET started_at = started_at - INTERVAL 30 SECOND WHERE token = ?', [$premiumBossToken]);
    $premiumSubmit = $clientA->api('POST', '/api/submit-score.php', [
        'token' => $premiumBossToken,
        'result' => ['grid' => array_map('intval', $premiumState['solution'] ?? [])],
    ]);
    st_check('Boss-Runde nach Premium-Umstellung wertbar', !empty($premiumSubmit['ok']),
        (string)($premiumSubmit['error'] ?? ''));
    $saveBoss = $clientA->api('POST', '/api/save-game.php', [
        'game_key' => 'sudoku', 'state' => ['boss_test' => 1],
    ]);
    $loadBoss = $clientA->api('GET', '/api/load-game.php?game_key=sudoku');
    st_check('Boss-Besitzer kann Spielstand speichern und laden',
        !empty($saveBoss['ok']) && !empty($loadBoss['ok']));
    $normalPremiumStart = $clientA->api('POST', '/api/start-game.php', ['game_key' => 'sudoku', 'difficulty' => 'easy']);
    st_check('Normaler Start bleibt trotz Boss-Kauf Premium-gesperrt', empty($normalPremiumStart['ok'])
        && (int)($normalPremiumStart['__status'] ?? 0) === 403);

    $cosmeticSave = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_item', 'item_key' => 'frame_gold',
        'price' => '555', 'min_level' => '9', 'is_active' => '1',
    ]);
    store_clear_cache();
    $frameItem = store_item('frame_gold');
    st_check('Admin speichert Kosmetik-Override', (int)$cosmeticSave['code'] === 200
        && str_contains($cosmeticSave['body'], 'Einstellungen gespeichert')
        && $frameItem !== null && (int)$frameItem['price'] === 555
        && (int)$frameItem['min_level'] === 9 && !empty($frameItem['is_active']));
    $cosmeticShop = $clientC->request('GET', '/shop.php?tab=style')['body'];
    st_check('Kosmetik-Preis erscheint im Shop', str_contains($cosmeticShop, 'id="item-frame_gold"')
        && str_contains($cosmeticShop, '555'));
    $adminCustom = $clientAdmin->request('GET', '/admin/store.php')['body'];
    st_check('Admin markiert Anpassung und bietet Reset', str_contains($adminCustom, 'angepasst')
        && str_contains($adminCustom, 'Standard'));

    $inactiveSave = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_item', 'item_key' => 'frame_gold',
        'price' => '555', 'min_level' => '9', 'is_active' => '0',
    ]);
    store_clear_cache();
    $inactiveItem = store_item('frame_gold');
    st_check('Deaktivierte Kosmetik ist nicht mehr im Verkauf', (int)$inactiveSave['code'] === 200
        && $inactiveItem !== null && empty($inactiveItem['is_active']));
    $inactiveBuy = store_buy_entitlement(st_fetch($c['id']), 'frame_gold');
    st_check('Kauf deaktivierter Kosmetik abgelehnt', empty($inactiveBuy['ok'])
        && str_contains((string)($inactiveBuy['error'] ?? ''), 'nicht im Verkauf'));
    $hiddenShop = $clientC->request('GET', '/shop.php?tab=style')['body'];
    st_check('Deaktivierte Kosmetik fehlt bei Nicht-Besitzern', !str_contains($hiddenShop, 'id="item-frame_gold"'));
    $unequipFrame = store_unequip_cosmetic(st_fetch($a['id']), 'avatar_frame');
    st_check('Besitzer kann Rahmen vor der Shop-Zustandsprüfung ablegen', !empty($unequipFrame['ok']));
    $ownerShop = $clientA->request('GET', '/shop.php?tab=style')['body'];
    st_check('Besitzer sieht deaktivierte Kosmetik weiterhin', str_contains($ownerShop, 'id="item-frame_gold"')
        && str_contains($ownerShop, 'Nicht im Verkauf'));
    $ownerFrameCard = st_shop_card($ownerShop, 'frame_gold');
    st_check('Gekauftes Cosmetic ist als Gekauft markiert',
        str_contains($ownerFrameCard, 'class="card shop-card is-owned"')
        && str_contains($ownerFrameCard, 'shop-card-state is-owned')
        && str_contains($ownerFrameCard, 'Gekauft'));

    $equipInactive = store_equip_cosmetic(st_fetch($a['id']), 'frame_gold');
    st_check('Besitzer kann deaktivierte Kosmetik weiter nutzen', !empty($equipInactive['ok'])
        && (string)db_val(
            'SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_frame"',
            [$a['id']]
        ) === 'frame_gold');
    $equippedShop = $clientA->request('GET', '/shop.php?tab=style')['body'];
    $equippedFrameCard = st_shop_card($equippedShop, 'frame_gold');
    st_check('Angelegtes Cosmetic ist als Angelegt markiert',
        str_contains($equippedFrameCard, 'class="card shop-card is-owned is-equipped"')
        && str_contains($equippedFrameCard, 'shop-card-state is-equipped')
        && str_contains($equippedFrameCard, 'Angelegt'));

    $resetCosmetic = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'reset_item', 'item_key' => 'frame_gold',
    ]);
    store_clear_cache();
    $resetFrame = store_item('frame_gold');
    st_check('Standard stellt Kosmetik zurück', (int)$resetCosmetic['code'] === 200
        && $resetFrame !== null && (int)$resetFrame['price'] === 700
        && (int)$resetFrame['min_level'] === 12 && !empty($resetFrame['is_active'])
        && (int)db_val('SELECT COUNT(*) FROM store_catalog_overrides WHERE item_key = ?', ['frame_gold']) === 0);

    $badItemPrice = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_item', 'item_key' => 'frame_gold',
        'price' => '0', 'min_level' => '9', 'is_active' => '1',
    ]);
    st_check('Katalogpreis unter 1 abgelehnt', str_contains($badItemPrice['body'], 'Preis (1–1.000.000)')
        && (int)db_val('SELECT COUNT(*) FROM store_catalog_overrides WHERE item_key = ?', ['frame_gold']) === 0);
    $badItemLevel = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_item', 'item_key' => 'frame_gold',
        'price' => '555', 'min_level' => '1000', 'is_active' => '1',
    ]);
    st_check('Katalog-Mindestlevel außerhalb 1–999 abgelehnt', str_contains($badItemLevel['body'], 'Mindestlevel')
        && (int)db_val('SELECT COUNT(*) FROM store_catalog_overrides WHERE item_key = ?', ['frame_gold']) === 0);

    $hintSave = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_item', 'item_key' => 'hint_3',
        'price' => '77', 'min_level' => '2', 'is_active' => '0',
    ]);
    store_clear_cache();
    $hintItem = store_item('hint_3');
    st_check('Tipp-Paket lässt sich deaktivieren', (int)$hintSave['code'] === 200
        && $hintItem !== null && (int)$hintItem['price'] === 77
        && (int)$hintItem['min_level'] === 2 && empty($hintItem['is_active']));
    $hintBuy = store_buy_consumable(st_fetch($a['id']), 'hint_3');
    st_check('Kauf deaktivierter Tipp-Pakete abgelehnt', empty($hintBuy['ok'])
        && str_contains((string)($hintBuy['error'] ?? ''), 'nicht im Verkauf'));
    $hintShop = $clientC->request('GET', '/shop.php?tab=hints')['body'];
    st_check('Deaktiviertes Tipp-Paket fehlt im Shop', !str_contains($hintShop, 'id="item-hint_3"'));
    $hintReset = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'reset_item', 'item_key' => 'hint_3',
    ]);
    store_clear_cache();
    $resetHint = store_item('hint_3');
    st_check('Standard stellt Tipp-Paket zurück', (int)$hintReset['code'] === 200
        && $resetHint !== null && (int)$resetHint['price'] === 120
        && (int)$resetHint['min_level'] === 4 && !empty($resetHint['is_active'])
        && (int)db_val('SELECT COUNT(*) FROM store_catalog_overrides WHERE item_key = ?', ['hint_3']) === 0);

    $unknownItem = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_item', 'item_key' => 'does_not_exist',
        'price' => '10', 'min_level' => '1', 'is_active' => '1',
    ]);
    st_check('Unbekannter Katalogschlüssel abgelehnt', str_contains($unknownItem['body'], 'nicht gefunden')
        && (int)db_val('SELECT COUNT(*) FROM store_catalog_overrides WHERE item_key = ?', ['does_not_exist']) === 0);

    // -------------------------------------------------------------- 10b. Benutzername ändern
    $servicePage = $clientAdmin->request('GET', '/admin/store.php')['body'];
    st_check('Admin-Shop zeigt Benutzername-Service', str_contains($servicePage, 'Benutzername ändern')
        && str_contains($servicePage, 'service_key')
        && str_contains($servicePage, 'name="price"'));

    $serviceSave = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_service', 'service_key' => 'username_change', 'price' => '333',
    ]);
    store_clear_cache();
    st_check('Admin speichert Benutzername-Preis', (int)$serviceSave['code'] === 200
        && str_contains($serviceSave['body'], 'Preis gespeichert')
        && store_username_change_price() === 333
        && (int)db_val('SELECT price FROM store_catalog_overrides WHERE item_key = ?', ['username_change']) === 333);

    $rename = st_user('rename', 1000, 5);
    $createdIds[] = $rename['id'];
    $clientRename = new StoreClient($baseUrl);
    st_check('Login Benutzername-Testkonto', $clientRename->login($rename['username'], $rename['password']), $clientRename->error());
    $renameProfile = $clientRename->request('GET', '/settings.php')['body'];
    st_check('Profil zeigt kostenlose erste Änderung', str_contains($renameProfile, 'id="username"')
        && str_contains($renameProfile, 'Deine erste Änderung ist')
        && str_contains($renameProfile, 'Kostenlos ändern')
        && str_contains($renameProfile, '333 Punkte'));

    $newName1 = 'rn_' . bin2hex(random_bytes(8));
    $wrongPassword = $clientRename->postForm('/settings.php', [
        'action' => 'username', 'new_username' => $newName1, 'current_password' => 'Falsch123!',
    ]);
    $renameRow = db_row('SELECT username, username_changes FROM users WHERE id = ?', [$rename['id']]);
    st_check('Falsches Passwort ändert den Namen nicht',
        str_contains($wrongPassword['body'], 'aktuelle Passwort ist falsch')
        && (string)$renameRow['username'] === $rename['username']
        && (int)$renameRow['username_changes'] === 0);

    $duplicateName = $clientRename->postForm('/settings.php', [
        'action' => 'username', 'new_username' => $a['username'], 'current_password' => $rename['password'],
    ]);
    $renameRow = db_row('SELECT username, username_changes FROM users WHERE id = ?', [$rename['id']]);
    st_check('Vergebener Benutzername wird ohne Verbrauch abgelehnt',
        str_contains($duplicateName['body'], 'bereits vergeben')
        && (string)$renameRow['username'] === $rename['username']
        && (int)$renameRow['username_changes'] === 0);

    $freeChange = $clientRename->postForm('/settings.php', [
        'action' => 'username', 'new_username' => $newName1, 'current_password' => $rename['password'],
    ]);
    $renameRow = db_row('SELECT username, username_changes FROM users WHERE id = ?', [$rename['id']]);
    st_check('Erste Benutzername-Änderung ist kostenlos', (int)$freeChange['code'] === 200
        && str_contains($freeChange['body'], 'kostenlose Änderung ist damit verbraucht')
        && (string)$renameRow['username'] === $newName1
        && (int)$renameRow['username_changes'] === 1
        && st_spent($rename['id']) === 0);
    $renameProfile = $clientRename->request('GET', '/settings.php')['body'];
    st_check('Profil zeigt verbrauchte kostenlose Änderung',
        str_contains($renameProfile, 'kostenlose Änderung ist verbraucht')
        && str_contains($renameProfile, 'Für 333 Punkte ändern'));

    $newName2 = 'r2_' . bin2hex(random_bytes(8));
    $gapBeforeRename = st_ledger_gap($rename['id']);
    $paidChange = $clientRename->postForm('/settings.php', [
        'action' => 'username', 'new_username' => $newName2, 'current_password' => $rename['password'],
    ]);
    $renameRow = db_row('SELECT username, username_changes FROM users WHERE id = ?', [$rename['id']]);
    st_check('Zweite Benutzername-Änderung kostet 333 Punkte', (int)$paidChange['code'] === 200
        && str_contains($paidChange['body'], '333 Punkte wurden abgebucht')
        && (string)$renameRow['username'] === $newName2
        && (int)$renameRow['username_changes'] === 2
        && st_spent($rename['id']) === 333
        && (int)db_val(
            'SELECT COUNT(*) FROM point_transactions WHERE user_id = ? AND delta = -333 AND reason LIKE ?',
            [$rename['id'], '%Benutzername ändern%']
        ) === 1);
    st_check('Punkte-Historie passt nach der Benutzername-Änderung zum Guthaben',
        st_ledger_gap($rename['id']) === $gapBeforeRename);

    $newLogin = new StoreClient($baseUrl);
    st_check('Login mit neuem Benutzernamen', $newLogin->login($newName2, $rename['password']), $newLogin->error());

    dbq('UPDATE user_stats SET points_spent = total_points WHERE user_id = ?', [$rename['id']]);
    $spentBeforePoor = st_spent($rename['id']);
    $newName3 = 'r3_' . bin2hex(random_bytes(8));
    $poorChange = $clientRename->postForm('/settings.php', [
        'action' => 'username', 'new_username' => $newName3, 'current_password' => $rename['password'],
    ]);
    $renameRow = db_row('SELECT username, username_changes FROM users WHERE id = ?', [$rename['id']]);
    st_check('Benutzername-Änderung ohne Guthaben abgelehnt',
        str_contains($poorChange['body'], 'Nicht genug Punkte')
        && (string)$renameRow['username'] === $newName2
        && (int)$renameRow['username_changes'] === 2
        && st_spent($rename['id']) === $spentBeforePoor);

    $serviceReset = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'reset_service', 'service_key' => 'username_change',
    ]);
    store_clear_cache();
    st_check('Standard stellt Benutzername-Preis zurück', (int)$serviceReset['code'] === 200
        && str_contains($serviceReset['body'], 'Standardpreis wiederhergestellt')
        && store_username_change_price() === 500
        && (int)db_val('SELECT COUNT(*) FROM store_catalog_overrides WHERE item_key = ?', ['username_change']) === 0);

    $badServicePrice = $clientAdmin->postForm('/admin/store.php', [
        'action' => 'save_service', 'service_key' => 'username_change', 'price' => '0',
    ]);
    st_check('Benutzername-Preis unter 1 abgelehnt', str_contains($badServicePrice['body'], 'Preis (1–1.000.000)')
        && (int)db_val('SELECT COUNT(*) FROM store_catalog_overrides WHERE item_key = ?', ['username_change']) === 0);

    // -------------------------------------------------------------- 11. Login und Kaskade
    $anonymous = new StoreClient($baseUrl);
    $anonymousStart = $anonymous->api('POST', '/api/start-game.php', ['game_key' => 'g2048', 'difficulty' => 'easy']);
    st_check('API ohne Login gesperrt', empty($anonymousStart['ok']) && (int)($anonymousStart['__status'] ?? 0) === 401);

    $deleteIds = $createdIds;
    st_delete_users($deleteIds);
    $left = 0;
    foreach ($deleteIds as $id) {
        $left += st_count('user_entitlements', $id);
        $left += st_count('user_cosmetic_equipment', $id);
        $left += st_count('user_showcase', $id);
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
    // Katalog-Overrides exakt auf den Stand vor dem Test zurücksetzen.
    if (isset($overrideBackup) && is_array($overrideBackup) && db_table_exists('store_catalog_overrides')) {
        foreach ($overrideBackup as $key => $row) {
            dbq('DELETE FROM store_catalog_overrides WHERE item_key = ?', [$key]);
            if ($row) {
                dbq(
                    'INSERT INTO store_catalog_overrides (item_key, price, min_level, is_active, updated_by, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [$row['item_key'], $row['price'], $row['min_level'], $row['is_active'], $row['updated_by'], $row['updated_at']]
                );
            }
        }
        store_clear_cache();
    }
    st_delete_users($createdIds);
}

echo "\n";
echo $failures === 0
    ? "Shop-Test: alle {$checks} Prüfungen bestanden.\n"
    : "Shop-Test: {$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
