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
 *     Spieler und Gäste; manipulierte Formulare ändern nichts.
 *   - Aktionen pick/remove/move (mit und ohne JavaScript), direkte Auswahl aus
 *     der Erfolgsliste (trophy_pick), Sprungziel ?erfolg=<id> zur Erfolgskarte
 *     und Seltenheitszahlen (nur aktive Spielkonten ohne Testkennzeichen).
 *   - Editor mit drei Platz-Kacheln, Kartenauswahl mit Icon und Beschreibung,
 *     Suche, gesperrten Karten bei voller Vitrine und Sprung zu #trophy-vitrine.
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

/** Steht die Meldung einmalig als Alert in der Erfolgskarte? */
function ts_flash_in_achievements(string $body, string $text, string $role): bool
{
    $card = strpos($body, 'id="achievements"');
    if ($card === false) return false;
    $pattern = '/<div class="alert alert-(?:success|error)" role="' . preg_quote($role, '/') . '">(?:(?!<\/div>).)*?'
        . preg_quote($text, '/') . '/s';
    if (preg_match_all($pattern, $body, $matches, PREG_OFFSET_CAPTURE) !== 1) return false;
    return (int)($matches[0][0][1] ?? 0) > $card;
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
    $itemsRarity = achievement_rarity((int)$a3['id'], achievement_rarity_stats());
    ts_check('Anzeige liefert Name, Icon, Spiel und Freischaltdatum sowie Seltenheitszahlen',
        (int)($items[0]['unlocked_count'] ?? -1) === $itemsRarity['unlocked_count']
        && (int)($items[0]['player_count'] ?? -1) === $itemsRarity['player_count']
        && (int)($items[0]['percent'] ?? -1) === $itemsRarity['percent']
        && (bool)($items[0]['rare'] ?? true) === $itemsRarity['rare']
        && ($items[0]['rarity_text'] ?? '') === $itemsRarity['text']
        && $itemsRarity['text'] !== '',
        json_encode($itemsRarity, JSON_UNESCAPED_UNICODE));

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

    // ---------------------------------------------------------- 3b. Aktionen & Seltenheit
    echo "Aktionen, direkte Auswahl & Seltenheit\n";
    $act = trophy_showcase_apply_action([], 'pick:' . $a1['id']);
    ts_check('Aktion pick legt den ersten Erfolg auf Platz 1',
        !empty($act['ok']) && $act['ids'] === [(int)$a1['id']], json_encode($act));
    $act = trophy_showcase_apply_action($act['ids'], 'pick:' . $a2['id']);
    $act = trophy_showcase_apply_action($act['ids'], 'pick:' . $a3['id']);
    ts_check('Aktion pick füllt Platz 1 bis 3 in Reihenfolge',
        !empty($act['ok']) && $act['ids'] === [(int)$a1['id'], (int)$a2['id'], (int)$a3['id']], json_encode($act));
    $fullIds = $act['ids'];
    $act = trophy_showcase_apply_action($fullIds, 'pick:' . $a4['id']);
    ts_check('Aktion pick lehnt den vierten Erfolg ab',
        empty($act['ok'])
        && ($act['error'] ?? '') === 'Die Vitrine ist voll. Entferne zuerst einen Erfolg.'
        && $act['ids'] === $fullIds,
        json_encode($act, JSON_UNESCAPED_UNICODE));
    $act = trophy_showcase_apply_action($fullIds, 'pick:' . $a2['id']);
    ts_check('Aktion pick lehnt einen doppelten Erfolg ab',
        empty($act['ok']) && str_contains((string)($act['error'] ?? ''), 'bereits') && $act['ids'] === $fullIds);
    $act = trophy_showcase_apply_action($fullIds, 'remove:' . $a2['id']);
    ts_check('Aktion remove entfernt und schließt die Lücke',
        !empty($act['ok']) && $act['ids'] === [(int)$a1['id'], (int)$a3['id']], json_encode($act));
    $act = trophy_showcase_apply_action([(int)$a1['id'], (int)$a3['id']], 'remove:' . $a2['id']);
    ts_check('Aktion remove lehnt einen nicht gewählten Erfolg ab',
        empty($act['ok']) && str_contains((string)($act['error'] ?? ''), 'nicht in deiner Vitrine'));
    $act = trophy_showcase_apply_action([(int)$a1['id'], (int)$a2['id']], 'move:2:left');
    ts_check('Aktion move tauscht nach links',
        !empty($act['ok']) && $act['ids'] === [(int)$a2['id'], (int)$a1['id']], json_encode($act));
    $act = trophy_showcase_apply_action([(int)$a1['id'], (int)$a2['id']], 'move:1:right');
    ts_check('Aktion move tauscht nach rechts',
        !empty($act['ok']) && $act['ids'] === [(int)$a2['id'], (int)$a1['id']], json_encode($act));
    $act = trophy_showcase_apply_action([(int)$a1['id'], (int)$a2['id']], 'move:1:left');
    ts_check('Aktion move am linken Rand lässt die Reihenfolge gleich',
        !empty($act['ok']) && $act['ids'] === [(int)$a1['id'], (int)$a2['id']]);
    $act = trophy_showcase_apply_action([(int)$a1['id'], (int)$a2['id']], 'move:2:right');
    ts_check('Aktion move am rechten Rand lässt die Reihenfolge gleich',
        !empty($act['ok']) && $act['ids'] === [(int)$a1['id'], (int)$a2['id']]);
    $invalidActs = ['', 'foo', 'pick:0', 'pick:abc', 'pick:' . $a1['id'] . ':x', 'remove:-5', 'move:0:left', 'move:4:left', 'move:1:up'];
    $invalidOk = true;
    foreach ($invalidActs as $badAction) {
        $bad = trophy_showcase_apply_action([(int)$a1['id']], $badAction);
        if (!empty($bad['ok']) || ($bad['error'] ?? '') !== 'Ungültige Aktion für die Trophäen-Vitrine.' || $bad['ids'] !== [(int)$a1['id']]) {
            $invalidOk = false;
        }
    }
    ts_check('Ungültige Aktionen werden abgelehnt und ändern nichts', $invalidOk);

    $userD = ts_user('d');
    $createdUserIds[] = $userD['id'];
    $dId = $userD['id'];
    foreach ([$a1, $a2, $a3, $a4] as $ach) {
        dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$dId, (int)$ach['id']]);
    }
    $r = trophy_showcase_pick($dId, (int)$a1['id'], 'add');
    ts_check('Direkte Auswahl legt den ersten Erfolg auf Platz 1',
        !empty($r['ok']) && ($r['message'] ?? '') === 'In die Vitrine aufgenommen (Platz 1).'
        && trophy_showcase_ids($dId) === [(int)$a1['id']], json_encode($r, JSON_UNESCAPED_UNICODE));
    trophy_showcase_pick($dId, (int)$a2['id'], 'add');
    $r = trophy_showcase_pick($dId, (int)$a3['id'], 'add');
    ts_check('Direkte Auswahl füllt Platz 2 und 3',
        !empty($r['ok']) && ($r['message'] ?? '') === 'In die Vitrine aufgenommen (Platz 3).'
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a2['id'], (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$a4['id'], 'add');
    ts_check('Direkte Auswahl lehnt bei voller Vitrine ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Vitrine ist voll')
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a2['id'], (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$a1['id'], 'add');
    ts_check('Direkte Auswahl lehnt doppelten Erfolg ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'bereits'));
    $r = trophy_showcase_pick($dId, (int)$a2['id'], 'remove');
    ts_check('Direkte Auswahl entfernt einen Erfolg',
        !empty($r['ok']) && ($r['message'] ?? '') === 'Aus der Vitrine entfernt.'
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$lockedAch['id'], 'add');
    ts_check('Direkte Auswahl lehnt gesperrten Erfolg ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur Erfolge')
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$foreignAch['id'], 'add');
    ts_check('Direkte Auswahl lehnt fremden Erfolg ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur Erfolge'));
    $r = trophy_showcase_pick($dId, (int)$a1['id'], 'toggle');
    ts_check('Direkte Auswahl lehnt unbekannte Aktion ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Ungültige Aktion'));
    $r = trophy_showcase_pick($dId, 0, 'add');
    ts_check('Direkte Auswahl lehnt ungültige ID ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Ungültige Auswahl'));
    $r = trophy_showcase_pick($dId, (int)$a4['id'], 'remove');
    ts_check('Direkte Auswahl entfernt nur gewählte Erfolge',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nicht in deiner Vitrine'));

    $r1 = achievement_rarity(5, ['players' => 100, 'unlocked' => [5 => 9]]);
    ts_check('Seltenheit rechnet Anteil und Text',
        $r1['rare'] === true && $r1['percent'] === 9 && $r1['text'] === '9 von 100 Spielern'
        && $r1['unlocked_count'] === 9 && $r1['player_count'] === 100, json_encode($r1));
    $r2 = achievement_rarity(5, ['players' => 20, 'unlocked' => [5 => 2]]);
    $r3 = achievement_rarity(5, ['players' => 20, 'unlocked' => [5 => 3]]);
    ts_check('Seltenheit nutzt die Grenze 10 % und 20 Spieler',
        $r2['rare'] === true && $r3['rare'] === false && $r3['percent'] === 15);
    $r4 = achievement_rarity(5, ['players' => 19, 'unlocked' => [5 => 0]]);
    $r5 = achievement_rarity(5, ['players' => 100, 'unlocked' => [5 => 11]]);
    ts_check('Seltenheit bleibt bei kleiner Spielerschaft und über 10 % aus',
        $r4['rare'] === false && $r5['rare'] === false && $r5['percent'] === 11);
    $r6 = achievement_rarity(5, ['players' => 0, 'unlocked' => []]);
    ts_check('Seltenheit ohne Spielkonten liefert leeren Text',
        $r6['rare'] === false && $r6['text'] === '' && $r6['player_count'] === 0);
    $r7 = achievement_rarity(5, ['players' => 29, 'unlocked' => [5 => 3]]);
    $r8 = achievement_rarity(5, ['players' => 20, 'unlocked' => [5 => 0]]);
    ts_check('Seltenheit rundet die 10-%-Grenze nicht auf und zählt 0 Freischaltungen als selten',
        $r7['percent'] === 10 && $r7['rare'] === false
        && $r8['percent'] === 0 && $r8['rare'] === true,
        json_encode([$r7, $r8]));

    $tempKey2 = 'ts_rar_' . substr(bin2hex(random_bytes(5)), 0, 10);
    dbq(
        'INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
         VALUES (?, "Temporärer Seltenheits-Erfolg", "Nur für den Test.", "🏆", "stat:games_played", 999999, 0, 0, 9999)',
        [$tempKey2]
    );
    $createdAchievementId = (int)db()->lastInsertId();
    $statsBefore = achievement_rarity_stats();
    $rUser1 = ts_user('r1');
    $rUser2 = ts_user('r2');
    $rUser3 = ts_user('r3');
    $createdUserIds[] = $rUser1['id'];
    $createdUserIds[] = $rUser2['id'];
    $createdUserIds[] = $rUser3['id'];
    dbq('UPDATE users SET is_active = 0 WHERE id = ?', [$rUser2['id']]);
    dbq('UPDATE users SET is_test = 1 WHERE id = ?', [$rUser3['id']]);
    foreach ([$rUser1, $rUser2, $rUser3] as $rUser) {
        dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [(int)$rUser['id'], $createdAchievementId]);
    }
    $statsAfter = achievement_rarity_stats();
    ts_check('Seltenheit zählt nur aktive Spielkonten ohne Testkennzeichen',
        ($statsAfter['players'] ?? 0) === ($statsBefore['players'] ?? 0) + 1
        && (int)($statsAfter['unlocked'][$createdAchievementId] ?? 0) === 1,
        json_encode([
            'before' => $statsBefore['players'] ?? null,
            'after' => $statsAfter['players'] ?? null,
            'unlocked' => $statsAfter['unlocked'][$createdAchievementId] ?? null,
        ]));
    $rarityTemp = achievement_rarity($createdAchievementId, $statsAfter);
    ts_check('Seltenheit eines Test-Erfolgs passt zu den geladenen Zahlen',
        $rarityTemp['unlocked_count'] === 1
        && $rarityTemp['player_count'] === $statsAfter['players']
        && $rarityTemp['text'] === '1 von ' . $statsAfter['players'] . ' Spielern',
        json_encode($rarityTemp));
    dbq('DELETE FROM achievements WHERE id = ?', [$createdAchievementId]);
    $createdAchievementId = 0;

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
    $a1RarityNow = achievement_rarity((int)$a1['id'], achievement_rarity_stats());
    $a3RarityNow = achievement_rarity((int)$a3['id'], achievement_rarity_stats());
    ts_check('Profilkopf zeigt genau die gewählten Erfolge in Reihenfolge',
        $headSection !== ''
        && substr_count($headSection, 'class="trophy-tile"') === 2
        && $posA3 !== false && $posA1 !== false && $posA3 < $posA1
        && str_contains($headSection, e((string)$a1['description']) . ' · Freigeschaltet am 02.01.2026')
        && str_contains($headSection, e((string)$a1['description'] . ' · Freigeschaltet am 02.01.2026 · ' . $a1RarityNow['text']))
        && str_contains($headSection, '<span class="sr-only">' . e((string)$a1['description']) . '</span>')
        && str_contains($headSection, '<span class="sr-only">' . e($a1RarityNow['text'] . ' haben diesen Erfolg.') . '</span>')
        && str_contains($headSection, e((string)$gameAch['game_name']) . ' · 02.01.2026')
        && str_contains($headSection, e((string)$gameAch['game_name']))
        && !str_contains($headSection, e((string)$a2['name']))
        && substr_count($headSection, 'erfolg=' . (int)$a3['id'] . '#erfolg-' . (int)$a3['id']) === 1
        && substr_count($headSection, 'erfolg=' . (int)$a1['id'] . '#erfolg-' . (int)$a1['id']) === 1
        && str_contains($ownProfile, 'id="achievements"')
        && str_contains($ownProfile, 'id="erfolg-' . (int)$a1['id'] . '"'),
        $headSection);
    $rareBadgeCount = (int)$a3RarityNow['rare'] + (int)$a1RarityNow['rare'];
    ts_check('Vitrinen-Kachel zeigt bei seltenen Erfolgen das Abzeichen Selten nur dann',
        substr_count($headSection, '<span class="trophy-rare">Selten</span>') === $rareBadgeCount,
        json_encode(['a3' => $a3RarityNow, 'a1' => $a1RarityNow], JSON_UNESCAPED_UNICODE));

    $ownAchStart = strpos($ownProfile, 'id="achievements"');
    $ownAchBlock = $ownAchStart !== false ? substr($ownProfile, $ownAchStart) : '';
    ts_check('Eigene Erfolgsliste bietet Kartenanker und direkte Vitrinen-Knöpfe',
        $ownAchBlock !== ''
        && str_contains($ownAchBlock, 'id="erfolg-' . (int)$a1['id'] . '"')
        && str_contains($ownAchBlock, 'id="erfolg-' . (int)$a3['id'] . '"')
        && str_contains($ownAchBlock, 'id="erfolg-' . (int)$a2['id'] . '"')
        && str_contains($ownAchBlock, 'id="erfolg-' . (int)$lockedAch['id'] . '"')
        && str_contains($ownAchBlock, 'Platz 1 in der Vitrine')
        && str_contains($ownAchBlock, 'name="achievement_id" value="' . (int)$a3['id'] . '"')
        && str_contains($ownAchBlock, 'name="op" value="remove"')
        && str_contains($ownAchBlock, 'name="op" value="add"')
        && str_contains($ownAchBlock, 'name="action" value="trophy_pick"')
        && str_contains($ownAchBlock, 'Vitrine bearbeiten')
        && str_contains($ownAchBlock, 'class="ach-rarity"')
        && str_contains($ownAchBlock, e($a1RarityNow['text']))
        && !str_contains($ownAchBlock, 'name="achievement_id" value="' . (int)$lockedAch['id'] . '"'),
        substr($ownAchBlock, 0, 500));

    $foreignProfile = $guest->get('/profile.php?u=' . urlencode($userA['username']))['body'];
    $foreignSection = ts_section($foreignProfile, '<section class="profile-trophies"');
    ts_check('Gast sieht die Vitrine eines fremden Profils',
        $foreignSection !== ''
        && substr_count($foreignSection, 'class="trophy-tile"') === 2
        && str_contains($foreignSection, e((string)$a3['name']))
        && str_contains($foreignSection, e((string)$a1['name']))
        && !str_contains($foreignProfile, 'id="trophy-vitrine"')
        && !str_contains($foreignProfile, 'value="trophy_showcase"'));

    $foreignErfolgLink = 'profile.php?u=' . rawurlencode($userA['username']) . '&amp;erfolg=' . (int)$a3['id'] . '#erfolg-' . (int)$a3['id'];
    ts_check('Fremde Vitrine verlinkt mit Profilname und Erfolgs-Sprungziel',
        ($foreignSection !== '' && str_contains($foreignSection, $foreignErfolgLink))
        && str_contains($foreignSection, 'profile.php?u=' . rawurlencode($userA['username']) . '&amp;erfolg=' . (int)$a1['id'] . '#erfolg-' . (int)$a1['id'])
        && !str_contains($foreignProfile, 'value="trophy_pick"'));

    $friendView = $clientB->get('/profile.php?u=' . urlencode($userA['username']))['body'];
    ts_check('Angemeldeter Spieler sieht fremde Vitrine ohne Editor',
        str_contains($friendView, 'class="profile-trophies"')
        && str_contains($friendView, e((string)$a3['name']))
        && !str_contains($friendView, 'id="trophy-vitrine"')
        && !str_contains($friendView, 'value="trophy_pick"'));

    $editor = $clientA->get('/profile.php?edit=1')['body'];
    $editorSection = ts_section($editor, 'id="trophy-vitrine"');
    $posEditorA3 = strpos($editorSection, e((string)$a3['name']));
    $posEditorA1 = strpos($editorSection, e((string)$a1['name']));
    ts_check('Editor zeigt drei Platz-Kacheln mit Vorschau und Tausch-Knöpfen statt Auswahlfeldern',
        $editorSection !== ''
        && substr_count($editorSection, 'name="trophies[]"') === 3
        && substr_count($editorSection, '<select') === 0
        && str_contains($editorSection, 'name="action" value="trophy_showcase"')
        && str_contains($editorSection, 'name="csrf_token"')
        && substr_count($editorSection, 'class="pe-trophy-slot-tile"') === 2
        && substr_count($editorSection, 'class="pe-trophy-slot-empty"') === 1
        && $posEditorA3 !== false && $posEditorA1 !== false && $posEditorA3 < $posEditorA1
        && str_contains($editorSection, 'value="move:1:left"')
        && str_contains($editorSection, 'value="move:2:right"')
        && str_contains($editorSection, 'value="remove:' . (int)$a3['id'] . '"')
        && str_contains($editorSection, e((string)$a3['description']))
        && str_contains($editorSection, e((string)$a1['description']))
        && str_contains($editorSection, 'id="trophy-vitrine-slots"')
        && str_contains($editorSection, 'id="trophy-vitrine-status"')
        && str_contains($editorSection, 'role="status"')
        && str_contains($editorSection, 'data-trophy-search')
        && str_contains($editor, 'assets/js/trophy-picker.js'),
        $editorSection);

    $unlockedNames = array_map(static fn(array $r): string => e((string)$r['name']), [$a1, $a2, $a3, $a4]);
    $missingUnlocked = array_values(array_filter(
        $unlockedNames,
        static fn(string $name): bool => !str_contains($editorSection, $name)
    ));
    $a2RarityNow = achievement_rarity((int)$a2['id'], achievement_rarity_stats());
    ts_check('Editor zeigt alle vier freigeschalteten Erfolge als Karten mit Icon und Beschreibung',
        $missingUnlocked === []
        && substr_count($editorSection, 'data-trophy-card') === 4
        && str_contains($editorSection, 'data-id="' . (int)$a2['id'] . '"')
        && str_contains($editorSection, 'data-desc="' . e((string)$a2['description']) . '"')
        && str_contains($editorSection, 'data-icon="' . e((string)$a2['icon']) . '"')
        && str_contains($editorSection, 'data-rarity="' . e($a2RarityNow['text']) . '"')
        && substr_count($editorSection, 'data-trophy-pick="add"') === 4
        && substr_count($editorSection, 'data-trophy-pick="remove"') === 6
        && str_contains($editorSection, 'Platz 1 in der Vitrine')
        && str_contains($editorSection, 'Platz 2 in der Vitrine')
        && preg_match('/data-trophy-pick="add" data-id="' . (int)$a2['id'] . '"[^>]*disabled/', $editorSection) === 0
        && !str_contains($editorSection, 'data-id="' . (int)$lockedAch['id'] . '"')
        && !str_contains($editorSection, 'data-id="' . (int)$foreignAch['id'] . '"')
        && !str_contains($editorSection, e((string)$lockedAch['name']))
        && !str_contains($editorSection, e((string)$foreignAch['name'])),
        'fehlend=' . implode(', ', $missingUnlocked));

    // Volle Vitrine: freie Karten und Knöpfe sind gesperrt.
    trophy_showcase_save($aId, [$a1['id'], $a2['id'], $a3['id']]);
    $editorFull = $clientA->get('/profile.php?edit=1')['body'];
    $editorFullSection = ts_section($editorFull, 'id="trophy-vitrine"');
    ts_check('Editor sperrt freie Karten bei drei belegten Plätzen',
        $editorFullSection !== ''
        && substr_count($editorFullSection, 'class="pe-trophy-slot-tile"') === 3
        && substr_count($editorFullSection, 'class="pe-trophy-slot-empty"') === 0
        && preg_match('/data-trophy-pick="add" data-id="' . (int)$a4['id'] . '"[^>]*disabled title="Die Vitrine ist voll/', $editorFullSection) === 1,
        substr($editorFullSection, 0, 500));
    $ownFull = $clientA->get('/profile.php')['body'];
    $ownFullAch = strpos($ownFull, 'id="achievements"') !== false ? substr($ownFull, strpos($ownFull, 'id="achievements"')) : '';
    ts_check('Erfolgsliste sperrt freie Erfolge bei voller Vitrine',
        $ownFullAch !== ''
        && str_contains($ownFullAch, '3 von 3 Plätzen belegt')
        && preg_match('/name="achievement_id" value="' . (int)$a4['id'] . '">\s*<input type="hidden" name="op" value="add">\s*<button[^>]*disabled title="Die Vitrine ist voll/', $ownFullAch) === 1,
        substr($ownFullAch, 0, 500));
    trophy_showcase_save($aId, [$a3['id'], $a1['id']]);

    // Sprungziel ?erfolg=<id>: Gruppe öffnen und Karte markieren.
    $baseProfile = $clientA->get('/profile.php')['body'];
    $ownTarget = $clientA->get('/profile.php?erfolg=' . (int)$a3['id'])['body'];
    $targetPos = strpos($ownTarget, 'id="erfolg-' . (int)$a3['id'] . '"');
    $detailsBefore = $targetPos !== false ? substr($ownTarget, 0, $targetPos) : '';
    $lastDetails = strrpos($detailsBefore, '<details');
    $targetGroupTag = $lastDetails !== false ? substr($detailsBefore, $lastDetails, 120) : '';
    ts_check('Sprungziel öffnet die passende Erfolgsgruppe und markiert die Karte',
        $targetPos !== false
        && str_contains($targetGroupTag, ' open>')
        && preg_match('/<div class="ach-card\s+is-target" id="erfolg-' . (int)$a3['id'] . '" tabindex="-1"/', $ownTarget) === 1
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $ownTarget) === 1
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $baseProfile) === 0
        && !str_contains($baseProfile, 'is-target')
        && str_contains($ownTarget, 'id="erfolg-' . (int)$a1['id'] . '"'),
        $targetGroupTag);

    $lockedTarget = $clientA->get('/profile.php?erfolg=' . (int)$lockedAch['id'])['body'];
    $unknownTarget = $clientA->get('/profile.php?erfolg=999999')['body'];
    $badTarget = $clientA->get('/profile.php?erfolg=abc')['body'];
    ts_check('Gesperrte und unbekannte Erfolgs-IDs öffnen keine Gruppe',
        preg_match_all('/<details class="ach-group[^"]*" open>/', $lockedTarget) === 0
        && !str_contains($lockedTarget, 'is-target')
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $unknownTarget) === 0
        && !str_contains($unknownTarget, 'is-target')
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $badTarget) === 0,
        '');

    $foreignTarget = $guest->get('/profile.php?u=' . rawurlencode($userA['username']) . '&erfolg=' . (int)$a3['id'])['body'];
    $foreignTargetPos = strpos($foreignTarget, 'id="erfolg-' . (int)$a3['id'] . '"');
    $foreignDetailsBefore = $foreignTargetPos !== false ? substr($foreignTarget, 0, $foreignTargetPos) : '';
    $foreignLastDetails = strrpos($foreignDetailsBefore, '<details');
    $foreignGroupTag = $foreignLastDetails !== false ? substr($foreignDetailsBefore, $foreignLastDetails, 120) : '';
    ts_check('Gast springt über ?u=…&erfolg=… zur Erfolgskarte eines fremden Profils',
        $foreignTargetPos !== false
        && str_contains($foreignGroupTag, ' open>')
        && preg_match('/<div class="ach-card\s+is-target" id="erfolg-' . (int)$a3['id'] . '" tabindex="-1"/', $foreignTarget) === 1
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $foreignTarget) === 1
        && !str_contains($foreignTarget, 'value="trophy_pick"'),
        $foreignGroupTag);

    // Direkte Auswahl aus der Erfolgsliste (trophy_pick).
    $pickAdd = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a2['id'], 'op' => 'add',
    ]);
    $pickAddCardPos = strpos($pickAdd['body'], 'id="erfolg-' . (int)$a2['id'] . '"');
    $pickAddAlertPos = $pickAddCardPos !== false
        ? strpos($pickAdd['body'], '<div class="alert alert-success" role="status">', $pickAddCardPos)
        : false;
    $pickAddNextCard = $pickAddCardPos !== false ? strpos($pickAdd['body'], 'id="erfolg-', $pickAddCardPos + 1) : false;
    ts_check('Erfolgsliste legt einen Erfolg auf Platz 3 und meldet es in der Erfolgskarte',
        $pickAdd['code'] === 200
        && ts_flash_in_achievements($pickAdd['body'], 'In die Vitrine aufgenommen (Platz 3).', 'status')
        && $pickAddCardPos !== false && $pickAddAlertPos !== false
        && $pickAddAlertPos > $pickAddCardPos
        && ($pickAddNextCard === false || $pickAddAlertPos < $pickAddNextCard)
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id'], (int)$a2['id']],
        json_encode(trophy_showcase_ids($aId)));
    $pickFull = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a4['id'], 'op' => 'add',
    ]);
    ts_check('Erfolgsliste lehnt bei voller Vitrine sichtbar ab',
        $pickFull['code'] === 200
        && ts_flash_in_achievements($pickFull['body'], 'Die Vitrine ist voll. Entferne zuerst einen Erfolg.', 'alert')
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id'], (int)$a2['id']]);
    $pickErrRedirect = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a4['id'], 'op' => 'remove',
    ], false);
    ts_check('Fehler bei der direkten Auswahl leitet zur sichtbaren Meldung in der Erfolgskarte',
        $pickErrRedirect['code'] === 302
        && str_contains($pickErrRedirect['location'], '#achievements')
        && !str_contains($pickErrRedirect['location'], '#erfolg-'),
        json_encode($pickErrRedirect, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $pickDup = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a1['id'], 'op' => 'add',
    ]);
    ts_check('Erfolgsliste lehnt doppelte Erfolge ab',
        $pickDup['code'] === 200
        && ts_flash_in_achievements($pickDup['body'], 'Dieser Erfolg steht bereits in deiner Vitrine.', 'alert')
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id'], (int)$a2['id']]);
    $pickRemoveRedirect = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a2['id'], 'op' => 'remove',
    ], false);
    ts_check('Erfolgsliste leitet nach dem Entfernen zur Erfolgskarte zurück',
        $pickRemoveRedirect['code'] === 302
        && str_contains($pickRemoveRedirect['location'], 'profile.php?erfolg=' . (int)$a2['id'] . '#erfolg-' . (int)$a2['id'])
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']],
        json_encode($pickRemoveRedirect, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a2['id'], 'op' => 'add',
    ]);
    $pickRemove = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a2['id'], 'op' => 'remove',
    ]);
    ts_check('Erfolgsliste entfernt einen Erfolg und meldet es in der Erfolgskarte',
        $pickRemove['code'] === 200
        && ts_flash_in_achievements($pickRemove['body'], 'Aus der Vitrine entfernt.', 'status')
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']],
        json_encode(trophy_showcase_ids($aId)));
    $pickRemoveAgain = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a2['id'], 'op' => 'remove',
    ]);
    ts_check('Erfolgsliste lehnt das Entfernen eines nicht gewählten Erfolgs ab',
        $pickRemoveAgain['code'] === 200
        && ts_flash_in_achievements($pickRemoveAgain['body'], 'Dieser Erfolg steht nicht in deiner Vitrine.', 'alert')
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']]);
    foreach ([
        'gesperrter Erfolg' => ['achievement_id' => $lockedAch['id'], 'op' => 'add', 'error' => 'nur Erfolge'],
        'fremder Erfolg' => ['achievement_id' => $foreignAch['id'], 'op' => 'add', 'error' => 'nur Erfolge'],
        'unbekannte Aktion' => ['achievement_id' => $a2['id'], 'op' => 'toggle', 'error' => 'Ungültige Aktion'],
        'ungültige ID' => ['achievement_id' => 0, 'op' => 'add', 'error' => 'Ungültige Auswahl'],
    ] as $pickLabel => $pickCase) {
        $pickBad = $clientA->postForm('/profile.php', [
            'action' => 'trophy_pick', 'achievement_id' => $pickCase['achievement_id'], 'op' => $pickCase['op'],
        ]);
        ts_check("Erfolgsliste lehnt ab: {$pickLabel}",
            $pickBad['code'] === 200
            && str_contains($pickBad['body'], $pickCase['error'])
            && str_contains($pickBad['body'], 'role="alert"')
            && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']]);
    }
    $pickNoCsrf = $clientA->postForm(
        '/profile.php',
        ['action' => 'trophy_pick', 'achievement_id' => $a2['id'], 'op' => 'add'],
        true,
        false
    );
    ts_check('Erfolgsliste ohne CSRF-Token wird abgelehnt',
        $pickNoCsrf['code'] === 403 && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']]);
    $pickCross = $clientB->postForm('/profile.php?u=' . rawurlencode($userA['username']), [
        'action' => 'trophy_pick', 'achievement_id' => $a2['id'], 'op' => 'add',
    ]);
    ts_check('Fremdes Profil nimmt keine direkte Auswahl an',
        $pickCross['code'] === 200 && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']]);
    $pickGuest = $guest->postForm('/profile.php?u=' . rawurlencode($userA['username']), [
        'action' => 'trophy_pick', 'achievement_id' => $a3['id'], 'op' => 'remove',
    ]);
    ts_check('Gast kann die Vitrine nicht über die Erfolgsliste ändern',
        $pickGuest['code'] === 200 && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']]);

    // Editor-Aktionen ohne JavaScript (trophy_action).
    $noJsMove = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a3['id'], $a1['id'], '0'],
        'trophy_action' => 'move:2:left',
    ]);
    ts_check('Editor-Aktion ohne JavaScript tauscht die Plätze',
        $noJsMove['code'] === 200
        && str_contains($noJsMove['body'], 'Trophäen-Vitrine gespeichert.')
        && trophy_showcase_ids($aId) === [(int)$a1['id'], (int)$a3['id']],
        json_encode(trophy_showcase_ids($aId)));
    $noJsPick = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a1['id'], $a3['id'], '0'],
        'trophy_action' => 'pick:' . (int)$a4['id'],
    ]);
    ts_check('Editor-Aktion ohne JavaScript legt einen Erfolg auf den freien Platz',
        $noJsPick['code'] === 200
        && str_contains($noJsPick['body'], 'Trophäen-Vitrine gespeichert.')
        && trophy_showcase_ids($aId) === [(int)$a1['id'], (int)$a3['id'], (int)$a4['id']],
        json_encode(trophy_showcase_ids($aId)));
    $noJsFull = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a1['id'], $a3['id'], $a4['id']],
        'trophy_action' => 'pick:' . (int)$a2['id'],
    ]);
    ts_check('Editor-Aktion ohne JavaScript lehnt den vierten Erfolg sichtbar ab',
        $noJsFull['code'] === 200
        && str_contains($noJsFull['body'], 'Die Vitrine ist voll. Entferne zuerst einen Erfolg.')
        && str_contains($noJsFull['body'], 'role="alert"')
        && trophy_showcase_ids($aId) === [(int)$a1['id'], (int)$a3['id'], (int)$a4['id']]);
    $noJsRemove = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a1['id'], $a3['id'], $a4['id']],
        'trophy_action' => 'remove:' . (int)$a3['id'],
    ]);
    ts_check('Editor-Aktion ohne JavaScript entfernt einen Erfolg',
        $noJsRemove['code'] === 200
        && trophy_showcase_ids($aId) === [(int)$a1['id'], (int)$a4['id']],
        json_encode(trophy_showcase_ids($aId)));
    $noJsBad = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a1['id'], $a4['id'], '0'],
        'trophy_action' => 'foo',
    ]);
    ts_check('Editor-Aktion ohne JavaScript lehnt ungültige Aktionen ab',
        $noJsBad['code'] === 200
        && str_contains($noJsBad['body'], 'Ungültige Aktion für die Trophäen-Vitrine.')
        && trophy_showcase_ids($aId) === [(int)$a1['id'], (int)$a4['id']]);
    $noJsBadIds = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => ['abc', $a4['id'], '0'],
        'trophy_action' => 'move:1:left',
    ]);
    ts_check('Editor-Aktion ohne JavaScript lehnt ungültige Auswahl ab',
        $noJsBadIds['code'] === 200
        && str_contains($noJsBadIds['body'], 'Ungültige Auswahl in der Trophäen-Vitrine.')
        && trophy_showcase_ids($aId) === [(int)$a1['id'], (int)$a4['id']]);
    trophy_showcase_save($aId, [$a3['id'], $a1['id']]);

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
