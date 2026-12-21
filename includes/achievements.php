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
                    'icon'        => $a['icon'],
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

// ------------------------------------------------------- Trophäen-Vitrine

/** Höchstzahl der Erfolge in der Trophäen-Vitrine. */
const TROPHY_SHOWCASE_LIMIT = 3;

/** Mindestzahl aktiver Spielkonten, ab der ein Erfolg als „Selten“ gilt. */
const ACHIEVEMENT_RARITY_MIN_PLAYERS = 20;

/** Höchster Anteil in Prozent, bis zu dem ein Erfolg als selten gilt. */
const ACHIEVEMENT_RARE_MAX_PERCENT = 10;

/** Ist die Tabelle für die Trophäen-Vitrine vorhanden? */
function trophy_showcase_ready(): bool
{
    return db_table_exists('user_trophy_showcase');
}

/**
 * Gewählte Erfolgs-IDs in Vitrinen-Reihenfolge.
 * Nicht mehr freigeschaltete Einträge fehlen.
 *
 * @return list<int>
 */
function trophy_showcase_ids(int $userId): array
{
    if ($userId <= 0 || !trophy_showcase_ready()) return [];
    $ids = dbq(
        'SELECT t.achievement_id
           FROM user_trophy_showcase t
           JOIN user_achievements ua ON ua.user_id = t.user_id AND ua.achievement_id = t.achievement_id
          WHERE t.user_id = ?
          ORDER BY t.position, t.achievement_id
          LIMIT ' . TROPHY_SHOWCASE_LIMIT,
        [$userId]
    )->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_map('intval', $ids));
}

/**
 * Wendet eine Vitrinen-Aktion auf eine geordnete ID-Liste an.
 * Reine Rechenfunktion ohne Datenbank; die Besitzprüfung macht trophy_showcase_save().
 *
 * Aktionen: pick:<id>, remove:<id>, move:<platz>:<left|right>.
 *
 * @param list<int> $ids
 * @return array{ok:bool,ids:list<int>,error:string}
 */
function trophy_showcase_apply_action(array $ids, string $action): array
{
    $current = array_values(array_map('intval', $ids));
    $invalid = 'Ungültige Aktion für die Trophäen-Vitrine.';
    $fail = static function (string $message) use ($current): array {
        return ['ok' => false, 'ids' => $current, 'error' => $message];
    };
    $parts = explode(':', trim($action));
    $kind = $parts[0] ?? '';

    if ($kind === 'pick' || $kind === 'remove') {
        if (count($parts) !== 2 || preg_match('/^\d+$/', $parts[1]) !== 1) return $fail($invalid);
        $id = (int)$parts[1];
        if ($id <= 0) return $fail($invalid);
        $index = array_search($id, $current, true);
        if ($kind === 'pick') {
            if ($index !== false) return $fail('Dieser Erfolg steht bereits in deiner Vitrine.');
            if (count($current) >= TROPHY_SHOWCASE_LIMIT) {
                return $fail('Die Vitrine ist voll. Entferne zuerst einen Erfolg.');
            }
            $current[] = $id;
            return ['ok' => true, 'ids' => array_values($current), 'error' => ''];
        }
        if ($index === false) return $fail('Dieser Erfolg steht nicht in deiner Vitrine.');
        array_splice($current, $index, 1);
        return ['ok' => true, 'ids' => array_values($current), 'error' => ''];
    }

    if ($kind === 'move') {
        if (count($parts) !== 3 || preg_match('/^\d+$/', $parts[1]) !== 1) return $fail($invalid);
        $slot = (int)$parts[1];
        $dir = $parts[2];
        if ($slot < 1 || $slot > TROPHY_SHOWCASE_LIMIT || ($dir !== 'left' && $dir !== 'right')) {
            return $fail($invalid);
        }
        $from = $slot - 1;
        $to = $dir === 'left' ? $from - 1 : $from + 1;
        if ($from >= count($current) || $to < 0 || $to >= count($current)) {
            return ['ok' => true, 'ids' => array_values($current), 'error' => ''];
        }
        $swap = $current[$from];
        $current[$from] = $current[$to];
        $current[$to] = $swap;
        return ['ok' => true, 'ids' => array_values($current), 'error' => ''];
    }

    return $fail($invalid);
}

/**
 * Einen Erfolg direkt aus der Erfolgsliste in die Vitrine legen oder entfernen.
 *
 * @return array{ok:bool,message?:string,error?:string}
 */
function trophy_showcase_pick(int $userId, int $achievementId, string $op): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Dafür musst du angemeldet sein.'];
    }
    if (!trophy_showcase_ready()) {
        return ['ok' => false, 'error' => 'Die Trophäen-Vitrine ist noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }
    if ($achievementId <= 0) {
        return ['ok' => false, 'error' => 'Ungültige Auswahl in der Trophäen-Vitrine.'];
    }
    $op = trim($op);
    if ($op !== 'add' && $op !== 'remove') {
        return ['ok' => false, 'error' => 'Ungültige Aktion für die Trophäen-Vitrine.'];
    }
    $current = trophy_showcase_ids($userId);
    $applied = trophy_showcase_apply_action($current, ($op === 'add' ? 'pick:' : 'remove:') . $achievementId);
    if (empty($applied['ok'])) {
        return ['ok' => false, 'error' => (string)$applied['error']];
    }
    $saved = trophy_showcase_save($userId, $applied['ids']);
    if (empty($saved['ok'])) return $saved;
    if ($op === 'add') {
        $position = (int)array_search($achievementId, $applied['ids'], true) + 1;
        return ['ok' => true, 'message' => 'In die Vitrine aufgenommen (Platz ' . $position . ').'];
    }
    return ['ok' => true, 'message' => 'Aus der Vitrine entfernt.'];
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
 * Bis zu drei gewählte Erfolge für die Anzeige im Profilkopf.
 *
 * @param list<array<string,mixed>>|null $games Spieleliste (game_key, name); null lädt sie aus der Datenbank.
 * @param array{players?:int,unlocked?:array<int,int>}|null $rarityStats Vorab geladene Seltenheitszahlen; null lädt sie.
 * @return list<array<string,mixed>>
 */
function trophy_showcase_items(int $userId, ?array $games = null, ?array $rarityStats = null): array
{
    if ($userId <= 0 || !trophy_showcase_ready()) return [];
    $items = dbq(
        'SELECT a.id, a.ach_key, a.name, a.description, a.icon, a.condition_type,
                ua.unlocked_at, t.position
           FROM user_trophy_showcase t
           JOIN user_achievements ua ON ua.user_id = t.user_id AND ua.achievement_id = t.achievement_id
           JOIN achievements a ON a.id = t.achievement_id
          WHERE t.user_id = ?
          ORDER BY t.position, t.achievement_id
          LIMIT ' . TROPHY_SHOWCASE_LIMIT,
        [$userId]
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
 * Trophäen-Vitrine speichern (höchstens drei freigeschaltete Erfolge).
 * Leere Werte entfernen den Platz; die Reihenfolge der übrigen bleibt erhalten.
 *
 * @param array<int|string,mixed> $rawIds
 * @return array{ok:bool,message?:string,error?:string}
 */
function trophy_showcase_save(int $userId, array $rawIds): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Dafür musst du angemeldet sein.'];
    }
    if (!trophy_showcase_ready()) {
        return ['ok' => false, 'error' => 'Die Trophäen-Vitrine ist noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }

    $ids = [];
    foreach ($rawIds as $raw) {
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
        if (in_array($id, $ids, true)) {
            return ['ok' => false, 'error' => 'Jeder Erfolg kann nur einmal in der Trophäen-Vitrine stehen.'];
        }
        $ids[] = $id;
    }

    if (count($ids) > TROPHY_SHOWCASE_LIMIT) {
        return ['ok' => false, 'error' => 'Wähle höchstens drei Erfolge für die Trophäen-Vitrine.'];
    }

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
            foreach ($ids as $index => $id) {
                $insert->execute([$userId, $id, $index + 1]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] Trophäen-Vitrine speichern: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Die Trophäen-Vitrine konnte nicht gespeichert werden. Bitte später erneut versuchen.'];
    }

    return [
        'ok' => true,
        'message' => $ids === [] ? 'Trophäen-Vitrine geleert.' : 'Trophäen-Vitrine gespeichert.',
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
                <?php foreach ($group['items'] as $item): $has = !empty($item['unlocked']); ?>
                <li class="ach-strip-item <?= $has ? 'done' : 'open' ?>">
                    <span class="ach-strip-emoji" aria-hidden="true"><?= $has ? icon('trophy', 15) : icon('lock', 14) ?></span>
                    <span class="ach-strip-text">
                        <strong><?= e($item['name']) ?></strong>
                        <span><?= e($item['description']) ?></span>
                    </span>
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
