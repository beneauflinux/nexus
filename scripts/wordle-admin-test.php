<?php
/**
 * NEXUS Arcade – Wörtle-Wortliste im Admin-Bereich
 * ============================================================================
 * Prüft den Admin-Reiter „Spiele“ und die Wörtle-Wortliste:
 *   - Zugriff nur für Admins, Auswahl anderer Spiele ohne Einstellungen,
 *   - Startbestand bleibt vollständig und in alter Reihenfolge,
 *   - Wörter mit Umlauten hinzufügen und entfernen, inklusive Protokoll,
 *   - Duplikate, falsche Längen und Sonderzeichen werden abgelehnt,
 *   - eine Vermutung mit Groß-Umlaut wird angenommen und gewertet,
 *   - das Tageswort bleibt nach dem Entfernen des Wortes gleich.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/wordle-admin-test.php [URL]
 *
 * Es werden nur Wegwerfkonten und Testwörter angelegt; der finally-Block
 * räumt beides wieder auf.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/wordle-admin-test.php');

const WA_PASSWORD = 'WordleAdmin123!';

$checks = 0;
$failures = 0;

function wa_check(string $label, bool $ok, string $detail = ''): void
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

/** HTTP-Client mit Cookie-Jar und CSRF-Token. */
final class WordleAdminClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxw_admin_');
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
    public function request(string $method, string $path, $body = null, bool $json = false, bool $follow = true, bool $withCsrf = true): array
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
            if ($json) {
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
            return ['ok' => false, 'error' => 'Ungültige Antwort (HTTP ' . $res['code'] . ')', '__status' => $res['code']];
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

/** @return array{id:int, username:string, password:string} */
function wa_user(string $tag, string $role = 'user'): array
{
    $username = 'wa_' . substr(hash('sha256', $tag . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, ?, NOW())',
        [$username, $username . '@example.invalid', password_hash(WA_PASSWORD, PASSWORD_DEFAULT), $role]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, ?, 10)', [$id, xp_for_level(10)]);
    return ['id' => $id, 'username' => $username, 'password' => WA_PASSWORD];
}

/** @return array<string,mixed>|null */
function wa_last_log(int $actorId, string $action): ?array
{
    return db_row(
        'SELECT action, target_username, details FROM admin_actions
          WHERE actor_id = ? AND action = ? ORDER BY id DESC LIMIT 1',
        [$actorId, $action]
    );
}

$adminId = 0;
$userIds = [];
$testWords = ['müsli', 'äpfel'];
$futureDate = '2099-12-31';

try {
    wa_check('Wortliste-Tabelle existiert', wordle_words_table_ready());
    if (!wordle_words_table_ready()) {
        throw new RuntimeException('Bitte php scripts/migrate.php ausführen.');
    }

    // Reste eines früheren Laufs entfernen, damit der Test wiederholbar ist.
    dbq('DELETE FROM wordle_words WHERE word IN (?, ?)', $testWords);
    dbq('DELETE FROM wordle_daily_words WHERE challenge_date = ?', [$futureDate]);
    wordle_words(true);

    $builtin = wordle_builtin_words();
    $words = wordle_words(true);
    wa_check('Startbestand ist vollständig', array_diff($builtin, $words) === [],
        implode(', ', array_diff($builtin, $words)));
    $positions = [];
    foreach ($builtin as $word) {
        $pos = array_search($word, $words, true);
        if ($pos !== false) $positions[] = $pos;
    }
    $sorted = $positions;
    sort($sorted);
    wa_check('Startbestand behält die alte Reihenfolge', $positions === $sorted);

    $admin = wa_user('wordle_admin', 'admin');
    $adminId = $admin['id'];
    $userIds[] = $admin['id'];
    $normal = wa_user('wordle_user');
    $userIds[] = $normal['id'];

    $clientAdmin = new WordleAdminClient($baseUrl);
    wa_check('Testadmin kann sich anmelden', $clientAdmin->login($admin['username'], $admin['password']), $clientAdmin->error());
    $clientUser = new WordleAdminClient($baseUrl);
    wa_check('Normaler Nutzer kann sich anmelden', $clientUser->login($normal['username'], $normal['password']), $clientUser->error());

    echo "\nZugriff und Seite\n";
    $guest = new WordleAdminClient($baseUrl);
    $guestPage = $guest->request('GET', '/admin/games.php', null, false, false);
    wa_check('Gast wird zum Login geleitet', (int)$guestPage['code'] === 302 && str_contains($guestPage['location'], '/login.php'));

    $userPage = $clientUser->request('GET', '/admin/games.php', null, false, false);
    wa_check('Normaler Nutzer bekommt 403', (int)$userPage['code'] === 403);

    $page = $clientAdmin->request('GET', '/admin/games.php?game=wordle');
    wa_check('Admin sieht den Reiter Spiele und die Wortliste',
        (int)$page['code'] === 200
        && str_contains($page['body'], 'Spiele-Einstellungen')
        && str_contains($page['body'], 'admin-subnav-active')
        && str_contains($page['body'], 'Wörtle-Wortliste')
        && str_contains($page['body'], 'name="game"')
        && str_contains($page['body'], 'name="word"')
        && str_contains($page['body'], 'apfel'),
        'HTTP ' . $page['code']);

    $changesPos = strpos($page['body'], 'Letzte Wort-Änderungen');
    $wordsPos = strpos($page['body'], 'Wörtle-Wortliste');
    wa_check('Letzte Änderungen stehen vor der Wortliste',
        $changesPos !== false && $wordsPos !== false && $changesPos < $wordsPos);
    wa_check('Wortliste ist kompakt und scrollbar',
        str_contains($page['body'], 'class="word-admin-scroll"')
        && str_contains($page['body'], 'class="word-admin-list"')
        && str_contains($page['body'], 'class="word-admin-remove"')
        && str_contains($page['body'], 'Liste scrollbar')
        && str_contains($page['body'], 'aria-label="Wort „apfel“ entfernen"'));

    $wordleJs = (string)file_get_contents(__DIR__ . '/../games/wordle/game.js');
    wa_check('Bildschirmtastatur folgt dem deutschen QWERTZ-Layout',
        str_contains($wordleJs, "'qwertzuiopü'.split('')")
        && str_contains($wordleJs, "'asdfghjklöä'.split('')")
        && !str_contains($wordleJs, "['ä', 'ö', 'ü']"));

    $otherPage = $clientAdmin->request('GET', '/admin/games.php?game=snake');
    wa_check('Andere Spiele zeigen noch keine Einstellungen',
        (int)$otherPage['code'] === 200
        && str_contains($otherPage['body'], 'noch keine Einstellungen')
        && !str_contains($otherPage['body'], 'Wörtle-Wortliste'));

    echo "\nWort hinzufügen\n";
    $upsert = $clientAdmin->postForm('/admin/games.php', [
        'action' => 'wordle_add_word',
        'word'   => 'MÜSLI',
    ]);
    $normalized = (string)db_val('SELECT word FROM wordle_words WHERE word = ?', ['müsli']);
    wa_check('Wort mit Umlaut wird klein gespeichert', $normalized === 'müsli', $normalized);
    wa_check('Bestätigung nennt das neue Wort',
        str_contains($upsert['body'], 'Wort „müsli“ hinzugefügt.')
        && str_contains($upsert['body'], 'müsli'));
    $pageAfterAdd = $clientAdmin->request('GET', '/admin/games.php?game=wordle');
    wa_check('Wortliste-Seite zeigt das neue Wort',
        str_contains($pageAfterAdd['body'], 'müsli'));
    wa_check('Letzte Änderung erscheint als kompakte Liste',
        str_contains($pageAfterAdd['body'], 'class="word-admin-changes"')
        && str_contains($pageAfterAdd['body'], 'Wörtle-Wort hinzugefügt')
        && str_contains($pageAfterAdd['body'], 'Wort „müsli“ hinzugefügt'));

    $addLog = wa_last_log($adminId, 'wordle_word_add');
    wa_check('Hinzufügen steht im Admin-Protokoll',
        $addLog !== null
        && str_contains((string)$addLog['details'], 'müsli')
        && (string)$addLog['target_username'] === 'Wörtle',
        json_encode($addLog));

    $logPage = $clientAdmin->request('GET', '/admin/users.php');
    wa_check('Admin-Log zeigt die neue Aktion',
        str_contains($logPage['body'], 'Wörtle-Wort hinzugefügt')
        && str_contains($logPage['body'], 'müsli'));

    $countBefore = (int)db_val('SELECT COUNT(*) FROM wordle_words');
    $duplicate = $clientAdmin->postForm('/admin/games.php', [
        'action' => 'wordle_add_word',
        'word'   => 'müsli',
    ]);
    wa_check('Duplikat wird abgelehnt',
        str_contains($duplicate['body'], 'steht schon in der Liste')
        && (int)db_val('SELECT COUNT(*) FROM wordle_words') === $countBefore);

    foreach (['maus', 'müslii', 'm1lch', 'müsli!'] as $bad) {
        $rejected = $clientAdmin->postForm('/admin/games.php', [
            'action' => 'wordle_add_word',
            'word'   => $bad,
        ]);
        wa_check('Ungültiges Wort „' . $bad . '“ wird abgelehnt',
            str_contains($rejected['body'], 'genau fünf Buchstaben')
            && (int)db_val('SELECT COUNT(*) FROM wordle_words') === $countBefore,
            $bad);
    }

    $noCsrf = $clientAdmin->postForm('/admin/games.php', [
        'action' => 'wordle_add_word',
        'word'   => 'äpfel',
    ], true, false);
    wa_check('Fehlendes CSRF-Token wird abgelehnt',
        str_contains($noCsrf['body'], 'Sicherheitstoken')
        && (int)db_val('SELECT COUNT(*) FROM wordle_words') === $countBefore);

    $search = $clientAdmin->request('GET', '/admin/games.php?game=wordle&q=m%C3%BCs');
    wa_check('Suche findet das Umlaut-Wort',
        str_contains($search['body'], 'müsli')
        && str_contains($search['body'], 'name="q" value="müs"')
        && !str_contains($search['body'], '>apfel<'));

    echo "\nRunde mit Umlaut\n";
    $start = $clientUser->api('POST', '/api/wordle-start.php', []);
    $token = (string)($start['token'] ?? '');
    wa_check('Freie Runde startet', !empty($start['ok']) && strlen($token) === 64, json_encode($start));
    $words = wordle_words(true);
    $index = array_search('müsli', $words, true);
    wa_check('Testwort steht in der aktuellen Liste', $index !== false);
    if ($token === '' || $index === false) throw new RuntimeException('Runde oder Wort fehlt.');

    $state = json_decode((string)db_val('SELECT state_json FROM game_sessions WHERE token = ?', [$token]), true);
    $state['seed'] = (int)$index;
    $state['answer'] = 'müsli';
    dbq('UPDATE game_sessions SET state_json = ? WHERE token = ?', [
        json_encode($state, JSON_UNESCAPED_UNICODE),
        $token,
    ]);

    $guess = $clientUser->api('POST', '/api/wordle-guess.php', ['token' => $token, 'guess' => 'MÜSLI']);
    wa_check('Groß-Umlaut wird als Lösung angenommen',
        !empty($guess['ok'])
        && ($guess['status'] ?? '') === 'won'
        && ($guess['answer'] ?? '') === 'müsli'
        && ($guess['guesses'][0]['word'] ?? '') === 'müsli'
        && ($guess['guesses'][0]['pattern'] ?? []) === ['g', 'g', 'g', 'g', 'g'],
        json_encode($guess));
    wa_check('Muster zählt Umlaute als ein Zeichen',
        wordle_pattern('müsli', 'müsli') === ['g', 'g', 'g', 'g', 'g']
        && wordle_pattern('müsli', 'salmi') === ['y', 'x', 'y', 'y', 'g']);
    wa_check('Getrennte Umlaute und Großschreibung werden normalisiert',
        wordle_clean_word("MU\u{0308}SLI") === 'müsli');

    sleep(4);
    $submit = $clientUser->api('POST', '/api/submit-score.php', ['token' => $token, 'result' => []]);
    $detail = json_decode((string)db_val(
        'SELECT detail FROM game_scores WHERE user_id = ? ORDER BY id DESC LIMIT 1',
        [$normal['id']]
    ), true);
    wa_check('Wertung speichert die Umlaut-Lösung',
        !empty($submit['ok'])
        && is_array($detail)
        && ($detail['answer'] ?? '') === 'müsli',
        json_encode($submit));

    echo "\nTageswort bleibt fest\n";
    $dailyWord = wordle_daily_answer($futureDate, (int)$index);
    wa_check('Tageswort wird aus der Liste gewählt', $dailyWord === 'müsli', $dailyWord);

    echo "\nWort entfernen\n";
    $remove = $clientAdmin->postForm('/admin/games.php', [
        'action' => 'wordle_remove_word',
        'word'   => 'müsli',
        'q'      => 'mü',
    ]);
    wa_check('Wort wird entfernt',
        str_contains($remove['body'], 'Wort „müsli“ entfernt.')
        && (int)db_val('SELECT COUNT(*) FROM wordle_words WHERE word = ?', ['müsli']) === 0);
    wa_check('Suche bleibt nach dem Entfernen erhalten',
        str_contains($remove['body'], 'name="q" value="mü"')
        && str_contains($remove['body'], 'Kein Wort passt zur Suche'));
    $removeLog = wa_last_log($adminId, 'wordle_word_remove');
    wa_check('Entfernen steht im Admin-Protokoll',
        $removeLog !== null
        && str_contains((string)$removeLog['details'], 'müsli')
        && (string)$removeLog['target_username'] === 'Wörtle',
        json_encode($removeLog));
    wa_check('Entferntes Wort ist nicht mehr auf der Seite',
        !str_contains($clientAdmin->request('GET', '/admin/games.php?game=wordle')['body'], '>müsli<'));

    $again = wordle_daily_answer($futureDate, (int)$index);
    wa_check('Tageswort bleibt nach dem Entfernen gleich', $again === 'müsli', $again);
    wa_check('Tageswort ist in der Tabelle festgeschrieben',
        (string)db_val('SELECT word FROM wordle_daily_words WHERE challenge_date = ?', [$futureDate]) === 'müsli');

    echo "\nLetztes Wort
";
    // Kurzzeitig eine Ein-Wort-Liste prüfen; der finally-Block stellt die
    // echte Tabelle wieder her (gleiches Muster wie im Shop-Test).
    dbq('DROP TABLE IF EXISTS wordle_words_guard_backup');
    dbq('RENAME TABLE wordle_words TO wordle_words_guard_backup');
    try {
        dbq('CREATE TABLE wordle_words LIKE wordle_words_guard_backup');
        dbq("INSERT INTO wordle_words (word, sort_order, created_at) VALUES ('apfel', 1, NOW())");
        $lastWord = $clientAdmin->postForm('/admin/games.php', [
            'action' => 'wordle_remove_word',
            'word'   => 'apfel',
        ]);
        wa_check('Letztes Wort lässt sich nicht entfernen',
            str_contains($lastWord['body'], 'Mindestens ein Wort muss in der Liste bleiben')
            && (int)db_val('SELECT COUNT(*) FROM wordle_words') === 1);
    } finally {
        dbq('DROP TABLE IF EXISTS wordle_words');
        dbq('RENAME TABLE wordle_words_guard_backup TO wordle_words');
        wordle_words(true);
    }
    wa_check('Echte Wortliste nach dem Schutztest wiederhergestellt',
        count(wordle_words(true)) >= count($builtin));

    wa_check('Datenbank-Dump enthält beide Wörtle-Tabellen',
        str_contains((string)file_get_contents(__DIR__ . '/../database/database.sql'), 'CREATE TABLE wordle_words')
        && str_contains((string)file_get_contents(__DIR__ . '/../database/database.sql'), 'CREATE TABLE wordle_daily_words'));
} catch (Throwable $e) {
    wa_check('Wörtle-Admin-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    try {
        dbq('DELETE FROM wordle_words WHERE word IN (?, ?)', $testWords);
        dbq('DELETE FROM wordle_daily_words WHERE challenge_date = ?', [$futureDate]);
        wordle_words(true);

        if ($adminId > 0) {
            dbq(
                "DELETE FROM admin_actions WHERE actor_id = ? AND action IN ('wordle_word_add', 'wordle_word_remove')",
                [$adminId]
            );
        }
        foreach ($userIds as $id) {
            dbq('DELETE FROM game_sessions WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM game_scores WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM daily_attempts WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM user_achievements WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM user_stats WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Wörtle-Admin-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Wörtle-Admin-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
