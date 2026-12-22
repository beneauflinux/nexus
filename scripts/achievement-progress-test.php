<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Fortschritt bei gesperrten Erfolgen
 * ============================================================================
 * Prüft die Fortschrittsberechnung und ihre Anzeige:
 *   - Grundwerte (Partien, Siege, Punkte, Level, Freunde) mit Text, Prozent
 *     und „Fast geschafft“ ab 75 % des Ziels (z. B. 8 von 10, 3 von 4),
 *   - Spielbedingungen: Siege, Schwer-Siege, Runden, Flaggen, Bestwert,
 *     2048-Kachel, Boss-Siege, Boss-Bestwert, Varianten, Summe, Stufen,
 *     Daily-Erfolge und alle vier Boss-Ziele,
 *   - Bedingungen ohne Zähler (record_break) liefern keinen Fortschritt,
 *   - der Fortschritt deckt sich für alle 137 Erfolge mit
 *     eval_achievement_condition() (erreicht genau dann, wenn geprüft),
 *   - die Anzeige (achievement_progress_html) blendet 0 und null aus und
 *     zeigt Text, Balken und „Fast geschafft“,
 *   - Profilkarten (Gast): Titel, Text, Balken, „Fast geschafft“-Markierung,
 *     Bedingungen ohne Zähler bleiben bei „Noch gesperrt“, freigeschaltete
 *     Karten zeigen keinen Fortschritt,
 *   - Spielleiste auf der Spielseite: nur angemeldet, mit Fortschritt und
 *     Fast-geschafft-Markierung; Gäste sehen keinen Fortschritt.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/achievement-progress-test.php [URL]
 *
 * Es werden nur Wegwerfkonten, Ergebnisse, Sitzungen, Daily-Versuche und
 * Freundschaften angelegt; der finally-Block löscht die Konten und damit per
 * Kaskade alle angehängten Daten.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/achievement-progress-test.php');

const AP_PASSWORD = 'ProgressTest123!';

$checks = 0;
$failures = 0;

function ap_check(string $label, bool $ok, string $detail = ''): void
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

/**
 * @param array{games_played?:int,wins?:int,total_points?:int,level?:int} $stats
 * @return array{id:int,username:string,password:string}
 */
function ap_user(string $tag, array $stats = []): array
{
    $username = 'ap_' . substr(hash('sha256', $tag . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(AP_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    $gamesPlayed = (int)($stats['games_played'] ?? 0);
    $wins = (int)($stats['wins'] ?? 0);
    $points = (int)($stats['total_points'] ?? 0);
    $level = (int)($stats['level'] ?? 1);
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level, games_played, wins) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $points, xp_for_level($level), $level, $gamesPlayed, $wins]
    );
    return ['id' => $id, 'username' => $username, 'password' => AP_PASSWORD];
}

/** Ein Rundenergebnis ohne Sitzung anlegen. */
function ap_score(int $userId, int $gameId, string $difficulty, array $opts = []): void
{
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, variant, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0, 0, "{}", NOW())',
        [
            $userId,
            $gameId,
            $difficulty,
            (string)($opts['variant'] ?? 'original'),
            (int)($opts['score'] ?? 0),
            array_key_exists('aux', $opts) ? (int)$opts['aux'] : null,
            !empty($opts['won']) ? 1 : 0,
        ]
    );
}

/** Abgeschlossenen oder offenen Daily-Versuch mit eigener Sitzung anlegen. */
function ap_daily(int $userId, int $gameId, string $gameKey, bool $finished): void
{
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, token, started_at, finished_at, status)
         VALUES (?, ?, "easy", ?, NOW(), ?, ?)',
        [$userId, $gameId, bin2hex(random_bytes(32)), $finished ? date('Y-m-d H:i:s') : null, $finished ? 'finished' : 'active']
    );
    $sessionId = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at, finished_at, score_value, points, assisted)
         VALUES (CURDATE(), ?, ?, ?, NOW(), ?, ?, 0, 0)',
        [$gameKey, $userId, $sessionId, $finished ? date('Y-m-d H:i:s') : null, $finished ? 10 : null]
    );
}

/** Einzelne Erfolgskarte aus dem Profil-HTML ausschneiden. */
function ap_card(string $html, int $achId): string
{
    $marker = 'id="erfolg-' . $achId . '"';
    $pos = strpos($html, $marker);
    if ($pos === false) return '';
    $start = strrpos(substr($html, 0, $pos), '<div class="ach-card');
    if ($start === false) return '';
    $next = strpos($html, '<div class="ach-card', $pos);
    $end = $next === false ? strlen($html) : $next;
    return substr($html, $start, $end - $start);
}

/** Kleiner HTTP-Client für den Login auf dem Testserver. */
final class AchievementProgressClient
{
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_ap_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    /** @return array{code:int,body:string} */
    public function get(string $path, bool $withCookies = true): array
    {
        $ch = curl_init($this->base . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($withCookies) {
            $opts[CURLOPT_COOKIEJAR] = $this->jar;
            $opts[CURLOPT_COOKIEFILE] = $this->jar;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($body) ? $body : ''];
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $match)) return false;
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
        return $code === 200 && is_string($body) && str_contains($body, 'id="profile-edit-open"');
    }
}

$userIds = [];

try {
    $achIds = [];
    $achNames = [];
    foreach (dbq('SELECT id, ach_key, name FROM achievements')->fetchAll() as $row) {
        $achIds[(string)$row['ach_key']] = (int)$row['id'];
        $achNames[(string)$row['ach_key']] = (string)$row['name'];
    }
    ap_check('Alle Test-Erfolge sind vorhanden',
        count($achIds) === 137
        && isset($achIds['wins_10'], $achIds['level_25'], $achIds['record_break'], $achIds['first_win'], $achIds['showcase_full']));

    // ---------------------------------------------------------- Grundwerte
    echo "Grundwerte\n";
    $statsUser = ap_user('stats', ['games_played' => 4, 'wins' => 7, 'total_points' => 2500, 'level' => 22]);
    $userIds[] = $statsUser['id'];
    $nearUser = ap_user('near', ['games_played' => 2, 'wins' => 3, 'level' => 1]);
    $userIds[] = $nearUser['id'];
    $zeroUser = ap_user('zero');
    $userIds[] = $zeroUser['id'];
    foreach ([1, 2, 3] as $friendIndex) {
        $friend = ap_user('friend' . $friendIndex);
        $userIds[] = $friend['id'];
        if ($friendIndex <= 2) {
            dbq(
                'INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())',
                [$statsUser['id'], $friend['id']]
            );
        } else {
            dbq(
                'INSERT INTO friendships (user_id_a, user_id_b, status) VALUES (?, ?, "pending")',
                [$statsUser['id'], $friend['id']]
            );
        }
    }

    $p = achievement_progress($statsUser['id'], 'stat:wins', 10);
    ap_check('7 von 10 Siegen: Text, Prozent und keine Fast-geschafft-Markierung',
        $p === ['current' => 7, 'target' => 10, 'percent' => 70, 'near' => false, 'text' => '7 von 10 Siegen'],
        json_encode($p, JSON_UNESCAPED_UNICODE));
    ap_check('Siege über 100: „7 von 100 Siegen“',
        (achievement_progress($statsUser['id'], 'stat:wins', 100)['text'] ?? '') === '7 von 100 Siegen');
    ap_check('Partien: „4 von 10 Partien“',
        (achievement_progress($statsUser['id'], 'stat:games_played', 10)['text'] ?? '') === '4 von 10 Partien');
    ap_check('Punkte mit Tausenderpunkt: „2.500 von 10.000 Punkten“',
        (achievement_progress($statsUser['id'], 'stat:total_points', 10000)['text'] ?? '') === '2.500 von 10.000 Punkten');
    $levelP = achievement_progress($statsUser['id'], 'stat:level', 25);
    ap_check('Level: „Level 22 von 25“ mit 88 % und Fast-geschafft-Markierung',
        $levelP === ['current' => 22, 'target' => 25, 'percent' => 88, 'near' => true, 'text' => 'Level 22 von 25'],
        json_encode($levelP, JSON_UNESCAPED_UNICODE));
    ap_check('Freunde zählen nur bestätigte: „2 von 10 Freunden“',
        (achievement_progress($statsUser['id'], 'stat:friends', 10)['text'] ?? '') === '2 von 10 Freunden');
    $nearP = achievement_progress($nearUser['id'], 'stat:wins', 4);
    ap_check('Genau 75 % (3 von 4) gilt als fast geschafft',
        $nearP === ['current' => 3, 'target' => 4, 'percent' => 75, 'near' => true, 'text' => '3 von 4 Siegen'],
        json_encode($nearP, JSON_UNESCAPED_UNICODE));
    $belowP = achievement_progress($nearUser['id'], 'stat:wins', 5);
    ap_check('Unter 75 % (3 von 5) gilt nicht als fast geschafft',
        ($belowP['near'] ?? true) === false && ($belowP['percent'] ?? 0) === 60,
        json_encode($belowP, JSON_UNESCAPED_UNICODE));
    $zeroP = achievement_progress($zeroUser['id'], 'stat:wins', 1);
    ap_check('Einzahl bei Ziel 1: „0 von 1 Sieg“',
        $zeroP === ['current' => 0, 'target' => 1, 'percent' => 0, 'near' => false, 'text' => '0 von 1 Sieg'],
        json_encode($zeroP, JSON_UNESCAPED_UNICODE));

    // ---------------------------------------------------------- Spieldaten
    echo "\nSpielbedingungen und Daily\n";
    $games = [];
    foreach (dbq('SELECT id, game_key FROM games')->fetchAll() as $g) $games[(string)$g['game_key']] = (int)$g['id'];
    $mixed = ap_user('mixed', ['games_played' => 1, 'wins' => 2, 'level' => 5]);
    $userIds[] = $mixed['id'];
    $mixedId = $mixed['id'];

    // Stack Tower: 3 Siege, 1 Schwer-Sieg, 4 Runden, 2 Flaggen, Bestwert 22.
    ap_score($mixedId, $games['stack'], 'medium', ['score' => 18, 'won' => 1]);
    ap_score($mixedId, $games['stack'], 'hard', ['score' => 22, 'won' => 1, 'aux' => 8]);
    ap_score($mixedId, $games['stack'], 'easy', ['score' => 5, 'aux' => 8]);
    ap_score($mixedId, $games['stack'], 'medium', ['score' => 12, 'won' => 1]);
    // Flattervogel: Bestwert 20 (nah an 25).
    ap_score($mixedId, $games['flappy'], 'medium', ['score' => 20]);
    // Sudoku: 4 Runden ohne Sieg.
    for ($i = 0; $i < 4; $i++) ap_score($mixedId, $games['sudoku'], 'medium', ['score' => 100]);
    // Minesweeper: 2 Stufen gewonnen, Boss-Sieg.
    ap_score($mixedId, $games['minesweeper'], 'easy', ['won' => 1, 'score' => 10]);
    ap_score($mixedId, $games['minesweeper'], 'hard', ['won' => 1, 'score' => 20]);
    ap_score($mixedId, $games['minesweeper'], 'medium', ['score' => 30]);
    ap_score($mixedId, $games['minesweeper'], 'boss', ['won' => 1, 'score' => 500]);
    // 2048: größte Kachel 1024.
    ap_score($mixedId, $games['g2048'], 'medium', ['score' => 0, 'aux' => 1024]);
    // Snake: Varianten, Summe 145, Boss-Bestwert 80.
    ap_score($mixedId, $games['snake'], 'medium', ['score' => 20, 'variant' => 'original']);
    ap_score($mixedId, $games['snake'], 'medium', ['score' => 30, 'variant' => 'extra']);
    ap_score($mixedId, $games['snake'], 'medium', ['score' => 15, 'variant' => 'original']);
    ap_score($mixedId, $games['snake'], 'boss', ['score' => 80, 'variant' => 'boss', 'won' => 1]);
    // Pong: eine Stufe gewonnen, eine verloren.
    ap_score($mixedId, $games['pong'], 'easy', ['won' => 1]);
    ap_score($mixedId, $games['pong'], 'hard', ['won' => 0]);
    // Daily: Serie 6 Tage, zwei abgeschlossene Daily-Spiele, ein offenes.
    dbq(
        'INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date) VALUES (?, 6, 6, CURDATE())',
        [$mixedId]
    );
    ap_daily($mixedId, $games['blockfill'], 'blockfill', true);
    ap_daily($mixedId, $games['stack'], 'stack', true);
    ap_daily($mixedId, $games['wordle'], 'wordle', false);
    // Zwei von vier Boss-Zielen freigeschaltet.
    dbq('INSERT INTO user_achievements (user_id, achievement_id) VALUES (?, ?)', [$mixedId, $achIds['boss_sudoku']]);
    dbq('INSERT INTO user_achievements (user_id, achievement_id) VALUES (?, ?)', [$mixedId, $achIds['boss100_flappy']]);

    ap_check('Siege im Spiel: „3 von 10 Siegen“',
        (achievement_progress($mixedId, 'gamecount:stack', 10)['text'] ?? '') === '3 von 10 Siegen');
    ap_check('Schwer-Siege: „1 von 10 Siegen“',
        (achievement_progress($mixedId, 'gamecount_hard:stack', 10)['text'] ?? '') === '1 von 10 Siegen');
    ap_check('Runden: „4 von 25 Runden“',
        (achievement_progress($mixedId, 'gameplays:sudoku', 25)['text'] ?? '') === '4 von 25 Runden');
    $flagP = achievement_progress($mixedId, 'flagcount:stack:8', 3);
    ap_check('Flaggen: „2 von 3 Malen“ ohne Fast-geschafft-Markierung',
        $flagP === ['current' => 2, 'target' => 3, 'percent' => 67, 'near' => false, 'text' => '2 von 3 Malen'],
        json_encode($flagP, JSON_UNESCAPED_UNICODE));
    $bestP = achievement_progress($mixedId, 'gamemaxscore:stack', 25);
    ap_check('Bestwert: „Bestwert 22 von 25“ mit Fast-geschafft-Markierung',
        $bestP === ['current' => 22, 'target' => 25, 'percent' => 88, 'near' => true, 'text' => 'Bestwert 22 von 25'],
        json_encode($bestP, JSON_UNESCAPED_UNICODE));
    $flappyP = achievement_progress($mixedId, 'gamemaxscore:flappy', 25);
    ap_check('Bestwert 20 von 25 gilt als fast geschafft',
        ($flappyP['near'] ?? false) === true && ($flappyP['text'] ?? '') === 'Bestwert 20 von 25');
    ap_check('2048-Kachel: „Bestwert 1.024 von 2.048“',
        (achievement_progress($mixedId, 'auxmax:g2048', 2048)['text'] ?? '') === 'Bestwert 1.024 von 2.048');
    ap_check('Boss-Bestwert: „Bestwert 80 von 100“ fast geschafft',
        ($p = achievement_progress($mixedId, 'bossmax:snake', 100)) !== null
        && $p['text'] === 'Bestwert 80 von 100' && $p['near'] === true,
        json_encode($p ?? null, JSON_UNESCAPED_UNICODE));
    ap_check('Boss-Sieg: „1 von 1 Sieg“',
        (achievement_progress($mixedId, 'boss:minesweeper', 1)['text'] ?? '') === '1 von 1 Sieg');
    ap_check('Variante: „Bestwert 20 von 25“ fast geschafft',
        ($p = achievement_progress($mixedId, 'variantmax:snake:original', 25)) !== null
        && $p['text'] === 'Bestwert 20 von 25' && $p['near'] === true,
        json_encode($p ?? null, JSON_UNESCAPED_UNICODE));
    ap_check('Summe: „Insgesamt 145 von 500“',
        (achievement_progress($mixedId, 'sumscore:snake', 500)['text'] ?? '') === 'Insgesamt 145 von 500');
    $diffP = achievement_progress($mixedId, 'difficultyall:minesweeper', 3);
    ap_check('Stufen: „2 von 3 Stufen“ zählt nur normale Stufen',
        $diffP === ['current' => 2, 'target' => 3, 'percent' => 67, 'near' => false, 'text' => '2 von 3 Stufen'],
        json_encode($diffP, JSON_UNESCAPED_UNICODE));
    $pongP = achievement_progress($mixedId, 'difficultyall:pong', 3);
    ap_check('Pong-Stufen: „1 von 3 Stufen“',
        ($pongP['text'] ?? '') === '1 von 3 Stufen', json_encode($pongP ?? null, JSON_UNESCAPED_UNICODE));
    ap_check('Daily abgeschlossen: „1 von 1 Challenge“ (zwei zählen nicht darüber hinaus)',
        (achievement_progress($mixedId, 'daily:completed', 1)['text'] ?? '') === '1 von 1 Challenge');
    $weekP = achievement_progress($mixedId, 'daily:streak', 7);
    ap_check('Daily-Serie: „6 von 7 Tagen“ fast geschafft',
        $weekP === ['current' => 6, 'target' => 7, 'percent' => 86, 'near' => true, 'text' => '6 von 7 Tagen'],
        json_encode($weekP, JSON_UNESCAPED_UNICODE));
    $dailyAllTarget = count(daily_games());
    $allP = achievement_progress($mixedId, 'daily:all', 1);
    ap_check('Daily-Allrounder zählt erledigte Daily-Spiele gegen alle Daily-Spiele',
        $allP === [
            'current' => 2,
            'target' => $dailyAllTarget,
            'percent' => (int)round(2 * 100 / $dailyAllTarget),
            'near' => false,
            'text' => '2 von ' . $dailyAllTarget . ' Daily-Spielen',
        ],
        json_encode($allP, JSON_UNESCAPED_UNICODE));
    $bossAllP = achievement_progress($mixedId, 'bossall', 1);
    ap_check('Boss-Bezwinger: „2 von 4 Boss-Zielen“',
        $bossAllP === ['current' => 2, 'target' => 4, 'percent' => 50, 'near' => false, 'text' => '2 von 4 Boss-Zielen'],
        json_encode($bossAllP, JSON_UNESCAPED_UNICODE));
    $showcaseUser = ap_user('showcase');
    $userIds[] = $showcaseUser['id'];
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "trophy_showcase", "cosmetic", 0, NOW())',
        [$showcaseUser['id']]
    );
    foreach (['first_game', 'first_win'] as $showcaseAchKey) {
        dbq(
            'INSERT INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, NOW())',
            [$showcaseUser['id'], $achIds[$showcaseAchKey]]
        );
    }
    dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, 1)', [$showcaseUser['id'], $achIds['first_game']]);
    dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, 2)', [$showcaseUser['id'], $achIds['first_win']]);
    $showcaseP = achievement_progress($showcaseUser['id'], 'trophy_showcase', 3);
    ap_check('Vitrine: „1 von 3 Plätzen“ zählt nur gekaufte belegte Plätze',
        $showcaseP === ['current' => 1, 'target' => 3, 'percent' => 33, 'near' => false, 'text' => '1 von 3 Plätzen'],
        json_encode($showcaseP, JSON_UNESCAPED_UNICODE));
    ap_check('Gesperrte Bedingung ohne Zähler liefert keinen Fortschritt',
        achievement_progress($mixedId, 'record_break', 1) === null
        && achievement_progress($mixedId, 'gamecount', 1) === null
        && achievement_progress($mixedId, 'unbekannt:xyz', 1) === null
        && achievement_progress(0, 'stat:wins', 1) === null
        && achievement_progress($mixedId, 'stat:wins', 0) === null);

    // Jede Bedingung im Katalog gegen die Erfolgsprüfung abgleichen.
    $pdo = db();
    $statsRow = db_row('SELECT games_played, wins, total_points, level FROM user_stats WHERE user_id = ?', [$mixedId]);
    $friendCount = (int)db_val(
        'SELECT COUNT(*) FROM friendships WHERE status = "accepted" AND (user_id_a = ? OR user_id_b = ?)',
        [$mixedId, $mixedId]
    );
    $allAchRows = dbq('SELECT ach_key, condition_type, condition_value FROM achievements ORDER BY sort_order, id')->fetchAll();
    $mismatch = [];
    $withProgress = 0;
    $without = [];
    foreach ($allAchRows as $achRow) {
        $type = (string)$achRow['condition_type'];
        $value = (int)$achRow['condition_value'];
        $progress = achievement_progress($mixedId, $type, $value);
        $passed = eval_achievement_condition($pdo, $mixedId, $type, $value, $statsRow, $friendCount);
        if ($progress === null) {
            $without[$type] = true;
            continue;
        }
        $withProgress++;
        if (($progress['current'] >= $progress['target']) !== $passed) {
            $mismatch[] = $achRow['ach_key'] . ' ' . $progress['current'] . '/' . $progress['target'] . ' geprüft=' . (int)$passed;
        }
    }
    ap_check('Fortschritt deckt sich mit der Erfolgsprüfung für alle 137 Erfolge',
        $withProgress === 136 && $mismatch === [],
        'mit=' . $withProgress . ' ' . implode(', ', $mismatch));
    ap_check('Nur record_break hat keinen Zähler', array_keys($without) === ['record_break'],
        implode(', ', array_keys($without)));

    // ---------------------------------------------------------- Anzeige
    echo "\nAnzeige\n";
    ap_check('Anzeige ohne Fortschritt oder bei 0 bleibt leer',
        achievement_progress_html(null) === ''
        && achievement_progress_html($zeroP) === '');
    $p70 = achievement_progress($statsUser['id'], 'stat:wins', 10);
    $html70 = achievement_progress_html($p70);
    ap_check('Anzeige zeigt Text und Balken ohne Fast-geschafft-Markierung',
        str_contains($html70, 'ach-progress-text">7 von 10 Siegen<')
        && str_contains($html70, 'style="width:70%"')
        && str_contains($html70, 'ach-progress-bar" aria-hidden="true"')
        && !str_contains($html70, 'Fast geschafft')
        && !str_contains($html70, 'is-near'),
        $html70);
    $html88 = achievement_progress_html($levelP);
    ap_check('Anzeige markiert fast geschaffte Ziele mit Abzeichen und eigener Klasse',
        str_contains($html88, 'class="ach-progress is-near"')
        && str_contains($html88, 'ach-progress-near">Fast geschafft<')
        && str_contains($html88, 'Level 22 von 25')
        && str_contains($html88, 'style="width:88%"'),
        $html88);

    // ---------------------------------------------------------- Profil (HTTP)
    echo "\nProfilkarten\n";
    foreach (['first_game', 'first_win', 'points_1000', 'level_10', 'friends_first'] as $unlockKey) {
        dbq('INSERT INTO user_achievements (user_id, achievement_id) VALUES (?, ?)', [$statsUser['id'], $achIds[$unlockKey]]);
    }
    $client = new AchievementProgressClient($baseUrl);
    $profile = $client->get('/profile.php?u=' . rawurlencode($statsUser['username']));
    ap_check('Profil eines fremden Spielers lädt mit kompakter Erfolgskarte',
        $profile['code'] === 200
        && str_contains($profile['body'], 'id="achievements"')
        && str_contains($profile['body'], 'ach-profile-card')
        && str_contains($profile['body'], 'achievements.php?u=' . rawurlencode($statsUser['username'])));
    $achPage = $client->get('/achievements.php?u=' . rawurlencode($statsUser['username']));
    ap_check('Erfolgsseite des fremden Spielers lädt',
        $achPage['code'] === 200 && str_contains($achPage['body'], 'id="achievements"'));
    $cardWins = ap_card($achPage['body'], $achIds['wins_10']);
    ap_check('Gesperrte Karte zeigt Stand, Balken und Titel „Noch gesperrt · 7 von 10 Siegen“',
        str_contains($cardWins, 'class="ach-card locked"')
        && str_contains($cardWins, 'title="Noch gesperrt · 7 von 10 Siegen"')
        && str_contains($cardWins, 'ach-progress-text">7 von 10 Siegen<')
        && str_contains($cardWins, 'style="width:70%"')
        && !str_contains($cardWins, 'Fast geschafft')
        && !str_contains($cardWins, 'is-near'),
        $cardWins);
    $cardLevel = ap_card($achPage['body'], $achIds['level_25']);
    ap_check('Fast geschaffte Karte ist markiert und nennt „Fast geschafft · Level 22 von 25“',
        str_contains($cardLevel, 'class="ach-card locked is-near"')
        && str_contains($cardLevel, 'title="Fast geschafft · Level 22 von 25"')
        && str_contains($cardLevel, 'class="ach-progress is-near"')
        && str_contains($cardLevel, 'ach-progress-near">Fast geschafft<')
        && str_contains($cardLevel, 'style="width:88%"'),
        $cardLevel);
    $cardRecord = ap_card($achPage['body'], $achIds['record_break']);
    ap_check('Bedingung ohne Zähler bleibt bei „Noch gesperrt“ ohne Balken',
        str_contains($cardRecord, 'class="ach-card locked"')
        && str_contains($cardRecord, 'title="Noch gesperrt"')
        && !str_contains($cardRecord, 'ach-progress'),
        $cardRecord);
    $cardFirstWin = ap_card($achPage['body'], $achIds['first_win']);
    ap_check('Freigeschaltete Karte zeigt weiter „geschafft“ und keinen Fortschritt',
        preg_match('/class="ach-card\s*"/', $cardFirstWin) === 1
        && str_contains($cardFirstWin, 'title="Freigeschaltet am ')
        && str_contains($cardFirstWin, '>geschafft<')
        && !str_contains($cardFirstWin, 'ach-progress'),
        $cardFirstWin);
    $cardFriends = ap_card($achPage['body'], $achIds['friends_10']);
    ap_check('Freunde-Karte zeigt „2 von 10 Freunden“',
        str_contains($cardFriends, 'ach-progress-text">2 von 10 Freunden<')
        && str_contains($cardFriends, 'style="width:20%"'),
        $cardFriends);

    // ---------------------------------------------------------- Quest-Belohnung
    echo "\nQuest-Belohnung\n";
    $questUser = ap_user('quest', ['total_points' => 990, 'level' => 1]);
    $userIds[] = $questUser['id'];
    $beforeQuest = achievement_progress($questUser['id'], 'stat:total_points', 1000);
    ap_check('Vor der Quest stehen 990 von 1.000 Punkten (fast geschafft)',
        ($beforeQuest['text'] ?? '') === '990 von 1.000 Punkten' && ($beforeQuest['near'] ?? false) === true,
        json_encode($beforeQuest, JSON_UNESCAPED_UNICODE));
    $claim = quest_claim($questUser['id'], 'd_login');
    $questUnlocked = (int)db_val(
        'SELECT COUNT(*) FROM user_achievements WHERE user_id = ? AND achievement_id = ?',
        [$questUser['id'], $achIds['points_1000']]
    );
    ap_check('Quest-Belohnung schaltet den Punkt-Erfolg sofort frei (kein gesperrtes 100-%-Ziel)',
        ($claim['ok'] ?? false) === true && $questUnlocked === 1
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$questUser['id']]) > 1000,
        json_encode(['claim' => $claim, 'unlocked' => $questUnlocked], JSON_UNESCAPED_UNICODE));

    // ---------------------------------------------------------- Spielleiste (HTTP)
    echo "\nSpielleiste auf der Spielseite\n";
    $client = new AchievementProgressClient($baseUrl);
    ap_check('Gemischtes Testkonto kann sich anmelden', $client->login($mixed['username'], $mixed['password']));
    $gamePage = $client->get('/games/stack/');
    $stripLogged = '';
    if (preg_match('/<details class="ach-strip">.*?<\/details>/s', $gamePage['body'], $stripMatch) === 1) {
        $stripLogged = $stripMatch[0];
    }
    ap_check('Angemeldet zeigt die Spielleiste Fortschritt für gesperrte Erfolge',
        $gamePage['code'] === 200
        && $stripLogged !== ''
        && str_contains($stripLogged, 'ach-progress-text">Bestwert 22 von 25<')
        && str_contains($stripLogged, 'style="width:88%"')
        && str_contains($stripLogged, 'ach-progress-text">2 von 3 Malen<')
        && str_contains($stripLogged, 'ach-strip-item open is-near')
        && str_contains($stripLogged, 'Fast geschafft'),
        $stripLogged);
    $achStackZero = '';
    $zeroName = preg_quote($achNames['stack_expert_1000'], '/');
    if (preg_match('/<li class="ach-strip-item[^"]*">(?:(?!<\/li>).)*' . $zeroName . '.*?<\/li>/s', $stripLogged, $zeroMatch) === 1) {
        $achStackZero = $zeroMatch[0];
    }
    ap_check('Gesperrter Erfolg ohne Fortschritt (0) bleibt in der Spielleiste ohne Balken',
        $achStackZero !== ''
        && str_contains($achStackZero, 'ach-strip-item open')
        && !str_contains($achStackZero, 'ach-progress')
        && !str_contains($achStackZero, 'Fast geschafft'),
        $achStackZero);
    $gameGuest = (new AchievementProgressClient($baseUrl))->get('/games/stack/', false);
    $stripGuest = '';
    if (preg_match('/<details class="ach-strip">.*?<\/details>/s', $gameGuest['body'], $guestMatch) === 1) {
        $stripGuest = $guestMatch[0];
    }
    ap_check('Gast sieht in der Spielleiste keinen Fortschritt',
        $gameGuest['code'] === 200
        && $stripGuest !== ''
        && str_contains($stripGuest, $achNames['stack_expert_1000'])
        && str_contains($stripGuest, 'Melde dich an, um deinen Fortschritt zu sehen')
        && !str_contains($stripGuest, 'ach-progress')
        && !str_contains($stripGuest, 'Fast geschafft'),
        $stripGuest);
} catch (Throwable $e) {
    ap_check('Erfolgsfortschritt-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    foreach (array_reverse($userIds) as $userId) {
        dbq('DELETE FROM users WHERE id = ?', [$userId]);
    }
}

echo "\n";
echo $failures === 0
    ? "Erfolgsfortschritt: alle {$checks} Prüfungen bestanden.\n"
    : "Erfolgsfortschritt: {$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
