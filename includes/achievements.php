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

    // Basisdaten einmal laden
    $stats = $pdo->prepare('SELECT games_played, wins, total_points, level FROM user_stats WHERE user_id = ?');
    $stats->execute([$userId]);
    $s = $stats->fetch() ?: ['games_played' => 0, 'wins' => 0, 'total_points' => 0, 'level' => 1];

    $stmtF = $pdo->prepare('SELECT COUNT(*) FROM friendships
                             WHERE status = "accepted" AND (user_id_a = ? OR user_id_b = ?)');
    $stmtF->execute([$userId, $userId]);
    $friendsCount = (int)$stmtF->fetchColumn();

    $unlocked = [];
    foreach ($rows as $a) {
        $aid = (int)$a['id'];
        if (isset($owned[$aid])) continue;

        if (eval_achievement_condition($pdo, $userId, $a['condition_type'], (int)$a['condition_value'], $s, $friendsCount)) {
            unlock_achievement($pdo, $userId, (string)$a['ach_key'], 'Achievement: ' . $a['name']);
            $unlocked[] = [
                'key'         => $a['ach_key'],
                'name'        => $a['name'],
                'description' => $a['description'],
                'icon'        => $a['icon'],
                'xp'          => (int)$a['xp_reward'],
            ];
        }
    }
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
            $done = dbq(
                'SELECT DISTINCT game_key FROM daily_attempts WHERE user_id = ? AND finished_at IS NOT NULL',
                [$userId]
            )->fetchAll(PDO::FETCH_COLUMN);
            return !array_diff(array_keys(daily_games()), $done);
        }
        return false;
    }

    // Spezialtypen: "gamecount:<key>" / "gamecount_hard:<key>" / "auxmax:<key>"
    //               "gameplays:<key>" / "flagcount:<key>:<bit>"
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
    return false;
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

    $pts = (int)$ach['points_reward'];
    $xp  = (int)$ach['xp_reward'];
    if ($pts > 0 || $xp > 0) {
        [$newLevel] = level_from_xp(
            (int)db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$userId]) + $xp
        );
        $pdo->prepare('UPDATE user_stats SET total_points = total_points + ?, total_xp = total_xp + ?, level = ?, updated_at = NOW()
                        WHERE user_id = ?')
            ->execute([$pts, $xp, $newLevel, $userId]);
        if ($pts > 0) {
            $pdo->prepare('INSERT INTO point_transactions (user_id, delta, reason, created_at) VALUES (?, ?, ?, NOW())')
                ->execute([$userId, $pts, $reason . ' – Bonus']);
        }
        if ($xp > 0) {
            $pdo->prepare('INSERT INTO xp_transactions (user_id, delta, reason, created_at) VALUES (?, ?, ?, NOW())')
                ->execute([$userId, $xp, $reason . ' – Bonus']);
        }
    }
}
