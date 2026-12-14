<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Spielzeit im Profil
 * ============================================================================
 * Prüft die Auswertung aus vorhandenen Spielsitzungen:
 *   - Gesamtzeit, Runden, Durchschnitt und Punkte pro Minute,
 *   - aktive und ungültige Runden zählen nicht,
 *   - sehr lange Runden werden auf vier Stunden begrenzt,
 *   - Aufteilung nach Spiel,
 *   - Profilkarte für eigene und fremde Profile sowie der Leerzustand.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/playtime-test.php [URL]
 *
 * Es werden nur Wegwerfkonten, Sitzungen und Ergebnisse angelegt; der
 * finally-Block räumt alles wieder auf.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

test_guard('scripts/playtime-test.php');

const PT_PASSWORD = 'PlaytimeTest123!';

$checks = 0;
$failures = 0;

function pt_check(string $label, bool $ok, string $detail = ''): void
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

/** @return array{id:int, username:string, password:string} */
function pt_user(string $tag): array
{
    $suffix = bin2hex(random_bytes(6));
    $username = 'pt_' . substr(hash('sha256', $tag . $suffix), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(PT_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    try {
        dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, ?, 1)', [$id, xp_for_level(1)]);
    } catch (Throwable $e) {
        dbq('DELETE FROM users WHERE id = ?', [$id]);
        throw $e;
    }
    return ['id' => $id, 'username' => $username, 'password' => PT_PASSWORD];
}

/** Legt eine Spielsitzung mit festen Zeitpunkten an. */
function pt_session(
    int $userId,
    int $gameId,
    string $startedAt,
    ?string $finishedAt,
    string $status = 'finished'
): void {
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, token, started_at, finished_at, status)
         VALUES (?, ?, "medium", ?, ?, ?, ?)',
        [$userId, $gameId, bin2hex(random_bytes(32)), $startedAt, $finishedAt, $status]
    );
}

/** Legt ein Rundenergebnis ohne Session-Bezug an. */
function pt_score(int $userId, int $gameId, int $points): void
{
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, points_earned)
         VALUES (?, ?, "medium", ?)',
        [$userId, $gameId, max(0, $points)]
    );
}

/** Kleiner HTTP-Client für den Login auf dem Testserver. */
final class PlaytimeClient
{
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_pt_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function get(string $path): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($body) ? $body : ''];
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $match)) {
            return false;
        }
        $ch = curl_init($this->base . '/login.php');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'csrf_token' => $match[1],
                'identity' => $identity,
                'password' => $password,
            ]),
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        // Nach der Weiterleitung steht bereits das eigene Profil im Body.
        return $code === 200 && is_string($body) && str_contains($body, 'id="profile-edit-open"');
    }
}

$userIds = [];

try {
    pt_check('Spielzeiten-Tabelle vorhanden', db_table_exists('game_sessions'));

    $gameIds = [];
    foreach (['wordle', 'snake', 'chess', 'sudoku', 'memory', 'g2048'] as $key) {
        $game = db_row('SELECT id, name FROM games WHERE game_key = ?', [$key]);
        pt_check('Spiel „' . $key . '“ ist vorhanden', $game !== null);
        if ($game !== null) $gameIds[$key] = $game;
    }
    if (count($gameIds) !== 6) throw new RuntimeException('Testspiele fehlen.');

    // IDs sofort erfassen, damit das Aufräumen auch bei einem Teilfehler greift.
    $userIds = [];
    $statsUser = pt_user('stats');
    $userIds[] = $statsUser['id'];
    $capUser = pt_user('cap');
    $userIds[] = $capUser['id'];
    $shortUser = pt_user('short');
    $userIds[] = $shortUser['id'];
    $topUser = pt_user('top');
    $userIds[] = $topUser['id'];
    $emptyUser = pt_user('empty');
    $userIds[] = $emptyUser['id'];

    // Zwei gültige Runden, eine aktive und eine mit Ende vor Start.
    pt_session($statsUser['id'], (int)$gameIds['wordle']['id'], '2026-01-01 10:00:00', '2026-01-01 10:02:00');
    pt_session($statsUser['id'], (int)$gameIds['snake']['id'], '2026-01-01 11:00:00', '2026-01-01 11:03:00');
    pt_session($statsUser['id'], (int)$gameIds['wordle']['id'], '2026-01-01 12:00:00', null, 'active');
    pt_session($statsUser['id'], (int)$gameIds['wordle']['id'], '2026-01-01 14:00:00', '2026-01-01 13:00:00');
    // „finished“ ohne Endzeit darf ebenfalls nicht zählen.
    pt_session($statsUser['id'], (int)$gameIds['wordle']['id'], '2026-01-01 15:00:00', null, 'finished');
    pt_score($statsUser['id'], (int)$gameIds['wordle']['id'], 60);
    pt_score($statsUser['id'], (int)$gameIds['snake']['id'], 90);
    // Punkte für ein Spiel ohne abgeschlossene Runde bleiben außen vor.
    pt_score($statsUser['id'], (int)$gameIds['chess']['id'], 50);

    // Eine fünfte Runde wird für die Statistik auf vier Stunden begrenzt.
    pt_session($capUser['id'], (int)$gameIds['chess']['id'], '2026-01-02 10:00:00', '2026-01-02 15:00:00');
    pt_score($capUser['id'], (int)$gameIds['chess']['id'], 100);

    // Unter einer Minute ist der Punkte-pro-Minute-Wert nicht aussagekräftig.
    pt_session($shortUser['id'], (int)$gameIds['wordle']['id'], '2026-01-03 10:00:00', '2026-01-03 10:00:30');
    pt_score($shortUser['id'], (int)$gameIds['wordle']['id'], 5);
    // Punkte ohne passende Runde erzeugen keine Spielzeitkarte.
    pt_score($emptyUser['id'], (int)$gameIds['chess']['id'], 50);

    // Sechs Spiele: Die Tabelle darf nur die fünf längsten zeigen.
    $topGames = [
        ['wordle', 60], ['snake', 120], ['chess', 180],
        ['sudoku', 240], ['memory', 300], ['g2048', 360],
    ];
    foreach ($topGames as $index => [$key, $seconds]) {
        $start = strtotime('2026-01-04 10:00:00') + $index * 3600;
        pt_session(
            $topUser['id'],
            (int)$gameIds[$key]['id'],
            date('Y-m-d H:i:s', $start),
            date('Y-m-d H:i:s', $start + $seconds)
        );
        pt_score($topUser['id'], (int)$gameIds[$key]['id'], 10);
    }

    echo "\nFormatierung\n";
    pt_check('Unter einer Minute wird verständlich angezeigt', format_playtime(59) === 'unter 1 Min.');
    pt_check('Minuten werden ohne Stunden angezeigt', format_playtime(300) === '5 Min.');
    pt_check('Stunden und Minuten werden getrennt angezeigt', format_playtime(3660) === '1 Std. 1 Min.');
    pt_check('Punkte pro Minute haben eine Nachkommastelle', format_points_per_minute(30.0) === '30,0');
    pt_check('Ohne Messwert erscheint ein Strich', format_points_per_minute(null) === '–');

    echo "\nAuswertung\n";
    $stats = playtime_stats($statsUser['id']);
    pt_check('Gesamtzeit zählt nur abgeschlossene Runden', (int)$stats['seconds'] === 300, json_encode($stats));
    pt_check('Runden zählen nur abgeschlossene Sitzungen', (int)$stats['rounds'] === 2, json_encode($stats));
    pt_check('Status finished ohne Endzeit zählt nicht', (int)$stats['rounds'] === 2 && (int)$stats['seconds'] === 300, json_encode($stats));
    pt_check('Rundenpunkte werden summiert', (int)$stats['points'] === 150, json_encode($stats));
    pt_check('Durchschnitt pro Runde stimmt', (int)$stats['avg_seconds'] === 150, json_encode($stats));
    pt_check('Punkte pro Minute stimmen', $stats['points_per_minute'] === 30.0, json_encode($stats));
    pt_check('Spiele sind nach Zeit sortiert', count($stats['games']) === 2
        && ($stats['games'][0]['game_key'] ?? '') === 'snake'
        && ($stats['games'][1]['game_key'] ?? '') === 'wordle', json_encode($stats['games']));
    pt_check('Zeit und Punkte pro Spiel stimmen',
        (int)($stats['games'][0]['seconds'] ?? 0) === 180
        && (int)($stats['games'][0]['points'] ?? 0) === 90
        && (int)($stats['games'][1]['seconds'] ?? 0) === 120
        && (int)($stats['games'][1]['points'] ?? 0) === 60,
        json_encode($stats['games']));

    $capped = playtime_stats($capUser['id']);
    pt_check('Sehr lange Runde wird auf vier Stunden begrenzt',
        (int)$capped['seconds'] === PLAYTIME_MAX_ROUND_SECONDS,
        json_encode($capped));
    pt_check('Begrenzte Runde zählt einmal und behält die Punkte',
        (int)$capped['rounds'] === 1 && (int)$capped['points'] === 100,
        json_encode($capped));
    pt_check('Punkte pro Minute der begrenzten Runde stimmen',
        $capped['points_per_minute'] === 0.4, json_encode($capped));
    pt_check('Vier Stunden werden lesbar formatiert',
        format_playtime(PLAYTIME_MAX_ROUND_SECONDS) === '4 Std.');

    $shortStats = playtime_stats($shortUser['id']);
    pt_check('Unter einer Minute gibt es keinen Punkte-pro-Minute-Wert',
        (int)$shortStats['seconds'] === 30
        && (int)$shortStats['rounds'] === 1
        && (int)$shortStats['points'] === 5
        && $shortStats['points_per_minute'] === null,
        json_encode($shortStats));
    pt_check('Kurze Spiele zeigen den Wert pro Spiel',
        ($shortStats['games'][0]['points_per_minute'] ?? null) === 10.0,
        json_encode($shortStats['games'][0] ?? null));

    $topStats = playtime_stats($topUser['id']);
    $topKeys = array_column($topStats['games'], 'game_key');
    pt_check('Tabelle zeigt nur die fünf Spiele mit der meisten Zeit',
        (int)$topStats['rounds'] === 6
        && count($topKeys) === 5
        && $topKeys === ['g2048', 'memory', 'sudoku', 'chess', 'snake'],
        json_encode($topKeys));

    $emptyStats = playtime_stats($emptyUser['id']);
    pt_check('Profil ohne Runden hat leere Statistik',
        (int)$emptyStats['rounds'] === 0
        && (int)$emptyStats['seconds'] === 0
        && $emptyStats['games'] === []
        && $emptyStats['points_per_minute'] === null,
        json_encode($emptyStats));

    echo "\nProfilkarte\n";
    $public = (new PlaytimeClient($baseUrl))->get('/profile.php?u=' . rawurlencode($statsUser['username']));
    pt_check('Öffentliches Profil ist erreichbar', $public['code'] === 200);
    pt_check('Profil zeigt die Spielzeitkarte', str_contains($public['body'], 'id="playtime-title"'));
    pt_check('Gesamtzeit steht auf der Karte',
        str_contains($public['body'], '<span class="playtime-value">5 Min.</span>'));
    pt_check('Durchschnitt und Punkte pro Minute stehen auf der Karte',
        str_contains($public['body'], '>2:30<')
        && str_contains($public['body'], '>30,0<'));
    $tableStart = strpos($public['body'], 'playtime-table');
    $table = $tableStart !== false ? substr($public['body'], $tableStart, 5000) : '';
    pt_check('Meiste Zeit zeigt beide Spiele',
        str_contains($public['body'], 'Meiste Zeit')
        && str_contains($table, (string)$gameIds['snake']['name'])
        && str_contains($table, (string)$gameIds['wordle']['name'])
        && str_contains($table, '<caption class="sr-only">Meiste Zeit pro Spiel</caption>'));

    $publicEmpty = (new PlaytimeClient($baseUrl))->get('/profile.php?u=' . rawurlencode($emptyUser['username']));
    pt_check('Fremdes Profil ohne Daten zeigt keine Spielzeitkarte',
        $publicEmpty['code'] === 200
        && !str_contains($publicEmpty['body'], 'id="playtime-title"')
        && !str_contains($publicEmpty['body'], 'playtime-card'));

    $client = new PlaytimeClient($baseUrl);
    pt_check('Leerer Testnutzer kann sich anmelden', $client->login($emptyUser['username'], $emptyUser['password']));
    $ownEmpty = $client->get('/profile.php');
    pt_check('Eigenes Profil ohne Daten zeigt den Leer-Hinweis',
        $ownEmpty['code'] === 200
        && str_contains($ownEmpty['body'], 'id="playtime-title"')
        && str_contains($ownEmpty['body'], 'Noch keine gewertete Runde')
        && !str_contains($ownEmpty['body'], 'class="playtime-metrics"'));
} catch (Throwable $e) {
    pt_check('Spielzeit-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    try {
        foreach ($userIds as $id) {
            dbq('DELETE FROM game_scores WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM game_sessions WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM daily_attempts WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM user_achievements WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM user_stats WHERE user_id = ?', [(int)$id]);
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        }
    } catch (Throwable $e) {
        pt_check('Aufräumen der Testdaten', false, $e->getMessage());
        fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Spielzeit-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Spielzeit-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
