<?php
/**
 * NEXUS Arcade – Gespeicherte Profil-Looks und Zufalls-Look
 * ============================================================================
 * Prüft die drei Look-Plätze (Alltag, Abend, Event) und den Zufalls-Look:
 *   - Migration und Tabellenstruktur (wiederholbar),
 *   - Speichern, Überschreiben, Anwenden und Trennung pro Nutzer,
 *   - erneute Besitzprüfung beim Anwenden (entfernte oder falsche Teile),
 *   - Zufalls-Look nutzt nur freie und gekaufte Profil-Teile, lässt Spiel-Looks,
 *     Vitrinen-Stil und gespeicherte Looks unverändert,
 *   - Profil-Editor, Formulare, CSRF-Schutz und Fehlermeldungen per HTTP.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/profile-looks-test.php [URL]
 *
 * Es werden ausschließlich Wegwerfkonten angelegt und am Ende gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('PROFILE_LOOKS_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/profile-looks-test.php');

const PL_TEST_PASSWORD = 'ProfileLooks123!';

$checks = 0;
$failures = 0;

function pl_check(string $label, bool $ok, string $detail = ''): void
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
final class ProfileLookClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_looks_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** @return array{code:int, body:string, url:string} */
    public function request(string $method, string $path, $body = null, bool $follow = true, bool $withCsrf = true): array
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : '', 'url' => $finalUrl];
    }

    public function postForm(string $path, array $fields, bool $follow = true, bool $withCsrf = true): array
    {
        return $this->request('POST', $path, $fields, $follow, $withCsrf);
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
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'], $mm)) {
            $this->lastError = 'Login fehlgeschlagen (Profil ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $mm[1];
        return true;
    }
}

/** @return array{id:int, username:string, password:string} */
function pl_user(string $tag): array
{
    $username = 'pl_' . substr(hash('sha256', $tag . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(PL_TEST_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$id]);
    return ['id' => $id, 'username' => $username, 'password' => PL_TEST_PASSWORD];
}

function pl_fetch(int $id): array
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

function pl_grant(int $userId, string $itemKey): void
{
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         VALUES (?, ?, "cosmetic", 0, NOW())',
        [$userId, $itemKey]
    );
    store_clear_cache();
}

function pl_equip(int $userId, string $itemKey): void
{
    $result = store_equip_cosmetic(pl_fetch($userId), $itemKey);
    if (empty($result['ok'])) {
        throw new RuntimeException('Ausrüsten fehlgeschlagen: ' . $itemKey . ' – ' . (string)($result['error'] ?? ''));
    }
}

function pl_free_avatar(int $userId, string $preset): void
{
    if (!in_array($preset, store_free_avatar_presets(), true)) {
        throw new InvalidArgumentException('Keine freie Avatarfarbe: ' . $preset);
    }
    dbq('UPDATE users SET avatar = ? WHERE id = ?', [$preset, $userId]);
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_color"', [$userId]);
    store_clear_cache();
}

function pl_set_pin_game(int $userId, int $gameId): void
{
    $result = store_set_showcase_game($userId, $gameId);
    if (empty($result['ok'])) {
        throw new RuntimeException('Lieblingsspiel nicht gesetzt: ' . (string)($result['error'] ?? ''));
    }
}

function pl_unequip(int $userId, string $slot): void
{
    $result = store_unequip_cosmetic(pl_fetch($userId), $slot);
    if (empty($result['ok'])) {
        throw new RuntimeException('Entfernen fehlgeschlagen: ' . $slot . ' – ' . (string)($result['error'] ?? ''));
    }
}

function pl_card_html(string $html, string $lookKey): string
{
    $needle = 'data-look-card="' . $lookKey . '"';
    $pos = strpos($html, $needle);
    if ($pos === false) return '';
    $start = strrpos(substr($html, 0, $pos), '<article');
    $end = strpos($html, '</article>', $pos);
    if ($start === false || $end === false) return '';
    return substr($html, $start, $end - $start + 10);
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

$staleWhere = 'username LIKE "pl\\_%" AND email LIKE "pl\\_%@example.invalid"';
$staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);
echo "  ℹ {$staleRemoved} Reste abgebrochener Läufe entfernt.\n";

$gameRows = dbq(
    'SELECT id, game_key, name FROM games WHERE is_active = 1 ORDER BY sort_order, id LIMIT 3'
)->fetchAll();
if (count($gameRows) < 2) {
    fwrite(STDERR, "Zu wenige aktive Spiele für den Look-Test.\n");
    exit(2);
}
$gameA = (int)$gameRows[0]['id'];
$gameAName = (string)$gameRows[0]['name'];
$gameB = (int)$gameRows[1]['id'];
$gameBName = (string)$gameRows[1]['name'];

foreach ([
    'avatar_polar', 'avatar_ocean', 'frame_gold', 'frame_neon', 'frame_silver',
    'theme_cosmos', 'theme_midnight', 'decor_bonsai', 'decor_telescope',
    'title_legend', 'title_tinkerer', 'effect_prism', 'effect_glow', 'showcase_pin',
    'trophy_showcase', 'vitrine_gold', 'g2048_tiles_candy',
] as $neededKey) {
    if (store_static_item($neededKey) === null) {
        fwrite(STDERR, "Katalog-Artikel fehlt: {$neededKey}\n");
        exit(2);
    }
}

try {
    // -------------------------------------------------------------- 1. Schema
    echo "\nSchema & Migration\n";
    $migrationOk = true;
    $migrationError = '';
    try {
        migration_run_file('migrate-profile-looks.sql');
        migration_run_file('migrate-profile-looks.sql');
    } catch (Throwable $e) {
        $migrationOk = false;
        $migrationError = $e->getMessage();
    }
    pl_check('Migration ist wiederholbar und Tabelle vorhanden',
        $migrationOk && store_profile_looks_ready(), $migrationError);
    $bannerMigrationOk = true;
    $bannerMigrationError = '';
    try {
        // Läuft in der Reihenfolge des Runners vor den Look-Migrationen; auf
        // bestehenden Tabellen trägt sie die Banner-Spalte nach.
        migration_run_file('migrate-profile-banner.sql');
        migration_run_file('migrate-profile-banner.sql');
    } catch (Throwable $e) {
        $bannerMigrationOk = false;
        $bannerMigrationError = $e->getMessage();
    }
    pl_check('Banner-Migration ist wiederholbar', $bannerMigrationOk, $bannerMigrationError);
    $lookColumns = dbq('SHOW COLUMNS FROM user_profile_looks')->fetchAll(PDO::FETCH_COLUMN);
    pl_check('Look-Tabelle hat die erwarteten Spalten',
        $lookColumns === [
            'user_id', 'look_key', 'avatar', 'avatar_frame', 'profile_theme', 'profile_banner', 'profile_decor',
            'title', 'name_effect', 'showcase', 'showcase_game_id', 'saved_at',
        ], implode(', ', $lookColumns));
    $previousMigrationOk = true;
    $previousMigrationError = '';
    try {
        migration_run_file('migrate-profile-look-previous.sql');
        migration_run_file('migrate-profile-look-previous.sql');
    } catch (Throwable $e) {
        $previousMigrationOk = false;
        $previousMigrationError = $e->getMessage();
    }
    pl_check('Migration für den vorherigen Look ist wiederholbar und Tabelle vorhanden',
        $previousMigrationOk && store_profile_look_previous_ready(), $previousMigrationError);
    $previousColumns = dbq('SHOW COLUMNS FROM user_profile_look_previous')->fetchAll(PDO::FETCH_COLUMN);
    pl_check('Tabelle für den vorherigen Look hat die erwarteten Spalten',
        $previousColumns === [
            'user_id', 'avatar', 'avatar_frame', 'profile_theme', 'profile_banner', 'profile_decor',
            'title', 'name_effect', 'showcase', 'showcase_game_id', 'saved_at',
        ], implode(', ', $previousColumns));
    pl_check('Drei feste Look-Plätze heißen Alltag, Abend und Event',
        array_keys(store_profile_look_slots()) === ['alltag', 'abend', 'event']
        && array_column(store_profile_look_slots(), 'label') === ['Alltag', 'Abend', 'Event']);
    pl_check('Look umfasst Avatar, sechs Kosmetik-Slots und Lieblingsspiel-Pin',
        store_profile_look_cosmetic_slots() === ['avatar_frame', 'profile_theme', 'profile_banner', 'profile_decor', 'title', 'name_effect']);

    // -------------------------------------------------------------- 2. Speichern & Anwenden
    echo "\nSpeichern und Anwenden\n";
    $a = pl_user('a');
    $createdIds[] = $a['id'];
    foreach ([
        'avatar_polar', 'avatar_ocean', 'frame_gold', 'frame_neon', 'frame_silver',
        'theme_cosmos', 'theme_midnight', 'banner_sudoku_boss', 'banner_flappy_boss',
        'decor_bonsai', 'decor_telescope',
        'title_legend', 'title_tinkerer', 'effect_prism', 'effect_glow', 'showcase_pin',
        'trophy_showcase', 'vitrine_gold', 'g2048_tiles_candy',
    ] as $key) {
        pl_grant($a['id'], $key);
    }

    // Look 1: gekaufte Avatarfarbe, alle sichtbaren Teile, Pin mit Spiel A.
    pl_equip($a['id'], 'avatar_polar');
    pl_equip($a['id'], 'frame_gold');
    pl_equip($a['id'], 'theme_cosmos');
    pl_equip($a['id'], 'banner_sudoku_boss');
    pl_equip($a['id'], 'decor_bonsai');
    pl_equip($a['id'], 'title_legend');
    pl_equip($a['id'], 'effect_prism');
    pl_equip($a['id'], 'showcase_pin');
    pl_set_pin_game($a['id'], $gameA);
    pl_equip($a['id'], 'vitrine_gold');
    pl_equip($a['id'], 'g2048_tiles_candy');

    $saveAlltag = store_profile_look_save($a['id'], 'alltag');
    pl_check('Alltag speichert den aktuellen Look',
        !empty($saveAlltag['ok'])
        && ($saveAlltag['message'] ?? '') === 'Look „Alltag“ gespeichert.'
        && ($saveAlltag['look'] ?? []) === [
            'avatar' => 'c1', 'avatar_frame' => 'frame_gold', 'profile_theme' => 'theme_cosmos',
            'profile_banner' => 'banner_sudoku_boss', 'profile_decor' => 'decor_bonsai',
            'title' => 'title_legend', 'name_effect' => 'effect_prism',
            'showcase' => true, 'showcase_game_id' => $gameA,
        ], json_encode($saveAlltag));
    $rowAlltag = db_row('SELECT * FROM user_profile_looks WHERE user_id = ? AND look_key = "alltag"', [$a['id']]);
    pl_check('Alltag steht vollständig in der Datenbank',
        is_array($rowAlltag)
        && (string)$rowAlltag['avatar'] === 'c1'
        && (string)$rowAlltag['avatar_frame'] === 'frame_gold'
        && (string)$rowAlltag['profile_theme'] === 'theme_cosmos'
        && (string)$rowAlltag['profile_banner'] === 'banner_sudoku_boss'
        && (string)$rowAlltag['profile_decor'] === 'decor_bonsai'
        && (string)$rowAlltag['title'] === 'title_legend'
        && (string)$rowAlltag['name_effect'] === 'effect_prism'
        && (int)$rowAlltag['showcase'] === 1
        && (int)$rowAlltag['showcase_game_id'] === $gameA
        && (string)$rowAlltag['saved_at'] !== '',
        json_encode($rowAlltag));

    // Look 2: andere Teile und Spiel B.
    pl_equip($a['id'], 'avatar_ocean');
    pl_equip($a['id'], 'frame_neon');
    pl_equip($a['id'], 'theme_midnight');
    pl_equip($a['id'], 'banner_flappy_boss');
    pl_equip($a['id'], 'decor_telescope');
    pl_equip($a['id'], 'title_tinkerer');
    pl_equip($a['id'], 'effect_glow');
    pl_set_pin_game($a['id'], $gameB);
    $saveAbend = store_profile_look_save($a['id'], 'abend');
    pl_check('Abend speichert den zweiten Look getrennt',
        !empty($saveAbend['ok'])
        && ($saveAbend['look']['avatar'] ?? '') === 'c3'
        && ($saveAbend['look']['showcase_game_id'] ?? 0) === $gameB
        && (string)db_val('SELECT avatar FROM user_profile_looks WHERE user_id = ? AND look_key = "alltag"', [$a['id']]) === 'c1');

    // Look 3: freie Avatarfarbe, keine Extras, Pin abgelegt.
    pl_free_avatar($a['id'], 'a2');
    foreach (['avatar_frame', 'profile_theme', 'profile_banner', 'profile_decor', 'title', 'name_effect', 'showcase'] as $slot) {
        pl_unequip($a['id'], $slot);
    }
    $saveEvent = store_profile_look_save($a['id'], 'event');
    pl_check('Event speichert freien Avatar ohne Extras und ohne Pin',
        !empty($saveEvent['ok'])
        && ($saveEvent['look'] ?? []) === [
            'avatar' => 'a2', 'avatar_frame' => '', 'profile_theme' => '', 'profile_banner' => '',
            'profile_decor' => '', 'title' => '', 'name_effect' => '',
            'showcase' => false, 'showcase_game_id' => 0,
        ], json_encode($saveEvent));
    $eventRow = db_row('SELECT * FROM user_profile_looks WHERE user_id = ? AND look_key = "event"', [$a['id']]);
    pl_check('Leerer Pin speichert kein Spiel',
        is_array($eventRow) && $eventRow['showcase_game_id'] === null);

    $allLooks = store_profile_looks($a['id']);
    pl_check('Look-Liste liefert alle drei Plätze in fester Reihenfolge',
        array_keys($allLooks) === ['alltag', 'abend', 'event']);

    // Aktuellen Look verstellen und Alltag wiederherstellen.
    pl_free_avatar($a['id'], 'a6');
    pl_equip($a['id'], 'frame_silver');
    pl_unequip($a['id'], 'profile_theme');
    pl_unequip($a['id'], 'showcase');
    $applyAlltag = store_profile_look_apply($a['id'], 'alltag');
    $equippedAlltag = store_equipped($a['id']);
    $userA = db_row('SELECT avatar FROM users WHERE id = ?', [$a['id']]);
    pl_check('Alltag anwenden stellt Avatar und alle Teile wieder her',
        !empty($applyAlltag['ok'])
        && ($applyAlltag['message'] ?? '') === 'Look „Alltag“ angewendet.'
        && (string)($userA['avatar'] ?? '') === 'c1'
        && ($equippedAlltag['avatar_color'] ?? '') === 'avatar_polar'
        && ($equippedAlltag['avatar_frame'] ?? '') === 'frame_gold'
        && ($equippedAlltag['profile_theme'] ?? '') === 'theme_cosmos'
        && ($equippedAlltag['profile_banner'] ?? '') === 'banner_sudoku_boss'
        && ($equippedAlltag['profile_decor'] ?? '') === 'decor_bonsai'
        && ($equippedAlltag['title'] ?? '') === 'title_legend'
        && ($equippedAlltag['name_effect'] ?? '') === 'effect_prism'
        && ($equippedAlltag['showcase'] ?? '') === 'showcase_pin',
        json_encode($equippedAlltag));
    pl_check('Anwenden stellt das gewählte Lieblingsspiel wieder her',
        store_showcase_game_id($a['id']) === $gameA);
    pl_check('Anwenden lässt Spiel-Looks und Vitrinen-Stil unverändert',
        ($equippedAlltag['g2048.tiles'] ?? '') === 'g2048_tiles_candy'
        && ($equippedAlltag['trophy_style'] ?? '') === 'vitrine_gold');

    $applyAbend = store_profile_look_apply($a['id'], 'abend');
    $equippedAbend = store_equipped($a['id']);
    pl_check('Abend anwenden stellt den zweiten Look samt Spiel B wieder her',
        !empty($applyAbend['ok'])
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$a['id']]) === 'c3'
        && ($equippedAbend['avatar_frame'] ?? '') === 'frame_neon'
        && ($equippedAbend['profile_theme'] ?? '') === 'theme_midnight'
        && ($equippedAbend['profile_banner'] ?? '') === 'banner_flappy_boss'
        && ($equippedAbend['profile_decor'] ?? '') === 'decor_telescope'
        && ($equippedAbend['title'] ?? '') === 'title_tinkerer'
        && ($equippedAbend['name_effect'] ?? '') === 'effect_glow'
        && store_showcase_game_id($a['id']) === $gameB,
        json_encode($equippedAbend));

    $applyEvent = store_profile_look_apply($a['id'], 'event');
    $equippedEvent = store_equipped($a['id']);
    $userA = db_row('SELECT avatar FROM users WHERE id = ?', [$a['id']]);
    pl_check('Event anwenden leert die Kosmetik-Slots und legt den Pin ab',
        !empty($applyEvent['ok'])
        && (string)($userA['avatar'] ?? '') === 'a2'
        && !isset($equippedEvent['avatar_color'])
        && !isset($equippedEvent['avatar_frame'])
        && !isset($equippedEvent['profile_theme'])
        && !isset($equippedEvent['profile_banner'])
        && !isset($equippedEvent['profile_decor'])
        && !isset($equippedEvent['title'])
        && !isset($equippedEvent['name_effect'])
        && !isset($equippedEvent['showcase'])
        && store_showcase_game_id($a['id']) === $gameB,
        json_encode($equippedEvent));
    pl_check('Event anwenden lässt Spiel-Looks und Vitrinen-Stil weiter unverändert',
        ($equippedEvent['g2048.tiles'] ?? '') === 'g2048_tiles_candy'
        && ($equippedEvent['trophy_style'] ?? '') === 'vitrine_gold');

    // Alltag überschreiben, Abend bleibt stehen.
    pl_free_avatar($a['id'], 'a3');
    pl_equip($a['id'], 'frame_silver');
    pl_unequip($a['id'], 'title');
    $beforeAbend = store_profile_look_get($a['id'], 'abend');
    $beforeEvent = store_profile_look_get($a['id'], 'event');
    $overwrite = store_profile_look_save($a['id'], 'alltag');
    $afterAbend = store_profile_look_get($a['id'], 'abend');
    $afterEvent = store_profile_look_get($a['id'], 'event');
    pl_check('Alltag überschreiben ändert die anderen Plätze nicht',
        !empty($overwrite['ok'])
        && $afterAbend === $beforeAbend
        && $afterEvent === $beforeEvent
        && ($overwrite['look']['avatar'] ?? '') === 'a3'
        && ($overwrite['look']['avatar_frame'] ?? '') === 'frame_silver'
        && ($overwrite['look']['profile_theme'] ?? '') === ''
        && ($overwrite['look']['profile_banner'] ?? '') === ''
        && ($overwrite['look']['title'] ?? '') === ''
        && empty($overwrite['look']['showcase']));
    store_profile_look_apply($a['id'], 'alltag');
    $equippedOverwrite = store_equipped($a['id']);
    pl_check('Überschriebener Alltag leert nicht mehr enthaltene Slots',
        (string)db_val('SELECT avatar FROM users WHERE id = ?', [$a['id']]) === 'a3'
        && ($equippedOverwrite['avatar_frame'] ?? '') === 'frame_silver'
        && !isset($equippedOverwrite['profile_theme'])
        && !isset($equippedOverwrite['profile_banner'])
        && !isset($equippedOverwrite['profile_decor'])
        && !isset($equippedOverwrite['title'])
        && !isset($equippedOverwrite['name_effect'])
        && !isset($equippedOverwrite['showcase']),
        json_encode($equippedOverwrite));

    // Trennung pro Nutzer.
    $b = pl_user('b');
    $createdIds[] = $b['id'];
    pl_grant($b['id'], 'frame_gold');
    pl_equip($b['id'], 'frame_gold');
    $saveB = store_profile_look_save($b['id'], 'alltag');
    pl_check('Zweiter Nutzer speichert seinen Alltag unabhängig',
        !empty($saveB['ok'])
        && (string)db_val('SELECT avatar_frame FROM user_profile_looks WHERE user_id = ? AND look_key = "alltag"', [$b['id']]) === 'frame_gold'
        && (string)db_val('SELECT avatar_frame FROM user_profile_looks WHERE user_id = ? AND look_key = "alltag"', [$a['id']]) === 'frame_silver');

    // -------------------------------------------------------------- 3. Fehler & Besitzprüfung
    echo "\nFehlerfälle und Besitzprüfung\n";
    $badKey = store_profile_look_save($a['id'], 'quatsch');
    $badApply = store_profile_look_apply($a['id'], 'quatsch');
    $emptyApply = store_profile_look_apply($b['id'], 'abend');
    pl_check('Unbekannter Look-Platz wird abgelehnt',
        empty($badKey['ok']) && ($badKey['error'] ?? '') === 'Diesen Look-Platz gibt es nicht.'
        && empty($badApply['ok']) && ($badApply['error'] ?? '') === 'Diesen Look-Platz gibt es nicht.');
    pl_check('Leerer Look-Platz meldet eine klare Fehlermeldung',
        empty($emptyApply['ok'])
        && ($emptyApply['error'] ?? '') === 'Für „Abend“ ist noch kein Look gespeichert.');

    $c = pl_user('c');
    $createdIds[] = $c['id'];
    foreach (['avatar_polar', 'frame_gold', 'title_legend', 'showcase_pin'] as $key) {
        pl_grant($c['id'], $key);
    }
    pl_equip($c['id'], 'avatar_polar');
    pl_equip($c['id'], 'frame_gold');
    pl_equip($c['id'], 'title_legend');
    pl_equip($c['id'], 'showcase_pin');
    pl_set_pin_game($c['id'], $gameA);
    store_profile_look_save($c['id'], 'alltag');
    foreach (['avatar_polar', 'frame_gold', 'title_legend', 'showcase_pin'] as $key) {
        dbq('DELETE FROM user_entitlements WHERE user_id = ? AND item_key = ?', [$c['id'], $key]);
    }
    store_clear_cache();
    pl_check('Entfernte Berechtigungen leeren die Ausrüstung',
        store_equipped($c['id']) === []);
    // Manipulierte Werte: fremde, nicht existierende und falsche Slots.
    dbq(
        'UPDATE user_profile_looks
            SET profile_theme = "theme_gibt_es_nicht", profile_decor = "decor_bonsai",
                name_effect = "g2048_tiles_candy", title = "title_tinkerer"
          WHERE user_id = ? AND look_key = "alltag"',
        [$c['id']]
    );
    $applyStale = store_profile_look_apply($c['id'], 'alltag');
    $equippedStale = store_equipped($c['id']);
    $staleUser = db_row('SELECT avatar FROM users WHERE id = ?', [$c['id']]);
    pl_check('Anwenden ignoriert nicht mehr besessene oder falsche Teile',
        !empty($applyStale['ok'])
        && (string)($staleUser['avatar'] ?? '') === ''
        && $equippedStale === []
        && ($applyStale['look'] ?? []) === [
            'avatar' => '', 'avatar_frame' => '', 'profile_theme' => '', 'profile_banner' => '',
            'profile_decor' => '', 'title' => '', 'name_effect' => '',
            'showcase' => false, 'showcase_game_id' => 0,
        ], json_encode($applyStale) . ' ' . json_encode($equippedStale));

    // -------------------------------------------------------------- 4. Zufalls-Look
    echo "\nZufalls-Look\n";
    $r = pl_user('random');
    $createdIds[] = $r['id'];
    foreach ([
        'avatar_polar', 'frame_gold', 'frame_neon', 'theme_cosmos', 'theme_midnight',
        'banner_snake_boss', 'decor_bonsai', 'title_legend', 'effect_prism', 'showcase_pin',
        'trophy_showcase', 'vitrine_gold', 'g2048_tiles_candy',
    ] as $key) {
        pl_grant($r['id'], $key);
    }
    pl_equip($r['id'], 'avatar_polar');
    pl_equip($r['id'], 'frame_gold');
    pl_equip($r['id'], 'theme_cosmos');
    pl_equip($r['id'], 'banner_snake_boss');
    pl_equip($r['id'], 'decor_bonsai');
    pl_equip($r['id'], 'title_legend');
    pl_equip($r['id'], 'effect_prism');
    pl_equip($r['id'], 'showcase_pin');
    pl_set_pin_game($r['id'], $gameA);
    pl_equip($r['id'], 'vitrine_gold');
    pl_equip($r['id'], 'g2048_tiles_candy');
    store_profile_look_save($r['id'], 'alltag');
    $randomSavedBefore = store_profile_look_get($r['id'], 'alltag');

    $seenOptions = [];
    $pickFirst = static function (array $options) use (&$seenOptions): string {
        $seenOptions[] = $options;
        return $options[0];
    };
    $randomOne = store_profile_look_random($r['id'], $pickFirst);
    $randomOneLook = (array)($randomOne['look'] ?? []);
    $equippedRandomOne = store_equipped($r['id']);
    pl_check('Zufalls-Look wählt nur freie und eigene Teile und wechselt sie',
        !empty($randomOne['ok'])
        && ($randomOne['message'] ?? '') === 'Zufalls-Look angewendet.'
        && in_array($randomOneLook['avatar'] ?? '', store_free_avatar_presets(), true)
        && ($randomOneLook['avatar'] ?? '') !== 'c1'
        && ($randomOneLook['avatar_frame'] ?? '') === 'frame_neon'
        && ($randomOneLook['profile_theme'] ?? '') === 'theme_midnight'
        && ($randomOneLook['profile_banner'] ?? '') === 'banner_snake_boss'
        && ($randomOneLook['profile_decor'] ?? '') === 'decor_bonsai'
        && ($randomOneLook['title'] ?? '') === 'title_legend'
        && ($randomOneLook['name_effect'] ?? '') === 'effect_prism'
        && empty($randomOneLook['showcase'])
        && !isset($equippedRandomOne['showcase']),
        json_encode($randomOne) . ' ' . json_encode($seenOptions));
    pl_check('Zufalls-Look bietet die aktuelle Auswahl nicht erneut an, wenn es Alternativen gibt',
        ($seenOptions[0] ?? []) !== []
        && !in_array('c1', (array)($seenOptions[0] ?? []), true)
        && ($seenOptions[1] ?? []) === ['frame_neon']
        && ($seenOptions[2] ?? []) === ['theme_midnight']
        && ($seenOptions[3] ?? []) === ['banner_snake_boss']
        && ($seenOptions[4] ?? []) === ['decor_bonsai']
        && ($seenOptions[5] ?? []) === ['title_legend']
        && ($seenOptions[6] ?? []) === ['effect_prism']
        && ($seenOptions[7] ?? []) === ['0'],
        json_encode($seenOptions));
    pl_check('Zufalls-Look lässt gespeicherte Looks, Spiel-Look und Vitrinen-Stil unverändert',
        store_profile_look_get($r['id'], 'alltag') === $randomSavedBefore
        && ($equippedRandomOne['g2048.tiles'] ?? '') === 'g2048_tiles_candy'
        && ($equippedRandomOne['trophy_style'] ?? '') === 'vitrine_gold');

    $pickLast = static fn(array $options): string => (string)$options[count($options) - 1];
    $randomTwo = store_profile_look_random($r['id'], $pickLast);
    $randomTwoLook = (array)($randomTwo['look'] ?? []);
    $equippedRandomTwo = store_equipped($r['id']);
    pl_check('Zweiter Zufalls-Look wechselt erneut und zeigt den Pin mit gemerktem Lieblingsspiel',
        !empty($randomTwo['ok'])
        && ($randomTwoLook['avatar'] ?? '') !== ($randomOneLook['avatar'] ?? '')
        && in_array($randomTwoLook['avatar'] ?? '', store_available_avatars($r['id']), true)
        && ($randomTwoLook['avatar_frame'] ?? '') === 'frame_gold'
        && ($randomTwoLook['profile_theme'] ?? '') === 'theme_cosmos'
        && ($randomTwoLook['profile_banner'] ?? '') === 'banner_snake_boss'
        && !empty($randomTwoLook['showcase'])
        && ($equippedRandomTwo['showcase'] ?? '') === 'showcase_pin'
        && ($randomTwoLook['showcase_game_id'] ?? 0) === $gameA
        && store_showcase_game_id($r['id']) === $gameA,
        json_encode($randomTwo) . ' ' . json_encode($equippedRandomTwo));

    // Nutzer ohne Extras: nur freie Avatarfarbe, keine fremden Teile.
    $n = pl_user('none');
    $createdIds[] = $n['id'];
    $defaultAvatar = avatar_resolved_preset(db_row('SELECT username, avatar FROM users WHERE id = ?', [$n['id']]));
    $randomNone = store_profile_look_random($n['id'], $pickFirst);
    $randomNoneLook = (array)($randomNone['look'] ?? []);
    $equippedNone = store_equipped($n['id']);
    pl_check('Zufalls-Look ohne Extras nutzt nur eine freie Avatarfarbe',
        !empty($randomNone['ok'])
        && in_array($randomNoneLook['avatar'] ?? '', store_free_avatar_presets(), true)
        && ($randomNoneLook['avatar'] ?? '') !== $defaultAvatar
        && ($randomNoneLook['avatar_frame'] ?? '') === ''
        && ($randomNoneLook['profile_theme'] ?? '') === ''
        && ($randomNoneLook['profile_banner'] ?? '') === ''
        && ($randomNoneLook['profile_decor'] ?? '') === ''
        && ($randomNoneLook['title'] ?? '') === ''
        && ($randomNoneLook['name_effect'] ?? '') === ''
        && empty($randomNoneLook['showcase'])
        && $equippedNone === [],
        json_encode($randomNone) . ' ' . json_encode($equippedNone));
    pl_check('Zufalls-Look legt keine ungekauften Teile an',
        (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ?', [$n['id']]) === 0);

    // -------------------------------------------------------------- 4b. Schnellwechsel & vorheriger Look
    echo "\nSchnellwechsel und vorheriger Look\n";
    $f = pl_user('quick');
    $createdIds[] = $f['id'];
    $noPrevious = store_profile_look_restore_previous($f['id']);
    pl_check('Ohne gemerkten Stand meldet Wiederherstellen einen klaren Hinweis',
        empty($noPrevious['ok'])
        && ($noPrevious['error'] ?? '') === 'Es gibt noch keinen vorherigen Look.');
    foreach (['avatar_polar', 'avatar_ocean', 'frame_gold', 'frame_neon', 'theme_cosmos', 'theme_midnight', 'showcase_pin'] as $key) {
        pl_grant($f['id'], $key);
    }
    pl_equip($f['id'], 'avatar_polar');
    pl_equip($f['id'], 'frame_gold');
    pl_equip($f['id'], 'theme_cosmos');
    pl_equip($f['id'], 'showcase_pin');
    pl_set_pin_game($f['id'], $gameA);
    store_profile_look_save($f['id'], 'alltag');
    pl_equip($f['id'], 'avatar_ocean');
    pl_equip($f['id'], 'frame_neon');
    pl_equip($f['id'], 'theme_midnight');
    pl_unequip($f['id'], 'showcase');
    pl_set_pin_game($f['id'], $gameB);
    store_profile_look_save($f['id'], 'abend');
    $quickBeforeApply = store_profile_look_snapshot($f['id']);
    $quickApply = store_profile_look_apply($f['id'], 'alltag');
    $quickPrevious = store_profile_look_previous_get($f['id']);
    pl_check('Anwenden merkt den vorherigen Look für den Schnellwechsel',
        !empty($quickApply['ok'])
        && is_array($quickPrevious)
        && store_profile_look_same($quickPrevious, $quickBeforeApply),
        json_encode($quickPrevious));
    $quickApplyAgain = store_profile_look_apply($f['id'], 'alltag');
    pl_check('Erneutes Anwenden des aktiven Looks überschreibt den vorherigen Look nicht',
        !empty($quickApplyAgain['ok'])
        && store_profile_look_same((array)store_profile_look_previous_get($f['id']), $quickBeforeApply));

    $quickRestore = store_profile_look_restore_previous($f['id']);
    store_clear_cache();
    $quickRestoredState = store_profile_look_snapshot($f['id']);
    $quickRestoredEquipped = store_equipped($f['id']);
    $quickSwapped = store_profile_look_previous_get($f['id']);
    pl_check('Vorheriger Look stellt den Stand vor dem Wechsel wieder her',
        !empty($quickRestore['ok'])
        && ($quickRestore['message'] ?? '') === 'Vorheriger Look wiederhergestellt.'
        && store_profile_look_same($quickRestoredState, $quickBeforeApply)
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$f['id']]) === 'c3'
        && ($quickRestoredEquipped['avatar_frame'] ?? '') === 'frame_neon'
        && ($quickRestoredEquipped['profile_theme'] ?? '') === 'theme_midnight'
        && !isset($quickRestoredEquipped['showcase'])
        && store_showcase_game_id($f['id']) === $gameB,
        json_encode($quickRestoredEquipped));
    $quickAlltagSaved = store_profile_look_resolve($f['id'], (array)store_profile_look_get($f['id'], 'alltag'));
    pl_check('Wiederherstellen merkt den verlassenen Stand für den nächsten Wechsel',
        is_array($quickSwapped) && store_profile_look_same($quickSwapped, $quickAlltagSaved),
        json_encode($quickSwapped));

    $quickBeforeRandom = store_profile_look_snapshot($f['id']);
    $quickRandom = store_profile_look_random($f['id'], static fn(array $options): string => (string)$options[0]);
    $quickRandomPrevious = store_profile_look_previous_get($f['id']);
    $quickRandomRestore = store_profile_look_restore_previous($f['id']);
    store_clear_cache();
    pl_check('Zufalls-Look merkt den bisherigen Look und lässt sich zurücknehmen',
        !empty($quickRandom['ok'])
        && is_array($quickRandomPrevious)
        && store_profile_look_same($quickRandomPrevious, $quickBeforeRandom)
        && !empty($quickRandomRestore['ok'])
        && store_profile_look_same(store_profile_look_snapshot($f['id']), $quickBeforeRandom),
        json_encode($quickRandomPrevious));

    // Manipulierter vorheriger Stand: Berechtigung entzogen, fremde Teile eingetragen.
    $h = pl_user('prevstale');
    $createdIds[] = $h['id'];
    pl_grant($h['id'], 'frame_gold');
    pl_grant($h['id'], 'theme_cosmos');
    pl_equip($h['id'], 'frame_gold');
    pl_equip($h['id'], 'theme_cosmos');
    store_profile_look_previous_set($h['id'], store_profile_look_snapshot($h['id']));
    dbq('DELETE FROM user_entitlements WHERE user_id = ? AND item_key = "frame_gold"', [$h['id']]);
    dbq(
        'UPDATE user_profile_look_previous
            SET avatar = "c99", profile_theme = "theme_cosmos", `title` = "title_legend",
                showcase = 1, showcase_game_id = ?
          WHERE user_id = ?',
        [$gameA, $h['id']]
    );
    store_clear_cache();
    $staleRestore = store_profile_look_restore_previous($h['id']);
    store_clear_cache();
    $staleEquipped = store_equipped($h['id']);
    $staleSnapshot = store_profile_look_snapshot($h['id']);
    pl_check('Vorheriger Look prüft Besitz und Katalog erneut',
        !empty($staleRestore['ok'])
        && $staleEquipped === ['profile_theme' => 'theme_cosmos']
        && ($staleSnapshot['avatar_frame'] ?? '') === ''
        && ($staleSnapshot['title'] ?? '') === ''
        && empty($staleSnapshot['showcase'])
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$h['id']]) === '',
        json_encode($staleRestore) . ' ' . json_encode($staleEquipped));

    // Zwei Stände, die sich nur in der Auswahl bei abgelegtem Pin unterscheiden.
    $gameBeforeToggle = store_showcase_game_id($h['id']);
    $toggleOne = store_profile_look_restore_previous($h['id']);
    $gameAfterToggleOne = store_showcase_game_id($h['id']);
    $toggleTwo = store_profile_look_restore_previous($h['id']);
    $gameAfterToggleTwo = store_showcase_game_id($h['id']);
    pl_check('Wiederherstellen tauscht auch bei abgelegtem Pin die gemerkte Spielauswahl',
        $gameBeforeToggle === $gameA
        && !empty($toggleOne['ok'])
        && $gameAfterToggleOne === 0
        && !empty($toggleTwo['ok'])
        && $gameAfterToggleTwo === $gameA,
        "vorher={$gameBeforeToggle}, nach1={$gameAfterToggleOne}, nach2={$gameAfterToggleTwo}");

    // -------------------------------------------------------------- 5. Kaskade
    echo "\nAufräumen per Kaskade\n";
    $e = pl_user('cascade');
    $createdIds[] = $e['id'];
    store_profile_look_save($e['id'], 'event');
    $cascadeDefaultAvatar = avatar_resolved_preset(pl_fetch($e['id']));
    $cascadeOtherAvatar = '';
    foreach (store_free_avatar_presets() as $preset) {
        if ($preset !== $cascadeDefaultAvatar) {
            $cascadeOtherAvatar = $preset;
            break;
        }
    }
    pl_free_avatar($e['id'], $cascadeOtherAvatar);
    store_profile_look_apply($e['id'], 'event');
    $cascadeBefore = (int)db_val('SELECT COUNT(*) FROM user_profile_looks WHERE user_id = ?', [$e['id']]);
    $cascadePrevBefore = (int)db_val('SELECT COUNT(*) FROM user_profile_look_previous WHERE user_id = ?', [$e['id']]);
    dbq('DELETE FROM users WHERE id = ?', [$e['id']]);
    $cascadeAfter = (int)db_val('SELECT COUNT(*) FROM user_profile_looks WHERE user_id = ?', [$e['id']]);
    $cascadePrevAfter = (int)db_val('SELECT COUNT(*) FROM user_profile_look_previous WHERE user_id = ?', [$e['id']]);
    pl_check('Gelöschtes Konto entfernt seine Look-Plätze und den vorherigen Look',
        $cascadeBefore === 1 && $cascadeAfter === 0 && $cascadePrevBefore === 1 && $cascadePrevAfter === 0,
        "vorher={$cascadeBefore}/{$cascadePrevBefore}, nachher={$cascadeAfter}/{$cascadePrevAfter}");

    // -------------------------------------------------------------- 6. HTTP & Profil-Editor
    echo "\nProfil-Editor und HTTP\n";
    $d = pl_user('http');
    $createdIds[] = $d['id'];
    foreach ([
        'avatar_polar', 'frame_gold', 'frame_neon', 'theme_cosmos', 'theme_midnight',
        'decor_bonsai', 'title_legend', 'effect_prism', 'showcase_pin',
        'trophy_showcase', 'vitrine_gold', 'g2048_tiles_candy',
    ] as $key) {
        pl_grant($d['id'], $key);
    }
    pl_equip($d['id'], 'avatar_polar');
    pl_equip($d['id'], 'frame_gold');
    pl_equip($d['id'], 'theme_cosmos');
    pl_equip($d['id'], 'decor_bonsai');
    pl_equip($d['id'], 'title_legend');
    pl_equip($d['id'], 'effect_prism');
    pl_equip($d['id'], 'showcase_pin');
    pl_set_pin_game($d['id'], $gameA);
    pl_equip($d['id'], 'vitrine_gold');
    pl_equip($d['id'], 'g2048_tiles_candy');

    $client = new ProfileLookClient($baseUrl);
    pl_check('Login Testkonto', $client->login($d['username'], $d['password']), $client->error());

    $editor = $client->request('GET', '/profile.php?edit=1&tab=look');
    $html = $editor['body'];
    $lookPanelPos = strpos($html, 'id="pe-panel-look"');
    $looksPos = strpos($html, 'id="look-slots"');
    $avatarSectionPos = strpos($html, '<h4>Avatarfarbe</h4>');
    $alltagPos = strpos($html, 'data-look-card="alltag"');
    $abendPos = strpos($html, 'data-look-card="abend"');
    $eventPos = strpos($html, 'data-look-card="event"');
    pl_check('Profil-Editor zeigt die drei Look-Plätze im Reiter Look',
        $editor['code'] === 200
        && $lookPanelPos !== false && $looksPos !== false && $avatarSectionPos !== false
        && $lookPanelPos < $avatarSectionPos && $avatarSectionPos < $looksPos
        && $alltagPos !== false && $abendPos !== false && $eventPos !== false
        && $alltagPos < $abendPos && $abendPos < $eventPos
        && substr_count($html, 'data-look-card=') === 3);
    $looksSectionStart = $looksPos !== false ? strpos($html, '<section class="pe-section pe-looks"', max(0, $looksPos - 200)) : false;
    $looksSectionEnd = $looksSectionStart !== false ? strpos($html, '</section>', $looksSectionStart) : false;
    $looksSection = ($looksSectionStart !== false && $looksSectionEnd !== false)
        ? substr($html, $looksSectionStart, $looksSectionEnd - $looksSectionStart + 10) : '';
    pl_check('Look-Bereich enthält die Namen Alltag, Abend, Event und den Knopf Zufalls-Look',
        $looksSection !== ''
        && str_contains($looksSection, '>Alltag</h5>')
        && str_contains($looksSection, '>Abend</h5>')
        && str_contains($looksSection, '>Event</h5>')
        && str_contains($looksSection, 'Zufalls-Look')
        && str_contains($looksSection, 'value="profile_look_random"')
        && substr_count($looksSection, 'value="profile_look_save"') === 3
        && substr_count($looksSection, 'Noch leer') === 3
        && !str_contains($looksSection, 'value="profile_look_apply"'),
        $looksSection);

    $guest = new ProfileLookClient($baseUrl);
    $guestProfile = $guest->request('GET', '/profile.php?u=' . rawurlencode($d['username']));
    pl_check('Fremde Profile und Gäste sehen keine Look-Plätze',
        $guestProfile['code'] === 200
        && !str_contains($guestProfile['body'], 'id="look-slots"')
        && !str_contains($guestProfile['body'], 'id="profile-looks"'));

    $guestStateBefore = store_profile_look_snapshot($d['id']);
    $guestQuickPost = $guest->postForm('/profile.php', [
        'action' => 'profile_look_quick_apply',
        'look' => 'alltag',
    ]);
    $guestPreviousPost = $guest->postForm('/profile.php', ['action' => 'profile_look_previous'], false);
    pl_check('Gast kann Schnellwechsel und vorherigen Look nicht auslösen',
        str_contains($guestQuickPost['url'], 'login.php')
        && $guestPreviousPost['code'] >= 300 && $guestPreviousPost['code'] < 400
        && store_profile_look_same(store_profile_look_snapshot($d['id']), $guestStateBefore),
        'URL=' . $guestQuickPost['url'] . ' HTTP ' . $guestPreviousPost['code']);

    // Speichern ohne CSRF wird abgewiesen.
    $noCsrf = $client->postForm('/profile.php', [
        'action' => 'profile_look_save',
        'look' => 'abend',
        'editor_tab' => 'look',
    ], false, false);
    pl_check('Speichern ohne CSRF wird abgewiesen',
        $noCsrf['code'] === 403
        && store_profile_look_get($d['id'], 'abend') === null,
        'HTTP ' . $noCsrf['code']);

    $saveHttp = $client->postForm('/profile.php', [
        'csrf_token' => $client->csrf,
        'action' => 'profile_look_save',
        'look' => 'alltag',
        'editor_tab' => 'look',
    ]);
    $alltagCard = pl_card_html($saveHttp['body'], 'alltag');
    $abendCard = pl_card_html($saveHttp['body'], 'abend');
    $frameGoldName = (string)store_static_item('frame_gold')['name'];
    pl_check('Speichern per Formular bleibt im Reiter Look und zeigt die Meldung',
        $saveHttp['code'] === 200
        && str_contains($saveHttp['url'], 'profile.php?edit=1&tab=look')
        && str_contains($saveHttp['body'], 'Look „Alltag“ gespeichert.'),
        'URL=' . $saveHttp['url']);
    pl_check('Gefüllter Platz zeigt Zusammenfassung, Anwenden und Überschreiben',
        str_contains($alltagCard, 'pe-look-card is-filled')
        && str_contains($alltagCard, 'Gespeichert')
        && str_contains($alltagCard, e($frameGoldName))
        && str_contains($alltagCard, 'Polarlicht')
        && str_contains($alltagCard, e($gameAName))
        && str_contains($alltagCard, 'value="profile_look_apply"')
        && str_contains($alltagCard, 'value="profile_look_save"')
        && str_contains($alltagCard, 'Anwenden')
        && str_contains($alltagCard, 'Überschreiben')
        && str_contains($abendCard, 'pe-look-card"')
        && str_contains($abendCard, 'Noch leer'),
        $alltagCard);

    $ownProfileQuick = $client->request('GET', '/profile.php');
    pl_check('Eigenes Profil zeigt Schnellwechsel mit Alltag, Abend, Event und Vorheriger Look',
        $ownProfileQuick['code'] === 200
        && str_contains($ownProfileQuick['body'], 'id="profile-looks" role="group" aria-label="Schnellwechsel der Looks"')
        && str_contains($ownProfileQuick['body'], 'Schnellwechsel')
        && preg_match('/data-quick-look="alltag"[^>]*aria-pressed="true"/', $ownProfileQuick['body']) === 1
        && preg_match('/<button[^>]*data-quick-look="abend"[^>]*disabled/', $ownProfileQuick['body']) === 1
        && preg_match('/<button[^>]*data-quick-look="event"[^>]*disabled/', $ownProfileQuick['body']) === 1
        && preg_match('/data-quick-look="previous"[^>]*disabled/', $ownProfileQuick['body']) === 1
        && str_contains($ownProfileQuick['body'], 'Vorheriger Look'),
        'HTTP ' . $ownProfileQuick['code']);

    $emptyProfileUser = pl_user('emptylooks');
    $createdIds[] = $emptyProfileUser['id'];
    $emptyClient = new ProfileLookClient($baseUrl);
    $emptyLoggedIn = $emptyClient->login($emptyProfileUser['username'], $emptyProfileUser['password']);
    $emptyProfile = $emptyLoggedIn ? $emptyClient->request('GET', '/profile.php') : ['code' => 0, 'body' => '', 'url' => ''];
    $emptyEditorLink = 'href="' . e(url('profile.php?edit=1&tab=look#look-slots')) . '"';
    pl_check('Eigenes Profil ohne gespeicherte Looks zeigt deaktivierten Schnellwechsel und Editor-Link',
        $emptyLoggedIn
        && $emptyProfile['code'] === 200
        && str_contains($emptyProfile['body'], 'id="profile-looks"')
        && preg_match('/<button[^>]*data-quick-look="alltag"[^>]*disabled/', $emptyProfile['body']) === 1
        && preg_match('/<button[^>]*data-quick-look="abend"[^>]*disabled/', $emptyProfile['body']) === 1
        && preg_match('/<button[^>]*data-quick-look="event"[^>]*disabled/', $emptyProfile['body']) === 1
        && preg_match('/data-quick-look="previous"[^>]*disabled/', $emptyProfile['body']) === 1
        && substr_count($emptyProfile['body'], 'data-quick-look=') === 4
        && str_contains($emptyProfile['body'], 'Looks im Editor speichern')
        && str_contains($emptyProfile['body'], $emptyEditorLink),
        'HTTP ' . $emptyProfile['code'] . ' Login=' . ($emptyLoggedIn ? 'ok' : $emptyClient->error()));

    // Aktuellen Look verstellen, dann gespeicherten Alltag per Formular anwenden.
    pl_free_avatar($d['id'], 'a2');
    pl_equip($d['id'], 'frame_neon');
    pl_equip($d['id'], 'theme_midnight');
    $applyHttp = $client->postForm('/profile.php', [
        'csrf_token' => $client->csrf,
        'action' => 'profile_look_apply',
        'look' => 'alltag',
        'editor_tab' => 'look',
    ]);
    store_clear_cache();
    $equippedHttp = store_equipped($d['id']);
    $avatarHttp = (string)db_val('SELECT avatar FROM users WHERE id = ?', [$d['id']]);
    pl_check('Anwenden per Formular stellt den Look wieder her und aktualisiert die Vorschau',
        $applyHttp['code'] === 200
        && str_contains($applyHttp['body'], 'Look „Alltag“ angewendet.')
        && $avatarHttp === 'c1'
        && ($equippedHttp['avatar_frame'] ?? '') === 'frame_gold'
        && ($equippedHttp['profile_theme'] ?? '') === 'theme_cosmos'
        && str_contains($applyHttp['body'], 'profile-view pe-preview-view has-theme theme-cosmos')
        && str_contains($applyHttp['body'], 'avatar c1 frame-gold pe-pv-avatar'),
        'Avatar=' . $avatarHttp . ' ' . json_encode($equippedHttp));

    // Inaktives Lieblingsspiel: Pin bleibt, Auswahl fällt auf Automatisch zurück.
    dbq('UPDATE games SET is_active = 0 WHERE id = ?', [$gameA]);
    store_clear_cache();
    try {
        $inactiveHttp = $client->postForm('/profile.php', [
            'csrf_token' => $client->csrf,
            'action' => 'profile_look_apply',
            'look' => 'alltag',
            'editor_tab' => 'look',
        ]);
        store_clear_cache();
        $equippedInactive = store_equipped($d['id']);
        $inactiveCard = pl_card_html($inactiveHttp['body'], 'alltag');
        pl_check('Inaktives Lieblingsspiel fällt beim Anwenden auf Automatisch zurück',
            $inactiveHttp['code'] === 200
            && str_contains($inactiveHttp['body'], 'Look „Alltag“ angewendet.')
            && ($equippedInactive['showcase'] ?? '') === 'showcase_pin'
            && store_showcase_game_id($d['id']) === 0
            && str_contains($inactiveCard, 'Lieblingsspiel: Automatisch')
            && !str_contains($inactiveCard, e($gameAName)),
            'HTTP ' . $inactiveHttp['code'] . ' ' . json_encode($equippedInactive));
    } finally {
        dbq('UPDATE games SET is_active = 1 WHERE id = ?', [$gameA]);
        store_clear_cache();
    }

    $emptyHttp = $client->postForm('/profile.php', [
        'csrf_token' => $client->csrf,
        'action' => 'profile_look_apply',
        'look' => 'event',
        'editor_tab' => 'look',
    ]);
    pl_check('Anwenden eines leeren Platzes zeigt die Fehlermeldung im Editor',
        $emptyHttp['code'] === 200
        && str_contains($emptyHttp['body'], 'Für „Event“ ist noch kein Look gespeichert.'),
        'HTTP ' . $emptyHttp['code']);

    $randomHttp = $client->postForm('/profile.php', [
        'csrf_token' => $client->csrf,
        'action' => 'profile_look_random',
        'editor_tab' => 'look',
    ]);
    store_clear_cache();
    $equippedRandomHttp = store_equipped($d['id']);
    $avatarRandomHttp = (string)db_val('SELECT avatar FROM users WHERE id = ?', [$d['id']]);
    $allowedAvatars = store_available_avatars($d['id']);
    pl_check('Zufalls-Look per Formular mischt nur eigene Teile',
        $randomHttp['code'] === 200
        && str_contains($randomHttp['body'], 'Zufalls-Look angewendet.')
        && str_contains($randomHttp['url'], 'profile.php?edit=1&tab=look')
        && in_array($avatarRandomHttp, $allowedAvatars, true)
        && $avatarRandomHttp !== 'c1'
        && in_array($equippedRandomHttp['avatar_frame'] ?? '', ['frame_gold', 'frame_neon'], true)
        && in_array($equippedRandomHttp['profile_theme'] ?? '', ['theme_cosmos', 'theme_midnight'], true)
        && ($equippedRandomHttp['profile_decor'] ?? '') === 'decor_bonsai'
        && ($equippedRandomHttp['title'] ?? '') === 'title_legend'
        && ($equippedRandomHttp['name_effect'] ?? '') === 'effect_prism'
        && !isset($equippedRandomHttp['showcase'])
        && ($equippedRandomHttp['g2048.tiles'] ?? '') === 'g2048_tiles_candy'
        && ($equippedRandomHttp['trophy_style'] ?? '') === 'vitrine_gold',
        'URL=' . $randomHttp['url'] . ' Avatar=' . $avatarRandomHttp . ' ' . json_encode($equippedRandomHttp));
    pl_check('Zufalls-Look per Formular ändert gespeicherte Plätze nicht',
        store_profile_look_get($d['id'], 'alltag') !== null
        && (string)db_val('SELECT avatar_frame FROM user_profile_looks WHERE user_id = ? AND look_key = "alltag"', [$d['id']]) === 'frame_gold');

    echo "\nSchnellwechsel im Profil per HTTP\n";
    $quickProfileBefore = store_profile_look_snapshot($d['id']);
    $quickApplyHttp = $client->postForm('/profile.php', [
        'csrf_token' => $client->csrf,
        'action' => 'profile_look_quick_apply',
        'look' => 'alltag',
    ]);
    store_clear_cache();
    $quickEquippedHttp = store_equipped($d['id']);
    $quickActiveState = store_profile_look_snapshot($d['id']);
    pl_check('Schnellwechsel per Formular wendet Alltag an und bleibt auf dem Profil',
        $quickApplyHttp['code'] === 200
        && str_contains($quickApplyHttp['url'], '/profile.php')
        && !str_contains($quickApplyHttp['url'], 'edit=1')
        && str_contains($quickApplyHttp['body'], 'Look „Alltag“ angewendet.')
        && preg_match('/data-quick-look="alltag"[^>]*aria-pressed="true"/', $quickApplyHttp['body']) === 1
        && preg_match('/data-quick-look="previous"[^>]*disabled/', $quickApplyHttp['body']) === 0
        && (string)db_val('SELECT avatar FROM users WHERE id = ?', [$d['id']]) === 'c1'
        && ($quickEquippedHttp['avatar_frame'] ?? '') === 'frame_gold'
        && ($quickEquippedHttp['profile_theme'] ?? '') === 'theme_cosmos'
        && store_profile_look_same($quickActiveState, store_profile_look_resolve($d['id'], (array)store_profile_look_get($d['id'], 'alltag')))
        && store_profile_look_same((array)store_profile_look_previous_get($d['id']), $quickProfileBefore),
        'URL=' . $quickApplyHttp['url'] . ' ' . json_encode($quickEquippedHttp));
    $quickNoCsrf = $client->postForm('/profile.php', [
        'action' => 'profile_look_previous',
    ], false, false);
    pl_check('Vorheriger Look ohne CSRF wird abgewiesen',
        $quickNoCsrf['code'] === 403
        && store_profile_look_same(store_profile_look_snapshot($d['id']), $quickActiveState),
        'HTTP ' . $quickNoCsrf['code']);
    $quickUndoHttp = $client->postForm('/profile.php', [
        'csrf_token' => $client->csrf,
        'action' => 'profile_look_previous',
    ]);
    store_clear_cache();
    $quickUndoneState = store_profile_look_snapshot($d['id']);
    $quickUndoneEquipped = store_equipped($d['id']);
    pl_check('Vorheriger Look per Formular nimmt den Schnellwechsel zurück',
        $quickUndoHttp['code'] === 200
        && str_contains($quickUndoHttp['url'], '/profile.php')
        && !str_contains($quickUndoHttp['url'], 'edit=1')
        && str_contains($quickUndoHttp['body'], 'Vorheriger Look wiederhergestellt.')
        && store_profile_look_same($quickUndoneState, $quickProfileBefore)
        && ($quickUndoneEquipped['avatar_frame'] ?? '') === 'frame_neon'
        && ($quickUndoneEquipped['profile_theme'] ?? '') === 'theme_midnight'
        && !isset($quickUndoneEquipped['showcase'])
        && preg_match('/data-quick-look="alltag"[^>]*aria-pressed="false"/', $quickUndoHttp['body']) === 1
        && preg_match('/data-quick-look="previous"[^>]*disabled/', $quickUndoHttp['body']) === 0,
        'URL=' . $quickUndoHttp['url'] . ' ' . json_encode($quickUndoneEquipped));
} catch (Throwable $e) {
    pl_check('Test ohne Ausnahme', false, $e->getMessage());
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
    ? "Alle {$checks} Profil-Look-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Profil-Look-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
