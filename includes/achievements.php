<?php
/**
 * Achievement-Engine.
 * Achievements werden nach jeder Spielrunde automatisch geprüft und
 * freigeschaltet. Bonus-Punkte/XP für Achievements werden ebenfalls
 * über die Transaktionshistorie protokolliert.
 */

/**
 * Alle noch nicht freigeschalteten Achievements prüfen.
 * @return array Liste neu freigeschalteter Achievements (für Frontend-Toasts)
 */
function check_achievements(PDO $pdo, int $userId): array
{
    $rows = $pdo->query('SELECT * FROM achievements ORDER BY sort_order, id')->fetchAll();

    // Erst Besitz prüfen
    $owned = [];
    $stmt = $pdo->prepare('SELECT achievement_id FROM user_achievements WHERE user_id = ?');
    $stmt->execute([$userId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $aid) $owned[(int)$aid] = true;

    // Basisdaten einmal laden. Altkonten ohne Statistik-Zeile bekommen sie
    // hier, damit spätere Bonus-Gutschriften nicht ins Leere laufen.
    $stats = $pdo->prepare('SELECT games_played, wins, total_points, level FROM user_stats WHERE user_id = ?');
    $stats->execute([$userId]);
    $s = $stats->fetch();
    if (!$s) {
        $pdo->prepare('INSERT IGNORE INTO user_stats (user_id) VALUES (?)')->execute([$userId]);
        $stats->execute([$userId]);
        $s = $stats->fetch() ?: ['games_played' => 0, 'wins' => 0, 'total_points' => 0, 'level' => 1];
    }

    $stmtF = $pdo->prepare('SELECT COUNT(*) FROM friendships
                             WHERE status = "accepted" AND (user_id_a = ? OR user_id_b = ?)');
    $stmtF->execute([$userId, $userId]);
    $friendsCount = (int)$stmtF->fetchColumn();

    $unlocked = [];
    $remaining = $rows;

    // Mehrere Durchläufe: Erfolge wie boss_all hängen von anderen Erfolgen ab.
    // Ohne den zweiten Durchlauf würde boss_all übersprungen, wenn seine
    // Sortierung vor einem erst in diesem Aufruf freigeschalteten Ziel liegt.
    do {
        $progress = false;
        foreach ($remaining as $i => $a) {
            $aid = (int)$a['id'];
            if (isset($owned[$aid])) {
                unset($remaining[$i]);
                continue;
            }

            if (eval_achievement_condition($pdo, $userId, $a['condition_type'], (int)$a['condition_value'], $s, $friendsCount)) {
                unlock_achievement($pdo, $userId, (string)$a['ach_key'], 'Achievement: ' . $a['name']);
                $owned[$aid] = true;
                unset($remaining[$i]);
                $unlocked[] = [
                    'key'         => $a['ach_key'],
                    'name'        => $a['name'],
                    'description' => $a['description'],
                    'icon'        => achievement_icon_name((string)$a['icon']),
                    'xp'          => (int)$a['xp_reward'],
                ];
                $progress = true;
            }
        }
    } while ($progress && $remaining);

    return $unlocked;
}

/** Einzelne Bedingung auswerten */
function eval_achievement_condition(PDO $pdo, int $userId, string $type, int $value, array $s, int $friendsCount): bool
{
    switch ($type) {
        case 'stat:games_played': return (int)$s['games_played'] >= $value;
        case 'stat:wins':         return (int)$s['wins'] >= $value;
        case 'stat:total_points': return (int)$s['total_points'] >= $value;
        case 'stat:level':        return (int)$s['level'] >= $value;
        case 'stat:friends':      return $friendsCount >= $value;
        case 'trophy_showcase':   return trophy_showcase_count($userId) >= $value;
        case 'gamecount':         // value = benötigte Siege im Spiel mit game_key wie im Wert ... hier extra Spalte nötig
            return false; // wird durch game:<key> Typen abgedeckt
    }
    // Tägliche Challenge: "daily:completed" / "daily:streak" / "daily:all"
    if (str_starts_with($type, 'daily:')) {
        $kind = substr($type, strlen('daily:'));
        if ($kind === 'completed') {
            return (int)db_val(
                'SELECT COUNT(*) FROM daily_attempts WHERE user_id = ? AND finished_at IS NOT NULL',
                [$userId]
            ) >= $value;
        }
        if ($kind === 'streak') {
            return (int)db_val(
                'SELECT COALESCE(longest_streak, 0) FROM user_daily_streaks WHERE user_id = ?',
                [$userId]
            ) >= $value;
        }
        if ($kind === 'all') {
            $required = array_keys(daily_games());
            if (!$required) return false;
            $done = dbq(
                'SELECT DISTINCT game_key FROM daily_attempts WHERE user_id = ? AND finished_at IS NOT NULL',
                [$userId]
            )->fetchAll(PDO::FETCH_COLUMN);
            return !array_diff($required, $done);
        }
        return false;
    }

    // Alle vier Boss-Ziele: Sudoku-Boss, 100 Röhren Flattervogel,
    // 100 Blöcke Stack Tower und 100 Futter Snake. Der Erfolg schaltet den
    // Boss-Titel frei. Bestehende Besitzer behalten ihn dauerhaft.
    if ($type === 'bossall') {
        $n = (int)db_val(
            "SELECT COUNT(DISTINCT a.ach_key)
               FROM user_achievements ua
               JOIN achievements a ON a.id = ua.achievement_id
              WHERE ua.user_id = ?
                AND a.ach_key IN ('boss_sudoku', 'boss100_flappy', 'boss100_stack', 'boss100_snake')",
            [$userId]
        );
        return $n >= 4;
    }

    // Spezialtypen: "gamecount:<key>" / "gamecount_hard:<key>" / "auxmax:<key>"
    //               "gameplays:<key>" / "flagcount:<key>:<bit>"
    //               "boss:<key>" (Sieg) / "bossmax:<key>" (höchste Boss-Wertung)
    if (str_starts_with($type, 'bossmax:')) {
        $key = substr($type, strlen('bossmax:'));
        if ($key === '') return false;
        $n = (int)db_val(
            'SELECT COALESCE(MAX(gs.score_value), 0) FROM game_scores gs JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = ? AND gs.difficulty = "boss"',
            [$userId, $key]
        );
        return $n >= $value;
    }
    if (str_starts_with($type, 'boss:')) {
        $key = substr($type, strlen('boss:'));
        if ($key === '') return false;
        $n = (int)db_val(
            'SELECT COUNT(*) FROM game_scores gs JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = ? AND gs.difficulty = "boss" AND gs.won = 1',
            [$userId, $key]
        );
        return $n >= max(1, $value);
    }
    if (str_starts_with($type, 'gameplays:')) {
        $key = substr($type, strlen('gameplays:'));
        $n = (int)db_val('SELECT COUNT(*) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                          WHERE gs.user_id = ? AND g.game_key = ?',
                          [$userId, $key]);
        return $n >= $value;
    }
    if (str_starts_with($type, 'flagcount:')) {
        $rest = substr($type, strlen('flagcount:'));
        $pos = strrpos($rest, ':');
        if ($pos === false) return false;
        $key = substr($rest, 0, $pos);
        $bit = (int)substr($rest, $pos + 1);
        if ($key === '' || $bit <= 0) return false;
        $n = (int)db_val('SELECT COUNT(*) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                          WHERE gs.user_id = ? AND g.game_key = ? AND (gs.aux_value & ?) <> 0',
                          [$userId, $key, $bit]);
        return $n >= $value;
    }
    // Siege auf allen drei normalen Stufen; Boss zählt bewusst nicht mit.
    if (str_starts_with($type, 'difficultyall:')) {
        $key = substr($type, strlen('difficultyall:'));
        if ($key === '') return false;
        $n = (int)db_val(
            'SELECT COUNT(DISTINCT gs.difficulty) FROM game_scores gs JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = ? AND gs.won = 1
                AND gs.difficulty IN ("easy", "medium", "hard")',
            [$userId, $key]
        );
        return $n >= $value;
    }
    if (str_starts_with($type, 'gamecount_hard:')) {
        $key = substr($type, strlen('gamecount_hard:'));
        $n = (int)db_val('SELECT COUNT(*) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                          WHERE gs.user_id = ? AND g.game_key = ? AND gs.won = 1 AND gs.difficulty = "hard"',
                          [$userId, $key]);
        return $n >= $value;
    }
    if (str_starts_with($type, 'gamecount:')) {
        $key = substr($type, strlen('gamecount:'));
        $n = (int)db_val('SELECT COUNT(*) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                          WHERE gs.user_id = ? AND g.game_key = ? AND gs.won = 1',
                          [$userId, $key]);
        return $n >= $value;
    }
    if (str_starts_with($type, 'auxmax:')) {
        $key = substr($type, strlen('auxmax:'));
        $n = (int)db_val('SELECT COALESCE(MAX(gs.aux_value), 0) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                          WHERE gs.user_id = ? AND g.game_key = ?',
                          [$userId, $key]);
        return $n >= $value;
    }
    if (str_starts_with($type, 'gamemaxscore:')) {
        $key = substr($type, strlen('gamemaxscore:'));
        $n = (int)db_val('SELECT COALESCE(MAX(gs.score_value), 0) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                          WHERE gs.user_id = ? AND g.game_key = ?',
                          [$userId, $key]);
        return $n >= $value;
    }
    // Höchster Wert einer Spielversion, z. B. "variantmax:snake:original".
    if (str_starts_with($type, 'variantmax:')) {
        $rest = substr($type, strlen('variantmax:'));
        $parts = explode(':', $rest, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') return false;
        $n = (int)db_val(
            'SELECT COALESCE(MAX(gs.score_value), 0)
               FROM game_scores gs JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = ? AND gs.variant = ?',
            [$userId, $parts[0], $parts[1]]
        );
        return $n >= $value;
    }
    // Summe aller Werte eines Spiels, z. B. "sumscore:snake" für 500 Futter.
    if (str_starts_with($type, 'sumscore:')) {
        $key = substr($type, strlen('sumscore:'));
        $n = (int)db_val('SELECT COALESCE(SUM(gs.score_value), 0) FROM game_scores gs JOIN games g ON g.id = gs.game_id
                          WHERE gs.user_id = ? AND g.game_key = ?',
                          [$userId, $key]);
        return $n >= $value;
    }
    return false;
}

/**
 * Roher Zählerstand einer Erfolgsbedingung, ohne Zielwert.
 *
 * Zählt dieselben Werte wie eval_achievement_condition(), aber liefert den
 * aktuellen Stand statt nur Ja/Nein. Condition-Typen ohne sinnvollen Zähler
 * (z. B. record_break) liefern null. Ergebnis wird je Benutzer und Bedingung
 * einmal pro Request berechnet.
 *
 * @return array{current:int,format:string,unit:array{0:string,1:string},target?:int}|null
 */
function achievement_progress_raw(int $userId, string $type): ?array
{
    static $cache = [];
    $key = $userId . '|' . $type;
    if (array_key_exists($key, $cache)) return $cache[$key];

    $result = null;
    $count = static fn(int $current, string $singular, string $plural): array => [
        'current' => $current, 'format' => 'count', 'unit' => [$singular, $plural],
    ];
    $best = static fn(int $current): array => ['current' => $current, 'format' => 'best', 'unit' => ['', '']];

    if (in_array($type, ['stat:games_played', 'stat:wins', 'stat:total_points', 'stat:level', 'stat:friends'], true)) {
        if ($type === 'stat:friends') {
            $current = (int)db_val(
                'SELECT COUNT(*) FROM friendships WHERE status = "accepted" AND (user_id_a = ? OR user_id_b = ?)',
                [$userId, $userId]
            );
            $result = $count($current, 'Freund', 'Freunden');
        } else {
            $s = db_row('SELECT games_played, wins, total_points, level FROM user_stats WHERE user_id = ?', [$userId]);
            if (!$s) $s = ['games_played' => 0, 'wins' => 0, 'total_points' => 0, 'level' => 1];
            if ($type === 'stat:games_played') $result = $count((int)$s['games_played'], 'Partie', 'Partien');
            elseif ($type === 'stat:wins') $result = $count((int)$s['wins'], 'Sieg', 'Siegen');
            elseif ($type === 'stat:total_points') $result = $count((int)$s['total_points'], 'Punkt', 'Punkten');
            else $result = ['current' => (int)$s['level'], 'format' => 'level', 'unit' => ['', '']];
        }
    } elseif ($type === 'trophy_showcase') {
        $result = $count(trophy_showcase_count($userId), 'Platz', 'Plätzen');
    } elseif (str_starts_with($type, 'daily:')) {
        $kind = substr($type, strlen('daily:'));
        if ($kind === 'completed') {
            $result = $count((int)db_val(
                'SELECT COUNT(*) FROM daily_attempts WHERE user_id = ? AND finished_at IS NOT NULL',
                [$userId]
            ), 'Challenge', 'Challenges');
        } elseif ($kind === 'streak') {
            $result = $count((int)db_val(
                'SELECT COALESCE(longest_streak, 0) FROM user_daily_streaks WHERE user_id = ?',
                [$userId]
            ), 'Tag', 'Tagen');
        } elseif ($kind === 'all') {
            $required = array_keys(daily_games());
            if ($required) {
                $done = dbq(
                    'SELECT DISTINCT game_key FROM daily_attempts WHERE user_id = ? AND finished_at IS NOT NULL',
                    [$userId]
                )->fetchAll(PDO::FETCH_COLUMN);
                $done = array_values(array_intersect($required, array_map('strval', $done)));
                $result = $count(count($done), 'Daily-Spiel', 'Daily-Spielen');
                $result['target'] = count($required);
            }
        }
    } elseif ($type === 'bossall') {
        $n = (int)db_val(
            "SELECT COUNT(DISTINCT a.ach_key)
               FROM user_achievements ua
               JOIN achievements a ON a.id = ua.achievement_id
              WHERE ua.user_id = ?
                AND a.ach_key IN ('boss_sudoku', 'boss100_flappy', 'boss100_stack', 'boss100_snake')",
            [$userId]
        );
        $result = $count($n, 'Boss-Ziel', 'Boss-Zielen');
        $result['target'] = 4;
    } elseif (str_starts_with($type, 'bossmax:')) {
        $gameKey = substr($type, strlen('bossmax:'));
        if ($gameKey !== '') {
            $result = $best(achievement_progress_game_value($userId, $gameKey, 'boss_max'));
        }
    } elseif (str_starts_with($type, 'boss:')) {
        $gameKey = substr($type, strlen('boss:'));
        if ($gameKey !== '') {
            $result = $count(achievement_progress_game_value($userId, $gameKey, 'boss_wins'), 'Sieg', 'Siegen');
        }
    } elseif (str_starts_with($type, 'gameplays:')) {
        $gameKey = substr($type, strlen('gameplays:'));
        if ($gameKey !== '') {
            $result = $count(achievement_progress_game_value($userId, $gameKey, 'plays'), 'Runde', 'Runden');
        }
    } elseif (str_starts_with($type, 'flagcount:')) {
        $rest = substr($type, strlen('flagcount:'));
        $pos = strrpos($rest, ':');
        if ($pos !== false) {
            $gameKey = substr($rest, 0, $pos);
            $bit = (int)substr($rest, $pos + 1);
            if ($gameKey !== '' && $bit > 0) {
                $result = $count(achievement_progress_game_flag($userId, $gameKey, $bit), 'Mal', 'Malen');
            }
        }
    } elseif (str_starts_with($type, 'difficultyall:')) {
        $gameKey = substr($type, strlen('difficultyall:'));
        if ($gameKey !== '') {
            $result = $count(achievement_progress_game_value($userId, $gameKey, 'levels'), 'Stufe', 'Stufen');
        }
    } elseif (str_starts_with($type, 'gamecount_hard:')) {
        $gameKey = substr($type, strlen('gamecount_hard:'));
        if ($gameKey !== '') {
            $result = $count(achievement_progress_game_value($userId, $gameKey, 'hard_wins'), 'Sieg', 'Siegen');
        }
    } elseif (str_starts_with($type, 'gamecount:')) {
        $gameKey = substr($type, strlen('gamecount:'));
        if ($gameKey !== '') {
            $result = $count(achievement_progress_game_value($userId, $gameKey, 'wins'), 'Sieg', 'Siegen');
        }
    } elseif (str_starts_with($type, 'auxmax:')) {
        $gameKey = substr($type, strlen('auxmax:'));
        if ($gameKey !== '') {
            $result = $best(achievement_progress_game_value($userId, $gameKey, 'max_aux'));
        }
    } elseif (str_starts_with($type, 'gamemaxscore:')) {
        $gameKey = substr($type, strlen('gamemaxscore:'));
        if ($gameKey !== '') {
            $result = $best(achievement_progress_game_value($userId, $gameKey, 'max_score'));
        }
    } elseif (str_starts_with($type, 'variantmax:')) {
        $parts = explode(':', substr($type, strlen('variantmax:')), 2);
        if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
            $gameStats = achievement_progress_game_stats($userId);
            $result = $best((int)($gameStats[$parts[0]]['variants'][$parts[1]] ?? 0));
        }
    } elseif (str_starts_with($type, 'sumscore:')) {
        $gameKey = substr($type, strlen('sumscore:'));
        if ($gameKey !== '') {
            $result = ['current' => achievement_progress_game_value($userId, $gameKey, 'sum_score'),
                'format' => 'sum', 'unit' => ['', '']];
        }
    }

    $cache[$key] = $result;
    return $result;
}

/**
 * Gesammelte Spielwerte eines Benutzers für den Erfolgsfortschritt.
 *
 * Drei Abfragen je Benutzer und Request (Werte, Varianten, Flaggen) statt
 * einer Abfrage pro gesperrtem Erfolg. Die Flaggenzählung summiert alle
 * Ergebnisse, deren `aux_value` das gesuchte Bit enthält – genau wie die
 * Bitprüfung `(aux_value & bit) <> 0` in eval_achievement_condition().
 *
 * @return array<string,array{plays:int,wins:int,hard_wins:int,boss_wins:int,levels:int,max_score:int,boss_max:int,max_aux:int,sum_score:int,variants:array<string,int>,flags:array<int,int>}>
 */
function achievement_progress_game_stats(int $userId): array
{
    static $cache = [];
    if (isset($cache[$userId])) return $cache[$userId];

    $blank = static fn(): array => [
        'plays' => 0, 'wins' => 0, 'hard_wins' => 0, 'boss_wins' => 0, 'levels' => 0,
        'max_score' => 0, 'boss_max' => 0, 'max_aux' => 0, 'sum_score' => 0,
        'variants' => [], 'flags' => [],
    ];
    $stats = [];
    $rows = dbq(
        'SELECT g.game_key,
                COUNT(*) AS plays,
                COALESCE(SUM(gs.won = 1), 0) AS wins,
                COALESCE(SUM(gs.won = 1 AND gs.difficulty = "hard"), 0) AS hard_wins,
                COALESCE(SUM(gs.won = 1 AND gs.difficulty = "boss"), 0) AS boss_wins,
                COUNT(DISTINCT CASE WHEN gs.won = 1 AND gs.difficulty IN ("easy", "medium", "hard") THEN gs.difficulty END) AS levels,
                COALESCE(MAX(gs.score_value), 0) AS max_score,
                COALESCE(MAX(CASE WHEN gs.difficulty = "boss" THEN gs.score_value END), 0) AS boss_max,
                COALESCE(MAX(gs.aux_value), 0) AS max_aux,
                COALESCE(SUM(gs.score_value), 0) AS sum_score
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ?
          GROUP BY g.game_key',
        [$userId]
    )->fetchAll();
    foreach ($rows as $row) {
        $stats[(string)$row['game_key']] = [
            'plays' => (int)$row['plays'], 'wins' => (int)$row['wins'], 'hard_wins' => (int)$row['hard_wins'],
            'boss_wins' => (int)$row['boss_wins'], 'levels' => (int)$row['levels'],
            'max_score' => (int)$row['max_score'], 'boss_max' => (int)$row['boss_max'],
            'max_aux' => (int)$row['max_aux'], 'sum_score' => (int)$row['sum_score'],
            'variants' => [], 'flags' => [],
        ];
    }
    foreach (dbq(
        'SELECT g.game_key, gs.variant, MAX(gs.score_value) AS max_score
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ?
          GROUP BY g.game_key, gs.variant',
        [$userId]
    )->fetchAll() as $row) {
        $key = (string)$row['game_key'];
        if (!isset($stats[$key])) $stats[$key] = $blank();
        $stats[$key]['variants'][(string)$row['variant']] = (int)$row['max_score'];
    }
    foreach (dbq(
        'SELECT g.game_key, gs.aux_value, COUNT(*) AS runs
           FROM game_scores gs
           JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND gs.aux_value IS NOT NULL AND gs.aux_value <> 0
          GROUP BY g.game_key, gs.aux_value',
        [$userId]
    )->fetchAll() as $row) {
        $key = (string)$row['game_key'];
        if (!isset($stats[$key])) $stats[$key] = $blank();
        $aux = (int)$row['aux_value'];
        $runs = (int)$row['runs'];
        for ($bit = 1; $bit > 0 && $bit <= $aux; $bit <<= 1) {
            if (($aux & $bit) !== 0) {
                $stats[$key]['flags'][$bit] = ($stats[$key]['flags'][$bit] ?? 0) + $runs;
            }
        }
    }

    return $cache[$userId] = $stats;
}

/** Einzelner gesammelter Spielwert eines Benutzers (0 ohne Ergebnisse). */
function achievement_progress_game_value(int $userId, string $gameKey, string $field): int
{
    $stats = achievement_progress_game_stats($userId);
    return (int)($stats[$gameKey][$field] ?? 0);
}

/** Anzahl der Ergebnisse eines Spiels, in denen das Flag-Bit gesetzt ist. */
function achievement_progress_game_flag(int $userId, string $gameKey, int $bit): int
{
    $stats = achievement_progress_game_stats($userId);
    return (int)($stats[$gameKey]['flags'][$bit] ?? 0);
}

/**
 * Fortschritt eines Erfolgs bis zum Ziel (nur für gesperrte Erfolge gedacht).
 *
 * „near“ markiert fast geschaffte Ziele ab 75 % des Zielwerts (3 von 4).
 *
 * @return array{current:int,target:int,percent:int,near:bool,text:string}|null
 */
function achievement_progress(int $userId, string $type, int $value): ?array
{
    if ($userId <= 0 || $value <= 0) return null;
    $raw = achievement_progress_raw($userId, $type);
    if ($raw === null) return null;

    $target = max(1, (int)($raw['target'] ?? $value));
    $current = max(0, min($target, (int)$raw['current']));
    $percent = (int)round($current * 100 / $target);
    $near = $current < $target && $current * 4 >= $target * 3;

    $format = (string)($raw['format'] ?? 'count');
    if ($format === 'level') {
        $text = 'Level ' . nf($current) . ' von ' . nf($target);
    } elseif ($format === 'best') {
        $text = 'Bestwert ' . nf($current) . ' von ' . nf($target);
    } elseif ($format === 'sum') {
        $text = 'Insgesamt ' . nf($current) . ' von ' . nf($target);
    } else {
        $unit = $raw['unit'] ?? ['', ''];
        $text = nf($current) . ' von ' . nf($target) . ' ' . ($target === 1 ? (string)$unit[0] : (string)$unit[1]);
    }

    return [
        'current' => $current,
        'target' => $target,
        'percent' => $percent,
        'near' => $near,
        'text' => $text,
    ];
}

/**
 * Fortschrittsanzeige für gesperrte Erfolge (Profil und Spielleiste).
 * Ohne Fortschritt (0 oder kein Zähler) bleibt die Anzeige leer.
 *
 * @param array{current:int,target:int,percent:int,near:bool,text:string}|null $progress
 */
function achievement_progress_html(?array $progress): string
{
    if ($progress === null || (int)($progress['current'] ?? 0) <= 0) return '';
    $near = !empty($progress['near']);
    $percent = max(0, min(100, (int)($progress['percent'] ?? 0)));
    ob_start(); ?>
    <div class="ach-progress<?= $near ? ' is-near' : '' ?>">
        <div class="ach-progress-head">
            <span class="ach-progress-text"><?= e((string)($progress['text'] ?? '')) ?></span>
            <?php if ($near): ?><span class="ach-progress-near">Fast geschafft</span><?php endif; ?>
        </div>
        <span class="ach-progress-bar" aria-hidden="true"><span style="width:<?= $percent ?>%"></span></span>
    </div>
    <?php
    return (string)ob_get_clean();
}

/**
 * Dauerhafte Kosmetik-Items, die ein Erfolg zusätzlich freischaltet.
 * @return array<string,string>
 */
function achievement_reward_items(): array
{
    return [
        'boss_sudoku' => 'title_sudoku_boss',
        'boss_flappy' => 'frame_flappy_boss',
        'boss_stack'  => 'frame_stack_boss',
        'boss_snake'  => 'effect_snake_boss',
        'boss_minesweeper_elite' => 'title_minesweeper_boss',
        'boss_pong_elite' => 'title_pong_boss',
        'boss_all'    => 'title_boss',
    ];
}

/**
 * Alle Kosmetik-Items eines Erfolgs: alte globale Belohnungen plus
 * Spiel-Looks, die ihren unlock_achievement nennen.
 *
 * @return list<string>
 */
function achievement_reward_item_keys(string $achKey): array
{
    $keys = [];
    $legacy = achievement_reward_items()[$achKey] ?? null;
    if ($legacy !== null) $keys[] = $legacy;
    foreach (game_cosmetic_reward_keys($achKey) as $key) {
        if (!in_array($key, $keys, true)) $keys[] = $key;
    }
    // Verdiente Profil-Extras mit eigenem unlock_achievement, z. B. die
    // Boss-Banner. Sie ergänzen die feste Altzuordnung oben, statt sie zu
    // ersetzen, damit bestehende Belohnungen erhalten bleiben.
    foreach (store_global_catalog() as $key => $item) {
        if (($item['kind'] ?? '') !== 'cosmetic' || empty($item['earned_only'])) continue;
        if ((string)($item['unlock_achievement'] ?? '') !== $achKey) continue;
        if (!in_array((string)$key, $keys, true)) $keys[] = (string)$key;
    }
    return $keys;
}

/**
 * Kosmetik-Belohnungen je Erfolg als vollständige Katalogartikel. Der Map
 * wird einmal pro Request gebaut; Profil und Shop lesen nur daraus.
 *
 * @return list<array<string,mixed>>
 */
function achievement_reward_catalog_items(string $achKey): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (store_static_catalog() as $key => $item) {
            if (($item['kind'] ?? '') !== 'cosmetic') continue;
            $ach = (string)($item['unlock_achievement'] ?? '');
            if ($ach === '') continue;
            $map[$ach][(string)$key] = $item;
        }
        foreach (achievement_reward_items() as $ach => $itemKey) {
            $item = store_static_item((string)$itemKey);
            if ($item === null || ($item['kind'] ?? '') !== 'cosmetic') continue;
            $map[$ach][(string)$itemKey] = $item;
        }
        foreach ($map as $ach => $items) $map[$ach] = array_values($items);
    }
    return $map[$achKey] ?? [];
}

/**
 * Hinweis auf neu freigeschaltete Erfolge für Meldungen nach einer Aktion.
 * Nennt bei Erfolgen mit Kosmetik-Belohnung auch die freigeschalteten Artikel.
 *
 * @param list<array<string,mixed>> $unlocked Rückgabe von check_achievements()
 */
function achievement_unlocked_notice(array $unlocked): string
{
    $entries = [];
    foreach ($unlocked as $item) {
        $name = trim((string)($item['name'] ?? ''));
        if ($name === '') continue;
        $entry = $name;
        $rewardNames = [];
        foreach (achievement_reward_catalog_items((string)($item['key'] ?? '')) as $reward) {
            $rewardName = trim((string)($reward['name'] ?? ''));
            if ($rewardName !== '') $rewardNames[] = $rewardName;
        }
        if ($rewardNames) $entry .= ' (' . implode(', ', $rewardNames) . ' freigeschaltet)';
        $entries[] = $entry;
    }
    if (!$entries) return '';
    return (count($entries) === 1 ? ' Neuer Erfolg: ' : ' Neue Erfolge: ') . implode(', ', $entries) . '.';
}

/**
 * Achievement freischalten (idempotent) inkl. Bonus-Punkte/XP.
 * Muss innerhalb einer laufenden Transaktion ODER autocommit aufgerufen werden.
 */
function unlock_achievement(PDO $pdo, int $userId, string $achKey, string $reason): void
{
    $ach = db_row('SELECT * FROM achievements WHERE ach_key = ?', [$achKey]);
    if (!$ach) return;

    $ins = $pdo->prepare('INSERT IGNORE INTO user_achievements (user_id, achievement_id, unlocked_at)
                          VALUES (?, ?, NOW())');
    $ins->execute([$userId, $ach['id']]);
    if ($ins->rowCount() === 0) return; // bereits freigeschaltet

    if (db_table_exists('user_entitlements')) {
        $insertReward = $pdo->prepare(
            'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
             VALUES (?, ?, "cosmetic", 0, NOW())'
        );
        foreach (achievement_reward_item_keys($achKey) as $rewardItem) {
            $item = store_static_item($rewardItem);
            if ($item !== null && ($item['kind'] ?? '') === 'cosmetic') {
                $insertReward->execute([$userId, $rewardItem]);
            }
        }
    }

    $pts = (int)$ach['points_reward'];
    $xp  = (int)$ach['xp_reward'];
    if ($pts > 0 || $xp > 0) {
        // Punkte, XP und Level über denselben Ledger-Helper wie Runden,
        // 1v1 und Quests. Ein Erfolg hängt an keinem einzelnen Spiel,
        // deshalb geht game_id als NULL in die Historie.
        credit_reward($pdo, $userId, null, $pts, $xp, $reason . ' – Bonus');
    }
}

// ------------------------------------------------------- Übersicht nach Spiel

/**
 * Ordnet ein Achievement über seine Bedingung einem Spiel zu.
 * @return string|null game_key oder null für spielübergreifende Erfolge
 */
function achievement_game_key(string $conditionType): ?string
{
    // variantmax:<key>:<version> – das Spiel steht vor dem zweiten Doppelpunkt.
    if (str_starts_with($conditionType, 'variantmax:')) {
        $parts = explode(':', substr($conditionType, strlen('variantmax:')), 2);
        return $parts[0] !== '' ? $parts[0] : null;
    }
    foreach (['gameplays:', 'gamecount_hard:', 'gamecount:', 'difficultyall:', 'gamemaxscore:', 'sumscore:', 'auxmax:', 'boss:', 'bossmax:'] as $prefix) {
        if (str_starts_with($conditionType, $prefix)) {
            $key = substr($conditionType, strlen($prefix));
            return $key !== '' ? $key : null;
        }
    }
    if (str_starts_with($conditionType, 'flagcount:')) {
        $rest = substr($conditionType, strlen('flagcount:'));
        $pos  = strrpos($rest, ':');
        if ($pos === false) return null;
        $key = substr($rest, 0, $pos);
        return $key !== '' ? $key : null;
    }
    return null;
}

/**
 * Alle Achievements mit Freischalt-Status, nach Spiel gruppiert.
 * Wird pro Benutzer einmal pro Request berechnet.
 *
 * @return array{unlocked:int,total:int,groups:array<string,array>}
 */
function achievement_overview(?int $userId = null): array
{
    static $cache = [];
    $cacheKey = (string)($userId ?? 0);
    if (isset($cache[$cacheKey])) return $cache[$cacheKey];

    $rows = dbq('SELECT * FROM achievements ORDER BY sort_order, id')->fetchAll();

    $unlocked = [];
    if ($userId) {
        $ids = dbq('SELECT achievement_id FROM user_achievements WHERE user_id = ?', [$userId])
            ->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) $unlocked[(int)$id] = true;
    }

    $games = [];
    foreach (dbq('SELECT game_key, name, cover_key, sort_order FROM games')->fetchAll() as $g) {
        $games[(string)$g['game_key']] = $g;
    }

    $groups = [];
    $count  = 0;
    foreach ($rows as $a) {
        $gameKey = achievement_game_key((string)$a['condition_type']);
        // Verwaiste Zuordnungen (Spiel entfernt) landen bei "Allgemein".
        if ($gameKey !== null && !isset($games[$gameKey])) $gameKey = null;

        $slot = $gameKey ?? '__all__';
        if (!isset($groups[$slot])) {
            $groups[$slot] = [
                'game_key' => $gameKey,
                'name'     => $gameKey !== null ? (string)$games[$gameKey]['name'] : 'Allgemein',
                'sort'     => $gameKey !== null ? (int)$games[$gameKey]['sort_order'] : 999,
                'unlocked' => 0,
                'total'    => 0,
                'items'    => [],
            ];
        }

        $isUnlocked = isset($unlocked[(int)$a['id']]);
        $a['unlocked'] = $isUnlocked;
        $groups[$slot]['items'][] = $a;
        $groups[$slot]['total']++;
        if ($isUnlocked) {
            $groups[$slot]['unlocked']++;
            $count++;
        }
    }

    uasort($groups, static function (array $x, array $y): int {
        return ($x['sort'] <=> $y['sort']) ?: strcmp($x['name'], $y['name']);
    });

    $overview = ['unlocked' => $count, 'total' => count($rows), 'groups' => $groups];
    $cache[$cacheKey] = $overview;
    return $overview;
}

/** Fortschritt eines einzelnen Spiels (null, wenn es keine Erfolge hat). */
function game_achievement_progress(string $gameKey, ?int $userId = null): ?array
{
    foreach (achievement_overview($userId)['groups'] as $group) {
        if ($group['game_key'] === $gameKey) return $group;
    }
    return null;
}

/** game_key der gerade geöffneten Spielseite (sonst null). */
function current_game_key(): ?string
{
    $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (!preg_match('#/games/([a-z0-9-]+)(?:/|$)#', $path, $m)) return null;
    $folderMap = ['2048' => 'g2048', 'labyrinth' => 'maze', 'block-blast' => 'blockblast'];
    $folder = strtolower($m[1]);
    return $folderMap[$folder] ?? $folder;
}

// ------------------------------------------------------- Trophäen-Vitrine

/** Höchstzahl der Erfolge in der Trophäen-Vitrine und höchster Platz. */
const TROPHY_SHOWCASE_LIMIT = 3;

/** Shop-Artikel, der die Trophäen-Vitrine mit Platz 1 freischaltet. */
const TROPHY_SHOWCASE_ITEM_KEY = 'trophy_showcase';

/** Shop-Artikel für Platz 2 und 3 (Platz => Artikel-Schlüssel). */
const TROPHY_SHOWCASE_SLOT_ITEMS = [2 => 'trophy_slot_2', 3 => 'trophy_slot_3'];

/** Mindestzahl aktiver Spielkonten, ab der ein Erfolg als „Selten“ gilt. */
const ACHIEVEMENT_RARITY_MIN_PLAYERS = 20;

/** Höchster Anteil in Prozent, bis zu dem ein Erfolg als selten gilt. */
const ACHIEVEMENT_RARE_MAX_PERCENT = 10;

/** Ist die Tabelle für die Trophäen-Vitrine vorhanden? */
function trophy_showcase_ready(): bool
{
    return db_table_exists('user_trophy_showcase');
}

/** Ist die Spalte für die Vitrine-Sichtbarkeit migriert? */
function showcase_visibility_ready(): bool
{
    return db_table_exists('users') && db_table_has_column('users', 'showcase_visibility');
}

/** Sichtbarkeit der Vitrine: all (Standard) oder friends. */
function showcase_visibility(array $user): string
{
    $value = (string)($user['showcase_visibility'] ?? 'all');
    return in_array($value, ['all', 'friends'], true) ? $value : 'all';
}

/** Darf der Betrachter die Vitrine sehen? all = alle, friends = Freunde, Eigentümer und Admins. */
function showcase_visibility_allows(string $visibility, bool $isOwner, bool $isFriend, bool $isAdmin): bool
{
    return $isOwner || $isAdmin || $visibility === 'all' || $isFriend;
}

/** Meldung, wenn die Trophäen-Vitrine nicht gekauft ist. */
function trophy_showcase_missing_message(): string
{
    return 'Dafür brauchst du die Trophäen-Vitrine aus dem Shop.';
}

/** Meldung für einen nicht gekauften Platz. */
function trophy_showcase_slot_locked_message(int $slot): string
{
    return 'Platz ' . $slot . ' ist nicht freigeschaltet. Kaufe ihn im Profil-Editor.';
}

/** Meldung, wenn alle verfügbaren Plätze belegt sind. */
function trophy_showcase_full_message(int $availableSlots): string
{
    if ($availableSlots < TROPHY_SHOWCASE_LIMIT) {
        return 'Alle deine Vitrinen-Plätze sind belegt. Weitere Plätze gibt es im Shop.';
    }
    return 'Die Vitrine ist voll. Entferne zuerst einen Erfolg.';
}

/**
 * Wie viele Vitrinen-Plätze hat der Spieler? 0 = Vitrine nicht gekauft.
 * Die Vitrine bringt Platz 1 mit; Platz 2 und 3 kommen als eigene Käufe dazu.
 */
function trophy_showcase_owned_slots(int $userId): int
{
    if ($userId <= 0 || !user_owns($userId, TROPHY_SHOWCASE_ITEM_KEY)) return 0;
    $ownedKeys = [TROPHY_SHOWCASE_ITEM_KEY];
    foreach (TROPHY_SHOWCASE_SLOT_ITEMS as $itemKey) {
        if (user_owns($userId, $itemKey)) $ownedKeys[] = $itemKey;
    }
    return trophy_showcase_limit_from_owned($ownedKeys);
}

/**
 * Höchster nutzbarer Platz aus den besessenen Artikelschlüsseln (0 ohne Vitrine).
 * Dieselbe Regel für Einzelabfrage und gebündeltes Laden der Mini-Vitrine.
 *
 * @param list<string> $ownedKeys
 */
function trophy_showcase_limit_from_owned(array $ownedKeys): int
{
    if (!in_array(TROPHY_SHOWCASE_ITEM_KEY, $ownedKeys, true)) return 0;
    $slots = 1;
    foreach (TROPHY_SHOWCASE_SLOT_ITEMS as $slot => $itemKey) {
        if (in_array($itemKey, $ownedKeys, true)) $slots = max($slots, $slot);
    }
    return min(TROPHY_SHOWCASE_LIMIT, $slots);
}

/**
 * Belegte Erfolge je Platz (1 bis 3), 0 = frei. Plätze über dem gekauften
 * Stand bleiben leer. Ein gelöschter Platz rückt die anderen nicht nach.
 *
 * @return array<int,int>
 */
function trophy_showcase_slots(int $userId): array
{
    $slots = [];
    for ($slot = 1; $slot <= TROPHY_SHOWCASE_LIMIT; $slot++) $slots[$slot] = 0;
    $limit = trophy_showcase_owned_slots($userId);
    if ($limit <= 0 || !trophy_showcase_ready()) return $slots;
    $rows = dbq(
        'SELECT t.position, t.achievement_id
           FROM user_trophy_showcase t
           JOIN user_achievements ua ON ua.user_id = t.user_id AND ua.achievement_id = t.achievement_id
          WHERE t.user_id = ? AND t.position <= ?
          ORDER BY t.position, t.achievement_id',
        [$userId, $limit]
    )->fetchAll();
    foreach ($rows as $row) {
        $position = (int)$row['position'];
        $id = (int)$row['achievement_id'];
        if ($position >= 1 && $position <= $limit && $id > 0 && !in_array($id, $slots, true)) {
            $slots[$position] = $id;
        }
    }
    return $slots;
}

/**
 * Gewählte Erfolgs-IDs in Platz-Reihenfolge (ohne leere Plätze).
 * Nicht mehr freigeschaltete Einträge fehlen.
 *
 * @return list<int>
 */
function trophy_showcase_ids(int $userId): array
{
    return array_values(array_filter(trophy_showcase_slots($userId)));
}

/** Zahl der belegten, gültigen Vitrinen-Plätze (0 bis 3). */
function trophy_showcase_count(int $userId): int
{
    return count(trophy_showcase_ids($userId));
}

/**
 * Trägt fehlende Vitrine-Erfolge für eine bestehende Vitrine nach, ohne dass
 * die Auswahl neu gespeichert werden muss (z. B. für Vitrinen, die vor den
 * Erfolgen angelegt wurden). Es zählen nur belegte Plätze auf gekauften
 * Plätzen; welche Erfolge dazu gehören, steht in der Erfolgstabelle
 * (`trophy_showcase`, Wert = nötige Plätze). unlock_achievement() vergibt
 * Punkte und XP dabei genau einmal.
 *
 * @return bool true, wenn mindestens ein Erfolg nachgetragen wurde
 */
function trophy_showcase_sync_achievements(int $userId): bool
{
    if ($userId <= 0 || !trophy_showcase_ready()) return false;
    $count = trophy_showcase_count($userId);
    if ($count <= 0) return false;
    $candidates = dbq(
        'SELECT ach_key, name FROM achievements
          WHERE condition_type = "trophy_showcase" AND condition_value <= ?
          ORDER BY condition_value, sort_order, id',
        [$count]
    )->fetchAll();
    if ($candidates === []) return false;
    $ownedRows = dbq(
        'SELECT a.ach_key FROM user_achievements ua
           JOIN achievements a ON a.id = ua.achievement_id
          WHERE ua.user_id = ? AND a.condition_type = "trophy_showcase"',
        [$userId]
    )->fetchAll(PDO::FETCH_COLUMN);
    $owned = array_fill_keys(array_map('strval', $ownedRows), true);
    $missing = [];
    foreach ($candidates as $ach) {
        if (!isset($owned[(string)$ach['ach_key']])) $missing[] = $ach;
    }
    if ($missing === []) return false;
    $pdo = db();
    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) $pdo->beginTransaction();
        foreach ($missing as $ach) {
            unlock_achievement($pdo, $userId, (string)$ach['ach_key'], 'Achievement: ' . $ach['name']);
        }
        if ($ownTx) $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] Vitrine-Erfolge nachtragen: ' . $e->getMessage());
        return false;
    }
}


/**
 * Vereinheitlicht eine Platz-Zuordnung (Platz 1 bis 3 => Erfolgs-ID).
 * Ungültige Werte und doppelte IDs werden verworfen.
 *
 * @param array<int|string,mixed> $slots
 * @return array<int,int>
 */
function trophy_showcase_normalize_slots(array $slots): array
{
    $out = [];
    for ($slot = 1; $slot <= TROPHY_SHOWCASE_LIMIT; $slot++) $out[$slot] = 0;
    $seen = [];
    foreach ($slots as $key => $raw) {
        $slot = (int)$key;
        if ($slot < 1 || $slot > TROPHY_SHOWCASE_LIMIT) continue;
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int)trim($raw);
        } else {
            $id = 0;
        }
        if ($id <= 0 || isset($seen[$id])) continue;
        $out[$slot] = $id;
        $seen[$id] = true;
    }
    return $out;
}

/**
 * Wendet eine Vitrinen-Aktion auf eine Platz-Zuordnung an.
 * Reine Rechenfunktion ohne Datenbank; Besitz und Freischaltung prüft trophy_showcase_save().
 *
 * Aktionen: pick:<platz>:<id> (setzen oder ersetzen), remove:<platz> (leeren).
 * Ein leerer Platz bleibt leer; die anderen Plätze rücken nicht nach.
 *
 * @param array<int|string,mixed> $slots Platz 1 bis 3 => Erfolgs-ID (0 = frei)
 * @return array{ok:bool,slots:array<int,int>,error:string}
 */
function trophy_showcase_apply_action(array $slots, string $action, int $maxSlots = TROPHY_SHOWCASE_LIMIT): array
{
    $current = trophy_showcase_normalize_slots($slots);
    $limit = max(0, min(TROPHY_SHOWCASE_LIMIT, $maxSlots));
    $invalid = 'Ungültige Aktion für die Trophäen-Vitrine.';
    $fail = static function (string $message) use ($current): array {
        return ['ok' => false, 'slots' => $current, 'error' => $message];
    };
    $parts = explode(':', trim($action));
    $kind = $parts[0] ?? '';

    if ($kind === 'pick') {
        if (count($parts) !== 3
            || preg_match('/^\d+$/', $parts[1]) !== 1
            || preg_match('/^\d+$/', $parts[2]) !== 1) {
            return $fail($invalid);
        }
        $slot = (int)$parts[1];
        $id = (int)$parts[2];
        if ($slot < 1 || $slot > TROPHY_SHOWCASE_LIMIT || $id <= 0) return $fail($invalid);
        if ($limit < 1) return $fail(trophy_showcase_missing_message());
        if ($slot > $limit) return $fail(trophy_showcase_slot_locked_message($slot));
        $existing = array_search($id, $current, true);
        if ($existing !== false) {
            if ((int)$existing === $slot) return $fail('Dieser Erfolg steht bereits auf Platz ' . $slot . '.');
            return $fail('Dieser Erfolg steht bereits in deiner Vitrine.');
        }
        $current[$slot] = $id;
        return ['ok' => true, 'slots' => $current, 'error' => ''];
    }

    if ($kind === 'remove') {
        if (count($parts) !== 2 || preg_match('/^\d+$/', $parts[1]) !== 1) return $fail($invalid);
        $slot = (int)$parts[1];
        if ($slot < 1 || $slot > TROPHY_SHOWCASE_LIMIT) return $fail($invalid);
        if ($limit < 1) return $fail(trophy_showcase_missing_message());
        if ($slot > $limit) return $fail(trophy_showcase_slot_locked_message($slot));
        if (($current[$slot] ?? 0) <= 0) return $fail('Auf Platz ' . $slot . ' steht kein Erfolg.');
        $current[$slot] = 0;
        return ['ok' => true, 'slots' => $current, 'error' => ''];
    }

    return $fail($invalid);
}

/**
 * Einen Erfolg direkt aus der Erfolgsliste in die Vitrine legen oder entfernen.
 * Hinzufügen belegt den ersten freien Platz; Entfernen lässt eine Lücke.
 *
 * @return array{ok:bool,message?:string,error?:string,unlocked?:list<array<string,mixed>>}
 */
function trophy_showcase_pick(int $userId, int $achievementId, string $op): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Dafür musst du angemeldet sein.'];
    }
    if (!trophy_showcase_ready()) {
        return ['ok' => false, 'error' => 'Die Trophäen-Vitrine ist noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }
    $availableSlots = trophy_showcase_owned_slots($userId);
    if ($availableSlots <= 0) {
        return ['ok' => false, 'error' => trophy_showcase_missing_message()];
    }
    if ($achievementId <= 0) {
        return ['ok' => false, 'error' => 'Ungültige Auswahl in der Trophäen-Vitrine.'];
    }
    $op = trim($op);
    if ($op !== 'add' && $op !== 'remove') {
        return ['ok' => false, 'error' => 'Ungültige Aktion für die Trophäen-Vitrine.'];
    }
    $slots = trophy_showcase_slots($userId);
    if ($op === 'add') {
        if (in_array($achievementId, $slots, true)) {
            return ['ok' => false, 'error' => 'Dieser Erfolg steht bereits in deiner Vitrine.'];
        }
        // Freischaltung zuerst prüfen, damit auch eine volle Vitrine den richtigen Hinweis gibt.
        $ownedCount = (int)db_val(
            'SELECT COUNT(*) FROM user_achievements WHERE user_id = ? AND achievement_id = ?',
            [$userId, $achievementId]
        );
        if ($ownedCount <= 0) {
            return ['ok' => false, 'error' => 'Wähle nur Erfolge, die du freigeschaltet hast.'];
        }
        $targetSlot = 0;
        for ($slot = 1; $slot <= $availableSlots; $slot++) {
            if (($slots[$slot] ?? 0) <= 0) {
                $targetSlot = $slot;
                break;
            }
        }
        if ($targetSlot <= 0) {
            return ['ok' => false, 'error' => trophy_showcase_full_message($availableSlots)];
        }
        $applied = trophy_showcase_apply_action($slots, 'pick:' . $targetSlot . ':' . $achievementId, $availableSlots);
    } else {
        $targetSlot = (int)array_search($achievementId, $slots, true);
        if ($targetSlot <= 0) {
            return ['ok' => false, 'error' => 'Dieser Erfolg steht nicht in deiner Vitrine.'];
        }
        $applied = trophy_showcase_apply_action($slots, 'remove:' . $targetSlot, $availableSlots);
    }
    if (empty($applied['ok'])) {
        return ['ok' => false, 'error' => (string)$applied['error']];
    }
    $saved = trophy_showcase_save($userId, $applied['slots']);
    if (empty($saved['ok'])) return $saved;
    $unlocked = is_array($saved['unlocked'] ?? null) ? $saved['unlocked'] : [];
    if ($op === 'add') {
        $position = (int)array_search($achievementId, $applied['slots'], true);
        return ['ok' => true, 'message' => 'In die Vitrine aufgenommen (Platz ' . $position . ').', 'unlocked' => $unlocked];
    }
    return ['ok' => true, 'message' => 'Aus der Vitrine entfernt.', 'unlocked' => $unlocked];
}

/**
 * Freischaltzahlen aller Erfolge für die Seltenheitsanzeige.
 * Grundlage sind aktive Spielkonten ohne Testkennzeichen.
 *
 * @return array{players:int,unlocked:array<int,int>}
 */
function achievement_rarity_stats(): array
{
    $players = (int)db_val('SELECT COUNT(*) FROM users WHERE is_active = 1 AND is_test = 0');
    $rows = dbq(
        'SELECT ua.achievement_id, COUNT(*) AS unlocked
           FROM user_achievements ua
           JOIN users u ON u.id = ua.user_id AND u.is_active = 1 AND u.is_test = 0
          GROUP BY ua.achievement_id'
    )->fetchAll();
    $unlocked = [];
    foreach ($rows as $row) {
        $unlocked[(int)$row['achievement_id']] = (int)$row['unlocked'];
    }
    return ['players' => $players, 'unlocked' => $unlocked];
}

/**
 * Seltenheit eines Erfolgs aus den vorab geladenen Zahlen.
 *
 * @param array{players?:int,unlocked?:array<int,int>} $stats
 * @return array{unlocked_count:int,player_count:int,percent:int,rare:bool,text:string}
 */
function achievement_rarity(int $achievementId, array $stats): array
{
    $players = max(0, (int)($stats['players'] ?? 0));
    $unlocked = max(0, (int)($stats['unlocked'][$achievementId] ?? 0));
    if ($players > 0 && $unlocked > $players) $unlocked = $players;
    $percent = $players > 0 ? (int)round($unlocked * 100 / $players) : 0;
    // Exakt prüfen, damit 10,4 % (gerundet 10 %) nicht als selten gelten.
    $rare = $players >= ACHIEVEMENT_RARITY_MIN_PLAYERS
        && $unlocked * 100 <= $players * ACHIEVEMENT_RARE_MAX_PERCENT;
    return [
        'unlocked_count' => $unlocked,
        'player_count'   => $players,
        'percent'        => $percent,
        'rare'           => $rare,
        'text'           => $players > 0 ? $unlocked . ' von ' . $players . ' Spielern' : '',
    ];
}

/**
 * Seltenste freigeschaltete Erfolge eines Spielers.
 * Sortiert nach dem kleinsten Anteil aller aktiven Spielkonten, danach nach
 * der kleinsten Zahl an Freischaltungen und dem Namen.
 *
 * @param array{players?:int,unlocked?:array<int,int>}|null $rarityStats Vorab geladene Seltenheitszahlen; null lädt sie.
 * @param array{unlocked:int,total:int,groups:array<string,array>}|null $overview Vorab geladene Übersicht; null lädt sie.
 * @return list<array<string,mixed>>
 */
function achievement_rarest_unlocked(int $userId, ?array $rarityStats = null, int $limit = 5, ?array $overview = null): array
{
    if ($userId <= 0 || $limit <= 0) return [];
    $limit = min($limit, 20);
    if ($rarityStats === null) $rarityStats = achievement_rarity_stats();
    if ($overview === null) $overview = achievement_overview($userId);

    $dates = [];
    foreach (dbq('SELECT achievement_id, unlocked_at FROM user_achievements WHERE user_id = ?', [$userId])->fetchAll() as $row) {
        $dates[(int)$row['achievement_id']] = (string)$row['unlocked_at'];
    }

    $items = [];
    foreach ($overview['groups'] as $group) {
        foreach ($group['items'] as $a) {
            if (empty($a['unlocked'])) continue;
            $id = (int)$a['id'];
            $rarity = achievement_rarity($id, $rarityStats);
            $items[] = [
                'id'             => $id,
                'ach_key'        => (string)($a['ach_key'] ?? ''),
                'name'           => (string)($a['name'] ?? ''),
                'description'    => (string)($a['description'] ?? ''),
                'icon'           => achievement_icon_name((string)($a['icon'] ?? '')),
                'game_key'       => $group['game_key'],
                'game_name'      => (string)$group['name'],
                'unlocked_at'    => $dates[$id] ?? '',
                'unlocked_count' => $rarity['unlocked_count'],
                'player_count'   => $rarity['player_count'],
                'percent'        => $rarity['percent'],
                'rare'           => $rarity['rare'],
                'rarity_text'    => $rarity['text'],
            ];
        }
    }
    usort($items, static function (array $x, array $y): int {
        return ($x['percent'] <=> $y['percent'])
            ?: ($x['unlocked_count'] <=> $y['unlocked_count'])
            ?: strnatcasecmp($x['name'], $y['name']);
    });
    return array_slice($items, 0, $limit);
}

/**
 * Kompakte Erfolgsübersicht für Profilkarte und Erfolgsseite.
 * Enthält Zahl und Anteil der freigeschalteten Erfolge, seltene und fast
 * geschaffte Ziele sowie die seltensten eigenen Erfolge.
 *
 * @param array{unlocked:int,total:int,groups:array<string,array>}|null $overview
 * @param array{players?:int,unlocked?:array<int,int>}|null $rarityStats
 * @return array{unlocked:int,total:int,percent:int,rare_count:int,near_count:int,rarest:list<array<string,mixed>>}
 */
function achievement_user_summary(int $userId, ?array $overview = null, ?array $rarityStats = null, int $rarestLimit = 3): array
{
    if ($rarityStats === null) $rarityStats = achievement_rarity_stats();
    if ($overview === null) $overview = achievement_overview($userId);

    $unlocked = (int)$overview['unlocked'];
    $total = (int)$overview['total'];
    $rareCount = 0;
    $nearCount = 0;
    foreach ($overview['groups'] as $group) {
        foreach ($group['items'] as $a) {
            $id = (int)$a['id'];
            if (!empty($a['unlocked'])) {
                if (achievement_rarity($id, $rarityStats)['rare']) $rareCount++;
            } elseif ($userId > 0) {
                $progress = achievement_progress($userId, (string)$a['condition_type'], (int)$a['condition_value']);
                if ($progress !== null && !empty($progress['near'])) $nearCount++;
            }
        }
    }

    return [
        'unlocked'    => $unlocked,
        'total'       => $total,
        'percent'     => $total > 0 ? (int)round($unlocked * 100 / $total) : 0,
        'rare_count'  => $rareCount,
        'near_count'  => $nearCount,
        'rarest'      => achievement_rarest_unlocked($userId, $rarityStats, $rarestLimit, $overview),
    ];
}

/**
 * Vergleich der eigenen Erfolgszahl mit bestätigten Freunden.
 * Die Liste enthält den eigenen Eintrag und alle aktiven Freunde, sortiert
 * nach freigeschalteten Erfolgen (bei Gleichstand alphabetisch). Spieler mit
 * gleich vielen Erfolgen teilen sich denselben Rang (Wettkampf-Rangliste:
 * 1, 1, 3).
 *
 * @return array{total:int,own_unlocked:int,own_percent:int,own_rank:int,friend_count:int,rows:list<array<string,mixed>>,ahead:int,behind:int,tied:int}
 */
function achievement_friend_comparison(int $userId): array
{
    $empty = [
        'total' => 0, 'own_unlocked' => 0, 'own_percent' => 0, 'own_rank' => 0,
        'friend_count' => 0, 'rows' => [], 'ahead' => 0, 'behind' => 0, 'tied' => 0,
    ];
    $own = db_row('SELECT id, username, avatar FROM users WHERE id = ? AND is_active = 1', [$userId]);
    if (!$own) return $empty;

    $total = (int)db_val('SELECT COUNT(*) FROM achievements');
    $ownUnlocked = (int)db_val('SELECT COUNT(*) FROM user_achievements WHERE user_id = ?', [$userId]);
    $friends = dbq(
        'SELECT u.id, u.username, u.avatar,
                (SELECT COUNT(*) FROM user_achievements ua WHERE ua.user_id = u.id) AS unlocked
           FROM friendships f
           JOIN users u ON u.id = CASE WHEN f.user_id_a = ? THEN f.user_id_b ELSE f.user_id_a END
          WHERE f.status = "accepted"
            AND (f.user_id_a = ? OR f.user_id_b = ?)
            AND u.is_active = 1
            AND u.id <> ?',
        [$userId, $userId, $userId, $userId]
    )->fetchAll();

    $percentOf = static fn(int $count): int => $total > 0 ? (int)round($count * 100 / $total) : 0;
    $rows = [[
        'id' => (int)$own['id'],
        'username' => (string)$own['username'],
        'avatar' => (string)($own['avatar'] ?? ''),
        'unlocked' => $ownUnlocked,
        'percent' => $percentOf($ownUnlocked),
        'is_own' => true,
        'diff' => 0,
        'rank' => 0,
    ]];
    $ahead = $behind = $tied = 0;
    foreach ($friends as $friend) {
        $count = (int)$friend['unlocked'];
        if ($count > $ownUnlocked) $ahead++;
        elseif ($count < $ownUnlocked) $behind++;
        else $tied++;
        $rows[] = [
            'id' => (int)$friend['id'],
            'username' => (string)$friend['username'],
            'avatar' => (string)($friend['avatar'] ?? ''),
            'unlocked' => $count,
            'percent' => $percentOf($count),
            'is_own' => false,
            'diff' => $count - $ownUnlocked,
            'rank' => 0,
        ];
    }
    usort($rows, static function (array $x, array $y): int {
        return ($y['unlocked'] <=> $x['unlocked'])
            ?: strnatcasecmp($x['username'], $y['username']);
    });
    $ownRank = 0;
    $lastCount = null;
    $lastRank = 0;
    foreach ($rows as $index => &$row) {
        $count = (int)$row['unlocked'];
        if ($lastCount === null || $count !== $lastCount) {
            $lastRank = $index + 1;
            $lastCount = $count;
        }
        $row['rank'] = $lastRank;
        if ($row['is_own']) $ownRank = $row['rank'];
    }
    unset($row);

    return [
        'total'        => $total,
        'own_unlocked' => $ownUnlocked,
        'own_percent'  => $percentOf($ownUnlocked),
        'own_rank'     => $ownRank,
        'friend_count' => count($friends),
        'rows'         => $rows,
        'ahead'        => $ahead,
        'behind'       => $behind,
        'tied'         => $tied,
    ];
}

/**
 * Gewählte Erfolge für die Anzeige im Profilkopf (nur gekaufte Plätze).
 * position ist der feste Platz 1 bis 3; leere Plätze fehlen in der Liste.
 *
 * @param list<array<string,mixed>>|null $games Spieleliste (game_key, name); null lädt sie aus der Datenbank.
 * @param array{players?:int,unlocked?:array<int,int>}|null $rarityStats Vorab geladene Seltenheitszahlen; null lädt sie.
 * @return list<array<string,mixed>>
 */
function trophy_showcase_items(int $userId, ?array $games = null, ?array $rarityStats = null): array
{
    $limit = trophy_showcase_owned_slots($userId);
    if ($userId <= 0 || !trophy_showcase_ready() || $limit <= 0) return [];
    $items = dbq(
        'SELECT a.id, a.ach_key, a.name, a.description, a.icon, a.condition_type,
                ua.unlocked_at, t.position
           FROM user_trophy_showcase t
           JOIN user_achievements ua ON ua.user_id = t.user_id AND ua.achievement_id = t.achievement_id
           JOIN achievements a ON a.id = t.achievement_id
          WHERE t.user_id = ? AND t.position <= ?
          ORDER BY t.position, t.achievement_id
          LIMIT ' . TROPHY_SHOWCASE_LIMIT,
        [$userId, $limit]
    )->fetchAll();
    if (!$items) return [];

    if ($games === null) {
        $games = dbq('SELECT game_key, name FROM games')->fetchAll();
    }
    if ($rarityStats === null) {
        $rarityStats = achievement_rarity_stats();
    }
    $gameNames = [];
    foreach ($games as $game) {
        $gameNames[(string)$game['game_key']] = (string)$game['name'];
    }
    foreach ($items as &$item) {
        $gameKey = achievement_game_key((string)$item['condition_type']);
        $item['id'] = (int)$item['id'];
        $item['position'] = (int)$item['position'];
        $item['icon'] = achievement_icon_name((string)($item['icon'] ?? ''));
        $item['game_name'] = $gameKey !== null && isset($gameNames[$gameKey])
            ? $gameNames[$gameKey]
            : 'Allgemein';
        $rarity = achievement_rarity((int)$item['id'], $rarityStats);
        $item['unlocked_count'] = $rarity['unlocked_count'];
        $item['player_count'] = $rarity['player_count'];
        $item['percent'] = $rarity['percent'];
        $item['rare'] = $rarity['rare'];
        $item['rarity_text'] = $rarity['text'];
    }
    unset($item);
    return $items;
}

/**
 * Gewählte Vitrinen-Erfolge mehrerer Spieler gebündelt laden (Mini-Vitrine).
 * Es zählen nur gekaufte Plätze; gelöschte oder nicht mehr freigeschaltete
 * Erfolge fehlen. Spieler ohne Vitrine oder ohne Auswahl fehlen im Ergebnis.
 * Bei showcase_visibility = friends erscheinen nur Spieler, die ihre Vitrine
 * für den Betrachter freigegeben haben (eigene, Admins, bestätigte Freunde).
 *
 * @param array<int|string,mixed> $userIds
 * @param int|null $viewerId Angemeldeter Betrachter, null = Gast
 * @return array<int, list<array{id:int,name:string,description:string,icon:string}>>
 */
function mini_showcase_for_users(array $userIds, ?int $viewerId = null): array
{
    $ids = [];
    foreach ($userIds as $raw) {
        $id = (int)$raw;
        if ($id > 0) $ids[$id] = $id;
    }
    if (!$ids || !trophy_showcase_ready() || !db_table_exists('user_entitlements')) return [];

    // Vitrine-Sichtbarkeit: friends nur für bestätigte Freunde, Eigentümer
    // und Admins. Gäste sehen ausschließlich Vitrinen mit all.
    if (showcase_visibility_ready()) {
        $idList = array_values($ids);
        $inVis = implode(',', array_fill(0, count($idList), '?'));
        $visRows = dbq(
            "SELECT id, showcase_visibility FROM users WHERE id IN ($inVis)",
            $idList
        )->fetchAll();
        $restricted = [];
        foreach ($visRows as $visRow) {
            $ownerId = (int)$visRow['id'];
            if (showcase_visibility($visRow) === 'friends' && $ownerId !== $viewerId) {
                $restricted[$ownerId] = true;
            }
        }
        if ($restricted) {
            $viewerIsAdmin = false;
            $friends = [];
            if ($viewerId !== null && $viewerId > 0) {
                $viewerIsAdmin = (string)db_val('SELECT role FROM users WHERE id = ?', [$viewerId]) === 'admin';
                if (!$viewerIsAdmin) {
                    $restrictedIds = array_keys($restricted);
                    $inRestricted = implode(',', array_fill(0, count($restrictedIds), '?'));
                    $friendRows = dbq(
                        "SELECT CASE WHEN user_id_a = ? THEN user_id_b ELSE user_id_a END AS friend_id
                           FROM friendships
                          WHERE status = 'accepted'
                            AND ((user_id_a = ? AND user_id_b IN ($inRestricted))
                              OR (user_id_b = ? AND user_id_a IN ($inRestricted)))",
                        array_merge([$viewerId, $viewerId], $restrictedIds, [$viewerId], $restrictedIds)
                    )->fetchAll();
                    foreach ($friendRows as $friendRow) {
                        $friends[(int)$friendRow['friend_id']] = true;
                    }
                }
            }
            foreach (array_keys($restricted) as $ownerId) {
                if (!showcase_visibility_allows('friends', false, isset($friends[$ownerId]), $viewerIsAdmin)) {
                    unset($ids[$ownerId]);
                }
            }
        }
    }
    if (!$ids) return [];
    $ids = array_values($ids);
    $in = implode(',', array_fill(0, count($ids), '?'));

    // Gekaufte Plätze je Spieler: Vitrine bringt Platz 1, Plätze 2 und 3 separat.
    $entitlements = dbq(
        "SELECT user_id, item_key FROM user_entitlements
          WHERE user_id IN ($in) AND item_key IN (?, ?, ?)",
        array_merge($ids, [
            TROPHY_SHOWCASE_ITEM_KEY,
            TROPHY_SHOWCASE_SLOT_ITEMS[2],
            TROPHY_SHOWCASE_SLOT_ITEMS[3],
        ])
    )->fetchAll();
    $owned = [];
    foreach ($entitlements as $entitlement) {
        $owned[(int)$entitlement['user_id']][] = (string)$entitlement['item_key'];
    }
    $limits = [];
    foreach ($ids as $userId) {
        $limit = trophy_showcase_limit_from_owned($owned[$userId] ?? []);
        if ($limit > 0) $limits[$userId] = $limit;
    }
    if (!$limits) return [];

    $showcaseIn = implode(',', array_fill(0, count($limits), '?'));
    $rows = dbq(
        "SELECT t.user_id, t.position, a.id, a.name, a.description, a.icon
           FROM user_trophy_showcase t
           JOIN user_achievements ua ON ua.user_id = t.user_id AND ua.achievement_id = t.achievement_id
           JOIN achievements a ON a.id = t.achievement_id
          WHERE t.user_id IN ($showcaseIn)
          ORDER BY t.user_id, t.position, t.achievement_id",
        array_keys($limits)
    )->fetchAll();

    $out = [];
    $seen = [];
    foreach ($rows as $row) {
        $userId = (int)$row['user_id'];
        $position = (int)$row['position'];
        $achievementId = (int)$row['id'];
        $limit = $limits[$userId] ?? 0;
        if ($limit <= 0 || $achievementId <= 0) continue;
        if ($position < 1 || $position > $limit) continue;
        if (isset($seen[$userId]['positions'][$position]) || isset($seen[$userId]['achievements'][$achievementId])) continue;
        if (count($out[$userId] ?? []) >= TROPHY_SHOWCASE_LIMIT) continue;
        $seen[$userId]['positions'][$position] = true;
        $seen[$userId]['achievements'][$achievementId] = true;
        $icon = achievement_icon_name((string)($row['icon'] ?? ''));
        $out[$userId][] = [
            'id' => $achievementId,
            'name' => (string)($row['name'] ?? ''),
            'description' => (string)($row['description'] ?? ''),
            'icon' => $icon,
        ];
    }
    return $out;
}

/**
 * Mini-Vitrine als Daten für JavaScript: Icon, Hinweistext und Profil-Link.
 *
 * @param list<array<string,mixed>> $items
 * @return list<array{id:int,name:string,description:string,icon:string,title:string,url:string}>
 */
function mini_showcase_payload(array $items, string $username): array
{
    $out = [];
    foreach ($items as $item) {
        if (count($out) >= TROPHY_SHOWCASE_LIMIT) break;
        $id = (int)($item['id'] ?? 0);
        if ($id <= 0) continue;
        $name = (string)($item['name'] ?? '');
        $description = (string)($item['description'] ?? '');
        $icon = achievement_icon_name((string)($item['icon'] ?? ''));
        $title = 'Erfolg: ' . $name;
        if ($description !== '') $title .= ' – ' . $description;
        $title .= ' · Zur Erfolgsseite von @' . $username;
        $out[] = [
            'id' => $id,
            'name' => $name,
            'description' => $description,
            'icon' => $icon,
            'title' => $title,
            'url' => url('achievements.php?u=' . rawurlencode($username) . '&erfolg=' . $id) . '#erfolg-' . $id,
        ];
    }
    return $out;
}

/**
 * Mini-Vitrine als HTML: bis zu drei verlinkte Erfolgs-Icons mit Hinweistext.
 * Ohne Auswahl entsteht kein Markup.
 *
 * @param list<array<string,mixed>> $items
 */
function mini_showcase_html(array $items, string $username): string
{
    $payload = mini_showcase_payload($items, $username);
    if (!$payload) return '';
    $html = '<span class="mini-vitrine" data-mini-vitrine>';
    foreach ($payload as $item) {
        $title = e($item['title']);
        $html .= '<a class="mini-vitrine-item" href="' . e($item['url']) . '"'
            . ' title="' . $title . '" aria-label="' . $title . '">'
            . '<span class="mini-vitrine-icon" aria-hidden="true">' . achievement_icon((string)$item['icon'], 14) . '</span>'
            . '</a>';
    }
    return $html . '</span>';
}

/**
 * Trophäen-Vitrine speichern (höchstens drei freigeschaltete Erfolge auf
 * gekauften Plätzen). Eingabe als Liste (Index 0 => Platz 1) oder als
 * Zuordnung Platz => Wert. 0 oder '' lässt den Platz leer; die übrigen
 * Plätze behalten ihre Nummer.
 *
 * @param array<int|string,mixed> $rawSlots
 * @return array{ok:bool,message?:string,error?:string,unlocked?:list<array<string,mixed>>}
 */
function trophy_showcase_save(int $userId, array $rawSlots): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Dafür musst du angemeldet sein.'];
    }
    if (!trophy_showcase_ready()) {
        return ['ok' => false, 'error' => 'Die Trophäen-Vitrine ist noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }
    $availableSlots = trophy_showcase_owned_slots($userId);
    if ($availableSlots <= 0) {
        return ['ok' => false, 'error' => trophy_showcase_missing_message()];
    }
    if (count($rawSlots) > TROPHY_SHOWCASE_LIMIT) {
        return ['ok' => false, 'error' => 'Wähle höchstens drei Erfolge für die Trophäen-Vitrine.'];
    }

    $slots = [];
    for ($slot = 1; $slot <= TROPHY_SHOWCASE_LIMIT; $slot++) $slots[$slot] = 0;
    $isList = $rawSlots === [] || array_keys($rawSlots) === range(0, count($rawSlots) - 1);
    foreach ($rawSlots as $key => $raw) {
        $slot = $isList ? ((int)$key + 1) : (int)$key;
        if ($slot < 1 || $slot > TROPHY_SHOWCASE_LIMIT) {
            return ['ok' => false, 'error' => 'Ungültige Auswahl in der Trophäen-Vitrine.'];
        }
        if ($raw === null || $raw === '') continue;
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int)trim($raw);
        } else {
            return ['ok' => false, 'error' => 'Ungültige Auswahl in der Trophäen-Vitrine.'];
        }
        if ($id === 0) continue;
        if ($id < 0) {
            return ['ok' => false, 'error' => 'Ungültige Auswahl in der Trophäen-Vitrine.'];
        }
        if (in_array($id, $slots, true)) {
            return ['ok' => false, 'error' => 'Jeder Erfolg kann nur einmal in der Trophäen-Vitrine stehen.'];
        }
        if ($slot > $availableSlots) {
            return ['ok' => false, 'error' => trophy_showcase_slot_locked_message($slot)];
        }
        $slots[$slot] = $id;
    }

    $ids = array_values(array_filter($slots));
    if ($ids !== []) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $owned = dbq(
            'SELECT achievement_id FROM user_achievements WHERE user_id = ? AND achievement_id IN (' . $placeholders . ')',
            array_merge([$userId], $ids)
        )->fetchAll(PDO::FETCH_COLUMN);
        $ownedMap = array_fill_keys(array_map('intval', $owned), true);
        foreach ($ids as $id) {
            if (!isset($ownedMap[$id])) {
                return ['ok' => false, 'error' => 'Wähle nur Erfolge, die du freigeschaltet hast.'];
            }
        }
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM user_trophy_showcase WHERE user_id = ?')->execute([$userId]);
        if ($ids !== []) {
            $insert = $pdo->prepare(
                'INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, ?)'
            );
            foreach ($slots as $slot => $id) {
                if ($id > 0) $insert->execute([$userId, $id, $slot]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] Trophäen-Vitrine speichern: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Die Trophäen-Vitrine konnte nicht gespeichert werden. Bitte später erneut versuchen.'];
    }

    // Neue belegte Plätze können Vitrine-Erfolge freischalten. Der Check läuft
    // nach dem Commit, damit ein Fehler im Erfolgssystem das Speichern nicht
    // rückgängig macht.
    $unlocked = [];
    try {
        $unlocked = check_achievements(db(), $userId);
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Erfolge nach Trophäen-Vitrine: ' . $e->getMessage());
    }

    return [
        'ok' => true,
        'message' => $ids === [] ? 'Trophäen-Vitrine geleert.' : 'Trophäen-Vitrine gespeichert.',
        'unlocked' => $unlocked,
    ];
}

/**
 * Einklappbare Erfolgsübersicht (Spielseiten).
 * Ohne game_key wird die aktuell geöffnete Spielseite verwendet.
 */
function achievement_strip(?string $gameKey = null, ?int $userId = null): string
{
    $gameKey = $gameKey ?? current_game_key();
    if ($gameKey === null || $gameKey === '') return '';

    $group = game_achievement_progress($gameKey, $userId);
    if (!$group || (int)$group['total'] === 0) return '';

    $isGuest = $userId === null;
    $total   = (int)$group['total'];
    $done    = (int)$group['unlocked'];
    $pct     = $total > 0 ? (int)round($done * 100 / $total) : 0;

    ob_start(); ?>
    <div class="container ach-strip-wrap">
        <details class="ach-strip">
            <summary class="ach-strip-head">
                <span class="ach-strip-trophy" aria-hidden="true"><?= icon('trophy', 16) ?></span>
                <span class="ach-strip-count"><?= $isGuest ? $total : $done . '/' . $total ?></span>
                <span class="ach-strip-label">Erfolge in <?= e($group['name']) ?></span>
                <span class="ach-strip-bar" aria-hidden="true"><span style="width:<?= $pct ?>%"></span></span>
                <span class="ach-strip-caret" aria-hidden="true">▾</span>
            </summary>
            <ul class="ach-strip-list">
                <?php foreach ($group['items'] as $item):
                    $has = !empty($item['unlocked']);
                    $itemProgress = (!$has && !$isGuest)
                        ? achievement_progress((int)$userId, (string)$item['condition_type'], (int)$item['condition_value'])
                        : null;
                    $itemProgressHtml = achievement_progress_html($itemProgress);
                    $itemNear = $itemProgressHtml !== '' && !empty($itemProgress['near']);
                ?>
                <li class="ach-strip-item <?= $has ? 'done' : 'open' ?><?= $itemNear ? ' is-near' : '' ?>">
                    <span class="ach-strip-emoji" aria-hidden="true"><?= $has ? icon('trophy', 15) : icon('lock', 14) ?></span>
                    <div class="ach-strip-text">
                        <strong><?= e($item['name']) ?></strong>
                        <span><?= e($item['description']) ?></span>
                        <?= $itemProgressHtml ?>
                    </div>
                    <span class="ach-strip-meta"><?= $has ? icon('check', 13) . ' geschafft' : '+' . (int)$item['xp_reward'] . ' XP' ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($isGuest): ?>
            <p class="ach-strip-note">Melde dich an, um deinen Fortschritt zu sehen –
                <a href="<?= url('register.php') ?>">kostenlos registrieren</a>.</p>
            <?php endif; ?>
        </details>
    </div>
    <?php
    return (string)ob_get_clean();
}
