<?php
/**
 * Trophäen-Vitrine im Profil
 * ============================================================================
 * Prüft Migration, Datenhaltung, Serverlogik, HTTP-Ablauf und Anzeige:
 *   - Migration legt user_trophy_showcase idempotent an; Schema, Schlüssel und
 *     Kaskaden stimmen; database.sql und check.php enthalten die Tabelle.
 *   - Vitrine und Plätze müssen im Shop gekauft werden: Vitrine (Platz 1) ab
 *     Level 6, Platz 2 ab Level 12, Platz 3 ab Level 20, jeweils mit Punkten
 *     und Voraussetzung. Ohne Kauf bleiben Anzeige, Editor und Aktionen zu.
 *   - Feste Plätze 1 bis 3: Einsetzen ersetzt nur den Platz, Leeren lässt eine
 *     Lücke; die anderen Plätze rücken nicht nach. Nur gekaufte Plätze zählen.
 *   - Höchstens drei freigeschaltete Erfolge; Duplikate, gesperrte, fremde,
 *     unbekannte, zu viele IDs und gesperrte Plätze werden abgelehnt.
 *   - Freischaltung entfernen, Erfolg löschen und Konto löschen räumen per
 *     Kaskade auf.
 *   - Speichern im Profil (CSRF), Anzeige im Profilkopf für Eigentümer, fremde
 *     Spieler und Gäste; manipulierte Formulare ändern nichts. Die Erfolgsliste
 *     zeigt die Erfolgs-Icons.
 *   - Aktionen pick:<platz>:<id>/remove:<platz> (mit und ohne JavaScript),
 *     direkte Auswahl aus der Erfolgsliste (trophy_pick), Sprungziel
 *     ?erfolg=<id> zur Erfolgskarte und Seltenheitszahlen (nur aktive
 *     Spielkonten ohne Testkennzeichen).
 *   - Editor: drei kompakte Platz-Kacheln, Platz antippen öffnet die Liste aller
 *     Erfolge mit Icon und Beschreibung, Suche, Filtern (Alle, Selten, Neueste,
 *     Spiel) und Sortierung; gesperrte Plätze zeigen Preis, Mindestlevel und
 *     Fehlbetrag und lassen sich direkt im Editor kaufen (Feld trophy_buy_slot
 *     im Vitrinen-Formular, Auswahl wird mitgespeichert).
 *   - Vitrine-Erfolge: „Erste Trophäe“, „Zweite Trophäe“ und „Volle Vitrine“
 *     (nur gekaufte belegte Plätze), Punkte/XP und Meldung (ohne Kosmetik-Belohnung).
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

/** HTML-Ausschnitt einer Shop-Karte anhand ihres Ankers. */
function ts_card(string $html, string $key): string
{
    $start = strpos($html, 'id="item-' . $key . '"');
    if ($start === false) return '';
    $end = strpos($html, '</article>', $start);
    return $end === false ? '' : substr($html, $start, $end - $start);
}

/** Aktions-Knopf einer Erfolgskarte im Editor. */
function ts_card_button(string $html, int $achievementId): string
{
    $cardStart = strpos($html, 'data-trophy-card data-id="' . $achievementId . '"');
    if ($cardStart === false) return '';
    $btnStart = strpos($html, '<button', $cardStart);
    if ($btnStart === false) return '';
    $btnEnd = strpos($html, '</button>', $btnStart);
    return $btnEnd === false ? '' : substr($html, $btnStart, $btnEnd - $btnStart + 9);
}

/** Karten-Ausschnitt einer Erfolgskarte im Editor. */
function ts_trophy_card(string $html, int $achievementId): string
{
    $cardStart = strpos($html, 'data-trophy-card data-id="' . $achievementId . '"');
    if ($cardStart === false) return '';
    $start = strrpos(substr($html, 0, $cardStart), '<article');
    $end = strpos($html, '</article>', $cardStart);
    if ($start === false || $end === false) return '';
    return substr($html, $start, $end - $start + 10);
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

/** Einmalige Freischaltung ohne Punkteabzug (Testdaten). */
function ts_grant(int $userId, string $itemKey): void
{
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "cosmetic", 0, NOW())',
        [$userId, $itemKey]
    );
    store_clear_cache();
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
    ts_run_migration('migrate-store_106-vitrine-achievements.sql');
    ts_run_migration('migrate-store_106-vitrine-achievements.sql');
    $showcaseAch = dbq(
        'SELECT ach_key, condition_type, condition_value, points_reward, xp_reward FROM achievements
          WHERE ach_key IN ("showcase_first", "showcase_second", "showcase_full")'
    )->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    ts_check('Migration legt drei Vitrine-Erfolge idempotent an',
        count($showcaseAch) === 3
        && ($showcaseAch['showcase_first']['condition_type'] ?? '') === 'trophy_showcase'
        && (int)($showcaseAch['showcase_first']['condition_value'] ?? 0) === 1
        && (int)($showcaseAch['showcase_first']['points_reward'] ?? 0) === 60
        && (int)($showcaseAch['showcase_first']['xp_reward'] ?? 0) === 60
        && ($showcaseAch['showcase_second']['condition_type'] ?? '') === 'trophy_showcase'
        && (int)($showcaseAch['showcase_second']['condition_value'] ?? 0) === 2
        && (int)($showcaseAch['showcase_second']['points_reward'] ?? 0) === 120
        && (int)($showcaseAch['showcase_second']['xp_reward'] ?? 0) === 120
        && ($showcaseAch['showcase_full']['condition_type'] ?? '') === 'trophy_showcase'
        && (int)($showcaseAch['showcase_full']['condition_value'] ?? 0) === 3
        && (int)($showcaseAch['showcase_full']['points_reward'] ?? 0) === 250
        && (int)($showcaseAch['showcase_full']['xp_reward'] ?? 0) === 250,
        json_encode($showcaseAch, JSON_UNESCAPED_UNICODE));
    ts_check('database.sql und README enthalten die Vitrine-Erfolge und ihre Migration',
        str_contains($dump, "('showcase_first'") && str_contains($dump, "('showcase_second'") && str_contains($dump, "('showcase_full'")
        && str_contains($readme, 'migrate-store_106-vitrine-achievements.sql')
        && str_contains($readme, '137 Achievements'));

    ts_run_migration('migrate-store_107-achievement-icons.sql');
    ts_run_migration('migrate-store_107-achievement-icons.sql');
    $iconRows = dbq('SELECT ach_key, icon FROM achievements')->fetchAll(PDO::FETCH_KEY_PAIR);
    $invalidIcons = [];
    foreach ($iconRows as $iconKey => $iconValue) {
        if (!array_key_exists((string)$iconValue, achievement_icon_paths())) $invalidIcons[] = $iconKey . '=' . $iconValue;
    }
    ts_check('Alle Erfolge nutzen Symbole aus dem festen eigenen Symbolsatz',
        count($iconRows) >= 137 && count(achievement_icon_paths()) >= 40 && $invalidIcons === [],
        implode(', ', $invalidIcons));
    $iconTempKey = 'ts_ico_' . substr(bin2hex(random_bytes(5)), 0, 10);
    dbq(
        'INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
         VALUES (?, "Temporärer Icon-Erfolg", "Nur für den Test.", "🎯", "stat:games_played", 999999, 0, 0, 9999)',
        [$iconTempKey]
    );
    $iconTempId = (int)db()->lastInsertId();
    dbq('UPDATE achievements SET icon = "🎮" WHERE ach_key = "first_game"');
    ts_run_migration('migrate-store_107-achievement-icons.sql');
    $iconFirstGame = (string)db_val('SELECT icon FROM achievements WHERE ach_key = "first_game"');
    $iconTempAfter = (string)db_val('SELECT icon FROM achievements WHERE id = ?', [$iconTempId]);
    dbq('DELETE FROM achievements WHERE id = ?', [$iconTempId]);
    ts_check('Migration 107 stellt bekannte Emojis um und fängt unbekannte Emoji-Werte mit der Trophäe ab',
        $iconFirstGame === 'gamepad' && $iconTempAfter === 'trophy',
        json_encode([$iconFirstGame, $iconTempAfter]));
    $sprite = achievement_icon_sprite();
    ts_check('Symbol-Sprite enthält jedes Symbol und die Anzeige nutzt das eigene SVG',
        substr_count($sprite, '<symbol id="ach-sym-') === count(achievement_icon_paths())
        && str_contains(achievement_icon('🎮'), 'data-ach-icon="gamepad"')
        && str_contains(achievement_icon('🎮'), '<use href="#ach-sym-gamepad"></use>')
        && achievement_icon_name('gibt-es-nicht') === 'trophy'
        && achievement_icon_name('') === 'trophy'
        && achievement_icon_name('🕹') === 'joystick'
        && achievement_icon_name('⚙') === 'gear'
        && achievement_icon_name('♟') === 'chess-pawn'
        && !preg_match('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $sprite));
    ts_check('database.sql und README nutzen den festen Erfolgs-Symbolsatz',
        str_contains($dump, "NOT NULL DEFAULT 'trophy'")
        && str_contains($readme, 'migrate-store_107-achievement-icons.sql')
        && str_contains($readme, 'Erfolgs-Symbolsatz'));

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
    $userNone = ts_user('none');
    $createdUserIds = [$userA['id'], $userB['id'], $userC['id'], $userNone['id']];
    $aId = $userA['id'];
    $bId = $userB['id'];
    $cId = $userC['id'];
    $noneId = $userNone['id'];
    // B besitzt nur die Vitrine (1 Platz), C alle drei Plätze. A kauft erst im
    // nächsten Abschnitt, damit der Zustand ohne Kauf geprüft werden kann.
    ts_grant($bId, 'trophy_showcase');
    foreach (['trophy_showcase', 'trophy_slot_2', 'trophy_slot_3'] as $grantKey) ts_grant($cId, $grantKey);

    $unlockA = function (array $ach, string $unlockedAt = '2026-02-03 12:00:00') use ($aId): void {
        dbq(
            'INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, ?)',
            [$aId, (int)$ach['id'], $unlockedAt]
        );
    };
    $unlockA($a1, '2026-01-02 10:00:00');
    foreach ([$a2, $a3] as $ach) $unlockA($ach);
    // a4 ist frisch freigeschaltet und zählt damit zum Filter „Neueste“.
    $a4UnlockedAt = date('Y-m-d H:i:s');
    $a4UnlockedTs = (int)strtotime($a4UnlockedAt);
    $unlockA($a4, $a4UnlockedAt);
    dbq('INSERT INTO user_achievements (user_id, achievement_id) VALUES (?, ?)', [$bId, (int)$foreignAch['id']]);

    // ---------------------------------------------------------- 3. Helfer
    echo "Datenhaltung & Regeln\n";
    ts_check('Vitrine startet leer',
        trophy_showcase_ids($aId) === []
        && trophy_showcase_items($aId) === []
        && trophy_showcase_ready());

    // Ohne gekaufte Vitrine bleibt alles zu.
    ts_check('Ohne Kauf keine Vitrine: 0 Plätze und leere Platzliste',
        trophy_showcase_owned_slots($aId) === 0
        && trophy_showcase_slots($aId) === [1 => 0, 2 => 0, 3 => 0]
        && trophy_showcase_ids($aId) === []);
    $r = trophy_showcase_save($aId, [$a3['id']]);
    ts_check('Speichern ohne gekaufte Vitrine wird abgelehnt',
        empty($r['ok']) && ($r['error'] ?? '') === trophy_showcase_missing_message()
        && trophy_showcase_ids($aId) === []);
    $r = trophy_showcase_pick($aId, (int)$a1['id'], 'add');
    ts_check('Direkte Auswahl ohne gekaufte Vitrine wird abgelehnt',
        empty($r['ok']) && ($r['error'] ?? '') === trophy_showcase_missing_message());
    $actNone = trophy_showcase_apply_action(trophy_showcase_slots($aId), 'pick:1:' . (int)$a1['id'], trophy_showcase_owned_slots($aId));
    ts_check('Aktion ohne gekaufte Vitrine wird abgelehnt',
        empty($actNone['ok']) && ($actNone['error'] ?? '') === trophy_showcase_missing_message());

    // Vitrine kaufen (Platz 1 inklusive), danach Platz 2 und Platz 3.
    ts_grant($aId, 'trophy_showcase');
    ts_check('Gekaufte Vitrine bringt genau einen Platz',
        trophy_showcase_owned_slots($aId) === 1
        && trophy_showcase_slots($aId) === [1 => 0, 2 => 0, 3 => 0]);
    $r = trophy_showcase_save($aId, [$a3['id'], $a1['id'], $a4['id']]);
    ts_check('Platz 2 und 3 sind vor dem Kauf nicht nutzbar',
        empty($r['ok']) && ($r['error'] ?? '') === trophy_showcase_slot_locked_message(2)
        && trophy_showcase_ids($aId) === []);
    $r = trophy_showcase_save($aId, ['', $a1['id']]);
    ts_check('Speichern auf gesperrtem Platz 2 wird abgelehnt',
        empty($r['ok']) && ($r['error'] ?? '') === trophy_showcase_slot_locked_message(2));
    $pointsBeforeFirst = (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$aId]);
    $xpBeforeFirst = (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$aId]);
    $r = trophy_showcase_save($aId, [$a3['id']]);
    ts_check('Erster Erfolg landet auf Platz 1',
        !empty($r['ok']) && ($r['message'] ?? '') === 'Trophäen-Vitrine gespeichert.'
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => 0, 3 => 0]
        && trophy_showcase_ids($aId) === [(int)$a3['id']]);
    ts_check('Ein belegter Platz schaltet „Erste Trophäe“ frei und gutschreibt Punkte und XP',
        array_column(is_array($r['unlocked'] ?? null) ? $r['unlocked'] : [], 'key') === ['showcase_first']
        && (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                         WHERE ua.user_id = ? AND a.ach_key = "showcase_first"', [$aId]) === 1
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$aId]) === $pointsBeforeFirst + 60
        && (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$aId]) === $xpBeforeFirst + 60
        && (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                         WHERE ua.user_id = ? AND a.ach_key IN ("showcase_second", "showcase_full")', [$aId]) === 0,
        json_encode($r['unlocked'] ?? null, JSON_UNESCAPED_UNICODE));
    $noMoreUnlock = trophy_showcase_save($aId, [$a3['id']]);
    ts_check('Erneutes Speichern mit einem Platz schreibt keine Erfolgsbelohnung doppelt gut',
        !empty($noMoreUnlock['ok'])
        && ($noMoreUnlock['unlocked'] ?? null) === []
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$aId]) === $pointsBeforeFirst + 60);
    ts_check('Erfolgsmeldung nennt einzelne und mehrere neue Erfolge mit Belohnung',
        achievement_unlocked_notice([]) === ''
        && achievement_unlocked_notice([['key' => 'level_10', 'name' => 'Aufsteiger']]) === ' Neuer Erfolg: Aufsteiger.'
        && achievement_unlocked_notice([
            ['key' => 'showcase_first', 'name' => 'Erste Trophäe'],
            ['key' => 'showcase_full', 'name' => 'Volle Vitrine'],
        ]) === ' Neue Erfolge: Erste Trophäe, Volle Vitrine.');
    $r = trophy_showcase_pick($aId, (int)$a1['id'], 'add');
    ts_check('Voller einziger Platz verweist auf weitere Plätze im Shop',
        empty($r['ok'])
        && ($r['error'] ?? '') === 'Alle deine Vitrinen-Plätze sind belegt. Weitere Plätze gibt es im Shop.'
        && trophy_showcase_ids($aId) === [(int)$a3['id']]);

    ts_grant($aId, 'trophy_slot_2');
    ts_check('Platz 2 ist nach dem Kauf nutzbar', trophy_showcase_owned_slots($aId) === 2);
    $r = trophy_showcase_save($aId, ['', $a1['id'], $a4['id']]);
    ts_check('Platz 3 bleibt gesperrt, solange er nicht gekauft ist',
        empty($r['ok']) && ($r['error'] ?? '') === trophy_showcase_slot_locked_message(3)
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => 0, 3 => 0]);
    $r = trophy_showcase_save($aId, [$a3['id'], $a1['id']]);
    ts_check('Zwei Plätze werden in Reihenfolge gespeichert',
        !empty($r['ok'])
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => (int)$a1['id'], 3 => 0]
        && array_column(trophy_showcase_items($aId), 'position') === [1, 2]);
    ts_check('Zweiter belegter Platz schaltet „Zweite Trophäe“ frei',
        array_column(is_array($r['unlocked'] ?? null) ? $r['unlocked'] : [], 'key') === ['showcase_second']
        && (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                         WHERE ua.user_id = ? AND a.ach_key = "showcase_second"', [$aId]) === 1
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$aId]) === $pointsBeforeFirst + 60 + 120,
        json_encode($r['unlocked'] ?? null, JSON_UNESCAPED_UNICODE));

    ts_grant($aId, 'trophy_slot_3');
    ts_check('Gekaufte Vitrine mit Platz 2 und 3 hat drei Plätze', trophy_showcase_owned_slots($aId) === 3);

    $res = trophy_showcase_save($aId, [$a3['id'], $a1['id'], $a4['id']]);
    $items = trophy_showcase_items($aId);
    ts_check('Drei Erfolge werden in Reihenfolge gespeichert',
        !empty($res['ok'])
        && ($res['message'] ?? '') === 'Trophäen-Vitrine gespeichert.'
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => (int)$a1['id'], 3 => (int)$a4['id']]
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
    ts_check('Dritter belegter Platz schaltet „Volle Vitrine“ frei, vergibt aber keinen Vitrinen-Stil',
        array_column(is_array($res['unlocked'] ?? null) ? $res['unlocked'] : [], 'key') === ['showcase_full']
        && !user_owns($aId, 'vitrine_triumph')
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$aId]) === 0
        && achievement_reward_item_keys('showcase_full') === [],
        json_encode($res['unlocked'] ?? null, JSON_UNESCAPED_UNICODE));

    // Feste Plätze: Ersetzen und Leeren lassen die anderen Plätze stehen.
    $res = trophy_showcase_save($aId, [$a3['id'], $a2['id'], $a4['id']]);
    ts_check('Ersetzen auf Platz 2 lässt Platz 1 und 3 unverändert',
        !empty($res['ok'])
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => (int)$a2['id'], 3 => (int)$a4['id']]
        && array_column(trophy_showcase_items($aId), 'position') === [1, 2, 3]
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$aId]) === 3);

    $res = trophy_showcase_save($aId, ['', $a2['id'], $a4['id']]);
    ts_check('Leerer Platz 1 lässt Platz 2 und 3 stehen (kein Nachrücken)',
        !empty($res['ok'])
        && trophy_showcase_slots($aId) === [1 => 0, 2 => (int)$a2['id'], 3 => (int)$a4['id']]
        && trophy_showcase_ids($aId) === [(int)$a2['id'], (int)$a4['id']]
        && array_column(trophy_showcase_items($aId), 'position') === [2, 3]
        && array_map('intval', dbq('SELECT position FROM user_trophy_showcase WHERE user_id = ? ORDER BY position', [$aId])
            ->fetchAll(PDO::FETCH_COLUMN)) === [2, 3]);
    $res = trophy_showcase_save($aId, [$a3['id'], $a2['id'], $a4['id']]);
    ts_check('Neuer Erfolg auf Platz 1 lässt Platz 2 und 3 stehen',
        !empty($res['ok'])
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => (int)$a2['id'], 3 => (int)$a4['id']]);

    $res = trophy_showcase_save($aId, ['0', '']);
    ts_check('Leere Auswahl leert die Vitrine',
        !empty($res['ok'])
        && ($res['message'] ?? '') === 'Trophäen-Vitrine geleert.'
        && trophy_showcase_ids($aId) === []
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$aId]) === 0);
    ts_check('Erfolge bleiben nach dem Leeren der Vitrine freigeschaltet',
        ($res['unlocked'] ?? null) === []
        && !user_owns($aId, 'vitrine_triumph')
        && (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                         WHERE ua.user_id = ? AND a.ach_key IN ("showcase_first", "showcase_second", "showcase_full")', [$aId]) === 3);

    $res = trophy_showcase_save($aId, [0, (string)$a2['id'], '', (string)$a3['id']]);
    ts_check('Vier Listeneinträge werden abgelehnt',
        empty($res['ok']) && str_contains((string)($res['error'] ?? ''), 'höchstens drei')
        && trophy_showcase_ids($aId) === []);
    $res = trophy_showcase_save($aId, [1 => $a2['id'], 3 => $a3['id']]);
    ts_check('Zuordnung Platz => Erfolg speichert auf den festen Plätzen',
        !empty($res['ok'])
        && trophy_showcase_slots($aId) === [1 => (int)$a2['id'], 2 => 0, 3 => (int)$a3['id']]
        && array_column(trophy_showcase_items($aId), 'position') === [1, 3]);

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

    $r = trophy_showcase_save($bId, ['', $foreignAch['id']]);
    ts_check('Platz 2 bleibt für Besitzer nur einer Vitrine gesperrt',
        empty($r['ok']) && ($r['error'] ?? '') === trophy_showcase_slot_locked_message(2)
        && trophy_showcase_ids($bId) === []);
    $r = trophy_showcase_save($bId, [$a1['id']]);
    ts_check('Anderer Spieler kann fremden Erfolg nicht wählen',
        empty($r['ok']) && trophy_showcase_ids($bId) === []);
    $r = trophy_showcase_save($bId, [$foreignAch['id']]);
    ts_check('Eigener freigeschalteter Erfolg wird gespeichert',
        !empty($r['ok']) && trophy_showcase_ids($bId) === [(int)$foreignAch['id']]
        && trophy_showcase_slots($bId) === [1 => (int)$foreignAch['id'], 2 => 0, 3 => 0]);
    $showcaseProgressB = achievement_progress($bId, 'trophy_showcase', 3);
    $bStatsRow = db_row('SELECT games_played, wins, total_points, level FROM user_stats WHERE user_id = ?', [$bId]);
    ts_check('Vitrine-Fortschritt zählt nur gekaufte belegte Plätze: „1 von 3 Plätzen“',
        $showcaseProgressB === ['current' => 1, 'target' => 3, 'percent' => 33, 'near' => false, 'text' => '1 von 3 Plätzen']
        && eval_achievement_condition(db(), $bId, 'trophy_showcase', 1, $bStatsRow, 0) === true
        && eval_achievement_condition(db(), $bId, 'trophy_showcase', 2, $bStatsRow, 0) === false,
        json_encode($showcaseProgressB, JSON_UNESCAPED_UNICODE));

    // Kaskade: Freischaltung entfernen. A hat Platz 1 = a1, Platz 2 = a2.
    dbq('DELETE FROM user_achievements WHERE user_id = ? AND achievement_id = ?', [$aId, (int)$a1['id']]);
    ts_check('Entfernte Freischaltung verschwindet per Kaskade aus der Vitrine',
        trophy_showcase_slots($aId) === [1 => 0, 2 => (int)$a2['id'], 3 => 0]
        && trophy_showcase_ids($aId) === [(int)$a2['id']]
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$aId]) === 1);
    $res = trophy_showcase_save($aId, trophy_showcase_slots($aId));
    ts_check('Gespeicherter Platz bleibt nach der Kaskade erhalten',
        !empty($res['ok'])
        && (int)db_val('SELECT position FROM user_trophy_showcase WHERE user_id = ? AND achievement_id = ?', [$aId, (int)$a2['id']]) === 2);
    $unlockA($a1, '2026-01-02 10:00:00');

    // Kaskade: Erfolg löschen (temporärer Erfolg).
    $tempKey = 'ts_tmp_' . substr(bin2hex(random_bytes(5)), 0, 10);
    dbq(
        'INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
         VALUES (?, "Temporärer Vitrinen-Erfolg", "Nur für den Test.", "trophy", "stat:games_played", 999999, 0, 0, 9999)',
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
        && (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                         WHERE ua.user_id = ? AND a.ach_key = "showcase_first"', [$cId]) === 1
        && (int)db_val('SELECT COUNT(*) FROM user_achievements WHERE user_id = ?', [$cId]) === 1);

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
    $act = trophy_showcase_apply_action([], 'pick:1:' . (int)$a1['id'], 3);
    ts_check('Aktion pick:1 legt den ersten Erfolg auf Platz 1',
        !empty($act['ok']) && $act['slots'] === [1 => (int)$a1['id'], 2 => 0, 3 => 0], json_encode($act));
    $act = trophy_showcase_apply_action($act['slots'], 'pick:2:' . (int)$a2['id'], 3);
    $act = trophy_showcase_apply_action($act['slots'], 'pick:3:' . (int)$a3['id'], 3);
    ts_check('Aktion pick belegt Platz 1 bis 3 an den festen Plätzen',
        !empty($act['ok']) && $act['slots'] === [1 => (int)$a1['id'], 2 => (int)$a2['id'], 3 => (int)$a3['id']], json_encode($act));
    $fullSlots = $act['slots'];
    $act = trophy_showcase_apply_action($fullSlots, 'pick:2:' . (int)$a4['id'], 3);
    ts_check('Aktion pick ersetzt den Erfolg auf dem gewählten Platz',
        !empty($act['ok']) && $act['slots'] === [1 => (int)$a1['id'], 2 => (int)$a4['id'], 3 => (int)$a3['id']], json_encode($act));
    $act = trophy_showcase_apply_action($fullSlots, 'pick:1:' . (int)$a1['id'], 3);
    ts_check('Aktion pick lehnt denselben Erfolg auf demselben Platz ab',
        empty($act['ok']) && ($act['error'] ?? '') === 'Dieser Erfolg steht bereits auf Platz 1.'
        && $act['slots'] === $fullSlots, json_encode($act, JSON_UNESCAPED_UNICODE));
    $act = trophy_showcase_apply_action($fullSlots, 'pick:3:' . (int)$a1['id'], 3);
    ts_check('Aktion pick lehnt doppelten Erfolg auf einem anderen Platz ab',
        empty($act['ok']) && ($act['error'] ?? '') === 'Dieser Erfolg steht bereits in deiner Vitrine.'
        && $act['slots'] === $fullSlots, json_encode($act, JSON_UNESCAPED_UNICODE));
    $act = trophy_showcase_apply_action($fullSlots, 'remove:1', 3);
    ts_check('Aktion remove:1 lässt Platz 2 und 3 stehen (kein Nachrücken)',
        !empty($act['ok']) && $act['slots'] === [1 => 0, 2 => (int)$a2['id'], 3 => (int)$a3['id']], json_encode($act));
    $gapSlots = $act['slots'];
    $act = trophy_showcase_apply_action($gapSlots, 'remove:1', 3);
    ts_check('Aktion remove lehnt einen leeren Platz ab',
        empty($act['ok']) && ($act['error'] ?? '') === 'Auf Platz 1 steht kein Erfolg.'
        && $act['slots'] === $gapSlots, json_encode($act, JSON_UNESCAPED_UNICODE));
    $act = trophy_showcase_apply_action($gapSlots, 'pick:1:' . (int)$a4['id'], 3);
    ts_check('Aktion pick füllt die Lücke auf Platz 1 wieder',
        !empty($act['ok']) && $act['slots'] === [1 => (int)$a4['id'], 2 => (int)$a2['id'], 3 => (int)$a3['id']]);
    $act = trophy_showcase_apply_action([1 => (int)$a1['id'], 2 => 0, 3 => 0], 'pick:2:' . (int)$a2['id'], 1);
    ts_check('Aktion auf nicht gekauften Platz 2 wird abgelehnt',
        empty($act['ok']) && ($act['error'] ?? '') === 'Platz 2 ist nicht freigeschaltet. Kaufe ihn im Profil-Editor.'
        && $act['slots'] === [1 => (int)$a1['id'], 2 => 0, 3 => 0], json_encode($act, JSON_UNESCAPED_UNICODE));
    $act = trophy_showcase_apply_action([1 => (int)$a1['id'], 2 => 0, 3 => 0], 'remove:2', 1);
    ts_check('Aktion remove auf nicht gekauften Platz 2 wird abgelehnt',
        empty($act['ok']) && ($act['error'] ?? '') === 'Platz 2 ist nicht freigeschaltet. Kaufe ihn im Profil-Editor.');
    $act = trophy_showcase_apply_action($fullSlots, 'remove:2', 0);
    ts_check('Aktion ohne gekaufte Vitrine wird mit Hinweis abgelehnt',
        empty($act['ok']) && ($act['error'] ?? '') === trophy_showcase_missing_message());

    $invalidActs = ['', 'foo', 'pick:0:5', 'pick:4:5', 'pick:1:0', 'pick:1:abc', 'pick:abc:5', 'pick:1', 'pick:1:2:3',
        'remove', 'remove:0', 'remove:4', 'remove:abc', 'remove:-5', 'move:2:left', 'move:1:right'];
    $invalidOk = true;
    foreach ($invalidActs as $badAction) {
        $bad = trophy_showcase_apply_action($fullSlots, $badAction, 3);
        if (!empty($bad['ok']) || ($bad['error'] ?? '') !== 'Ungültige Aktion für die Trophäen-Vitrine.' || $bad['slots'] !== $fullSlots) {
            $invalidOk = false;
        }
    }
    ts_check('Ungültige Aktionen werden abgelehnt und ändern nichts', $invalidOk);
    $normalized = trophy_showcase_normalize_slots([1 => 5, 2 => '7', 3 => 7, 4 => 9]);
    ts_check('Platz-Normalisierung verwirft doppelte und fremde Plätze',
        $normalized === [1 => 5, 2 => 7, 3 => 0], json_encode($normalized));

    $userD = ts_user('d');
    $createdUserIds[] = $userD['id'];
    $dId = $userD['id'];
    foreach (['trophy_showcase', 'trophy_slot_2', 'trophy_slot_3'] as $grantKey) ts_grant($dId, $grantKey);
    foreach ([$a1, $a2, $a3, $a4] as $ach) {
        dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$dId, (int)$ach['id']]);
    }
    $r = trophy_showcase_pick($dId, (int)$a1['id'], 'add');
    ts_check('Direkte Auswahl legt den ersten Erfolg auf Platz 1',
        !empty($r['ok']) && ($r['message'] ?? '') === 'In die Vitrine aufgenommen (Platz 1).'
        && trophy_showcase_slots($dId) === [1 => (int)$a1['id'], 2 => 0, 3 => 0], json_encode($r, JSON_UNESCAPED_UNICODE));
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
    ts_check('Direkte Auswahl entfernt einen Erfolg und lässt die Lücke',
        !empty($r['ok']) && ($r['message'] ?? '') === 'Aus der Vitrine entfernt.'
        && trophy_showcase_slots($dId) === [1 => (int)$a1['id'], 2 => 0, 3 => (int)$a3['id']]
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$lockedAch['id'], 'add');
    ts_check('Direkte Auswahl lehnt gesperrten Erfolg ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur Erfolge')
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$foreignAch['id'], 'add');
    ts_check('Direkte Auswahl lehnt fremden Erfolg ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur Erfolge')
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$a1['id'], 'toggle');
    ts_check('Direkte Auswahl lehnt unbekannte Aktion ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Ungültige Aktion'));
    $r = trophy_showcase_pick($dId, 0, 'add');
    ts_check('Direkte Auswahl lehnt ungültige ID ab',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Ungültige Auswahl'));
    $r = trophy_showcase_pick($dId, (int)$a4['id'], 'add');
    ts_check('Direkte Auswahl füllt den ersten freien Platz wieder auf',
        !empty($r['ok']) && ($r['message'] ?? '') === 'In die Vitrine aufgenommen (Platz 2).'
        && trophy_showcase_slots($dId) === [1 => (int)$a1['id'], 2 => (int)$a4['id'], 3 => (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$a1['id'], 'remove');
    ts_check('Entfernen von Platz 1 über die Erfolgsliste lässt Platz 2 und 3 stehen',
        !empty($r['ok']) && trophy_showcase_slots($dId) === [1 => 0, 2 => (int)$a4['id'], 3 => (int)$a3['id']]
        && trophy_showcase_ids($dId) === [(int)$a4['id'], (int)$a3['id']]
        && array_column(trophy_showcase_items($dId), 'position') === [2, 3]);
    $r = trophy_showcase_pick($dId, (int)$a1['id'], 'add');
    ts_check('Nächste Aufnahme belegt Platz 1 wieder',
        !empty($r['ok']) && ($r['message'] ?? '') === 'In die Vitrine aufgenommen (Platz 1).'
        && trophy_showcase_slots($dId) === [1 => (int)$a1['id'], 2 => (int)$a4['id'], 3 => (int)$a3['id']]);
    $r = trophy_showcase_pick($dId, (int)$a2['id'], 'remove');
    ts_check('Direkte Auswahl entfernt nur gewählte Erfolge',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nicht in deiner Vitrine'));
    $r = trophy_showcase_pick($dId, (int)$lockedAch['id'], 'add');
    ts_check('Volle Vitrine meldet bei gesperrtem Erfolg die fehlende Freischaltung',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur Erfolge')
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a4['id'], (int)$a3['id']],
        json_encode($r, JSON_UNESCAPED_UNICODE));
    $r = trophy_showcase_pick($dId, 999999, 'add');
    ts_check('Volle Vitrine meldet bei unbekanntem Erfolg die fehlende Freischaltung',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur Erfolge')
        && trophy_showcase_ids($dId) === [(int)$a1['id'], (int)$a4['id'], (int)$a3['id']],
        json_encode($r, JSON_UNESCAPED_UNICODE));

    // Ein gekaufter Platz: erst Freischaltung, dann Voll-Hinweis auf den Shop, Leeren geht.
    $r = trophy_showcase_pick($bId, (int)$lockedAch['id'], 'add');
    ts_check('Einzelner Platz prüft auch bei voller Vitrine zuerst die Freischaltung',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'nur Erfolge')
        && trophy_showcase_slots($bId) === [1 => (int)$foreignAch['id'], 2 => 0, 3 => 0],
        json_encode($r, JSON_UNESCAPED_UNICODE));
    dbq('INSERT INTO user_achievements (user_id, achievement_id) VALUES (?, ?)', [$bId, (int)$a2['id']]);
    $r = trophy_showcase_pick($bId, (int)$a2['id'], 'add');
    ts_check('Einzelner Platz verweist bei voller Vitrine auf weitere Plätze im Shop',
        empty($r['ok'])
        && ($r['error'] ?? '') === 'Alle deine Vitrinen-Plätze sind belegt. Weitere Plätze gibt es im Shop.'
        && trophy_showcase_slots($bId) === [1 => (int)$foreignAch['id'], 2 => 0, 3 => 0],
        json_encode($r, JSON_UNESCAPED_UNICODE));
    dbq('DELETE FROM user_achievements WHERE user_id = ? AND achievement_id = ?', [$bId, (int)$a2['id']]);
    $r = trophy_showcase_pick($bId, (int)$foreignAch['id'], 'remove');
    ts_check('Einzelner Platz lässt sich leeren',
        !empty($r['ok']) && ($r['message'] ?? '') === 'Aus der Vitrine entfernt.'
        && trophy_showcase_slots($bId) === [1 => 0, 2 => 0, 3 => 0]);
    $r = trophy_showcase_pick($bId, (int)$foreignAch['id'], 'add');
    ts_check('Einzelner Platz nimmt den Erfolg wieder auf Platz 1 auf',
        !empty($r['ok']) && ($r['message'] ?? '') === 'In die Vitrine aufgenommen (Platz 1).'
        && trophy_showcase_slots($bId) === [1 => (int)$foreignAch['id'], 2 => 0, 3 => 0]);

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
         VALUES (?, "Temporärer Seltenheits-Erfolg", "Nur für den Test.", "trophy", "stat:games_played", 999999, 0, 0, 9999)',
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

    // ---------------------------------------------------------- 4. Kauf im Shop
    echo "Kauf im Shop\n";
    $catalogShowcase = store_item('trophy_showcase');
    $catalogSlot2 = store_item('trophy_slot_2');
    $catalogSlot3 = store_item('trophy_slot_3');
    $profileSlots = store_profile_slots();
    ts_check('Shop-Katalog führt Vitrine und beide Plätze mit Preis, Level und Voraussetzung',
        $catalogShowcase !== null && $catalogSlot2 !== null && $catalogSlot3 !== null
        && ($catalogShowcase['price'] ?? 0) === 250 && ($catalogShowcase['min_level'] ?? 0) === 6
        && ($catalogShowcase['name'] ?? '') === 'Trophäen-Vitrine'
        && !empty($catalogShowcase['no_equip']) && empty($catalogShowcase['requires'])
        && ($catalogSlot2['price'] ?? 0) === 600 && ($catalogSlot2['min_level'] ?? 0) === 12
        && ($catalogSlot2['name'] ?? '') === 'Vitrine: Platz 2'
        && ($catalogSlot2['requires'] ?? '') === 'trophy_showcase' && !empty($catalogSlot2['no_equip'])
        && ($catalogSlot3['price'] ?? 0) === 1100 && ($catalogSlot3['min_level'] ?? 0) === 20
        && ($catalogSlot3['name'] ?? '') === 'Vitrine: Platz 3'
        && ($catalogSlot3['requires'] ?? '') === 'trophy_slot_2' && !empty($catalogSlot3['no_equip'])
        && ($profileSlots['trophy_showcase']['shop_label'] ?? '') === 'Trophäen-Vitrine'
        && empty($profileSlots['trophy_showcase']['editor']),
        json_encode([$catalogShowcase, $catalogSlot2, $catalogSlot3], JSON_UNESCAPED_UNICODE));

    // Konto mit Level 11 und 5000 Punkten: Vitrine kaufbar, Plätze noch gesperrt.
    $shopUser = ts_user('shop');
    $createdUserIds[] = $shopUser['id'];
    $shopId = $shopUser['id'];
    dbq('UPDATE user_stats SET total_points = 5000, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(11), 11, $shopId]);
    $clientShop = new TrophyClient($baseUrl);
    ts_check('Kauf-Konto kann sich anmelden', $clientShop->login($shopUser['username'], TROPHY_TEST_PASSWORD));

    // Unter Level 6 ist die Vitrine noch gesperrt.
    $lowUser = ts_user('low');
    $createdUserIds[] = $lowUser['id'];
    dbq('UPDATE user_stats SET total_points = 5000, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(5), 5, $lowUser['id']]);
    $clientLow = new TrophyClient($baseUrl);
    ts_check('Kauf-Konto unter Level 6 kann sich anmelden', $clientLow->login($lowUser['username'], TROPHY_TEST_PASSWORD));
    $lowCard = ts_card($clientLow->get('/shop.php?tab=style')['body'], 'trophy_showcase');
    $buyLow = $clientLow->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_showcase']);
    ts_check('Vitrine verlangt Mindestlevel 6',
        str_contains($lowCard, 'Gesperrt')
        && preg_match('/<button[^>]*disabled[^>]*>\s*Gesperrt/s', $lowCard) === 1
        && $buyLow['code'] === 200
        && str_contains($buyLow['body'], 'Dafür brauchst du Level 6.')
        && !user_owns($lowUser['id'], 'trophy_showcase')
        && trophy_showcase_owned_slots($lowUser['id']) === 0
        && user_points_balance($lowUser['id']) === 5000,
        $lowCard);

    $shopPage = $clientShop->get('/shop.php?tab=style')['body'];
    $cardShowcase = ts_card($shopPage, 'trophy_showcase');
    $cardSlot2 = ts_card($shopPage, 'trophy_slot_2');
    $cardSlot3 = ts_card($shopPage, 'trophy_slot_3');
    ts_check('Shop zeigt Vitrine und Plätze als eigene Karten mit Preis und Level',
        $cardShowcase !== '' && $cardSlot2 !== '' && $cardSlot3 !== ''
        && str_contains($cardShowcase, 'Trophäen-Vitrine') && str_contains($cardShowcase, '250 Punkte')
        && str_contains($cardShowcase, 'ab Level 6') && preg_match('/>\s*Kaufen\s*</', $cardShowcase) === 1
        && str_contains($cardSlot2, 'Vitrine: Platz 2') && str_contains($cardSlot2, '600 Punkte')
        && str_contains($cardSlot2, 'ab Level 12') && str_contains($cardSlot2, 'Gesperrt')
        && str_contains($cardSlot3, 'Vitrine: Platz 3') && str_contains($cardSlot3, '1.100 Punkte')
        && str_contains($cardSlot3, 'ab Level 20') && str_contains($cardSlot3, 'Gesperrt')
        && preg_match('/<button[^>]*disabled[^>]*>\s*Gesperrt/s', $cardSlot2) === 1,
        $cardSlot2);

    $buySlot2Locked = $clientShop->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_2']);
    ts_check('Platz 2 verlangt Level 12',
        $buySlot2Locked['code'] === 200
        && str_contains($buySlot2Locked['body'], 'Dafür brauchst du Level 12.')
        && !user_owns($shopId, 'trophy_slot_2') && user_points_balance($shopId) === 5000);
    $buySlot3Locked = $clientShop->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_3']);
    ts_check('Platz 3 verlangt Level 20',
        $buySlot3Locked['code'] === 200
        && str_contains($buySlot3Locked['body'], 'Dafür brauchst du Level 20.')
        && !user_owns($shopId, 'trophy_slot_3') && user_points_balance($shopId) === 5000);

    $buyBase = $clientShop->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_showcase']);
    ts_check('Vitrine lässt sich im Shop kaufen und bringt Platz 1',
        $buyBase['code'] === 200
        && str_contains($buyBase['body'], 'Trophäen-Vitrine freigeschaltet.')
        && user_owns($shopId, 'trophy_showcase')
        && trophy_showcase_owned_slots($shopId) === 1
        && user_points_balance($shopId) === 4750
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ?', [$shopId, 'trophy_showcase']) === 0);
    $buyAgain = $clientShop->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_showcase']);
    ts_check('Vitrine lässt sich nicht doppelt kaufen',
        str_contains($buyAgain['body'], 'Diesen Artikel besitzt du bereits.') && user_points_balance($shopId) === 4750);

    $shopPageAfterBase = $clientShop->get('/shop.php?tab=style')['body'];
    ts_check('Shop zeigt gekaufte Vitrine als freigeschaltet, Platz 2 bleibt bis Level 12 gesperrt',
        str_contains(ts_card($shopPageAfterBase, 'trophy_showcase'), 'Freigeschaltet')
        && !str_contains(ts_card($shopPageAfterBase, 'trophy_showcase'), 'Kaufen')
        && str_contains(ts_card($shopPageAfterBase, 'trophy_slot_2'), 'Gesperrt')
        && !str_contains(ts_card($shopPageAfterBase, 'trophy_showcase'), '>Anlegen')
        && !str_contains(ts_card($shopPageAfterBase, 'trophy_showcase'), 'action" value="equip"'));

    dbq('UPDATE user_stats SET total_points = 5000, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(12), 12, $shopId]);
    $buySlot2 = $clientShop->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_2']);
    ts_check('Platz 2 ist ab Level 12 kaufbar',
        $buySlot2['code'] === 200
        && str_contains($buySlot2['body'], 'Vitrine: Platz 2 freigeschaltet.')
        && user_owns($shopId, 'trophy_slot_2')
        && trophy_showcase_owned_slots($shopId) === 2
        && user_points_balance($shopId) === 4150);
    $buySlot3Early = $clientShop->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_3']);
    ts_check('Platz 3 bleibt bis Level 20 gesperrt',
        str_contains($buySlot3Early['body'], 'Dafür brauchst du Level 20.')
        && !user_owns($shopId, 'trophy_slot_3') && trophy_showcase_owned_slots($shopId) === 2);

    dbq('UPDATE user_stats SET total_points = 5000, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(20), 20, $shopId]);
    $buySlot3 = $clientShop->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_3']);
    ts_check('Platz 3 ist ab Level 20 kaufbar',
        $buySlot3['code'] === 200
        && str_contains($buySlot3['body'], 'Vitrine: Platz 3 freigeschaltet.')
        && user_owns($shopId, 'trophy_slot_3')
        && trophy_showcase_owned_slots($shopId) === 3
        && user_points_balance($shopId) === 3050);
    $shopPageAfterAll = $clientShop->get('/shop.php?tab=style')['body'];
    $allCards = ts_card($shopPageAfterAll, 'trophy_showcase') . ts_card($shopPageAfterAll, 'trophy_slot_2') . ts_card($shopPageAfterAll, 'trophy_slot_3');
    ts_check('Gekaufte Vitrine und Plätze zeigen Freigeschaltet statt Anlegen',
        substr_count($allCards, 'Freigeschaltet') === 3
        && !str_contains($allCards, '>Kaufen')
        && !str_contains($allCards, '>Anlegen')
        && !str_contains($allCards, 'action" value="equip"'));
    $equipTry = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$shopId]), 'trophy_showcase');
    ts_check('Vitrine und Plätze lassen sich nicht ausrüsten',
        empty($equipTry['ok']) && ($equipTry['error'] ?? '') === 'Dieser Artikel ist nicht ausrüstbar.'
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ?', [$shopId, 'trophy_showcase']) === 0);
    $unequipTry = store_unequip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$shopId]), 'trophy_showcase');
    ts_check('Vitrinen-Slot lässt sich nicht über Ausrüsten entfernen',
        empty($unequipTry['ok']) && ($unequipTry['error'] ?? '') === 'Unbekannter Slot.',
        json_encode($unequipTry, JSON_UNESCAPED_UNICODE));

    // Reihenfolge der Voraussetzungen: Platz 2 vor Platz 3, Vitrine vor Platz 2.
    $noBaseUser = ts_user('nobase');
    $createdUserIds[] = $noBaseUser['id'];
    $noBaseId = $noBaseUser['id'];
    dbq('UPDATE user_stats SET total_points = 5000, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(30), 30, $noBaseId]);
    $clientNoBase = new TrophyClient($baseUrl);
    ts_check('Konto ohne Vitrine kann sich anmelden', $clientNoBase->login($noBaseUser['username'], TROPHY_TEST_PASSWORD));
    $noBasePage = $clientNoBase->get('/shop.php?tab=style')['body'];
    ts_check('Shop verlangt für Platz 2 die Vitrine und für Platz 3 Platz 2',
        str_contains(ts_card($noBasePage, 'trophy_slot_2'), 'Braucht Trophäen-Vitrine')
        && str_contains(ts_card($noBasePage, 'trophy_slot_3'), 'Braucht Vitrine: Platz 2')
        && preg_match('/>\s*Kaufen\s*</', ts_card($noBasePage, 'trophy_showcase')) === 1
        && preg_match('/<button[^>]*disabled[^>]*>\s*Braucht Trophäen-Vitrine/s', ts_card($noBasePage, 'trophy_slot_2')) === 1
        && preg_match('/<button[^>]*disabled[^>]*>\s*Braucht Vitrine: Platz 2/s', ts_card($noBasePage, 'trophy_slot_3')) === 1);
    $noBaseSlot2 = $clientNoBase->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_2']);
    ts_check('Platz 2 ohne Vitrine wird mit Voraussetzungs-Hinweis abgelehnt',
        str_contains($noBaseSlot2['body'], 'Dafür brauchst du zuerst: Trophäen-Vitrine.')
        && !user_owns($noBaseId, 'trophy_slot_2') && user_points_balance($noBaseId) === 5000);
    $noBaseSlot3 = $clientNoBase->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_3']);
    ts_check('Platz 3 ohne Platz 2 wird mit Voraussetzungs-Hinweis abgelehnt',
        str_contains($noBaseSlot3['body'], 'Dafür brauchst du zuerst: Vitrine: Platz 2.')
        && !user_owns($noBaseId, 'trophy_slot_3') && user_points_balance($noBaseId) === 5000);
    $noBaseBuyBase = $clientNoBase->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_showcase']);
    $noBasePage2 = $clientNoBase->get('/shop.php?tab=style')['body'];
    $noBaseSlot3Card = ts_card($noBasePage2, 'trophy_slot_3');
    ts_check('Nach dem Vitrinen-Kauf ist Platz 2 kaufbar, Platz 3 verlangt weiter Platz 2',
        str_contains($noBaseBuyBase['body'], 'Trophäen-Vitrine freigeschaltet.')
        && user_points_balance($noBaseId) === 4750
        && preg_match('/>\s*Kaufen\s*</', ts_card($noBasePage2, 'trophy_slot_2')) === 1
        && !str_contains(ts_card($noBasePage2, 'trophy_slot_2'), 'disabled')
        && str_contains($noBaseSlot3Card, 'Braucht Vitrine: Platz 2')
        && preg_match('/<button[^>]*disabled[^>]*>\s*Braucht Vitrine: Platz 2/s', $noBaseSlot3Card) === 1);
    $noBaseBuySlot2 = $clientNoBase->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_2']);
    $noBaseBuySlot3 = $clientNoBase->postForm('/shop.php', ['action' => 'buy', 'item' => 'trophy_slot_3']);
    ts_check('Plätze 2 und 3 lassen sich danach nacheinander kaufen',
        str_contains($noBaseBuySlot2['body'], 'Vitrine: Platz 2 freigeschaltet.')
        && str_contains($noBaseBuySlot3['body'], 'Vitrine: Platz 3 freigeschaltet.')
        && trophy_showcase_owned_slots($noBaseId) === 3
        && user_points_balance($noBaseId) === 3050);

    // ---------------------------------------------------------- 5. HTTP & Anzeige
    echo "Profil, Editor & HTTP\n";
    $clientA = new TrophyClient($baseUrl);
    $clientB = new TrophyClient($baseUrl);
    $guest = new TrophyClient($baseUrl);
    ts_check('Spieler A kann sich anmelden', $clientA->login($userA['username'], TROPHY_TEST_PASSWORD));
    ts_check('Spieler B kann sich anmelden', $clientB->login($userB['username'], TROPHY_TEST_PASSWORD));

    // Besitzer mit einem Platz und ohne Erfolge sieht die passende Zahl im Hinweis.
    $emptyUser = ts_user('empty');
    $createdUserIds[] = $emptyUser['id'];
    ts_grant($emptyUser['id'], 'trophy_showcase');
    $clientEmpty = new TrophyClient($baseUrl);
    ts_check('Konto ohne Erfolge kann sich anmelden', $clientEmpty->login($emptyUser['username'], TROPHY_TEST_PASSWORD));
    $emptyEditor = $clientEmpty->get('/profile.php?edit=1')['body'];
    $emptyEditorSection = ts_section($emptyEditor, 'id="trophy-vitrine"');
    $emptyPreviewSection = ts_section($emptyEditor, 'id="profile-preview"');
    ts_check('Vorschau ohne gewählte Erfolge blendet die Vitrine aus',
        $emptyPreviewSection !== ''
        && str_contains($emptyPreviewSection, 'data-preview-trophies hidden')
        && substr_count($emptyPreviewSection, 'class="pe-pv-trophy"') === 0,
        $emptyPreviewSection);
    ts_check('Editor ohne Erfolge nennt die Zahl der gekauften Plätze und zeigt gesperrte Plätze mit Kaufknopf',
        str_contains($emptyEditor, 'Danach kannst du hier einen Erfolg für deine Vitrine auswählen.')
        && !str_contains($emptyEditor, 'bis zu drei') && !str_contains($emptyEditor, 'bis zu zwei')
        && $emptyEditorSection !== ''
        && !str_contains($emptyEditorSection, 'data-trophy-vitrine')
        && substr_count($emptyEditorSection, 'data-trophy-slot-open=') === 0
        && str_contains($emptyEditorSection, 'Noch keine Erfolge')
        && substr_count($emptyEditorSection, 'pe-trophy-slot is-locked') === 2
        && substr_count($emptyEditorSection, 'name="trophy_buy_slot" value="2"') === 1
        && substr_count($emptyEditorSection, 'name="trophy_buy_slot" value="3"') === 1
        && substr_count($emptyEditorSection, 'pe-trophy-slot-buy" disabled') === 2,
        substr($emptyEditorSection, 0, 800));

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
        && str_contains($headSection, achievement_icon((string)$a3['icon'], 28))
        && str_contains($headSection, achievement_icon((string)$a1['icon'], 28))
        && str_contains($ownProfile, 'id="achievements"')
        && str_contains($ownProfile, 'Erfolgsseite öffnen')
        && !str_contains($ownProfile, 'id="erfolg-'),
        $headSection);
    $rareBadgeCount = (int)$a3RarityNow['rare'] + (int)$a1RarityNow['rare'];
    ts_check('Vitrinen-Kachel zeigt bei seltenen Erfolgen das Abzeichen Selten nur dann',
        substr_count($headSection, '<span class="trophy-rare">Selten</span>') === $rareBadgeCount,
        json_encode(['a3' => $a3RarityNow, 'a1' => $a1RarityNow], JSON_UNESCAPED_UNICODE));

    $ownPreviewSection = ts_section($ownProfile, 'id="profile-preview"');
    $ownMainEnd = strpos($ownProfile, '</main>');
    $ownPreviewPos = strpos($ownProfile, 'id="profile-preview"');
    $previewA3Pos = strpos($ownPreviewSection, e((string)$a3['name']));
    $previewA1Pos = strpos($ownPreviewSection, e((string)$a1['name']));
    ts_check('Vorschau im Profil zeigt die gewählte Vitrine in Reihenfolge und ohne Links',
        $ownPreviewSection !== ''
        && $ownMainEnd !== false && $ownPreviewPos !== false && $ownPreviewPos > $ownMainEnd
        && str_contains($ownPreviewSection, 'data-profile-preview')
        && str_contains($ownPreviewSection, 'data-preview-view')
        && str_contains($ownPreviewSection, 'So sehen andere deinen Profilkopf')
        && str_contains($ownPreviewSection, 'data-preview-trophies')
        && !str_contains($ownPreviewSection, 'data-preview-trophies hidden')
        && substr_count($ownPreviewSection, 'class="pe-pv-trophy"') === 2
        && $previewA3Pos !== false && $previewA1Pos !== false && $previewA3Pos < $previewA1Pos
        && str_contains($ownPreviewSection, '<span class="trophy-emblem pe-pv-emblem" aria-hidden="true">' . achievement_icon((string)$a3['icon'], 18) . '</span>')
        && str_contains($ownPreviewSection, '<span class="trophy-emblem pe-pv-emblem" aria-hidden="true">' . achievement_icon((string)$a1['icon'], 18) . '</span>')
        && substr_count($ownPreviewSection, 'class="trophy-rare pe-pv-rare">Selten</span>') === $rareBadgeCount
        && substr_count($ownPreviewSection, 'pe-pv-trophy-game') === 2
        && !str_contains($ownPreviewSection, e((string)$a2['name']))
        && !str_contains($ownPreviewSection, '<a ')
        && !str_contains($ownPreviewSection, '<button')
        && str_contains($ownProfile, 'assets/js/profile-preview.js')
        && strpos($ownProfile, 'assets/js/profile-preview.js') < strpos($ownProfile, 'assets/js/trophy-picker.js'),
        $ownPreviewSection);

    $ownAchPage = $clientA->get('/achievements.php')['body'];
    $ownAchStart = strpos($ownAchPage, 'id="achievements"');
    $ownAchBlock = $ownAchStart !== false ? substr($ownAchPage, $ownAchStart) : '';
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
        && str_contains($ownAchPage, 'Vitrine bearbeiten')
        && str_contains($ownAchBlock, 'class="ach-rarity"')
        && str_contains($ownAchBlock, e($a1RarityNow['text']))
        && !str_contains($ownAchBlock, 'name="achievement_id" value="' . (int)$lockedAch['id'] . '"'),
        substr($ownAchBlock, 0, 500));

    $ownA1Icon = '<div class="ach-icon" aria-hidden="true">' . achievement_icon((string)$a1['icon'], 18) . '</div>';
    $ownLockedIcon = '<div class="ach-icon" aria-hidden="true">' . achievement_icon((string)$lockedAch['icon'], 18) . '</div>';
    ts_check('Erfolgsliste zeigt auf den Karten die Erfolgs-Icons aus dem Symbol-Sprite',
        array_key_exists((string)$a1['icon'], achievement_icon_paths())
        && array_key_exists((string)$lockedAch['icon'], achievement_icon_paths())
        && preg_match('/id="erfolg-' . (int)$a1['id'] . '"[^>]*>\s*' . preg_quote($ownA1Icon, '/') . '/u', $ownAchBlock) === 1
        && preg_match('/id="erfolg-' . (int)$lockedAch['id'] . '"[^>]*>\s*' . preg_quote($ownLockedIcon, '/') . '/u', $ownAchBlock) === 1
        && substr_count($ownAchPage, '<symbol id="ach-sym-') === count(achievement_icon_paths()),
        substr($ownAchBlock, 0, 400));

    $foreignProfile = $guest->get('/profile.php?u=' . urlencode($userA['username']))['body'];
    $foreignSection = ts_section($foreignProfile, '<section class="profile-trophies"');
    ts_check('Gast sieht die Vitrine eines fremden Profils',
        $foreignSection !== ''
        && substr_count($foreignSection, 'class="trophy-tile"') === 2
        && str_contains($foreignSection, e((string)$a3['name']))
        && str_contains($foreignSection, e((string)$a1['name']))
        && !str_contains($foreignProfile, 'id="trophy-vitrine"')
        && !str_contains($foreignProfile, 'value="trophy_showcase"'));
    ts_check('Fremde Profile und Gäste sehen keine Profil-Vorschau',
        !str_contains($foreignProfile, 'data-profile-preview')
        && !str_contains($foreignProfile, 'id="profile-preview"')
        && !str_contains($foreignProfile, 'assets/js/profile-preview.js'));

    $foreignErfolgLink = 'achievements.php?u=' . rawurlencode($userA['username']) . '&amp;erfolg=' . (int)$a3['id'] . '#erfolg-' . (int)$a3['id'];
    ts_check('Fremde Vitrine verlinkt mit Profilname und Erfolgs-Sprungziel',
        ($foreignSection !== '' && str_contains($foreignSection, $foreignErfolgLink))
        && str_contains($foreignSection, 'achievements.php?u=' . rawurlencode($userA['username']) . '&amp;erfolg=' . (int)$a1['id'] . '#erfolg-' . (int)$a1['id'])
        && !str_contains($foreignProfile, 'value="trophy_pick"'));

    $friendView = $clientB->get('/profile.php?u=' . urlencode($userA['username']))['body'];
    ts_check('Angemeldeter Spieler sieht fremde Vitrine ohne Editor',
        str_contains($friendView, 'class="profile-trophies"')
        && str_contains($friendView, e((string)$a3['name']))
        && !str_contains($friendView, 'id="trophy-vitrine"')
        && !str_contains($friendView, 'value="trophy_pick"')
        && !str_contains($friendView, 'data-profile-preview')
        && !str_contains($friendView, 'id="profile-preview"')
        && !str_contains($friendView, 'assets/js/profile-preview.js'));

    $editor = $clientA->get('/profile.php?edit=1')['body'];
    $editorSection = ts_section($editor, 'id="trophy-vitrine"');
    $posEditorA3 = strpos($editorSection, e((string)$a3['name']));
    $posEditorA1 = strpos($editorSection, e((string)$a1['name']));
    ts_check('Editor zeigt drei kompakte Platz-Kacheln und hält die Erfolgsliste geschlossen',
        $editorSection !== ''
        && str_contains($editorSection, 'data-trophy-vitrine')
        && str_contains($editorSection, 'data-trophy-max-slots="3"')
        && str_contains($editorSection, 'data-trophy-active-slot="0"')
        && substr_count($editorSection, 'name="trophies[]"') === 3
        && substr_count($editorSection, 'data-trophy-hidden') === 3
        && substr_count($editorSection, '<select') === 2
        && str_contains($editorSection, 'role="group" aria-label="Erfolge filtern"')
        && str_contains($editorSection, 'data-trophy-filter="all" aria-pressed="true">Alle</button>')
        && str_contains($editorSection, 'data-trophy-filter="rare" aria-pressed="false"')
        && str_contains($editorSection, 'data-trophy-filter="recent" aria-pressed="false"')
        && str_contains($editorSection, 'data-trophy-game aria-label="Nach Spiel filtern"')
        && str_contains($editorSection, 'data-trophy-sort aria-label="Erfolge sortieren"')
        && str_contains($editorSection, '<option value="">Alle Spiele</option>')
        && str_contains($editorSection, '<option value="Allgemein">Allgemein</option>')
        && str_contains($editorSection, '<option value="default">Standard</option>')
        && str_contains($editorSection, '<option value="rarest">Seltenste zuerst</option>')
        && str_contains($editorSection, '<option value="newest">Neueste zuerst</option>')
        && str_contains($editorSection, '<option value="oldest">Älteste zuerst</option>')
        && str_contains($editorSection, '<option value="name">Name A–Z</option>')
        && str_contains($editorSection, 'Keine Erfolge passen zu Suche und Filtern.')
        && str_contains($editorSection, 'name="action" value="trophy_showcase"')
        && str_contains($editorSection, 'name="csrf_token"')
        && substr_count($editorSection, 'data-trophy-slot-open=') === 3
        && substr_count($editorSection, 'pe-trophy-slot-btn is-filled') === 2
        && substr_count($editorSection, 'class="pe-trophy-slot-empty"') === 1
        && substr_count($editorSection, 'is-locked') === 0
        && $posEditorA3 !== false && $posEditorA1 !== false && $posEditorA3 < $posEditorA1
        && str_contains($editorSection, 'profile.php?edit=1&trophy_slot=1#trophy-vitrine')
        && str_contains($editorSection, 'profile.php?edit=1&trophy_slot=2#trophy-vitrine')
        && str_contains($editorSection, 'profile.php?edit=1&trophy_slot=3#trophy-vitrine')
        && str_contains($editorSection, 'data-trophy-slot-open="1" aria-expanded="false" aria-controls="trophy-picker"')
        && str_contains($editorSection, 'id="trophy-picker" data-trophy-picker hidden')
        && str_contains($editorSection, '2 von 3 Plätzen belegt')
        && str_contains($editorSection, 'id="trophy-vitrine-slots"')
        && str_contains($editorSection, 'id="trophy-vitrine-status"')
        && str_contains($editorSection, 'role="status"')
        && str_contains($editorSection, 'data-trophy-search')
        && !str_contains($editorSection, 'move:')
        && !str_contains($editorSection, 'pe-trophy-slot-desc')
        && !str_contains($editorSection, 'pe-trophy-slot-actions')
        && !str_contains($editorSection, 'data-trophy-pick=')
        && str_contains($editor, 'assets/js/trophy-picker.js'),
        $editorSection);

    $unlockedNames = array_map(static fn(array $r): string => e((string)$r['name']), [$a1, $a2, $a3, $a4]);
    $missingUnlocked = array_values(array_filter(
        $unlockedNames,
        static fn(string $name): bool => !str_contains($editorSection, $name)
    ));
    $a2RarityNow = achievement_rarity((int)$a2['id'], achievement_rarity_stats());
    ts_check('Erfolgsliste im Editor zeigt alle sieben freigeschalteten Erfolge als Karten mit Icon und Beschreibung',
        $missingUnlocked === []
        && substr_count($editorSection, 'data-trophy-card data-id=') === 7
        && substr_count($editorSection, 'data-trophy-card-action data-id=') === 7
        && substr_count($editorSection, 'data-trophy-card-action-text') === 7
        && str_contains($editorSection, 'data-id="' . (int)$a2['id'] . '"')
        && str_contains($editorSection, 'data-desc="' . e((string)$a2['description']) . '"')
        && str_contains($editorSection, 'data-icon="' . e((string)$a2['icon']) . '"')
        && str_contains($editorSection, 'data-rarity="' . e($a2RarityNow['text']) . '"')
        && preg_match_all('/<button type="submit" form="trophy-vitrine-form" name="trophy_action" value=""[^>]* hidden>/', $editorSection) === 7
        && !str_contains($editorSection, 'data-id="' . (int)$lockedAch['id'] . '"')
        && !str_contains($editorSection, 'data-id="' . (int)$foreignAch['id'] . '"')
        && !str_contains($editorSection, e((string)$lockedAch['name']))
        && !str_contains($editorSection, e((string)$foreignAch['name'])),
        'fehlend=' . implode(', ', $missingUnlocked));

    $a4EditorCard = ts_trophy_card($editorSection, (int)$a4['id']);
    $a1EditorCard = ts_trophy_card($editorSection, (int)$a1['id']);
    $a4RarityNow = achievement_rarity((int)$a4['id'], achievement_rarity_stats());
    ts_check('Erfolgsliste kennzeichnet Seltenheit, Freischaltdatum und Neu-Filter je Karte',
        $a4EditorCard !== '' && $a1EditorCard !== ''
        && str_contains($a4EditorCard, 'data-recent="1"')
        && str_contains($a4EditorCard, 'data-unlocked-ts="' . $a4UnlockedTs . '"')
        && str_contains($a4EditorCard, 'data-rarity-pct="' . (int)$a4RarityNow['percent'] . '"')
        && str_contains($a4EditorCard, 'data-rarity-count="' . (int)$a4RarityNow['unlocked_count'] . '"')
        && str_contains($a1EditorCard, 'data-recent="0"')
        && str_contains($a1EditorCard, 'data-unlocked-ts="' . (int)strtotime('2026-01-02 10:00:00') . '"')
        && str_contains($editorSection, 'data-trophy-group data-game="Allgemein"')
        && str_contains($editorSection, 'data-trophy-group data-game="'),
        json_encode([$a4EditorCard, $a1EditorCard], JSON_UNESCAPED_UNICODE));

    $editorSlot2 = $clientA->get('/profile.php?edit=1&trophy_slot=2')['body'];
    $slot2Section = ts_section($editorSlot2, 'id="trophy-vitrine"');
    $slot2PickerOpen = $slot2Section !== ''
        && str_contains($slot2Section, 'data-trophy-active-slot="2"')
        && preg_match('/id="trophy-picker" data-trophy-picker>/', $slot2Section) === 1;
    ts_check('Platz 2 antippen (ohne JavaScript) öffnet die Erfolgsliste für Platz 2',
        $slot2PickerOpen
        && str_contains($slot2Section, 'Erfolg für Platz 2 wählen')
        && str_contains($slot2Section, 'data-trophy-slot-open="2" aria-expanded="true" aria-controls="trophy-picker"')
        && str_contains($slot2Section, 'pe-trophy-slot-btn is-filled is-active')
        && substr_count($slot2Section, 'aria-expanded="true"') === 1,
        substr($slot2Section, 0, 600));
    $slot2A1Btn = ts_card_button($slot2Section, (int)$a1['id']);
    $slot2A2Btn = ts_card_button($slot2Section, (int)$a2['id']);
    $slot2A3Btn = ts_card_button($slot2Section, (int)$a3['id']);
    $slot2A4Btn = ts_card_button($slot2Section, (int)$a4['id']);
    ts_check('Erfolgsliste bietet je Karte einen Knopf: Entfernen, Belegt oder In Platz 2 legen',
        $slot2PickerOpen
        && str_contains($slot2A1Btn, 'value="remove:2"') && str_contains($slot2A1Btn, '>Entfernen</span>')
        && str_contains($slot2A1Btn, 'aus Platz 2 entfernen')
        && !str_contains($slot2A1Btn, 'disabled') && !str_contains($slot2A1Btn, ' hidden')
        && str_contains($slot2A3Btn, 'value="pick:2:' . (int)$a3['id'] . '"')
        && str_contains($slot2A3Btn, '>Belegt Platz 1</span>') && str_contains($slot2A3Btn, 'disabled')
        && str_contains($slot2A3Btn, 'title="Dieser Erfolg steht bereits in deiner Vitrine."')
        && str_contains($slot2A2Btn, 'value="pick:2:' . (int)$a2['id'] . '"')
        && str_contains($slot2A2Btn, '>In Platz 2 legen</span>') && !str_contains($slot2A2Btn, 'disabled')
        && str_contains($slot2A4Btn, 'value="pick:2:' . (int)$a4['id'] . '"')
        && str_contains($slot2A4Btn, '>In Platz 2 legen</span>') && !str_contains($slot2A4Btn, 'disabled'),
        json_encode([$slot2A1Btn, $slot2A3Btn], JSON_UNESCAPED_UNICODE));

    $slot4Section = ts_section($clientA->get('/profile.php?edit=1&trophy_slot=4')['body'], 'id="trophy-vitrine"');
    $slot0Section = ts_section($clientA->get('/profile.php?edit=1&trophy_slot=abc')['body'], 'id="trophy-vitrine"');
    ts_check('Ungültige Platznummer öffnet die Erfolgsliste nicht',
        $slot4Section !== '' && $slot0Section !== ''
        && str_contains($slot4Section, 'data-trophy-active-slot="0"')
        && str_contains($slot4Section, 'id="trophy-picker" data-trophy-picker hidden')
        && str_contains($slot0Section, 'data-trophy-active-slot="0"')
        && str_contains($slot0Section, 'id="trophy-picker" data-trophy-picker hidden'));

    // Spieler B hat nur einen Platz und Level 1: gesperrte Kacheln zeigen den
    // Fehlbetrag und bieten den Direktkauf an (Knopf deaktiviert). Den
    // Erfolgsbonus aus dem ersten Vitrine-Speichern setzen wir dafür zurück.
    dbq('UPDATE user_stats SET total_points = 0, total_xp = 0, level = 1 WHERE user_id = ?', [$bId]);
    $editorBSection = ts_section($clientB->get('/profile.php?edit=1')['body'], 'id="trophy-vitrine"');
    preg_match('/<form[^>]*id="trophy-vitrine-form".*?<\/form>/s', $editorBSection, $editorBMainForm);
    $editorBMainFormHtml = $editorBMainForm[0] ?? '';
    ts_check('Editor zeigt gesperrte Plätze mit fehlendem Level/Punkten und Kaufknopf',
        $editorBSection !== ''
        && str_contains($editorBSection, 'data-trophy-max-slots="1"')
        && substr_count($editorBSection, 'data-trophy-slot-open=') === 1
        && substr_count($editorBSection, 'pe-trophy-slot is-locked') === 2
        && str_contains($editorBSection, 'ab Level 12 · 600 P.')
        && str_contains($editorBSection, 'ab Level 20 · 1.100 P.')
        && str_contains($editorBSection, 'Noch 11 Level · noch 600 Punkte')
        && str_contains($editorBSection, 'Braucht zuerst: Vitrine: Platz 2')
        && str_contains($editorBSection, 'Noch 19 Level · noch 1.100 Punkte')
        && substr_count($editorBSection, 'name="trophy_buy_slot" value="2"') === 1
        && substr_count($editorBSection, 'name="trophy_buy_slot" value="3"') === 1
        && substr_count($editorBSection, 'class="btn btn-primary btn-sm pe-trophy-slot-buy" disabled') === 2
        && substr_count($editorBSection, '>Gesperrt</button>') === 2
        && !str_contains($editorBSection, 'shop.php?tab=style#item-trophy_slot')
        && !str_contains($editorBSection, '>Im Shop</a>')
        && str_contains($editorBSection, '1 von 1 Plätzen belegt'));
    ts_check('Kaufknöpfe liegen im Vitrinen-Formular ohne verschachtelte Formulare',
        $editorBMainFormHtml !== ''
        && substr_count($editorBMainFormHtml, '<form') === 1
        && substr_count($editorBMainFormHtml, 'name="trophy_buy_slot"') === 2
        && str_contains($editorBMainFormHtml, 'name="trophies[]"')
        && substr_count($editorBMainFormHtml, 'name="csrf_token"') === 1
        && substr_count($editorBSection, '<form') === 1,
        $editorBMainFormHtml);
    $editorBLocked = ts_section($clientB->get('/profile.php?edit=1&trophy_slot=2')['body'], 'id="trophy-vitrine"');
    ts_check('Gesperrter Platz lässt sich nicht über die URL öffnen',
        $editorBLocked !== ''
        && !str_contains($editorBLocked, 'data-trophy-active-slot="2"')
        && str_contains($editorBLocked, 'id="trophy-picker" data-trophy-picker hidden')
        && !str_contains($editorBLocked, 'Erfolg für Platz 2 wählen'));

    // Direktkauf im Profil-Editor: Fehlbeträge, Level, Punkte, Voraussetzung.
    $buyer = ts_user('slotbuy');
    $createdUserIds[] = $buyer['id'];
    $buyerId = $buyer['id'];
    dbq('UPDATE user_stats SET total_points = 5000, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(12), 12, $buyerId]);
    ts_grant($buyerId, 'trophy_showcase');
    dbq(
        'INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())',
        [$buyerId, (int)$a1['id']]
    );
    // Für Level 12 und 5.000 Punkte sind diese beiden Erfolge längst verdient;
    // sie sollen die Erfolgsmeldung beim Vitrine-Speichern nicht überlagern.
    dbq(
        'INSERT IGNORE INTO user_achievements (user_id, achievement_id, unlocked_at)
         SELECT ?, id, NOW() FROM achievements WHERE ach_key IN ("points_1000", "level_10")',
        [$buyerId]
    );
    $clientBuyer = new TrophyClient($baseUrl);
    ts_check('Kauf-Konto für den Editor kann sich anmelden', $clientBuyer->login($buyer['username'], TROPHY_TEST_PASSWORD));
    $buyPost = static function (int $slot, array $trophies = [0, 0, 0]): array {
        return ['action' => 'trophy_showcase', 'trophies' => $trophies, 'trophy_buy_slot' => $slot];
    };

    $buyerEditor1 = ts_section($clientBuyer->get('/profile.php?edit=1')['body'], 'id="trophy-vitrine"');
    ts_check('Gesperrter Platz 2 ist ab Level 12 und genug Punkten direkt kaufbar',
        $buyerEditor1 !== ''
        && str_contains($buyerEditor1, 'data-trophy-max-slots="1"')
        && substr_count($buyerEditor1, 'pe-trophy-slot is-locked') === 2
        && str_contains($buyerEditor1, '<button type="submit" name="trophy_buy_slot" value="2" class="btn btn-primary btn-sm pe-trophy-slot-buy" aria-label="Vitrine: Platz 2 – Kaufen">Kaufen</button>')
        && str_contains($buyerEditor1, 'Braucht zuerst: Vitrine: Platz 2')
        && str_contains($buyerEditor1, 'Noch 8 Level')
        && !str_contains($buyerEditor1, 'noch 1.100 Punkte')
        && str_contains($buyerEditor1, 'class="btn btn-primary btn-sm pe-trophy-slot-buy" disabled aria-label="Vitrine: Platz 3 – Gesperrt">Gesperrt</button>'),
        $buyerEditor1);

    $buyerBalanceStart = user_points_balance($buyerId);
    $showcaseFirstPoints = (int)db_val('SELECT points_reward FROM achievements WHERE ach_key = "showcase_first"');
    $buyInvalid1 = $clientBuyer->postForm('/profile.php', $buyPost(1));
    $buyInvalid4 = $clientBuyer->postForm('/profile.php', $buyPost(4));
    $buyInvalidSection = ts_section($buyInvalid1['body'], 'id="trophy-vitrine"');
    ts_check('Direktkauf lehnt ungültige Platznummern ab',
        $buyInvalid1['code'] === 200 && $buyInvalid4['code'] === 200
        && str_contains($buyInvalidSection, 'alert-error')
        && str_contains($buyInvalidSection, 'Diesen Vitrinen-Platz gibt es nicht.')
        && str_contains(ts_section($buyInvalid4['body'], 'id="trophy-vitrine"'), 'Diesen Vitrinen-Platz gibt es nicht.')
        && user_points_balance($buyerId) === $buyerBalanceStart
        && trophy_showcase_owned_slots($buyerId) === 1,
        $buyInvalidSection);

    $buyNoCsrf = $clientBuyer->postForm('/profile.php', $buyPost(2), true, false);
    ts_check('Direktkauf ohne CSRF-Token wird abgelehnt',
        $buyNoCsrf['code'] === 403
        && user_points_balance($buyerId) === $buyerBalanceStart
        && !user_owns($buyerId, 'trophy_slot_2'));

    $crossBuy = $clientB->postForm('/profile.php?u=' . rawurlencode($buyer['username']), $buyPost(2));
    $guestBuy = $guest->postForm('/profile.php?u=' . rawurlencode($buyer['username']), $buyPost(2));
    ts_check('Fremdes Profil und Gast lösen keinen Platz-Kauf aus',
        $crossBuy['code'] === 200 && $guestBuy['code'] === 200
        && user_points_balance($buyerId) === $buyerBalanceStart
        && !user_owns($buyerId, 'trophy_slot_2'));

    $levelBuy = $clientB->postForm('/profile.php', $buyPost(2, [$foreignAch['id'], 0, 0]));
    ts_check('Direktkauf verlangt das Mindestlevel',
        $levelBuy['code'] === 200
        && str_contains(ts_section($levelBuy['body'], 'id="trophy-vitrine"'), 'Dafür brauchst du Level 12.')
        && !user_owns($bId, 'trophy_slot_2')
        && trophy_showcase_owned_slots($bId) === 1
        && trophy_showcase_ids($bId) === [(int)$foreignAch['id']]);

    $buySlot3Low = $clientBuyer->postForm('/profile.php', $buyPost(3));
    $slot3LowSection = ts_section($buySlot3Low['body'], 'id="trophy-vitrine"');
    ts_check('Direktkauf von Platz 3 verlangt zuerst Level 20',
        $buySlot3Low['code'] === 200
        && str_contains($slot3LowSection, 'alert-error')
        && str_contains($slot3LowSection, 'Dafür brauchst du Level 20.')
        && !user_owns($buyerId, 'trophy_slot_3')
        && trophy_showcase_owned_slots($buyerId) === 1
        && user_points_balance($buyerId) === $buyerBalanceStart,
        $slot3LowSection);

    // Level 20 erreicht, aber Platz 2 fehlt: Knopf nennt die Voraussetzung.
    dbq('UPDATE user_stats SET total_points = 5000, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(20), 20, $buyerId]);
    $buyerEditor20 = ts_section($clientBuyer->get('/profile.php?edit=1')['body'], 'id="trophy-vitrine"');
    ts_check('Platz 3 ohne Platz 2 nennt bei genug Level die Voraussetzung im Knopf und sperrt den Kauf',
        !str_contains($buyerEditor20, 'Braucht zuerst: Vitrine: Platz 2')
        && !str_contains($buyerEditor20, 'Noch 8 Level')
        && !str_contains($buyerEditor20, 'Noch 1.100 Punkte')
        && str_contains($buyerEditor20, 'class="btn btn-primary btn-sm pe-trophy-slot-buy" disabled aria-label="Vitrine: Platz 3 – Braucht Vitrine: Platz 2">Braucht Vitrine: Platz 2</button>')
        && str_contains($buyerEditor20, '<button type="submit" name="trophy_buy_slot" value="2" class="btn btn-primary btn-sm pe-trophy-slot-buy" aria-label="Vitrine: Platz 2 – Kaufen">Kaufen</button>'),
        $buyerEditor20);
    $buySlot3Early = $clientBuyer->postForm('/profile.php', $buyPost(3));
    $slot3EarlySection = ts_section($buySlot3Early['body'], 'id="trophy-vitrine"');
    ts_check('Direktkauf von Platz 3 ohne Platz 2 wird mit Voraussetzungs-Hinweis abgelehnt',
        $buySlot3Early['code'] === 200
        && str_contains($slot3EarlySection, 'alert-error')
        && str_contains($slot3EarlySection, 'Dafür brauchst du zuerst: Vitrine: Platz 2.')
        && substr_count($buySlot3Early['body'], 'Dafür brauchst du zuerst: Vitrine: Platz 2.') === 1
        && !user_owns($buyerId, 'trophy_slot_3')
        && trophy_showcase_owned_slots($buyerId) === 1
        && user_points_balance($buyerId) === $buyerBalanceStart,
        $slot3EarlySection);

    // Ungespeicherte Auswahl im Formular: Platz 1 mit a1 belegt, dann Platz 2 kaufen.
    $buySlot2 = $clientBuyer->postForm('/profile.php', $buyPost(2, [$a1['id'], 0, 0]));
    $slot2BoughtSection = ts_section($buySlot2['body'], 'id="trophy-vitrine"');
    ts_check('Platz 2 lässt sich direkt im Profil-Editor kaufen und speichert die Auswahl mit',
        $buySlot2['code'] === 200
        && user_owns($buyerId, 'trophy_slot_2')
        && trophy_showcase_owned_slots($buyerId) === 2
        && $showcaseFirstPoints === 60
        && user_points_balance($buyerId) === $buyerBalanceStart + $showcaseFirstPoints - 600
        && trophy_showcase_slots($buyerId) === [1 => (int)$a1['id'], 2 => 0, 3 => 0]
        && str_contains($slot2BoughtSection, 'data-trophy-max-slots="2"')
        && str_contains($slot2BoughtSection, 'alert-success')
        && str_contains($slot2BoughtSection, 'Vitrine: Platz 2 freigeschaltet.')
        && substr_count($buySlot2['body'], 'Vitrine: Platz 2 freigeschaltet.') === 1
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ?', [$buyerId, 'trophy_showcase']) === 0,
        $slot2BoughtSection);
    ts_check('Kauf im Editor meldet den neuen Erfolg „Erste Trophäe“ in der Meldung',
        str_contains($slot2BoughtSection, 'Vitrine: Platz 2 freigeschaltet. Neuer Erfolg: Erste Trophäe.')
        && (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                         WHERE ua.user_id = ? AND a.ach_key = "showcase_first"', [$buyerId]) === 1,
        $slot2BoughtSection);

    $buyerEditor2 = ts_section($clientBuyer->get('/profile.php?edit=1')['body'], 'id="trophy-vitrine"');
    ts_check('Nach dem Kauf ist Platz 2 offen und Platz 3 ohne Voraussetzung direkt kaufbar',
        $buyerEditor2 !== ''
        && str_contains($buyerEditor2, 'data-trophy-max-slots="2"')
        && substr_count($buyerEditor2, 'data-trophy-slot-open=') === 2
        && substr_count($buyerEditor2, 'pe-trophy-slot is-locked') === 1
        && !str_contains($buyerEditor2, 'name="trophy_buy_slot" value="2"')
        && str_contains($buyerEditor2, 'name="trophy_buy_slot" value="3"')
        && !str_contains($buyerEditor2, 'Braucht zuerst: Vitrine: Platz 2')
        && !str_contains($buyerEditor2, 'pe-trophy-slot-missing')
        && str_contains($buyerEditor2, '<button type="submit" name="trophy_buy_slot" value="3" class="btn btn-primary btn-sm pe-trophy-slot-buy" aria-label="Vitrine: Platz 3 – Kaufen">Kaufen</button>'),
        $buyerEditor2);

    // Level 20, aber nur 600 Punkte: 500 Punkte fehlen für Platz 3.
    dbq('UPDATE user_stats SET total_points = 5000, points_spent = 4400, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(20), 20, $buyerId]);
    $buyerEditor3 = ts_section($clientBuyer->get('/profile.php?edit=1')['body'], 'id="trophy-vitrine"');
    ts_check('Platz 3 zeigt bei zu wenig Punkten den Fehlbetrag und sperrt den Kaufknopf',
        str_contains($buyerEditor3, 'Noch 500 Punkte')
        && !str_contains($buyerEditor3, 'Noch 8 Level')
        && str_contains($buyerEditor3, 'class="btn btn-primary btn-sm pe-trophy-slot-buy" disabled aria-label="Vitrine: Platz 3 – Zu wenig Punkte">Zu wenig Punkte</button>'),
        $buyerEditor3);
    $buyPoor = $clientBuyer->postForm('/profile.php', $buyPost(3, [$a1['id'], 0, 0]));
    $buyPoorSection = ts_section($buyPoor['body'], 'id="trophy-vitrine"');
    ts_check('Direktkauf mit zu wenig Punkten wird abgelehnt und nennt den Fehlbetrag',
        $buyPoor['code'] === 200
        && str_contains($buyPoorSection, 'alert-error')
        && str_contains($buyPoorSection, 'Nicht genug Punkte. Dir fehlen 500.')
        && !user_owns($buyerId, 'trophy_slot_3')
        && user_points_balance($buyerId) === 600
        && trophy_showcase_slots($buyerId) === [1 => (int)$a1['id'], 2 => 0, 3 => 0],
        $buyPoorSection);

    // Genug Punkte: Platz 3 kaufen.
    dbq('UPDATE user_stats SET total_points = 5600, points_spent = 4400, total_xp = ?, level = ? WHERE user_id = ?', [xp_for_level(20), 20, $buyerId]);
    $buyerEditor4 = ts_section($clientBuyer->get('/profile.php?edit=1')['body'], 'id="trophy-vitrine"');
    ts_check('Platz 3 ist mit genug Level und Punkten direkt kaufbar',
        str_contains($buyerEditor4, '<button type="submit" name="trophy_buy_slot" value="3" class="btn btn-primary btn-sm pe-trophy-slot-buy" aria-label="Vitrine: Platz 3 – Kaufen">Kaufen</button>')
        && !str_contains($buyerEditor4, 'pe-trophy-slot-missing')
        && !str_contains($buyerEditor4, 'disabled'),
        $buyerEditor4);
    $buySlot3 = $clientBuyer->postForm('/profile.php', $buyPost(3, [$a1['id'], 0, 0]));
    $slot3BoughtSection = ts_section($buySlot3['body'], 'id="trophy-vitrine"');
    ts_check('Platz 3 lässt sich direkt im Profil-Editor kaufen',
        $buySlot3['code'] === 200
        && user_owns($buyerId, 'trophy_slot_3')
        && trophy_showcase_owned_slots($buyerId) === 3
        && user_points_balance($buyerId) === 100
        && trophy_showcase_slots($buyerId) === [1 => (int)$a1['id'], 2 => 0, 3 => 0]
        && str_contains($slot3BoughtSection, 'data-trophy-max-slots="3"')
        && str_contains($slot3BoughtSection, 'alert-success')
        && str_contains($slot3BoughtSection, 'Vitrine: Platz 3 freigeschaltet.')
        && substr_count($buySlot3['body'], 'Vitrine: Platz 3 freigeschaltet.') === 1
        && substr_count($slot3BoughtSection, 'pe-trophy-slot is-locked') === 0
        && substr_count($slot3BoughtSection, 'pe-trophy-slot-buy') === 0
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ?', [$buyerId, 'trophy_showcase']) === 0,
        $slot3BoughtSection);
    $buyerEditor5 = ts_section($clientBuyer->get('/profile.php?edit=1')['body'], 'id="trophy-vitrine"');
    ts_check('Nach beiden Käufen hat der Editor drei offene Plätze ohne Kaufknöpfe',
        substr_count($buyerEditor5, 'data-trophy-slot-open=') === 3
        && substr_count($buyerEditor5, 'pe-trophy-slot is-locked') === 0
        && !str_contains($buyerEditor5, 'trophy_buy_slot'),
        $buyerEditor5);
    $buyOwnedAgain = $clientBuyer->postForm('/profile.php', $buyPost(2, [$a1['id'], 0, 0]));
    ts_check('Bereits gekaufter Platz lässt sich nicht erneut kaufen',
        str_contains(ts_section($buyOwnedAgain['body'], 'id="trophy-vitrine"'), 'Diesen Artikel besitzt du bereits.')
        && user_points_balance($buyerId) === 100
        && trophy_showcase_slots($buyerId) === [1 => (int)$a1['id'], 2 => 0, 3 => 0]);

    // Konto ohne Vitrine: nur Hinweis und Shop-Link, keine Auswahl im Profil.
    $clientNone = new TrophyClient($baseUrl);
    ts_check('Konto ohne Vitrine kann sich anmelden', $clientNone->login($userNone['username'], TROPHY_TEST_PASSWORD));
    $editorNone = ts_section($clientNone->get('/profile.php?edit=1')['body'], 'id="trophy-vitrine"');
    ts_check('Editor ohne Vitrine zeigt Hinweis und Shop-Link statt Formular',
        $editorNone !== ''
        && str_contains($editorNone, 'pe-trophy-locked')
        && str_contains($editorNone, 'shop.php?tab=style#item-trophy_showcase')
        && str_contains($editorNone, 'Im Shop ansehen')
        && !str_contains($editorNone, 'data-trophy-vitrine')
        && !str_contains($editorNone, 'name="trophies[]"')
        && !str_contains($editorNone, 'data-trophy-picker')
        && !str_contains($editorNone, 'data-trophy-card'),
        $editorNone);
    $noneProfile = $clientNone->get('/profile.php')['body'];
    ts_check('Profil ohne Vitrine zeigt keinen Vitrinen-Link und keine Direktauswahl',
        !str_contains($noneProfile, 'class="profile-trophies"')
        && !str_contains($noneProfile, 'value="trophy_pick"')
        && !str_contains($noneProfile, 'Vitrine bearbeiten')
        && !str_contains($noneProfile, 'Plätzen belegt'));

    // Volle Vitrine: Kacheln gefüllt; im Picker ersetzt ein freier Erfolg den Platz.
    trophy_showcase_save($aId, [$a1['id'], $a2['id'], $a3['id']]);
    $editorFullSection = ts_section($clientA->get('/profile.php?edit=1&trophy_slot=2')['body'], 'id="trophy-vitrine"');
    $fullA1Btn = ts_card_button($editorFullSection, (int)$a1['id']);
    $fullA2Btn = ts_card_button($editorFullSection, (int)$a2['id']);
    $fullA3Btn = ts_card_button($editorFullSection, (int)$a3['id']);
    $fullA4Btn = ts_card_button($editorFullSection, (int)$a4['id']);
    ts_check('Volle Vitrine: drei gefüllte Kacheln, Platz 2 tauscht gegen freien Erfolg',
        $editorFullSection !== ''
        && substr_count($editorFullSection, 'pe-trophy-slot-btn is-filled') === 3
        && substr_count($editorFullSection, 'class="pe-trophy-slot-empty"') === 0
        && str_contains($editorFullSection, '3 von 3 Plätzen belegt')
        && str_contains($fullA2Btn, 'value="remove:2"') && str_contains($fullA2Btn, '>Entfernen</span>')
        && str_contains($fullA1Btn, 'value="pick:2:' . (int)$a1['id'] . '"')
        && str_contains($fullA1Btn, '>Belegt Platz 1</span>') && str_contains($fullA1Btn, 'disabled')
        && str_contains($fullA3Btn, 'value="pick:2:' . (int)$a3['id'] . '"')
        && str_contains($fullA3Btn, '>Belegt Platz 3</span>') && str_contains($fullA3Btn, 'disabled')
        && str_contains($fullA4Btn, 'value="pick:2:' . (int)$a4['id'] . '"')
        && str_contains($fullA4Btn, '>In Platz 2 legen</span>') && !str_contains($fullA4Btn, 'disabled'),
        json_encode([$fullA1Btn, $fullA4Btn], JSON_UNESCAPED_UNICODE));
    $ownFull = $clientA->get('/achievements.php')['body'];
    $ownFullAch = strpos($ownFull, 'id="achievements"') !== false ? substr($ownFull, strpos($ownFull, 'id="achievements"')) : '';
    ts_check('Erfolgsliste sperrt freie Erfolge bei voller Vitrine',
        $ownFullAch !== ''
        && str_contains($ownFull, '3 von 3 Plätzen belegt')
        && preg_match('/name="achievement_id" value="' . (int)$a4['id'] . '">\s*<input type="hidden" name="op" value="add">\s*<button[^>]*disabled title="Die Vitrine ist voll/', $ownFullAch) === 1,
        substr($ownFullAch, 0, 500));
    trophy_showcase_save($aId, [$a3['id'], $a1['id']]);

    // Sprungziel ?erfolg=<id>: Gruppe öffnen und Karte markieren.
    $baseProfile = $clientA->get('/achievements.php')['body'];
    $ownTarget = $clientA->get('/achievements.php?erfolg=' . (int)$a3['id'])['body'];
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

    $lockedTarget = $clientA->get('/achievements.php?erfolg=' . (int)$lockedAch['id'])['body'];
    $unknownTarget = $clientA->get('/achievements.php?erfolg=999999')['body'];
    $badTarget = $clientA->get('/achievements.php?erfolg=abc')['body'];
    ts_check('Gesperrte und unbekannte Erfolgs-IDs öffnen keine Gruppe',
        preg_match_all('/<details class="ach-group[^"]*" open>/', $lockedTarget) === 0
        && !str_contains($lockedTarget, 'is-target')
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $unknownTarget) === 0
        && !str_contains($unknownTarget, 'is-target')
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $badTarget) === 0,
        '');

    $foreignTarget = $guest->get('/achievements.php?u=' . rawurlencode($userA['username']) . '&erfolg=' . (int)$a3['id'])['body'];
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

    // Speichern per Formular meldet neue Erfolge dort, wo die Meldung sonst steht.
    $formUser = ts_user('form');
    $createdUserIds[] = $formUser['id'];
    $formId = $formUser['id'];
    ts_grant($formId, 'trophy_showcase');
    dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$formId, (int)$a1['id']]);
    $clientForm = new TrophyClient($baseUrl);
    ts_check('Konto für Formular-Speichern kann sich anmelden', $clientForm->login($formUser['username'], TROPHY_TEST_PASSWORD));
    $formSave = $clientForm->postForm('/profile.php', [
        'action'   => 'trophy_showcase',
        'trophies' => [(string)$a1['id'], '0', '0'],
    ]);
    ts_check('Speichern per Formular meldet den neuen Erfolg „Erste Trophäe“',
        $formSave['code'] === 200
        && str_contains($formSave['body'], 'Trophäen-Vitrine gespeichert. Neuer Erfolg: Erste Trophäe.')
        && substr_count($formSave['body'], 'Neuer Erfolg: Erste Trophäe.') === 1
        && trophy_showcase_ids($formId) === [(int)$a1['id']],
        substr($formSave['body'], 0, 400));

    // Bestehende Vitrinen vor den Erfolgen: Der Abgleich trägt nur die Erfolge
    // nach, deren Plätze belegt sind, und gutschreibt jede Belohnung einmal.
    $legacyOneUser = ts_user('legacy1');
    $legacyTwoUser = ts_user('legacy2');
    $createdUserIds[] = $legacyOneUser['id'];
    $createdUserIds[] = $legacyTwoUser['id'];
    ts_grant($legacyOneUser['id'], 'trophy_showcase');
    ts_grant($legacyTwoUser['id'], 'trophy_showcase');
    ts_grant($legacyTwoUser['id'], 'trophy_slot_2');
    foreach ([[$legacyOneUser['id'], [$a1]], [$legacyTwoUser['id'], [$a1, $a2]]] as [$legacyUid, $legacyAchs]) {
        foreach ($legacyAchs as $legacyPos => $ach) {
            dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$legacyUid, (int)$ach['id']]);
            dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, ?)', [$legacyUid, (int)$ach['id'], $legacyPos + 1]);
        }
    }
    $syncOneFirst = trophy_showcase_sync_achievements($legacyOneUser['id']);
    $syncOneAgain = trophy_showcase_sync_achievements($legacyOneUser['id']);
    $syncTwo = trophy_showcase_sync_achievements($legacyTwoUser['id']);
    $legacyKeys = static fn(int $legacyUid): array => array_map('strval', dbq(
        'SELECT a.ach_key FROM user_achievements ua
           JOIN achievements a ON a.id = ua.achievement_id
          WHERE ua.user_id = ? AND a.ach_key IN ("showcase_first", "showcase_second", "showcase_full")
          ORDER BY a.sort_order',
        [$legacyUid]
    )->fetchAll(PDO::FETCH_COLUMN));
    ts_check('Nachholen für bestehende Vitrinen vergibt nur die Erfolge der belegten Plätze',
        $syncOneFirst === true && $syncOneAgain === false && $syncTwo === true
        && $legacyKeys($legacyOneUser['id']) === ['showcase_first']
        && $legacyKeys($legacyTwoUser['id']) === ['showcase_first', 'showcase_second']
        && user_points_balance($legacyOneUser['id']) === 60
        && user_points_balance($legacyTwoUser['id']) === 60 + 120
        && !user_owns($legacyTwoUser['id'], 'vitrine_triumph'),
        json_encode([$legacyKeys($legacyOneUser['id']), $legacyKeys($legacyTwoUser['id'])]));

    // Bestehende volle Vitrine ohne Vitrine-Erfolge (z. B. aus der Zeit vor den
    // Erfolgen): Das Öffnen des eigenen Profils trägt Erfolge, Punkte und XP
    // nach – ohne neues Speichern oder Spielen und ohne Kosmetik-Belohnung.
    $legacyUser = ts_user('legacy');
    $createdUserIds[] = $legacyUser['id'];
    $legacyId = $legacyUser['id'];
    foreach (['trophy_showcase', 'trophy_slot_2', 'trophy_slot_3'] as $grantKey) ts_grant($legacyId, $grantKey);
    foreach ([$a1, $a2, $a3] as $slotIndex => $ach) {
        dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$legacyId, (int)$ach['id']]);
        dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, ?)', [$legacyId, (int)$ach['id'], $slotIndex + 1]);
    }
    $legacyBefore = user_points_balance($legacyId);
    $legacyXpBefore = (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$legacyId]);
    $showcaseFullId = (int)db_val('SELECT id FROM achievements WHERE ach_key = "showcase_full"');
    $legacyOtherView = $clientA->get('/profile.php?u=' . rawurlencode($legacyUser['username']));
    ts_check('Fremder Profilaufruf trägt keine Vitrine-Erfolge nach',
        $legacyOtherView['code'] === 200
        && (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                         WHERE ua.user_id = ? AND a.ach_key IN ("showcase_first", "showcase_second", "showcase_full")', [$legacyId]) === 0
        && !user_owns($legacyId, 'vitrine_triumph'));
    $guestLegacy = new TrophyClient($baseUrl);
    $legacyGuestView = $guestLegacy->get('/profile.php?u=' . rawurlencode($legacyUser['username']));
    ts_check('Gast-Profilaufruf trägt keine Vitrine-Erfolge nach',
        $legacyGuestView['code'] === 200
        && (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                         WHERE ua.user_id = ? AND a.ach_key IN ("showcase_first", "showcase_second", "showcase_full")', [$legacyId]) === 0
        && !user_owns($legacyId, 'vitrine_triumph'));
    $clientLegacy = new TrophyClient($baseUrl);
    ts_check('Konto mit bestehender Vitrine kann sich anmelden', $clientLegacy->login($legacyUser['username'], TROPHY_TEST_PASSWORD));
    $legacyProfile = $clientLegacy->get('/profile.php')['body'];
    $legacyBody = $clientLegacy->get('/achievements.php')['body'];
    ts_check('Bestehende volle Vitrine erhält Vitrine-Erfolge beim Öffnen des eigenen Profils, aber keinen Vitrinen-Stil',
        (int)db_val('SELECT COUNT(*) FROM user_achievements ua JOIN achievements a ON a.id = ua.achievement_id
                      WHERE ua.user_id = ? AND a.ach_key IN ("showcase_first", "showcase_second", "showcase_full")', [$legacyId]) === 3
        && !user_owns($legacyId, 'vitrine_triumph')
        && user_points_balance($legacyId) === $legacyBefore + 60 + 120 + 250
        && (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$legacyId]) === $legacyXpBefore + 60 + 120 + 250
        && (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$legacyId]) === 0
        && preg_match('/<div class="ach-card(?![^"]*locked)[^"]*" id="erfolg-' . $showcaseFullId . '"/', $legacyBody) === 1
        && str_contains($legacyProfile, 'Verfügbare Punkte: ' . nf($legacyBefore + 60 + 120 + 250)),
        substr($legacyBody, 0, 200));
    $legacyAgain = $clientLegacy->get('/profile.php')['body'];
    ts_check('Zweiter Profilaufruf schreibt die Erfolgsbelohnung nicht erneut gut',
        $legacyAgain !== ''
        && user_points_balance($legacyId) === $legacyBefore + 60 + 120 + 250
        && (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$legacyId]) === $legacyXpBefore + 60 + 120 + 250);

    // Erfolgsmeldungen nach direkter Auswahl: frische Spielerin mit drei Plätzen.
    $notifyUser = ts_user('notify');
    $createdUserIds[] = $notifyUser['id'];
    $notifyId = $notifyUser['id'];
    foreach (['trophy_showcase', 'trophy_slot_2', 'trophy_slot_3'] as $grantKey) ts_grant($notifyId, $grantKey);
    foreach ([$a1, $a2, $a3] as $ach) {
        dbq('INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())', [$notifyId, (int)$ach['id']]);
    }
    $clientNotify = new TrophyClient($baseUrl);
    ts_check('Konto für Erfolgsmeldungen kann sich anmelden', $clientNotify->login($notifyUser['username'], TROPHY_TEST_PASSWORD));
    $notifyFirst = $clientNotify->postForm('/profile.php', ['action' => 'trophy_pick', 'achievement_id' => $a1['id'], 'op' => 'add']);
    $notifySecond = $clientNotify->postForm('/profile.php', ['action' => 'trophy_pick', 'achievement_id' => $a2['id'], 'op' => 'add']);
    $notifyThird = $clientNotify->postForm('/profile.php', ['action' => 'trophy_pick', 'achievement_id' => $a3['id'], 'op' => 'add']);
    ts_check('Direkte Auswahl meldet neue Vitrine-Erfolge in der Erfolgskarte',
        ts_flash_in_achievements($notifyFirst['body'], 'In die Vitrine aufgenommen (Platz 1). Neuer Erfolg: Erste Trophäe.', 'status')
        && ts_flash_in_achievements($notifySecond['body'], 'In die Vitrine aufgenommen (Platz 2). Neuer Erfolg: Zweite Trophäe.', 'status')
        && ts_flash_in_achievements($notifyThird['body'], 'In die Vitrine aufgenommen (Platz 3). Neuer Erfolg: Volle Vitrine.', 'status')
        && !user_owns($notifyId, 'vitrine_triumph')
        && trophy_showcase_ids($notifyId) === [(int)$a1['id'], (int)$a2['id'], (int)$a3['id']],
        substr($notifyThird['body'], 0, 400));
    $notifyProfile = $clientNotify->get('/achievements.php')['body'];
    $notifyFullId = (int)db_val('SELECT id FROM achievements WHERE ach_key = "showcase_full"');
    $notifyFullCard = '';
    if ($notifyFullId > 0) {
        $notifyPos = strpos($notifyProfile, 'id="erfolg-' . $notifyFullId . '"');
        if ($notifyPos !== false) {
            $notifyStart = strrpos(substr($notifyProfile, 0, $notifyPos), '<div class="ach-card');
            $notifyNext = strpos($notifyProfile, '<div class="ach-card', $notifyPos);
            $notifyFullCard = substr($notifyProfile, (int)$notifyStart, ($notifyNext === false ? strlen($notifyProfile) : $notifyNext) - (int)$notifyStart);
        }
    }
    ts_check('Erfolgskarte „Volle Vitrine“ zeigt keine Kosmetik-Belohnung mehr',
        $notifyFullCard !== ''
        && str_contains($notifyFullCard, 'Volle Vitrine')
        && !str_contains($notifyFullCard, 'ach-reward')
        && !str_contains($notifyFullCard, 'vitrine_triumph'),
        $notifyFullCard);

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
        && str_contains($pickRemoveRedirect['location'], 'achievements.php?erfolg=' . (int)$a2['id'] . '#erfolg-' . (int)$a2['id'])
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
    $pickRemoveFirst = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a3['id'], 'op' => 'remove',
    ]);
    ts_check('Erfolgsliste entfernt Platz 1 und lässt Platz 2 stehen',
        $pickRemoveFirst['code'] === 200
        && ts_flash_in_achievements($pickRemoveFirst['body'], 'Aus der Vitrine entfernt.', 'status')
        && trophy_showcase_slots($aId) === [1 => 0, 2 => (int)$a1['id'], 3 => 0]
        && trophy_showcase_ids($aId) === [(int)$a1['id']],
        json_encode(trophy_showcase_slots($aId)));
    $pickReAddFirst = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $a3['id'], 'op' => 'add',
    ]);
    ts_check('Erneutes Aufnehmen aus der Erfolgsliste belegt Platz 1 wieder',
        $pickReAddFirst['code'] === 200
        && ts_flash_in_achievements($pickReAddFirst['body'], 'In die Vitrine aufgenommen (Platz 1).', 'status')
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => (int)$a1['id'], 3 => 0]
        && trophy_showcase_ids($aId) === [(int)$a3['id'], (int)$a1['id']],
        json_encode(trophy_showcase_slots($aId)));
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
    $noJsPick = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a3['id'], $a1['id'], '0'],
        'trophy_action' => 'pick:3:' . (int)$a4['id'],
    ]);
    ts_check('Editor-Aktion ohne JavaScript legt einen Erfolg auf Platz 3',
        $noJsPick['code'] === 200
        && str_contains($noJsPick['body'], 'Trophäen-Vitrine gespeichert.')
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => (int)$a1['id'], 3 => (int)$a4['id']],
        json_encode(trophy_showcase_slots($aId)));
    $noJsReplace = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a3['id'], $a1['id'], $a4['id']],
        'trophy_action' => 'pick:2:' . (int)$a2['id'],
    ]);
    ts_check('Editor-Aktion ohne JavaScript ersetzt nur den gewählten Platz',
        $noJsReplace['code'] === 200
        && str_contains($noJsReplace['body'], 'Trophäen-Vitrine gespeichert.')
        && trophy_showcase_slots($aId) === [1 => (int)$a3['id'], 2 => (int)$a2['id'], 3 => (int)$a4['id']],
        json_encode(trophy_showcase_slots($aId)));
    $noJsRemove = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a3['id'], $a2['id'], $a4['id']],
        'trophy_action' => 'remove:1',
    ]);
    ts_check('Editor-Aktion ohne JavaScript entfernt Platz 1 ohne Nachrücken',
        $noJsRemove['code'] === 200
        && trophy_showcase_slots($aId) === [1 => 0, 2 => (int)$a2['id'], 3 => (int)$a4['id']]
        && trophy_showcase_ids($aId) === [(int)$a2['id'], (int)$a4['id']],
        json_encode(trophy_showcase_slots($aId)));
    $noJsFill = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => ['0', $a2['id'], $a4['id']],
        'trophy_action' => 'pick:1:' . (int)$a1['id'],
    ]);
    ts_check('Editor-Aktion ohne JavaScript füllt Platz 1 wieder',
        $noJsFill['code'] === 200
        && trophy_showcase_slots($aId) === [1 => (int)$a1['id'], 2 => (int)$a2['id'], 3 => (int)$a4['id']],
        json_encode(trophy_showcase_slots($aId)));
    $noJsIgnoreHidden = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => ['abc', '999999999', '0'],
        'trophy_action' => 'remove:3',
    ]);
    ts_check('Editor-Aktion ohne JavaScript ignoriert die versteckten Felder und entfernt Platz 3',
        $noJsIgnoreHidden['code'] === 200
        && str_contains($noJsIgnoreHidden['body'], 'Trophäen-Vitrine gespeichert.')
        && trophy_showcase_slots($aId) === [1 => (int)$a1['id'], 2 => (int)$a2['id'], 3 => 0],
        json_encode(trophy_showcase_slots($aId)));
    $noJsBad = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a1['id'], $a2['id'], '0'],
        'trophy_action' => 'foo',
    ]);
    ts_check('Editor-Aktion ohne JavaScript lehnt ungültige Aktionen ab',
        $noJsBad['code'] === 200
        && str_contains($noJsBad['body'], 'Ungültige Aktion für die Trophäen-Vitrine.')
        && str_contains($noJsBad['body'], 'role="alert"')
        && trophy_showcase_slots($aId) === [1 => (int)$a1['id'], 2 => (int)$a2['id'], 3 => 0]);
    $noJsBadSlot = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a1['id'], $a2['id'], '0'],
        'trophy_action' => 'pick:1:abc',
    ]);
    ts_check('Editor-Aktion ohne JavaScript lehnt ungültige Erfolgs-ID ab',
        $noJsBadSlot['code'] === 200
        && str_contains($noJsBadSlot['body'], 'Ungültige Aktion für die Trophäen-Vitrine.')
        && trophy_showcase_slots($aId) === [1 => (int)$a1['id'], 2 => (int)$a2['id'], 3 => 0]);
    $noJsRemoveEmpty = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a1['id'], $a2['id'], '0'],
        'trophy_action' => 'remove:3',
    ]);
    ts_check('Editor-Aktion ohne JavaScript meldet leeren Platz sichtbar',
        $noJsRemoveEmpty['code'] === 200
        && str_contains($noJsRemoveEmpty['body'], 'Auf Platz 3 steht kein Erfolg.')
        && str_contains($noJsRemoveEmpty['body'], 'role="alert"')
        && trophy_showcase_slots($aId) === [1 => (int)$a1['id'], 2 => (int)$a2['id'], 3 => 0]);
    trophy_showcase_save($aId, [$a3['id'], $a1['id']]);

    // Gesperrte Plätze und fehlende Vitrine auch per POST.
    $bBeforeLocked = trophy_showcase_slots($bId);
    $noJsLocked = $clientB->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$foreignAch['id'], '0', '0'],
        'trophy_action' => 'pick:2:' . (int)$foreignAch['id'],
    ]);
    ts_check('Editor-Aktion auf gesperrtem Platz 2 wird abgelehnt',
        $noJsLocked['code'] === 200
        && str_contains($noJsLocked['body'], trophy_showcase_slot_locked_message(2))
        && str_contains($noJsLocked['body'], 'role="alert"')
        && trophy_showcase_slots($bId) === $bBeforeLocked,
        json_encode(trophy_showcase_slots($bId)));
    $lockedSlotSave = $clientB->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$foreignAch['id'], (string)$a1['id'], '0'],
    ]);
    ts_check('Speichern auf gesperrtem Platz 2 wird per HTTP abgelehnt',
        $lockedSlotSave['code'] === 200
        && str_contains($lockedSlotSave['body'], trophy_showcase_slot_locked_message(2))
        && str_contains($lockedSlotSave['body'], 'role="alert"')
        && trophy_showcase_slots($bId) === $bBeforeLocked);
    $noJsNone = $clientNone->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [$a1['id']],
        'trophy_action' => 'pick:1:' . (int)$a1['id'],
    ]);
    ts_check('Ohne Vitrine lehnt auch die Editor-Aktion ab',
        $noJsNone['code'] === 200
        && str_contains($noJsNone['body'], trophy_showcase_missing_message())
        && str_contains($noJsNone['body'], 'role="alert"')
        && trophy_showcase_slots($noneId) === [1 => 0, 2 => 0, 3 => 0]);
    $noneSave = $clientNone->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [(string)$a1['id'], '0', '0'],
    ]);
    ts_check('Ohne Vitrine wird auch das Speichern abgelehnt',
        $noneSave['code'] === 200
        && str_contains($noneSave['body'], trophy_showcase_missing_message())
        && str_contains($noneSave['body'], 'role="alert"')
        && (int)db_val('SELECT COUNT(*) FROM user_trophy_showcase WHERE user_id = ?', [$noneId]) === 0);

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

    // Vitrinen-Stile: Klassen im Profilkopf und in der Vorschau, Kacheln im Editor,
    // Ausrüsten und Ablegen per Formular.
    trophy_showcase_save($aId, [$a1['id']]);
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "vitrine_glass", "cosmetic", 0, NOW())', [$aId]);
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "vitrine_gold", "cosmetic", 0, NOW())', [$aId]);
    store_clear_cache();
    $styleEquip = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$aId]), 'vitrine_gold');
    store_clear_cache();
    $styleEditor = $clientA->get('/profile.php?edit=1')['body'];
    ts_check('Profilkopf und Editor-Vorschau tragen den Vitrinen-Stil',
        !empty($styleEquip['ok'])
        && preg_match('/<section class="profile-trophies vitrine-gold" aria-label="Trophäen-Vitrine">/', $styleEditor) === 1
        && str_contains($styleEditor, 'class="profile-trophies pe-pv-trophies vitrine-gold" data-preview-trophies'),
        substr($styleEditor, max(0, (int)strpos($styleEditor, 'profile-trophies') - 40), 200));
    $styleSection = '';
    if (preg_match('/<section class="pe-section">\s*<h4>(?:(?!<\/h4>).)*Vitrinen-Stil<\/h4>.*?<\/section>/s', $styleEditor, $styleMatch) === 1) {
        $styleSection = $styleMatch[0];
    }
    ts_check('Editor zeigt den Abschnitt Vitrinen-Stil mit Kacheln, Vorschau und Standard-Knopf',
        $styleSection !== ''
        && str_contains($styleSection, 'data-preview-equip="trophy_style" data-preview-class="vitrine-glass"')
        && str_contains($styleSection, 'vitrine-preview vitrine-glass')
        && str_contains($styleSection, 'vitrine-preview vitrine-gold')
        && str_contains($styleSection, 'data-preview-clear="trophy_style"')
        && str_contains($styleSection, 'aria-current="true"')
        && !str_contains($styleSection, 'data-preview-equip="trophy_style" data-preview-class="vitrine-gold"'),
        substr($styleSection, 0, 600));
    $panelOf = static function (string $html, string $from, string $to): string {
        $start = strpos($html, $from);
        $end = strpos($html, $to, $start !== false ? $start + 1 : 0);
        return ($start !== false && $end !== false) ? substr($html, $start, $end - $start) : '';
    };
    $lookPanel = $panelOf($styleEditor, 'id="pe-panel-look"', 'id="pe-panel-vitrine"');
    $vitrinePanel = $panelOf($styleEditor, 'id="pe-panel-vitrine"', 'id="pe-panel-konto"');
    ts_check('Vitrinen-Stil und Trophäen-Vitrine liegen im Reiter Vitrine, nicht im Reiter Look',
        $lookPanel !== '' && $vitrinePanel !== ''
        && $styleSection !== '' && str_contains($vitrinePanel, $styleSection)
        && str_contains($vitrinePanel, 'id="trophy-vitrine"')
        && strpos($vitrinePanel, 'id="trophy-vitrine"') < strpos($vitrinePanel, 'Vitrinen-Stil')
        && str_contains($vitrinePanel, 'name="editor_tab" value="vitrine"')
        && substr_count($styleSection, 'name="editor_tab" value="vitrine"') === substr_count($styleSection, '<form ')
        && substr_count($styleSection, '<form ') >= 1
        && !str_contains($lookPanel, 'Vitrinen-Stil')
        && !str_contains($lookPanel, 'id="trophy-vitrine"'),
        substr($vitrinePanel, 0, 500));
    $styleEditorVitrine = $clientA->get('/profile.php?edit=1&tab=vitrine')['body'];
    ts_check('Direktaufruf ?edit=1&tab=vitrine öffnet den Reiter Vitrine mit sichtbarem Panel und Stil-Formularen',
        preg_match('/id="pe-tab-vitrine"[^>]*aria-selected="true"[^>]*tabindex="0"/', $styleEditorVitrine) === 1
        && preg_match('/id="pe-tab-look"[^>]*aria-selected="false"[^>]*tabindex="-1"/', $styleEditorVitrine) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*data-pe-panel="vitrine"[^>]*tabindex="0">/', $styleEditorVitrine) === 1
        && preg_match('/id="pe-panel-look"[^>]*data-pe-panel="look"[^>]*tabindex="0" hidden>/', $styleEditorVitrine) === 1
        && str_contains($styleEditorVitrine, 'assets/js/profile-editor-tabs.js')
        && str_contains($styleEditorVitrine, 'name="editor_tab" value="vitrine"'));
    $slotEditor = $clientA->get('/profile.php?edit=1&tab=look&trophy_slot=2')['body'];
    ts_check('trophy_slot öffnet den Reiter Vitrine auch gegen ?tab=look und klappt die Erfolgsliste auf',
        preg_match('/id="pe-tab-vitrine"[^>]*aria-selected="true"[^>]*tabindex="0"/', $slotEditor) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*data-pe-panel="vitrine"[^>]*tabindex="0">/', $slotEditor) === 1
        && preg_match('/id="pe-panel-look"[^>]*data-pe-panel="look"[^>]*tabindex="0" hidden>/', $slotEditor) === 1
        && str_contains($slotEditor, 'data-trophy-active-slot="2"')
        && preg_match('/id="trophy-vitrine"/', $slotEditor) === 1
        && !preg_match('/id="trophy-picker"[^>]*\shidden/', $slotEditor));
    $styleGuest = $guest->get('/profile.php?u=' . rawurlencode($userA['username']))['body'];
    ts_check('Gast sieht den Vitrinen-Stil im Profilkopf, aber keine Editor-Vorschau',
        preg_match('/<section class="profile-trophies vitrine-gold" aria-label="Trophäen-Vitrine">/', $styleGuest) === 1
        && !str_contains($styleGuest, 'data-preview-trophies'));
    ts_check('Gast sieht weder Editor-Reiter noch Reiter-Skript',
        !str_contains($styleGuest, 'data-pe-tabs')
        && !str_contains($styleGuest, 'profile-editor-tabs.js'));
    $styleSwitch = $clientA->postForm('/profile.php', ['action' => 'cosmetic_equip', 'item' => 'vitrine_glass', 'editor_tab' => 'vitrine']);
    ts_check('Vitrinen-Stil wechselt per Formular und der Profilkopf zeigt die neue Klasse',
        $styleSwitch['code'] === 200
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$aId]) === 'vitrine_glass'
        && preg_match('/<section class="profile-trophies vitrine-glass" aria-label="Trophäen-Vitrine">/', $styleSwitch['body']) === 1);
    ts_check('Vitrinen-Stil-Formular führt zurück in den Reiter Vitrine',
        preg_match('/id="pe-tab-vitrine"[^>]*aria-selected="true"[^>]*tabindex="0"/', $styleSwitch['body']) === 1
        && preg_match('/id="pe-panel-vitrine"[^>]*data-pe-panel="vitrine"[^>]*tabindex="0">/', $styleSwitch['body']) === 1
        && preg_match('/id="pe-panel-look"[^>]*data-pe-panel="look"[^>]*tabindex="0" hidden>/', $styleSwitch['body']) === 1);
    $slotsNow = trophy_showcase_slots($aId);
    $saveRedirect = $clientA->postForm('/profile.php', [
        'action' => 'trophy_showcase',
        'trophies' => [(string)($slotsNow[1] ?? '0'), (string)($slotsNow[2] ?? '0'), (string)($slotsNow[3] ?? '0')],
    ], false);
    ts_check('Vitrine speichern leitet in den Reiter Vitrine zurück',
        $saveRedirect['code'] === 302
        && str_contains($saveRedirect['location'], 'profile.php?edit=1&tab=vitrine'));
    $styleNone = $clientA->postForm('/profile.php', ['action' => 'cosmetic_unequip', 'slot' => 'trophy_style']);
    ts_check('Standard entfernt den Vitrinen-Stil und lässt die Vitrine ohne Stil-Klasse zurück',
        $styleNone['code'] === 200
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "trophy_style"', [$aId]) === ''
        && str_contains($styleNone['body'], '<section class="profile-trophies" aria-label="Trophäen-Vitrine">')
        && str_contains($styleNone['body'], 'class="profile-trophies pe-pv-trophies" data-preview-trophies'));
    dbq('INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "vitrine_triumph", "cosmetic", 0, NOW())', [$aId]);
    store_clear_cache();
    $triumphEquip = store_equip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$aId]), 'vitrine_triumph');
    store_clear_cache();
    $triumphProfile = $clientA->get('/profile.php')['body'];
    $triumphEditor = $clientA->get('/profile.php?edit=1&tab=vitrine')['body'];
    $triumphHeadline = '/<section class="profile-trophies vitrine-triumph" aria-label="Trophäen-Vitrine">/';
    $triumphActiveTile = '/<div class="pe-tile is-active" aria-current="true">\s*<span class="pe-preview"><span class="vitrine-preview vitrine-triumph"/';
    ts_check('Gekaufte Triumph-Vitrine lässt sich ausrüsten und gestaltet Profilkopf und Vorschau',
        !empty($triumphEquip['ok'])
        && preg_match($triumphHeadline, $triumphProfile) === 1
        && preg_match($triumphHeadline, $triumphEditor) === 1
        && str_contains($triumphEditor, 'class="profile-trophies pe-pv-trophies vitrine-triumph" data-preview-trophies')
        && preg_match($triumphActiveTile, $triumphEditor) === 1,
        json_encode([
            'equip' => $triumphEquip,
            'profile' => preg_match($triumphHeadline, $triumphProfile) === 1,
            'editor' => preg_match($triumphHeadline, $triumphEditor) === 1,
            'preview' => str_contains($triumphEditor, 'class="profile-trophies pe-pv-trophies vitrine-triumph" data-preview-trophies'),
            'tile' => preg_match($triumphActiveTile, $triumphEditor) === 1,
        ], JSON_UNESCAPED_UNICODE));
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
