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
        $xpNow = db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$userId]);
        if ($xpNow === null) {
            $pdo->prepare('INSERT IGNORE INTO user_stats (user_id) VALUES (?)')->execute([$userId]);
            $xpNow = 0;
        }
        [$newLevel] = level_from_xp((int)$xpNow + $xp);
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

// ------------------------------------------------------- Übersicht nach Spiel

/**
 * Ordnet ein Achievement über seine Bedingung einem Spiel zu.
 * @return string|null game_key oder null für spielübergreifende Erfolge
 */
function achievement_game_key(string $conditionType): ?string
{
    foreach (['gameplays:', 'gamecount_hard:', 'gamecount:', 'gamemaxscore:', 'auxmax:'] as $prefix) {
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
                'icon'     => $gameKey !== null ? game_icon((string)$games[$gameKey]['cover_key']) : '🌟',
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
                <span class="ach-strip-trophy" aria-hidden="true">🏆</span>
                <span class="ach-strip-count"><?= $isGuest ? $total : $done . '/' . $total ?></span>
                <span class="ach-strip-label">Erfolge in <?= e($group['name']) ?></span>
                <span class="ach-strip-bar" aria-hidden="true"><span style="width:<?= $pct ?>%"></span></span>
                <span class="ach-strip-caret" aria-hidden="true">▾</span>
            </summary>
            <ul class="ach-strip-list">
                <?php foreach ($group['items'] as $item): $has = !empty($item['unlocked']); ?>
                <li class="ach-strip-item <?= $has ? 'done' : 'open' ?>">
                    <span class="ach-strip-emoji" aria-hidden="true"><?= $has ? $item['icon'] : '🔒' ?></span>
                    <span class="ach-strip-text">
                        <strong><?= e($item['name']) ?></strong>
                        <span><?= e($item['description']) ?></span>
                    </span>
                    <span class="ach-strip-meta"><?= $has ? '✔' : '+' . (int)$item['xp_reward'] . ' XP' ?></span>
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
