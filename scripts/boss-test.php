<?php
/**
 * NEXUS Arcade – Boss-Modi und Boss-Erfolge
 * ============================================================================
 * Prüft die neuen Boss-Modi ohne Testzugänge im Produktionscode:
 *   - Konfiguration, Ziel und Punktefaktor für Flattervogel, Stack Tower, Snake
 *     und Minesweeper,
 *   - echte Boss-Runden über start_game_session() + evaluate_and_award(),
 *   - die Erfolge boss:<game> für Sudoku, Flattervogel, Stack Tower, Snake und
 *     Minesweeper,
 *   - dass Boss-Runden weiterhin keinen record-Multiplier auslösen.
 *
 * Die Testkonten und Folgedaten werden am Ende gelöscht.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/boss-test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/snake-test.php';

test_guard('scripts/boss-test.php');

$checks = 0;
$failures = 0;
$userIds = [];

function boss_check(string $label, bool $ok, string $detail = ''): void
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

function boss_user(): int
{
    global $userIds;
    $suffix = bin2hex(random_bytes(4));
    $name = 'boss_test_' . $suffix;
    dbq(
        'INSERT INTO users (username, email, password_hash, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('BossTest123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    $userIds[] = $id;
    return $id;
}

function boss_cleanup(): void
{
    global $userIds;
    foreach ($userIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [$id]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
    $userIds = [];
}

register_shutdown_function('boss_cleanup');

/** Perfekte Stack-Tipps für eine echte Boss-Runde. */
function boss_stack_drops(int $seed, int $count, string $difficulty = 'boss', bool $slow = false): array
{
    $cfg = stack_config($difficulty);
    $half = intdiv((int)$cfg['base_w'], 2);
    $fp = ['x0' => -$half, 'x1' => $half, 'z0' => -$half, 'z1' => $half];
    $rng = $seed & 0xFFFFFFFF;
    $side = rng2048_next($rng) < 0.5 ? 1 : -1;
    $drops = [];
    $start = 0;
    $streak = 0;
    $need = (int)$cfg['grow_streak'];

    for ($level = 1; $level <= $count; $level++) {
        $s = stack_block_setup($level, $fp, $cfg, $side);
        $axis = (string)$s['axis'];
        $w = (int)$s['width'];
        $from = $level === 1 ? 0 : 8;
        $span = intdiv(2 * (int)$s['R'], max(1, (int)$s['speed'])) + 40;

        $bestT = $from;
        $bestDist = PHP_INT_MAX;
        for ($t = $from; $t < $from + $span; $t++) {
            $dist = abs(stack_position((int)$s['side'], (int)$s['speed'], $t, (int)$s['R']));
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $bestT = $t;
            }
            if ($dist === 0) break;
        }

        // Für den Langzeit-Test denselben Treffer um ganze Bewegungszyklen
        // nach hinten schieben: Die Position wiederholt sich exakt, der Lauf
        // wird aber länger als das alte 4,5-Minuten-Limit.
        if ($slow) {
            $cycle = intdiv(4 * (int)$s['R'], max(1, (int)$s['speed']));
            $bestT += $cycle * (($level % 3 === 0) ? 4 : 2);
        }

        $drops[] = $start + $bestT;
        $p = stack_position((int)$s['side'], (int)$s['speed'], $bestT, (int)$s['R']);
        $bLo = $p - intdiv($w, 2);
        $bHi = $bLo + $w;
        $oLo = max($fp[$axis . '0'], $bLo);
        $oHi = min($fp[$axis . '1'], $bHi);
        if ($oHi - $oLo <= 0) break;

        if ($oHi - $oLo < $w - (int)$s['tol']) {
            $fp[$axis . '0'] = $oLo;
            $fp[$axis . '1'] = $oHi;
            $streak = 0;
        } else {
            $streak++;
            if ($need > 0 && $streak % $need === 0) $fp = stack_grow_footprint($fp, $cfg);
        }

        $start = $drops[count($drops) - 1] + 1;
        $side = -$side;
    }

    return $drops;
}

/**
 * Einfacher Autopilot für einen echten Flattervogel-Bosslauf.
 * Die Simulation ist bewusst dieselbe wie in flappy_replay(); nur so können
 * die erzeugten Flügelschläge anschließend serverseitig geprüft werden.
 */
function boss_flappy_flaps(int $seed, string $difficulty = 'boss'): array
{
    $cfg = flappy_config($difficulty);
    $scale = (int)$cfg['scale'];
    $maxFrames = (int)$cfg['max_frames'];
    $gravity = (int)$cfg['gravity'];
    $flapV = (int)$cfg['flap'];
    $maxFall = (int)$cfg['max_fall'];
    $scroll = (int)$cfg['scroll'];
    $interval = (int)$cfg['interval'];
    $birdX = (int)$cfg['bird_x'] * $scale;
    $birdR = (int)$cfg['bird_r'] * $scale;
    $pipeW = (int)$cfg['pipe_w'] * $scale;
    $gapH = (int)$cfg['gap_h'] * $scale;
    $margin = (int)$cfg['margin'] * $scale;
    $spawnX = (int)$cfg['world_w'] * $scale;
    $floorY = ((int)$cfg['world_h'] - (int)$cfg['ground_h']) * $scale;
    $span = ($floorY - $gapH - $margin) - $margin + 1;
    $rng = $seed & 0xFFFFFFFF;
    $y = (int)$cfg['bird_y'] * $scale;
    $vy = 0;
    $pipes = [];
    $flaps = [];

    for ($frame = 0; $frame < $maxFrames; $frame++) {
        $targetY = (int)$cfg['bird_y'] * $scale;
        $bestX = PHP_INT_MAX;
        foreach ($pipes as $p) {
            if ($p['x'] + $pipeW <= $birdX - $birdR) continue;
            if ($p['x'] < $bestX) {
                $bestX = $p['x'];
                $targetY = $p['gap'] + intdiv($gapH, 2);
            }
        }

        // Der Schlag setzt weiter unter der Lückenmitte an: Nach dem letzten
        // Schlag steigt der Vogel noch rund 50 px weiter, sonst streift er bei
        // der engen Boss-Lücke die Oberkante.
        if ($y + $vy + $gravity > $targetY + 24 * $scale) {
            $vy = $flapV;
            $flaps[] = $frame;
        }

        $vy += $gravity;
        if ($vy > $maxFall) $vy = $maxFall;
        $y += $vy;

        foreach ($pipes as $i => $p) $pipes[$i]['x'] = $p['x'] - $scroll;
        if ($frame % $interval === 0) {
            $pipes[] = [
                'x' => $spawnX,
                'gap' => $margin + (int)floor(rng2048_next($rng) * $span),
                'passed' => false,
            ];
        }

        $top = $y - $birdR;
        $bottom = $y + $birdR;
        $left = $birdX - $birdR;
        $right = $birdX + $birdR;
        if ($bottom >= $floorY || $top <= 0) break;
        foreach ($pipes as $p) {
            if ($right > $p['x'] && $left < $p['x'] + $pipeW
                && ($top < $p['gap'] || $bottom > $p['gap'] + $gapH)) {
                break 2;
            }
        }
    }

    return $flaps;
}

function boss_score_row(int $userId, int $gameId): array
{
    $row = db_row(
        'SELECT difficulty, score_value, won, points_earned, detail
           FROM game_scores WHERE user_id = ? AND game_id = ? ORDER BY id DESC LIMIT 1',
        [$userId, $gameId]
    );
    if (!$row) return [];
    $row['detail_decoded'] = json_decode((string)$row['detail'], true);
    return $row;
}

try {
    $games = [];
    foreach (['sudoku', 'flappy', 'stack', 'g2048', 'snake', 'minesweeper'] as $key) {
        $games[$key] = db_row('SELECT * FROM games WHERE game_key = ?', [$key]);
    }
    boss_check('Alle Boss-Spiele vorhanden',
        $games['sudoku'] && $games['flappy'] && $games['stack'] && $games['snake'] && $games['minesweeper']);
    boss_check('Flattervogel, Stack, Snake und Minesweeper unterstützen den Boss-Modus',
        store_game_supports_boss($games['flappy'])
        && store_game_supports_boss($games['stack'])
        && store_game_supports_boss($games['snake'])
        && store_game_supports_boss($games['minesweeper']));
    boss_check('2048 bleibt ohne Boss-Modus', !store_game_supports_boss($games['g2048']));

    $flappyCfg = flappy_config('boss');
    $stackCfg = stack_config('boss');
    $snakeCfg = snake_config('boss');
    $minesweeperCfg = minesweeper_config('boss');
    boss_check('Minesweeper-Boss: 30×16 Feld mit 99 Minen',
        (int)($minesweeperCfg['cols'] ?? 0) === 30
        && (int)($minesweeperCfg['rows'] ?? 0) === 16
        && (int)($minesweeperCfg['mines'] ?? 0) === 99);
    boss_check('Flattervogel-Boss: Sieg ab 20, Meister ab 100',
        (int)($flappyCfg['boss_target'] ?? 0) === 20 && (int)($flappyCfg['boss_elite'] ?? 0) === 100);
    boss_check('Stack-Boss: Sieg ab 20, Meister ab 100',
        (int)($stackCfg['boss_target'] ?? 0) === 20 && (int)($stackCfg['boss_elite'] ?? 0) === 100);
    boss_check('Snake-Boss: Sieg ab 20, Meister ab 100',
        (int)($snakeCfg['boss_target'] ?? 0) === 20 && (int)($snakeCfg['boss_elite'] ?? 0) === 100);
    boss_check('Boss-Limits sind großzügiger als normale Runden',
        (int)($flappyCfg['max_frames'] ?? 0) > (int)(flappy_config('normal')['max_frames'] ?? 0)
        && (int)($stackCfg['max_frames'] ?? 0) > (int)(stack_config('hard')['max_frames'] ?? 0)
        && (int)($snakeCfg['max_ticks'] ?? 0) > (int)(snake_config('medium')['max_ticks'] ?? 0));
    boss_check('Stack erlaubt bis zu 1000 Blöcke in normalen und Boss-Runden',
        (int)(stack_config('medium')['max_blocks'] ?? 0) === 1000
        && (int)($stackCfg['max_blocks'] ?? 0) === 1000
        && (int)(stack_config('medium')['max_frames'] ?? 0) === 60000
        && (int)($stackCfg['max_frames'] ?? 0) === 72000
        && preg_match(
            '~max_blocks:\s*1000,\s*max_frames:\s*60000~',
            (string)file_get_contents(APP_ROOT . '/games/stack/game.js')
        ) === 1);
    boss_check('Boss-Clients stoppen am Serverlimit',
        str_contains((string)file_get_contents(APP_ROOT . '/games/flappy/game.js'), 'c.max_frames')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/stack/game.js'), 'S.cfg.max_frames')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/snake/game.js'), 'S.cfg.max_ticks'));
    $hardCfg = stack_config('hard');
    $bossStartSpeed = intdiv((int)$stackCfg['speed_base'] * (int)$stackCfg['speed_num'], (int)$stackCfg['speed_den']);
    $hardStartSpeed = intdiv((int)$hardCfg['speed_base'] * (int)$hardCfg['speed_num'], (int)$hardCfg['speed_den']);
    boss_check('Stack-Boss ist schneller und schmaler als Schwer',
        $bossStartSpeed > $hardStartSpeed && (int)$stackCfg['min_width'] > (int)$hardCfg['min_width'],
        'Boss ' . $bossStartSpeed . '/min ' . $stackCfg['min_width']
        . ', Schwer ' . $hardStartSpeed . '/min ' . $hardCfg['min_width']);
    boss_check('Snake-Boss ist schneller als Schwer',
        (int)$snakeCfg['tps'] > (int)snake_config('hard')['tps'],
        'Boss ' . $snakeCfg['tps'] . '/s, Schwer ' . snake_config('hard')['tps'] . '/s');
    boss_check('Boss bringt den höheren Punktefaktor',
        flappy_points_factor('boss') === 1.5
        && stack_points_factor('boss') === 1.5
        && snake_points_factor('boss') === 1.5);
    boss_check('Stack-Deckel liegt im Zielbereich 300–350 Punkte',
        STACK_MAX_POINTS >= 300 && STACK_MAX_POINTS <= 350,
        'Deckel ' . STACK_MAX_POINTS);
    boss_check('Boss-Shop-Item für Flattervogel vorhanden', store_item('boss:' . (int)$games['flappy']['id']) !== null);
    boss_check('Boss-Shop-Item für Stack vorhanden', store_item('boss:' . (int)$games['stack']['id']) !== null);
    boss_check('Boss-Shop-Item für Snake vorhanden', store_item('boss:' . (int)$games['snake']['id']) !== null);
    boss_check('Boss-Shop-Item für Minesweeper vorhanden', store_item('boss:' . (int)$games['minesweeper']['id']) !== null);
    boss_check('Boss-Ziele sind in den Spielseiten hinterlegt',
        str_contains((string)file_get_contents(APP_ROOT . '/games/flappy/index.php'), 'data-boss-target="<?= $flappyBossTarget ?>"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/stack/index.php'), 'data-boss-target="<?= $stackBossTarget ?>"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/snake/index.php'), 'data-boss-target="<?= $snakeBossTarget ?>"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/flappy/index.php'), 'data-diff="boss"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/stack/index.php'), 'data-diff="boss"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/snake/index.php'), 'data-diff="boss"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/flappy/index.php'), 'data-boss-elite="<?= $flappyBossElite ?>"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/stack/index.php'), 'data-boss-elite="<?= $stackBossElite ?>"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/snake/index.php'), 'data-boss-elite="<?= $snakeBossElite ?>"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/minesweeper/index.php'), 'data-diff="boss"')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/minesweeper/index.php'), 'data-boss-owned')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/minesweeper/index.php'), 'ms-boss-goal'));
    boss_check('Boss-Runden enden im Client nicht an der Siegmarke',
        !str_contains((string)file_get_contents(APP_ROOT . '/games/flappy/game.js'), 'finishBoss')
        && !str_contains((string)file_get_contents(APP_ROOT . '/games/stack/game.js'), "endRun('boss')")
        && !str_contains((string)file_get_contents(APP_ROOT . '/games/snake/game.js'), "endRun('boss')"));
    boss_check('Boss-Ziel bleibt auf dem Handy sichtbar',
        str_contains((string)file_get_contents(APP_ROOT . '/games/flappy/style.css'), '.flappy-boss-goal:not([hidden])')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/stack/style.css'), '.stack-boss-goal:not([hidden])')
        && str_contains((string)file_get_contents(APP_ROOT . '/games/snake/style.css'), '.snake-boss-goal:not([hidden])'));

    // Migration: Eine bewusst deaktivierte Zeile (Mindestlevel 5) bleibt aus,
    // eine noch unkonfigurierte Standardzeile (Mindestlevel 1) wird aktiviert.
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $migrationSql = (string)file_get_contents(APP_ROOT . '/database/migrate-store_6-boss-games.sql');
        boss_check('Boss-Migration enthält genau einen Default-Update',
            preg_match_all('/UPDATE games.*?;/s', $migrationSql) === 1);
        preg_match('/UPDATE games.*?;/s', $migrationSql, $migrationMatch);
        $migrationUpdate = (string)($migrationMatch[0] ?? '');

        // Der Besitz-Guard der Migration darf hier nicht auf Reste früherer
        // Testläufe reagieren: Der Ausgangszustand wird im Test selbst
        // hergestellt und am Ende zurückgerollt.
        dbq('DELETE FROM user_entitlements WHERE item_key = ?', ['boss:' . (int)$games['flappy']['id']]);

        dbq('UPDATE games SET boss_enabled = 0, boss_price = 0, boss_min_level = 5 WHERE id = ?', [(int)$games['flappy']['id']]);
        $pdo->exec($migrationUpdate);
        $disabledBoss = db_row('SELECT boss_enabled, boss_price FROM games WHERE id = ?', [(int)$games['flappy']['id']]);
        boss_check('Migration reaktiviert keinen deaktivierten Boss',
            (int)($disabledBoss['boss_enabled'] ?? 1) === 0 && (int)($disabledBoss['boss_price'] ?? 1) === 0);

        // Der Admin-Deaktivierungspfad setzt den Sentinel boss_min_level=0.
        dbq('UPDATE games SET boss_enabled = 0, boss_price = 0, boss_min_level = 0 WHERE id = ?', [(int)$games['flappy']['id']]);
        $pdo->exec($migrationUpdate);
        $sentinelBoss = db_row('SELECT boss_enabled, boss_price FROM games WHERE id = ?', [(int)$games['flappy']['id']]);
        boss_check('Migration lässt den Admin-Sentinel unangetastet',
            (int)($sentinelBoss['boss_enabled'] ?? 1) === 0 && (int)($sentinelBoss['boss_price'] ?? 1) === 0);

        dbq('UPDATE games SET boss_enabled = 0, boss_price = 0, boss_min_level = 1 WHERE id = ?', [(int)$games['flappy']['id']]);
        $pdo->exec($migrationUpdate);
        $defaultBoss = db_row('SELECT boss_enabled, boss_price, boss_min_level FROM games WHERE id = ?', [(int)$games['flappy']['id']]);
        boss_check('Migration aktiviert den unkonfigurierten Standard-Boss',
            (int)($defaultBoss['boss_enabled'] ?? 0) === 1
            && (int)($defaultBoss['boss_price'] ?? 0) === 500
            && (int)($defaultBoss['boss_min_level'] ?? 0) === 5);
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }

    $endlessMigration = (string)file_get_contents(APP_ROOT . '/database/migrate-store_7-boss-endless.sql');
    boss_check('Endlos-Migration ergänzt beide 100er-Erfolge',
        str_contains($endlessMigration, 'boss100_flappy')
        && str_contains($endlessMigration, 'boss100_stack'));
    $titleMigration = (string)file_get_contents(APP_ROOT . '/database/migrate-store_8-boss-title.sql');
    boss_check('Titel-Migration ergänzt den Boss-Bezwinger-Erfolg',
        str_contains($titleMigration, "'boss_all'")
        && str_contains($titleMigration, "'bossall'")
        && achievement_reward_items()['boss_all'] === 'title_boss');
    $bossRewardMap = achievement_reward_items();
    boss_check('Jeder Boss-Erfolg hat eine eigene Kosmetik',
        ($bossRewardMap['boss_sudoku'] ?? '') === 'title_sudoku_boss'
        && ($bossRewardMap['boss_flappy'] ?? '') === 'frame_flappy_boss'
        && ($bossRewardMap['boss_stack'] ?? '') === 'frame_stack_boss'
        && ($bossRewardMap['boss_snake'] ?? '') === 'effect_snake_boss');
    $bossCosmeticMigration = (string)file_get_contents(APP_ROOT . '/database/migrate-store_99999-boss-cosmetics.sql');
    boss_check('Boss-Kosmetik-Migration zieht bestehende Erfolge nach',
        str_contains($bossCosmeticMigration, 'title_sudoku_boss')
        && str_contains($bossCosmeticMigration, 'frame_flappy_boss')
        && str_contains($bossCosmeticMigration, 'frame_stack_boss')
        && str_contains($bossCosmeticMigration, 'effect_snake_boss'));
    $snakeMigration = (string)file_get_contents(APP_ROOT . '/database/migrate-store_99-snake.sql');
    boss_check('Snake-Migration ergänzt Spiel, Boss-Erfolge und Boss-Titel',
        str_contains($snakeMigration, "'snake'")
        && str_contains($snakeMigration, 'boss_snake')
        && str_contains($snakeMigration, 'boss100_snake')
        && str_contains($snakeMigration, 'boss_all'));
    $minesweeperMigration = (string)file_get_contents(APP_ROOT . '/database/migrate-store_100-minesweeper.sql');
    boss_check('Minesweeper-Migration ergänzt Spiel, Boss, Erfolge und Belohnungen',
        str_contains($minesweeperMigration, "'minesweeper'")
        && str_contains($minesweeperMigration, 'boss_minesweeper')
        && str_contains($minesweeperMigration, 'boss_minesweeper_elite')
        && str_contains($minesweeperMigration, 'title_minesweeper_boss')
        && str_contains($minesweeperMigration, 'minesweeper_tiles_boss'));
    $minesweeperRewardMap = achievement_reward_items();
    boss_check('Minesweeper-Boss hat eine eigene Kosmetik',
        ($minesweeperRewardMap['boss_minesweeper_elite'] ?? '') === 'title_minesweeper_boss');

    $userId = boss_user();
    foreach (['sudoku', 'flappy', 'stack', 'snake', 'minesweeper'] as $key) {
        dbq(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid)
             VALUES (?, ?, "boss", 0)',
            [$userId, 'boss:' . (int)$games[$key]['id']]
        );
    }

    $_SESSION['user_id'] = $userId;
    $_SESSION['csrf_token'] = $csrf = bin2hex(random_bytes(32));
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf;

    // Frisches Konto: Der erste 26-Block-Sieg ist der erste Boss-Sieg
    // überhaupt. Die Runde wird auf den Stack-Basisdeckel (300) begrenzt
    // gewertet, die Erfolge kommen wie gewohnt hinzu. Ein perfekter Lauf
    // schaltet auch die neuen Serien-Erfolge für 12 und 15 Treffer frei
    // (500 XP zusammen); der Einstieg bleibt trotzdem unter 1.500 XP.
    dbq('UPDATE user_stats SET level = 5, total_xp = ? WHERE user_id = ?', [xp_for_level(5), $userId]);
    $firstWinSeed = 7;
    $firstWinDrops = boss_stack_drops($firstWinSeed, 26, 'boss');
    $firstWinToken = start_game_session('stack', 'boss', ['seed' => $firstWinSeed]);
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE token = ?', [$firstWinToken]);
    $firstWinResponse = evaluate_and_award($firstWinToken, ['drops' => $firstWinDrops]);
    $firstWinKeys = dbq(
        'SELECT a.ach_key FROM user_achievements ua
           JOIN achievements a ON a.id = ua.achievement_id
          WHERE ua.user_id = ?',
        [$userId]
    )->fetchAll(PDO::FETCH_COLUMN);
    $firstWinPoints = (int)($firstWinResponse['points'] ?? 0);
    $firstWinXp = (int)($firstWinResponse['xp'] ?? 0);
    $firstWinAchievementPoints = 0;
    foreach ($firstWinKeys as $firstWinKey) {
        $firstWinReward = db_row('SELECT points_reward, xp_reward FROM achievements WHERE ach_key = ?', [$firstWinKey]);
        $firstWinAchievementPoints += (int)($firstWinReward['points_reward'] ?? 0);
        $firstWinXp += (int)($firstWinReward['xp_reward'] ?? 0);
    }
    $firstWinPoints += $firstWinAchievementPoints;
    boss_check('Erster 26-Block-Boss-Sieg zählt first_game und first_win mit',
        in_array('first_game', $firstWinKeys, true) && in_array('first_win', $firstWinKeys, true),
        implode(', ', $firstWinKeys));
    boss_check('Erster 26-Block-Boss-Sieg bringt gedeckelte ' . STACK_MAX_POINTS . ' Punkte',
        (int)($firstWinResponse['points'] ?? 0) === STACK_MAX_POINTS,
        'Punkte ' . (int)($firstWinResponse['points'] ?? 0));
    boss_check('Erster 26-Block-Boss-Sieg summiert Runde und Erfolge (' . $firstWinPoints . ' gesamt)',
        $firstWinAchievementPoints > 0 && $firstWinPoints === STACK_MAX_POINTS + $firstWinAchievementPoints,
        'Summe ' . $firstWinPoints . ' aus ' . implode(', ', $firstWinKeys));
    boss_check('Erster 26-Block-Boss-Sieg schaltet die neuen Serien-Erfolge frei',
        in_array('stack_streak12', $firstWinKeys, true) && in_array('stack_streak15', $firstWinKeys, true),
        implode(', ', $firstWinKeys));
    boss_check('Erster 26-Block-Boss-Sieg bleibt unter 1.500 XP (' . $firstWinXp . ' gesamt)',
        $firstWinXp < 1500,
        'XP ' . $firstWinXp);
    boss_check('Stack-Boss: Erfolg boss_stack ist freigeschaltet',
        in_array('boss_stack', $firstWinKeys, true));

    // Stack: echte Session, echte Freischaltung und eine Endlosrunde bis zur
    // 100er-Meistermarke – zugleich der Nachweis, dass die Runde nicht bei 20 endet.
    $stackSeed = 1;
    $stackDrops = boss_stack_drops($stackSeed, 100, 'boss');
    $stackToken = start_game_session('stack', 'boss', ['seed' => $stackSeed]);
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE token = ?', [$stackToken]);
    $stackResponse = evaluate_and_award($stackToken, ['drops' => $stackDrops]);
    $stackRow = boss_score_row($userId, (int)$games['stack']['id']);

    boss_check('Stack-Boss: echte Runde ist siegreich', (int)($stackRow['won'] ?? 0) === 1);
    boss_check('Stack-Boss: Runde läuft bis zur Meistermarke', (int)($stackRow['score_value'] ?? 0) >= 100);
    boss_check('Stack-Boss: API bestätigt den Sieg', ($stackResponse['won'] ?? false) === true);
    boss_check('Stack-Boss: Wertung behält difficulty=boss', (string)($stackRow['difficulty'] ?? '') === 'boss');
    boss_check('Stack-Boss: detail nennt Boss, Ziel und Meistermarke',
        !empty($stackRow['detail_decoded']['boss'])
        && (int)($stackRow['detail_decoded']['boss_target'] ?? 0) === 20
        && (int)($stackRow['detail_decoded']['boss_elite'] ?? 0) === 100);
    boss_check('Stack-Boss: kein record-Multiplier', !isset($stackResponse['record']));
    $stackAchievements = array_column((array)($stackResponse['achievements'] ?? []), 'key');
    boss_check('Stack-Boss: 100er-Erfolg wird in derselben Runde freigeschaltet',
        in_array('boss100_stack', $stackAchievements, true));

    $bossStackReward = db_row('SELECT points_reward, xp_reward FROM achievements WHERE ach_key = "boss_stack"');
    boss_check('Stack-Boss: Erfolg boss_stack gibt 10 Punkte und 10 XP',
        (int)($bossStackReward['points_reward'] ?? 0) === 10
        && (int)($bossStackReward['xp_reward'] ?? 0) === 10,
        json_encode($bossStackReward));

    // Alle Blöcke zählen ins Replay, die Basis wird aber auf STACK_MAX_POINTS
    // (300) begrenzt: 26 perfekte Schwer-Blöcke ergeben roh
    // (26×6 + 26×4) × 1,25 = 325 Punkte und landen bei 300 Punkten / 150 XP.
    $hardSeed = 1;
    $hardDrops = boss_stack_drops($hardSeed, 26, 'hard');
    $hardToken = start_game_session('stack', 'hard', ['seed' => $hardSeed]);
    $hardSession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$hardToken]);
    $hardScore = score_stack($hardSession, ['drops' => $hardDrops], 120);
    boss_check('Stack-Schwer: 26 perfekte Blöcke werden auf ' . STACK_MAX_POINTS . ' Punkte und ' . (int)ceil(STACK_MAX_POINTS / 2) . ' XP gedeckelt',
        (int)($hardScore['points'] ?? 0) === STACK_MAX_POINTS
        && (int)($hardScore['xp'] ?? 0) === (int)ceil(STACK_MAX_POINTS / 2),
        'points=' . ($hardScore['points'] ?? '?') . ' xp=' . ($hardScore['xp'] ?? '?'));
    dbq('DELETE FROM game_sessions WHERE token = ?', [$hardToken]);

    // Das angehobene Blocklimit: 1000 perfekte Blöcke müssen in jeder Stufe
    // vollständig durch das Replay kommen, die Basisbelohnung bleibt aber auf
    // STACK_MAX_POINTS (300) begrenzt. Besonders Leicht braucht mit Abstand
    // die meisten Frames.
    $stackLimitCases = [
        'easy'   => ['points' => STACK_MAX_POINTS, 'xp' => (int)ceil(STACK_MAX_POINTS / 2), 'label' => 'Leicht'],
        'medium' => ['points' => STACK_MAX_POINTS, 'xp' => (int)ceil(STACK_MAX_POINTS / 2), 'label' => 'Mittel'],
        'hard'   => ['points' => STACK_MAX_POINTS, 'xp' => (int)ceil(STACK_MAX_POINTS / 2), 'label' => 'Schwer'],
        'boss'   => ['points' => STACK_MAX_POINTS, 'xp' => (int)ceil(STACK_MAX_POINTS / 2), 'label' => 'Boss'],
    ];
    foreach ($stackLimitCases as $diff => $case) {
        $longDrops = boss_stack_drops($hardSeed, 1000, $diff);
        $longToken = start_game_session('stack', $diff, ['seed' => $hardSeed]);
        $longSession = db_row('SELECT * FROM game_sessions WHERE token = ?', [$longToken]);
        $longReplay = stack_replay($hardSeed, $longDrops, $diff);
        $longScore = score_stack($longSession, ['drops' => $longDrops], 1200);
        boss_check('Stack-' . $case['label'] . ': 1000 perfekte Blöcke laufen durch das Replay',
            !empty($longReplay['ok'])
            && (int)($longReplay['blocks'] ?? 0) === 1000
            && (int)($longReplay['perfect'] ?? 0) === 1000
            && (int)($longReplay['frames'] ?? 0) <= (int)stack_config($diff)['max_frames'],
            json_encode([
                'blocks' => $longReplay['blocks'] ?? null,
                'perfect' => $longReplay['perfect'] ?? null,
                'frames' => $longReplay['frames'] ?? null,
                'max_frames' => stack_config($diff)['max_frames'],
            ]));
        boss_check('Stack-' . $case['label'] . ': 1000 perfekte Blöcke werden auf ' . $case['points'] . ' Punkte / ' . $case['xp'] . ' XP gedeckelt',
            (int)($longScore['score_value'] ?? 0) === 1000
            && (int)($longScore['points'] ?? 0) === $case['points']
            && (int)($longScore['xp'] ?? 0) === $case['xp'],
            'points=' . ($longScore['points'] ?? '?') . ' xp=' . ($longScore['xp'] ?? '?'));
        dbq('DELETE FROM game_sessions WHERE token = ?', [$longToken]);
    }

    // Derselbe 100-Block-Lauf, aber mit ganzen Bewegungszyklen Pause pro
    // Block: Er liegt über dem alten 16.200-Frame-Limit und muss trotzdem
    // vollständig wertbar bleiben.
    $slowDrops = boss_stack_drops($stackSeed, 100, 'boss', true);
    $slowReplay = stack_replay($stackSeed, $slowDrops, 'boss');
    boss_check('Stack-Boss: langsamer 100-Block-Lauf bleibt gültig',
        !empty($slowReplay['ok'])
        && (int)($slowReplay['blocks'] ?? 0) === 100
        && (int)($slowReplay['frames'] ?? 0) > 16200,
        'frames ' . (int)($slowReplay['frames'] ?? 0));

    // Flattervogel: Autopilot liefert eine reproduzierbare, serverseitig
    // nachspielbare Flugbahn bis deutlich über das Boss-Ziel.
    $flappySeed = 1;
    $flappyFlaps = boss_flappy_flaps($flappySeed, 'boss');
    $flappyReplay = flappy_replay($flappySeed, $flappyFlaps, 'boss');
    boss_check('Flattervogel-Boss: Autopilot erreicht die Meistermarke',
        (int)($flappyReplay['pipes'] ?? 0) >= 100, (string)($flappyReplay['pipes'] ?? ''));

    $flappySeconds = (int)ceil(((int)($flappyReplay['frames'] ?? 0)) / max(1, (int)($flappyCfg['fps'] ?? 60))) + 30;
    $flappyToken = start_game_session('flappy', 'boss', ['seed' => $flappySeed]);
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $flappySeconds . ' SECOND) WHERE token = ?', [$flappyToken]);
    $flappyResponse = evaluate_and_award($flappyToken, ['flaps' => $flappyFlaps]);
    $flappyRow = boss_score_row($userId, (int)$games['flappy']['id']);

    boss_check('Flattervogel-Boss: echte Runde ist siegreich', (int)($flappyRow['won'] ?? 0) === 1);
    boss_check('Flattervogel-Boss: Ziel wird erreicht', (int)($flappyRow['score_value'] ?? 0) >= 20);
    boss_check('Flattervogel-Boss: API bestätigt den Sieg', ($flappyResponse['won'] ?? false) === true);
    boss_check('Flattervogel-Boss: kein record-Multiplier', !isset($flappyResponse['record']));
    $flappyAchievements = array_column((array)($flappyResponse['achievements'] ?? []), 'key');
    boss_check('Flattervogel-Boss: Erfolg boss_flappy wird freigeschaltet',
        in_array('boss_flappy', $flappyAchievements, true));
    boss_check('Flattervogel-Boss: 100er-Erfolg wird in derselben Runde freigeschaltet',
        in_array('boss100_flappy', $flappyAchievements, true));
    // Snake: dieselbe echte Session, ein BFS-Autopilot bis über das Boss-Ziel.
    $snakeSeed = 1;
    $snakeMoves = snake_test_autopilot($snakeSeed, 'boss', 22);
    $snakeReplay = snake_replay($snakeSeed, $snakeMoves, 'boss');
    boss_check('Snake-Boss: Autopilot erreicht das Ziel',
        (int)($snakeReplay['food'] ?? 0) >= 20, json_encode($snakeReplay));
    $snakeSeconds = (int)ceil(((int)($snakeReplay['ticks'] ?? 0)) / max(1, (int)$snakeCfg['tps'])) + 30;
    $snakeToken = start_game_session('snake', 'boss', ['seed' => $snakeSeed]);
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL ' . $snakeSeconds . ' SECOND) WHERE token = ?', [$snakeToken]);
    $snakeResponse = evaluate_and_award($snakeToken, ['moves' => $snakeMoves]);
    $snakeRow = boss_score_row($userId, (int)$games['snake']['id']);

    boss_check('Snake-Boss: echte Runde ist siegreich', (int)($snakeRow['won'] ?? 0) === 1);
    boss_check('Snake-Boss: Ziel wird erreicht', (int)($snakeRow['score_value'] ?? 0) >= 20);
    boss_check('Snake-Boss: API bestätigt den Sieg', ($snakeResponse['won'] ?? false) === true);
    boss_check('Snake-Boss: Wertung behält difficulty=boss', (string)($snakeRow['difficulty'] ?? '') === 'boss');
    boss_check('Snake-Boss: detail nennt Boss, Ziel und Meistermarke',
        !empty($snakeRow['detail_decoded']['boss'])
        && (int)($snakeRow['detail_decoded']['boss_target'] ?? 0) === 20
        && (int)($snakeRow['detail_decoded']['boss_elite'] ?? 0) === 100);
    boss_check('Snake-Boss: kein record-Multiplier', !isset($snakeResponse['record']));
    $snakeAchievements = array_column((array)($snakeResponse['achievements'] ?? []), 'key');
    boss_check('Snake-Boss: Erfolg boss_snake wird freigeschaltet',
        in_array('boss_snake', $snakeAchievements, true));

    // Minesweeper: echte Boss-Session. Alle sicheren Felder werden aufgedeckt,
    // alle Minen markiert; die Zeit kommt aus der Session und liegt unter der
    // 10-Minuten-Meistermarke.
    $msSeed = 424242;
    $msBoard = minesweeper_generate('boss', $msSeed);
    $msSafe = [];
    $msMines = [];
    foreach ($msBoard['mine_map'] as $index => $isMine) {
        if ((int)$isMine === 1) $msMines[] = (int)$index;
        else $msSafe[] = (int)$index;
    }
    $msToken = start_game_session('minesweeper', 'boss', ['seed' => $msSeed, 'board' => $msBoard]);
    dbq('UPDATE game_sessions SET started_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE token = ?', [$msToken]);
    $msResponse = evaluate_and_award($msToken, ['revealed' => $msSafe, 'flags' => $msMines]);
    $msRow = boss_score_row($userId, (int)$games['minesweeper']['id']);
    boss_check('Minesweeper-Boss: echte Runde ist siegreich', (int)($msRow['won'] ?? 0) === 1);
    boss_check('Minesweeper-Boss: Serverzeit ist die Bestzeit',
        (int)($msRow['score_value'] ?? 0) >= 120 && (int)($msRow['score_value'] ?? 0) <= 122,
        (string)($msRow['score_value'] ?? ''));
    boss_check('Minesweeper-Boss: API bestätigt den Sieg', ($msResponse['won'] ?? false) === true);
    boss_check('Minesweeper-Boss: Wertung behält difficulty=boss', (string)($msRow['difficulty'] ?? '') === 'boss');
    boss_check('Minesweeper-Boss: detail nennt Feld, Minen und Serverprüfung',
        (int)($msRow['detail_decoded']['rows'] ?? 0) === 16
        && (int)($msRow['detail_decoded']['cols'] ?? 0) === 30
        && (int)($msRow['detail_decoded']['mines'] ?? 0) === 99
        && (string)($msRow['detail_decoded']['verified'] ?? '') === 'server');
    boss_check('Minesweeper-Boss: kein record-Multiplier', !isset($msResponse['record']));
    boss_check('Minesweeper-Boss: Bestzeit wird zurückgegeben',
        (int)($msResponse['bests']['boss'] ?? 0) >= 120
        && (int)($msResponse['bests']['boss'] ?? 0) <= 122,
        (string)($msResponse['bests']['boss'] ?? ''));
    $msAchievements = array_column((array)($msResponse['achievements'] ?? []), 'key');
    boss_check('Minesweeper-Boss: Erfolg boss_minesweeper wird freigeschaltet',
        in_array('boss_minesweeper', $msAchievements, true));
    boss_check('Minesweeper-Boss: Meister-Erfolg wird freigeschaltet',
        in_array('boss_minesweeper_elite', $msAchievements, true));
    boss_check('Minesweeper-Boss: Alle-Minen-Erfolg wird freigeschaltet',
        in_array('minesweeper_flags', $msAchievements, true));

    boss_check('Boss-Titel wartet auf den Sudoku-Boss', !user_owns($userId, 'title_boss'));

    // Sudoku-Boss: der Erfolg hängt an der gewonnenen Boss-Zeile. Eine
    // direkte Zeile prüft die Achievement-Bedingung ohne ein komplettes
    // Rätsel erneut zu lösen; der echte Sudoku-Boss läuft in record-e2e.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "boss", 200, 1, 0, 0, 0, "{}", NOW())',
        [$userId, (int)$games['sudoku']['id']]
    );
    // Snake-Meister: die 100er-Marke hängt an der besten Boss-Zeile. Die echte
    // Runde oben bleibt bei 22; die Zeile prüft den 100er-Erfolg isoliert.
    dbq(
        'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, won, assisted, points_earned, xp_earned, detail, created_at)
         VALUES (?, ?, "boss", 100, 1, 0, 0, 0, "{}", NOW())',
        [$userId, (int)$games['snake']['id']]
    );
    $newAchievements = check_achievements(db(), $userId);
    $newKeys = array_column($newAchievements, 'key');
    boss_check('Sudoku-Boss: Erfolg boss_sudoku wird freigeschaltet',
        in_array('boss_sudoku', $newKeys, true));
    boss_check('Snake-Boss: 100er-Erfolg wird freigeschaltet',
        in_array('boss100_snake', $newKeys, true));
    boss_check('Alle vier Boss-Ziele schalten den Boss-Bezwinger-Erfolg frei',
        in_array('boss_all', $newKeys, true));
    $titleItem = store_static_item('title_boss');
    boss_check('Boss-Bezwinger-Erfolg schaltet den Boss-Titel frei', user_owns($userId, 'title_boss'));
    boss_check('Minesweeper-Boss: Titel „Minen-Boss“ freigeschaltet',
        user_owns($userId, 'title_minesweeper_boss'));
    boss_check('Minesweeper-Boss: Boss-Kacheln freigeschaltet',
        user_owns($userId, 'minesweeper_tiles_boss'));
    foreach ([
        'title_sudoku_boss' => 'Sudoku-Titel',
        'frame_flappy_boss' => 'Flattervogel-Rahmen',
        'frame_stack_boss' => 'Stack-Rahmen',
        'effect_snake_boss' => 'Snake-Effekt',
    ] as $rewardItemKey => $rewardLabel) {
        boss_check('Boss-Erfolg schaltet ' . $rewardLabel . ' frei', user_owns($userId, $rewardItemKey));
    }
    $titlePurchase = store_buy_entitlement(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'title_boss');
    boss_check('Boss-Titel ist ohne Admin-Freigabe nicht käuflich',
        empty($titlePurchase['ok'])
        && str_contains((string)($titlePurchase['error'] ?? ''), 'Boss-Sieg'));
    $earnedPurchase = store_buy_entitlement(db_row('SELECT * FROM users WHERE id = ?', [$userId]), 'frame_flappy_boss');
    boss_check('Boss-Rahmen ist auch als Besitzer nicht nachkaufbar',
        empty($earnedPurchase['ok'])
        && str_contains((string)($earnedPurchase['error'] ?? ''), 'Boss-Sieg'));
    boss_check('Boss-Titel ist ein Titel und standardmäßig nicht im Verkauf',
        $titleItem !== null
        && (string)($titleItem['slot'] ?? '') === 'title'
        && empty($titleItem['is_active'])
        && !empty($titleItem['earned_only']));
    foreach (['title_sudoku_boss', 'frame_flappy_boss', 'frame_stack_boss', 'effect_snake_boss'] as $rewardItemKey) {
        $rewardItem = store_static_item($rewardItemKey);
        boss_check('Boss-Kosmetik ' . $rewardItemKey . ' ist nicht im Verkauf',
            $rewardItem !== null && !empty($rewardItem['earned_only']) && empty($rewardItem['is_active']));
    }

    // Die Nachzieh-Migration wirklich ausführen: Belohnung entfernen, SQL
    // laufen lassen und prüfen, dass der bestehende Erfolg sie wiederherstellt.
    dbq('DELETE FROM user_entitlements WHERE user_id = ? AND item_key = ?', [$userId, 'frame_flappy_boss']);
    $backfillSql = (string)preg_replace('/^\s*--.*$/m', '', $bossCosmeticMigration);
    $backfillStatements = array_filter(array_map('trim', explode(';', $backfillSql)));
    foreach ($backfillStatements as $statement) db()->exec($statement);
    boss_check('Boss-Kosmetik-Migration stellt bestehende Erfolge wieder her',
        user_owns($userId, 'frame_flappy_boss'));
    foreach ($backfillStatements as $statement) db()->exec($statement);
    boss_check('Boss-Kosmetik-Migration bleibt idempotent',
        (int)db_val(
            'SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = ?',
            [$userId, 'frame_flappy_boss']
        ) === 1);
    boss_check('Boss-Erfolg wird dem richtigen Spiel zugeordnet',
        achievement_game_key('boss:flappy') === 'flappy'
        && achievement_game_key('boss:stack') === 'stack'
        && achievement_game_key('boss:sudoku') === 'sudoku'
        && achievement_game_key('boss:snake') === 'snake'
        && achievement_game_key('boss:minesweeper') === 'minesweeper'
        && achievement_game_key('bossmax:flappy') === 'flappy'
        && achievement_game_key('bossmax:stack') === 'stack');
} catch (Throwable $e) {
    boss_check('Boss-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    boss_cleanup();
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Boss-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Boss-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);