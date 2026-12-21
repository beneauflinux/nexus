<?php
/**
 * Trophäen-Vitrine im Profil
 * ============================================================================
 * Prüft Migration, Datenhaltung, Serverlogik, HTTP-Ablauf und Anzeige:
 *   - Migration legt user_trophy_showcase idempotent an; Schema, Schlüssel und
 *     Kaskaden stimmen; database.sql und check.php enthalten die Tabelle.
 *   - Höchstens drei freigeschaltete Erfolge, Reihenfolge bleibt erhalten;
 *     Duplikate, gesperrte, fremde, unbekannte und zu viele IDs werden abgelehnt.
 *   - Freischaltung entfernen, Erfolg löschen und Konto löschen räumen per
 *     Kaskade auf.
 *   - Speichern im Profil (CSRF), Anzeige im Profilkopf für Eigentümer, fremde
 *     Spieler und Gäste, Editor mit drei Auswahlfeldern und nur freigeschalteten
 *     Erfolgen; manipulierte Formulare ändern nichts.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/trophy-showcase-test.php [URL]
 *
 * Es werden nur Wegwerfkonten und ein temporärer Erfolg angelegt und am Ende
 * wieder gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('TROPHY_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/trophy-showcase-test.php');

if (!function_exists('curl_init')) {
    fwrite(STDERR, "PHP-Erweiterung curl fehlt.\n");
    exit(2);
}

const TROPHY_TEST_PASSWORD = 'TrophyTest123!';

$checks = 0;
$failures = 0;

function ts_check(string $label, bool $ok, string $detail = ''): void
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

/** Einfache SQL-Migration aus database/ ausführen (nur für Tests). */
function ts_run_migration(string $filename): void
{
    $sql = (string)file_get_contents(APP_ROOT . '/database/' . $filename);
    $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        db()->exec($statement);
    }
}

/** HTTP-Client mit eigenem Cookie-Jar und CSRF-Token. */
final class TrophyClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_trophy_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    /** @return array{code:int,body:string,location:string} */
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
        $res = [
            'code'     => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body'     => is_string($raw) ? $raw : '',
            'location' => (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL),
        ];
        curl_close($ch);
        return $res;
    }

    public function get(string $path, bool $follow = true): array
    {
        return $this->request('GET', $path, null, $follow);
    }

    public function postForm(string $path, array $fields, bool $follow = true, bool $withCsrf = true): array
    {
        return $this->request('POST', $path, $fields, $follow, $withCsrf);
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->postForm('/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
            'redirect'   => '',
        ]);
        $profile = $this->get('/profile.php');
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'], $mm)) {
            $this->csrf = $mm[1];
            return true;
        }
        return false;
    }
}

/** Ausschnitt einer <section> anhand eines Textstücks im Start-Tag. */
function ts_section(string $html, string $needle): string
{
    $start = strpos($html, $needle);
    if ($start === false) return '';
    $end = strpos($html, '</section>', $start);
    return $end === false ? '' : substr($html, $start, $end - $start + 10);
}

/** Wegwerfkonto anlegen. @return array{id:int,username:string} */
function ts_user(string $tag): array
{
    $username = 'tt_' . substr(hash('sha256', $tag . random_bytes(8)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(TROPHY_TEST_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    return ['id' => $id, 'username' => $username];
}

$createdUserIds = [];
$createdAchievementId = 0;

function ts_cleanup(): void
{
    global $createdUserIds, $createdAchievementId;
    foreach ($createdUserIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen Konto fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
    $createdUserIds = [];
    if ($createdAchievementId > 0) {
        try {
            dbq('DELETE FROM achievements WHERE id = ?', [$createdAchievementId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen Erfolg fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
        $createdAchievementId = 0;
    }
}

register_shutdown_function('ts_cleanup');

$probe = @file_get_contents($baseUrl . '/login.php', false, stream_context_create([
    'http' => ['timeout' => 5, 'ignore_errors' => true],
]));
if ($probe === false) {
    fwrite(STDERR, "Server nicht erreichbar: {$baseUrl}\nStarte ihn zuerst, z. B.:\n  NEXUS_BASE_URL=" . $baseUrl . " php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .\n");
    exit(2);
}

try {
    // ---------------------------------------------------------- 1. Migration & Schema
    echo "Migration & Schema\n";
    ts_run_migration('migrate-trophy-showcase.sql');
    ts_run_migration('migrate-trophy-showcase.sql');

    $columns = dbq(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "user_trophy_showcase"
          ORDER BY ORDINAL_POSITION'
    )->fetchAll(PDO::FETCH_COLUMN);
    ts_check('Migration legt die Tabelle idempotent an',
        $columns === ['user_id', 'achievement_id', 'position', 'updated_at'], implode(',', $columns));

    $pk = dbq(
        'SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "user_trophy_showcase"
            AND CONSTRAINT_NAME = "PRIMARY"
          ORDER BY ORDINAL_POSITION'
    )->fetchAll(PDO::FETCH_COLUMN);
    ts_check('Primärschlüssel verbietet zwei Erfolge auf demselben Platz',
        $pk === ['user_id', 'position'], implode(',', $pk));

    $unique = dbq(
        'SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "user_trophy_showcase"
            AND CONSTRAINT_NAME = "uq_trophy_achievement"
          ORDER BY ORDINAL_POSITION'
    )->fetchAll(PDO::FETCH_COLUMN);
    ts_check('Eindeutiger Schlüssel verbietet doppelte Erfolge',
        $unique === ['user_id', 'achievement_id'], implode(',', $unique));

    $fks = dbq(
        'SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE
           FROM information_schema.REFERENTIAL_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = "user_trophy_showcase"'
    )->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    ts_check('Fremdschlüssel verweisen auf Benutzer und Freischaltung mit Kaskade',
        ($fks['fk_trophy_user']['REFERENCED_TABLE_NAME'] ?? '') === 'users'
        && ($fks['fk_trophy_user']['DELETE_RULE'] ?? '') === 'CASCADE'
        && ($fks['fk_trophy_unlocked']['REFERENCED_TABLE_NAME'] ?? '') === 'user_achievements'
        && ($fks['fk_trophy_unlocked']['DELETE_RULE'] ?? '') === 'CASCADE',
        json_encode($fks));

    $foreignColumns = dbq(
        'SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "user_trophy_showcase"
            AND CONSTRAINT_NAME = "fk_trophy_unlocked"
          ORDER BY ORDINAL_POSITION'
    )->fetchAll(PDO::FETCH_COLUMN);
    ts_check('Zusammengesetzter Fremdschlüssel nutzt Benutzer und Erfolg',
        $foreignColumns === ['user_id', 'achievement_id'], implode(',', $foreignColumns));

    $dump = (string)file_get_contents(APP_ROOT . '/database/database.sql');
    ts_check('database.sql enthält Tabelle und Drop-Eintrag',
        str_contains($dump, 'CREATE TABLE user_trophy_showcase')
        && preg_match('/DROP TABLE IF EXISTS[^;]*user_trophy_showcase/s', $dump) === 1);
    $checkSource = (string)file_get_contents(APP_ROOT . '/check.php');
    ts_check('check.php prüft die neue Tabelle', str_contains($checkSource, "'user_trophy_showcase'"));
    $readme = (string)file_get_contents(APP_ROOT . '/README.md');
    ts_check('README nennt Migration und Test',
        str_contains($readme, 'migrate-trophy-showcase.sql')
        && str_contains($readme, 'scripts/trophy-showcase-test.php'));

    // ---------------------------------------------------------- 2. Testdaten
    $allAch = dbq(
        'SELECT id, ach_key, name, description, icon, condition_type
           FROM achievements ORDER BY sort_order, id'
    )->fetchAll();
    if (count($allAch) < 8) {
        throw new RuntimeException('Zu wenige Erfolge für den Test.');
    }

    $gameAch = null;
    foreach ($allAch as $row) {
        $gameKey = achievement_game_key((string)$row['condition_type']);
        if ($gameKey === null) continue;
        $gameName = db_val('SELECT name FROM games WHERE game_key = ?', [$gameKey]);
        if ($gameName !== null) {
            $row['game_name'] = (string)$gameName;
            $gameAch = $row;
            break;
        }
    }
    if ($gameAch === null) {
        throw new RuntimeException('Kein Erfolg mit Spielzuordnung gefunden.');
    }
    $general = array_values(array_filter(
        $allAch,
        static fn(array $row): bool => (int)$row['id'] !== (int)$gameAch['id']
    ));
    $a1 = $gameAch;
    $a2 = $general[0];
    $a3 = $general[1];
    $a4 = $general[2];
    $foreignAch = $general[3];
    $lockedAch = $general[4];

    $userA = ts_user('a');
    $userB = ts_user('b');
    $userC = ts_user('c');
    $createdUserIds = [$userA['id'], $userB['id'], $userC['id']];
    $aId = $userA['id'];
    $bId = $userB['id'];
    $cId = $userC['id'];

    $unlockA = function (array $ach, string $unlockedAt = '2026-02-03 12:00:00') use ($aId): void {
        dbq(
            'INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, ?)',
            [$aId, (int)$ach['id'], $unlockedAt]
        );
    };
    $unlockA($a1, '2026-01-02 10:00:00');
    foreach ([$a2, $a3, $a4] as $ach) $unlockA($ach);
    dbq('INSERT INTO user_achievements (user_id, achievement_id) VALUES (?, ?)', [$bId, (int)$foreignAch['id']]);

    // ---------------------------------------------------------- 3. Helfer
    echo "Datenhaltung & Regeln\n";
    ts_check('Vitrine startet leer',
        trophy_showcase_ids($aId) === []
        && trophy_showcase_items($aId) === []
        && trophy_showcase_ready());

    $res = trophy_showcase_save($aId, [$a3['id'], $a1['id'], $a4['id']]);
    $items = trophy_showcase_items($aId);
    ts_check('Drei Erfolge werden in Reihenfolge gespeichert',
        !empty($res['ok'])
        && ($res['message'] ?? '') === 'Trophäen-Vitrine gespeichert.'
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id'], (int)$a4['id']]
        && array_column($items, 'position') === [1, 2, 3]);
    ts_check('Anzeige liefert Name, Icon, Spiel und Freischaltdatum',
        count($items) === 3
        && ($items[0]['name'] ?? '') === (string)$a3['name']
        && ($items[0]['icon'] ?? '') === (string)$a3['icon']
        && ($items[1]['name'] ?? '') === (string)$a1['name']
        && ($items[1]['game_name'] ?? '') === (string)$gameAch['game_name']
        && ($items[1]['unlocked_at'] ?? '') === '2026-01-02 10:00:00'
        && ($items[2]['description'] ?? '') === (string)$a4['description'],
        json_encode($items, JSON_UNESCAPED_UNICODE));

    $res = trophy_showcase_save($aId, [$a2['id'], $a3['id']]);
    ts_check('Umsortieren und Verkleinern kompaktiert die Plätze',
        !empty($res['ok'])
        && trophy_showcase_ids($aId) === [(int)$a2['id'], (int)$a3['id']]
        && array_column(trophy_showcase_items($aId), 'position') === [1, 2]
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$aId]) === 2);

    $res = trophy_showcase_save($aId, ['0', '']);
    ts_check('Leere Auswahl leert die Vitrine',
        !empty($res['ok'])
        && ($res['message'] ?? '') === 'Trophäen-Vitrine geleert.'
        && trophy_showcase_ids($aId) === []
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$aId]) === 0);

    $res = trophy_showcase_save($aId, [0, (string)$a2['id'], '', (string)$a3['id']]);
    ts_check('Leere Werte werden übersprungen und Plätze lückenlos vergeben',
        !empty($res['ok'])
        && trophy_showcase_ids($aId) === [(int)$a2['id'], (int)$a3['id']]
        && array_map('intval', dbq('SELECT position FROM user_trophy_showcase WHERE user_id = ? ORDER BY position', [$aId])
            ->fetchAll(PDO::FETCH_COLUMN)) === [1, 2]);

    trophy_showcase_save($aId, [$a1['id'], $a2['id']]);
    $keep = [(int)$a1['id'], (int)$a2['id']];
    $rejects = [
        'Doppelter Erfolg' => [[$a3['id'], $a3['id']], 'nur einmal'],
        'Mehr als drei Erfolge' => [[$a1['id'], $a2['id'], $a3['id'], $a4['id']], 'höchstens drei'],
        'Gesperrter Erfolg' => [[$a1['id'], $lockedAch['id']], 'nur Erfolge'],
        'Fremder Erfolg' => [[$a1['id'], $foreignAch['id']], 'nur Erfolge'],
        'Unbekannter Erfolg' => [[$a1['id'], 999999999], 'nur Erfolge'],
        'Ungültiger Wert' => [['abc'], 'Ungültige Auswahl'],
        'Negativer Wert' => [[-5], 'Ungültige Auswahl'],
    ];
    foreach ($rejects as $label => [$rawIds, $expectedError]) {
        $r = trophy_showcase_save($aId, $rawIds);
        ts_check("Abgelehnt: {$label}",
            empty($r['ok'])
            && str_contains((string)($r['error'] ?? ''), $expectedError)
            && trophy_showcase_ids($aId) === $keep,
            json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    $r = trophy_showcase_save($bId, [$a1['id']]);
    ts_check('Anderer Spieler kann fremden Erfolg nicht wählen',
        empty($r['ok']) && trophy_showcase_ids($bId) === []);
    $r = trophy_showcase_save($bId, [$foreignAch['id']]);
    ts_check('Eigener freigeschalteter Erfolg wird gespeichert',
        !empty($r['ok']) && trophy_showcase_ids($bId) === [(int)$foreignAch['id']]);

    // Kaskade: Freischaltung entfernen.
    dbq('DELETE FROM user_achievements WHERE user_id = ? AND achievement_id = ?', [$aId, (int)$a1['id']]);
    ts_check('Entfernte Freischaltung verschwindet per Kaskade aus der Vitrine',
        trophy_showcase_ids($aId) === [(int)$a2['id']]
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$aId]) === 1);
    $res = trophy_showcase_save($aId, [$a2['id']]);
    ts_check('Speichern danach vergibt Platz 1 neu',
        !empty($res['ok'])
        && (int)db_val('SELECT position FROM user_trophy_showcase WHERE user_id = ? AND achievement_id = ?', [$aId, (int)$a2['id']]) === 1);
    $unlockA($a1, '2026-01-02 10:00:00');

    // Kaskade: Erfolg löschen (temporärer Erfolg).
    $tempKey = 'ts_tmp_' . substr(bin2hex(random_bytes(5)), 0, 10);
    dbq(
        'INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
         VALUES (?, "Temporärer Vitrinen-Erfolg", "Nur für den Test.", "🏆", "stat:games_played", 999999, 0, 0, 9999)',
        [$tempKey]
    );
    $createdAchievementId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_achievements (user_id, achievement_id) VALUES (?, ?)', [$cId, $createdAchievementId]);
    $res = trophy_showcase_save($cId, [$createdAchievementId]);
    dbq('DELETE FROM achievements WHERE id = ?', [$createdAchievementId]);
    $createdAchievementId = 0;
    ts_check('Gelöschter Erfolg entfernt Freischaltung und Vitrinen-Eintrag per Kaskade',
        !empty($res['ok'])
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$cId]) === 0
        && (int)db_val('SELECT COUNT(*) FROM user_achievements WHERE user_id = ?', [$cId]) === 0);

    // Kaskade: Konto löschen.
    dbq('INSERT INTO user_achievements (user_id, achievement_id) VALUES (?, ?)', [$cId, (int)$a1['id']]);
    $res = trophy_showcase_save($cId, [$a1['id']]);
    dbq('DELETE FROM users WHERE id = ?', [$cId]);
    ts_check('Konto-Löschung räumt die Vitrine per Kaskade ab',
        !empty($res['ok'])
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$cId]) === 0);
    $createdUserIds = [$userA['id'], $userB['id']];

    // ---------------------------------------------------------- 4. HTTP & Anzeige
    echo "Profil, Editor & HTTP\n";
    $clientA = new TrophyClient($baseUrl);
    $clientB = new TrophyClient($baseUrl);
    $guest = new TrophyClient($baseUrl);
    ts_check('Spieler A kann sich anmelden', $clientA->login($userA['username'], TROPHY_TEST_PASSWORD));
    ts_check('Spieler B kann sich anmelden', $clientB->login($userB['username'], TROPHY_TEST_PASSWORD));

    $save = $clientA->postForm('/profile.php', [
        'action'   => 'trophy_showcase',
        'trophies' => [$a3['id'], $a1['id'], '0'],
    ]);
    ts_check('Profilformular speichert die Auswahl',
        $save['code'] === 200
        && str_contains($save['body'], 'Trophäen-Vitrine gespeichert.')
        && str_contains($save['body'], 'role="status"')
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']]);

    $ownProfile = $clientA->get('/profile.php')['body'];
    $headSection = ts_section($ownProfile, '<section class="profile-trophies"');
    $posA3 = strpos($headSection, e((string)$a3['name']));
    $posA1 = strpos($headSection, e((string)$a1['name']));
    ts_check('Profilkopf zeigt genau die gewählten Erfolge in Reihenfolge',
        $headSection !== ''
        && substr_count($headSection, 'class="trophy-tile"') === 2
        && $posA3 !== false && $posA1 !== false && $posA3 < $posA1
        && str_contains($headSection, e((string)$a1['description']) . ' · Freigeschaltet am 02.01.2026')
        && str_contains($headSection, '<span class="sr-only">' . e((string)$a1['description']) . '</span>')
        && str_contains($headSection, e((string)$gameAch['game_name']) . ' · 02.01.2026')
        && str_contains($headSection, e((string)$gameAch['game_name']))
        && !str_contains($headSection, e((string)$a2['name']))
        && substr_count($ownProfile, 'href="#achievements"') >= 2
        && str_contains($ownProfile, 'id="achievements"'),
        $headSection);

    $foreignProfile = $guest->get('/profile.php?u=' . urlencode($userA['username']))['body'];
    $foreignSection = ts_section($foreignProfile, '<section class="profile-trophies"');
    ts_check('Gast sieht die Vitrine eines fremden Profils',
        $foreignSection !== ''
        && substr_count($foreignSection, 'class="trophy-tile"') === 2
        && str_contains($foreignSection, e((string)$a3['name']))
        && str_contains($foreignSection, e((string)$a1['name']))
        && !str_contains($foreignProfile, 'id="trophy-vitrine"')
        && !str_contains($foreignProfile, 'value="trophy_showcase"'));

    $friendView = $clientB->get('/profile.php?u=' . urlencode($userA['username']))['body'];
    ts_check('Angemeldeter Spieler sieht fremde Vitrine ohne Editor',
        str_contains($friendView, 'class="profile-trophies"')
        && str_contains($friendView, e((string)$a3['name']))
        && !str_contains($friendView, 'id="trophy-vitrine"'));

    $editor = $clientA->get('/profile.php?edit=1')['body'];
    $editorSection = ts_section($editor, 'id="trophy-vitrine"');
    ts_check('Editor bietet drei Auswahlfelder und die gespeicherte Reihenfolge',
        $editorSection !== ''
        && substr_count($editorSection, 'name="trophies[]"') === 3
        && str_contains($editorSection, 'name="action" value="trophy_showcase"')
        && str_contains($editorSection, 'name="csrf_token"')
        && preg_match('/value="' . (int)$a3['id'] . '"\s+selected/', $editorSection) === 1
        && preg_match('/value="' . (int)$a1['id'] . '"\s+selected/', $editorSection) === 1
        && str_contains($editorSection, 'Platz 1')
        && str_contains($editorSection, 'Platz 3'),
        $editorSection);

    $unlockedNames = array_map(static fn(array $r): string => e((string)$r['name']), [$a1, $a2, $a3, $a4]);
    $missingUnlocked = array_values(array_filter(
        $unlockedNames,
        static fn(string $name): bool => !str_contains($editorSection, $name)
    ));
    ts_check('Editor listet alle vier freigeschalteten Erfolge und keine gesperrten',
        $missingUnlocked === []
        && substr_count($editorSection, '<option value="') === 3 * (1 + 4)
        && !str_contains($editorSection, 'value="' . (int)$lockedAch['id'] . '"')
        && !str_contains($editorSection, 'value="' . (int)$foreignAch['id'] . '"')
        && !str_contains($editorSection, e((string)$lockedAch['name']))
        && !str_contains($editorSection, e((string)$foreignAch['name'])),
        'fehlend=' . implode(', ', $missingUnlocked));

    $before = trophy_showcase_ids($aId);
    $badRequests = [
        'Doppelter Erfolg' => [[$a2['id'], $a2['id']], 'nur einmal'],
        'Mehr als drei Erfolge' => [[$a1['id'], $a2['id'], $a3['id'], $a4['id']], 'höchstens drei'],
        'Gesperrter Erfolg' => [[$a1['id'], $lockedAch['id']], 'nur Erfolge'],
        'Fremder Erfolg' => [[$a1['id'], $foreignAch['id']], 'nur Erfolge'],
        'Ungültiger Wert' => [['abc'], 'Ungültige Auswahl'],
    ];
    foreach ($badRequests as $label => [$ids, $expectedError]) {
        $r = $clientA->postForm('/profile.php', ['action' => 'trophy_showcase', 'trophies' => $ids]);
        ts_check("HTTP abgelehnt: {$label}",
            $r['code'] === 200
            && str_contains($r['body'], $expectedError)
            && str_contains($r['body'], 'role="alert"')
            && trophy_showcase_ids($aId) === $before);
    }

    $noCsrf = $clientA->postForm(
        '/profile.php',
        ['action' => 'trophy_showcase', 'trophies' => [$a2['id']]],
        true,
        false
    );
    ts_check('HTTP ohne CSRF-Token wird abgelehnt',
        $noCsrf['code'] === 403 && trophy_showcase_ids($aId) === $before);

    $bBefore = trophy_showcase_ids($bId);
    $crossPost = $clientA->postForm('/profile.php?u=' . urlencode($userB['username']), [
        'action'   => 'trophy_showcase',
        'trophies' => [$a2['id']],
    ]);
    ts_check('Fremdes Profil lässt sich per POST nicht ändern',
        $crossPost['code'] === 200
        && trophy_showcase_ids($bId) === $bBefore
        && trophy_showcase_ids($bId) === [(int)$foreignAch['id']]
        && trophy_showcase_ids($aId) === $before);

    $guestPost = $guest->postForm('/profile.php?u=' . urlencode($userA['username']), [
        'action'   => 'trophy_showcase',
        'trophies' => [$a2['id']],
    ]);
    ts_check('Gast kann die Vitrine nicht ändern',
        $guestPost['code'] === 200 && trophy_showcase_ids($aId) === $before);

    // Entfernte Freischaltung verschwindet auch aus der Anzeige.
    dbq('DELETE FROM user_achievements WHERE user_id = ? AND achievement_id = ?', [$aId, (int)$a3['id']]);
    $afterRemove = $clientA->get('/profile.php')['body'];
    $afterSection = ts_section($afterRemove, '<section class="profile-trophies"');
    ts_check('Profilkopf blendet entfernte Freischaltung sofort aus',
        $afterSection !== ''
        && substr_count($afterSection, 'class="trophy-tile"') === 1
        && str_contains($afterSection, e((string)$a1['name']))
        && !str_contains($afterSection, e((string)$a3['name'])));
    $unlockA($a3);

    $clear = $clientA->postForm('/profile.php', [
        'action'   => 'trophy_showcase',
        'trophies' => ['0', '', '0'],
    ]);
    ts_check('Profilformular leert die Vitrine',
        $clear['code'] === 200
        && str_contains($clear['body'], 'Trophäen-Vitrine geleert.')
        && trophy_showcase_ids($aId) === []);
    $emptyProfile = $clientA->get('/profile.php')['body'];
    ts_check('Ohne Auswahl fehlt der Vitrinen-Bereich im Profilkopf',
        !str_contains($emptyProfile, 'class="profile-trophies"')
        && str_contains($emptyProfile, 'id="trophy-vitrine"'));
} catch (Throwable $e) {
    ts_check('Trophäen-Vitrine-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    ts_cleanup();
}

echo "\n";
echo $failures === 0
    ? "Trophäen-Vitrine: alle {$checks} Prüfungen bestanden.\n"
    : "Trophäen-Vitrine: {$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
