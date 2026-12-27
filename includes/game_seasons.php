<?php
/**
 * Saison-Looks: zeitlich begrenzte Looks, die über Tages-Serien oder
 * Saison-Aktionen verdient werden.
 * ============================================================================
 * Eine Saison ist ein wiederkehrendes Zeitfenster im Jahr (Winter, Halloween,
 * Sommer). Wer während der Saison eine aktive Tages-Serie von 7 Tagen hat oder
 * alle drei Saison-Aktionen erfüllt, schaltet das komplette Set dauerhaft
 * frei. Die Looks sind earned_only und nicht käuflich; bereits verdiente Sets
 * bleiben für immer. Es gibt keine Achievements und keine Schemaänderung.
 *
 * Geprüft wird nach jeder gewerteten Runde (scoring.php) und beim Öffnen von
 * Shop und Tages-Challenge. Für die Saison, die gestern endete, gilt ein Tag
 * Kulanz, damit der letzte Abschluss am Saisonende nicht verloren geht.
 */

declare(strict_types=1);

/** Standard-Ziel einer Saison: aktive Tages-Serie in Tagen. */
const GAME_SEASON_STREAK_DAYS = 7;

/**
 * Alle Saisons in Anzeigereihenfolge.
 *
 * @return array<string,array{key:string,name:string,short:string,icon:string,description:string,period:string,months:int[],streak_days:int,actions:array<string,array{label:string,target:int}>,items:string[]}>
 */
function game_season_definitions(): array
{
    static $definitions = null;
    if ($definitions !== null) return $definitions;

    $actions = [
        'rounds'  => ['label' => 'Runden spielen', 'target' => 10],
        'dailies' => ['label' => 'Tages-Challenges abschließen', 'target' => 3],
        'wins'    => ['label' => 'Partien gewinnen', 'target' => 5],
    ];

    return $definitions = [
        'winter' => [
            'key'         => 'winter',
            'name'        => 'Winter-Set',
            'short'       => 'Winter',
            'icon'        => '❄️',
            'description' => 'Frostige Looks für die kalte Jahreszeit: Frost-Karten für Memory, Schnee-Weg fürs Labyrinth und Frost-Kacheln für Minesweeper.',
            'period'      => '1. Dezember – 28./29. Februar',
            'months'      => [12, 1, 2],
            'streak_days' => GAME_SEASON_STREAK_DAYS,
            'actions'     => $actions,
            'items'       => ['memory_cards_frost', 'maze_path_snow', 'minesweeper_tiles_frost'],
        ],
        'halloween' => [
            'key'         => 'halloween',
            'name'        => 'Halloween-Set',
            'short'       => 'Halloween',
            'icon'        => '🎃',
            'description' => 'Dunkle Looks für die Geisternacht: Kürbis-Zeichen für Tic-Tac-Toe, Kürbis-Kacheln für Wörtle und das Geisterbrett für Gleiswerk.',
            'period'      => '1. – 31. Oktober',
            'months'      => [10],
            'streak_days' => GAME_SEASON_STREAK_DAYS,
            'actions'     => $actions,
            'items'       => ['tic_tac_toe_marks_pumpkin', 'wordle_tiles_pumpkin', 'connect_tracks_board_pumpkin'],
        ],
        'summer' => [
            'key'         => 'summer',
            'name'        => 'Sommer-Set',
            'short'       => 'Sommer',
            'icon'        => '☀️',
            'description' => 'Warme Looks für lange Tage: Strandbrett für 2048, Sonnenuntergangs-Brett für Vier gewinnt und Sonnen-Tastatur für Wörtle.',
            'period'      => '1. Juni – 31. August',
            'months'      => [6, 7, 8],
            'streak_days' => GAME_SEASON_STREAK_DAYS,
            'actions'     => $actions,
            'items'       => ['g2048_board_beach', 'connect_four_board_sunset', 'wordle_keyboard_sun'],
        ],
    ];
}

/** Die drei Saison-Aktionen als Aufzählung, z. B. "10 Runden spielen, 3 Tages-Challenges abschließen, 5 Partien gewinnen". */
function game_season_actions_text(array $season): string
{
    $parts = [];
    foreach ((array)($season['actions'] ?? []) as $action) {
        $parts[] = (int)($action['target'] ?? 0) . ' ' . (string)($action['label'] ?? '');
    }
    return implode(', ', $parts);
}

/** Kurzer Belohnungshinweis eines Looks (für Katalog und Shop-Karten). */
function game_season_reward_hint(string $key): string
{
    $season = game_season_definitions()[$key] ?? null;
    if ($season === null) return '';
    return $season['short'] . '-Set: ' . (int)$season['streak_days'] . ' Tage Tages-Serie oder alle '
        . $season['short'] . '-Aktionen (' . game_season_actions_text($season) . '; ' . $season['period'] . ')';
}

/** Prüft ein Datum (Y-m-d) und gibt es normalisiert zurück; sonst das heutige Datum. */
function game_season_date(?string $date = null): string
{
    $date = trim((string)$date);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed !== false && $parsed->format('Y-m-d') === $date) return $date;
    }
    return function_exists('daily_today') ? (string)daily_today() : date('Y-m-d');
}

/** Datum um Tage verschieben (Y-m-d). */
function game_season_shift_date(string $date, int $days): string
{
    $base = new DateTimeImmutable(game_season_date($date) . ' 12:00:00');
    return $base->modify(($days >= 0 ? '+' : '') . $days . ' day')->format('Y-m-d');
}

/** Deutsches Tagesdatum ohne Jahr, z. B. "1. Dezember". */
function game_season_date_label(string $date): string
{
    static $months = [
        1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
        'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember',
    ];
    $date = game_season_date($date);
    return (int)substr($date, 8, 2) . '. ' . $months[(int)substr($date, 5, 2)];
}

/** Saison, deren Monate das Datum enthalten, sonst null. */
function game_season_for_date(string $date): ?array
{
    $date = game_season_date($date);
    $month = (int)substr($date, 5, 2);
    foreach (game_season_definitions() as $season) {
        if (in_array($month, $season['months'], true)) return $season;
    }
    return null;
}

/**
 * Zeitfenster einer Saison, das das Datum enthält.
 * Der Winter beginnt im Dezember des Vorjahres und endet im Februar
 * (im Schaltjahr am 29. Februar).
 *
 * @return array{key:string,start:string,end:string,start_year:int}|null
 */
function game_season_window(string $key, string $date): ?array
{
    $season = game_season_definitions()[$key] ?? null;
    if ($season === null) return null;
    $date = game_season_date($date);
    $month = (int)substr($date, 5, 2);
    if (!in_array($month, $season['months'], true)) return null;

    $startYear = (int)substr($date, 0, 4);
    $startMonth = (int)$season['months'][0];
    if ($month < $startMonth) $startYear--;
    $endIndex = $startMonth + count($season['months']) - 1;
    $endYear = $startYear + intdiv($endIndex - 1, 12);
    $endMonth = (($endIndex - 1) % 12) + 1;
    $endDay = (int)(new DateTimeImmutable(sprintf('%04d-%02d-01 12:00:00', $endYear, $endMonth)))->format('t');
    return [
        'key'        => (string)$season['key'],
        'start'      => sprintf('%04d-%02d-01', $startYear, $startMonth),
        'end'        => sprintf('%04d-%02d-%02d', $endYear, $endMonth, $endDay),
        'start_year' => $startYear,
    ];
}

/** Laufende Saison am Datum (Saison + Fenster) oder null. */
function game_season_current(?string $date = null): ?array
{
    $date = game_season_date($date);
    $season = game_season_for_date($date);
    if ($season === null) return null;
    $window = game_season_window((string)$season['key'], $date);
    if ($window === null) return null;
    return ['season' => $season, 'window' => $window];
}

/**
 * Nächstes Fenster einer Saison ab dem Datum.
 * Läuft die Saison gerade, ist das das laufende Fenster; sonst der nächste
 * Beginn (auch wenn eine andere Saison gerade läuft).
 *
 * @return array{key:string,start:string,end:string,start_year:int}|null
 */
function game_season_next_window(string $key, ?string $date = null): ?array
{
    $season = game_season_definitions()[$key] ?? null;
    if ($season === null) return null;
    $date = game_season_date($date);
    $current = game_season_window($key, $date);
    if ($current !== null) return $current;
    $firstMonth = (int)$season['months'][0];
    $year = (int)substr($date, 0, 4);
    $candidate = sprintf('%04d-%02d-01', $year, $firstMonth);
    if ($candidate <= $date) $candidate = sprintf('%04d-%02d-01', $year + 1, $firstMonth);
    return game_season_window($key, $candidate);
}

/**
 * Nächste Saison nach dem Datum (ohne die gerade laufende):
 * ['key','season','start'] oder null.
 */
function game_season_next(?string $date = null): ?array
{
    $date = game_season_date($date);
    $current = game_season_current($date);
    $best = null;
    foreach (game_season_definitions() as $key => $season) {
        if ($current !== null && (string)$key === (string)$current['season']['key']) continue;
        $window = game_season_next_window((string)$key, $date);
        if ($window === null) continue;
        if ($best === null || $window['start'] < $best['start']) {
            $best = ['key' => (string)$key, 'season' => $season, 'start' => $window['start'], 'window' => $window];
        }
    }
    return $best;
}

/**
 * Aktive Tages-Serie relativ zum Bezugsdatum.
 * Wie daily_streak(): Der letzte Abschluss darf heute oder gestern liegen.
 */
function game_season_streak_current(int $userId, string $today, ?PDO $pdo = null): int
{
    $today = game_season_date($today);
    $pdo = $pdo ?? db();
    $stmt = $pdo->prepare('SELECT current_streak, last_date FROM user_daily_streaks WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($row === null || (string)($row['last_date'] ?? '') === '') return 0;
    $yesterday = game_season_shift_date($today, -1);
    return (string)$row['last_date'] >= $yesterday ? max(0, (int)$row['current_streak']) : 0;
}

/**
 * Fortschritt eines Spielers in einem Saisonfenster.
 *
 * Gezählt werden nur gewertete Runden, abgeschlossene Tages-Challenges und
 * Siege innerhalb des Fensters. Die Tages-Serie zählt relativ zum Bezugsdatum.
 *
 * @param array{key:string,start:string,end:string} $window
 * @param PDO|null $pdo Verbindung für Lesen und Schreiben (Standard: db())
 * @return array{key:string,season:array,window:array,streak:array{current:int,target:int,value:int,done:bool},actions:array<string,array{key:string,label:string,value:int,raw:int,target:int,done:bool}>,by_streak:bool,by_actions:bool,earned:bool}
 */
function game_season_progress_for_window(int $userId, array $window, ?string $date = null, ?PDO $pdo = null): array
{
    $key = (string)($window['key'] ?? '');
    $season = game_season_definitions()[$key] ?? null;
    if ($season === null) return [];
    $today = game_season_date($date);
    $from = (string)$window['start'] . ' 00:00:00';
    $to = (string)$window['end'] . ' 23:59:59';
    $pdo = $pdo ?? db();
    $countRows = static function (string $sql, array $params) use ($pdo): int {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    };

    $streakCurrent = $userId > 0 ? game_season_streak_current($userId, $today, $pdo) : 0;
    $streakTarget = (int)$season['streak_days'];
    $byStreak = $streakCurrent >= $streakTarget;

    $raw = ['rounds' => 0, 'dailies' => 0, 'wins' => 0];
    if ($userId > 0) {
        $raw['rounds'] = $countRows(
            'SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND created_at BETWEEN ? AND ?',
            [$userId, $from, $to]
        );
        $raw['dailies'] = $countRows(
            'SELECT COUNT(*) FROM daily_attempts WHERE user_id = ? AND finished_at IS NOT NULL AND challenge_date BETWEEN ? AND ?',
            [$userId, (string)$window['start'], (string)$window['end']]
        );
        $raw['wins'] = $countRows(
            'SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND won = 1 AND created_at BETWEEN ? AND ?',
            [$userId, $from, $to]
        );
    }

    $actions = [];
    $allActions = true;
    foreach ($season['actions'] as $actionKey => $action) {
        $target = max(1, (int)$action['target']);
        $value = (int)($raw[$actionKey] ?? 0);
        $done = $value >= $target;
        if (!$done) $allActions = false;
        $actions[(string)$actionKey] = [
            'key'    => (string)$actionKey,
            'label'  => (string)$action['label'],
            'value'  => min($value, $target),
            'raw'    => $value,
            'target' => $target,
            'done'   => $done,
        ];
    }

    return [
        'key'      => $key,
        'season'   => $season,
        'window'   => $window,
        'streak'   => [
            'current' => $streakCurrent,
            'target'  => $streakTarget,
            'value'   => min($streakCurrent, $streakTarget),
            'done'    => $byStreak,
        ],
        'actions'  => $actions,
        'by_streak' => $byStreak,
        'by_actions' => $allActions,
        'earned'   => $byStreak || $allActions,
    ];
}

/**
 * Saison-Looks freischalten, wenn die Bedingungen erfüllt sind.
 *
 * Prüft die heute laufende Saison und mit einem Tag Kulanz die Saison, die
 * gestern endete. Neu freigeschaltete Looks landen als dauerhafte
 * Berechtigungen in user_entitlements (kein Auto-Equip, kein Kauf).
 *
 * @return array<int,array{key:string,name:string,icon:string,items:string[]}> neu freigeschaltete Sets
 */
function game_season_award(PDO $pdo, int $userId, ?string $today = null): array
{
    if ($userId <= 0) return [];
    $today = game_season_date($today);

    $windows = [];
    $seen = [];
    foreach ([$today, game_season_shift_date($today, -1)] as $day) {
        $current = game_season_current($day);
        if ($current === null) continue;
        $signature = $current['window']['key'] . '|' . $current['window']['start'];
        if (isset($seen[$signature])) continue;
        $seen[$signature] = true;
        $windows[] = $current['window'];
    }
    if ($windows === []) return [];

    $items = game_cosmetic_items();
    $insert = $pdo->prepare(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         VALUES (?, ?, ?, 0, NOW())'
    );
    $unlocked = [];
    foreach ($windows as $window) {
        $season = game_season_definitions()[(string)$window['key']] ?? null;
        if ($season === null) continue;
        $seasonItems = [];
        foreach ((array)$season['items'] as $itemKey) {
            $item = $items[(string)$itemKey] ?? null;
            if ($item === null || ($item['kind'] ?? '') !== 'cosmetic' || empty($item['earned_only'])) continue;
            $seasonItems[(string)$itemKey] = (string)$item['name'];
        }
        if ($seasonItems === []) continue;
        // Wer das Set schon komplett besitzt, braucht keine Fortschrittsabfrage.
        $placeholders = implode(', ', array_fill(0, count($seasonItems), '?'));
        $ownedStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key IN ({$placeholders})"
        );
        $ownedStmt->execute(array_merge([$userId], array_keys($seasonItems)));
        if ((int)$ownedStmt->fetchColumn() >= count($seasonItems)) continue;
        $progress = game_season_progress_for_window($userId, $window, $today, $pdo);
        if (empty($progress['earned'])) continue;
        $names = [];
        foreach ($seasonItems as $itemKey => $itemName) {
            $insert->execute([$userId, $itemKey, 'cosmetic']);
            if ($insert->rowCount() > 0) $names[] = $itemName;
        }
        if ($names !== []) {
            $unlocked[] = [
                'key'   => (string)$season['key'],
                'name'  => (string)$season['name'],
                'icon'  => (string)$season['icon'],
                'items' => $names,
            ];
        }
    }
    return $unlocked;
}

/**
 * Saison-Prüfung ohne Abbruch: Fehler landen im Log, die Seite bleibt nutzbar.
 *
 * @return array<int,array{key:string,name:string,icon:string,items:string[]}>
 */
function game_season_sync(int $userId, ?string $today = null): array
{
    if ($userId <= 0) return [];
    try {
        return game_season_award(db(), $userId, $today);
    } catch (Throwable $e) {
        error_log('[GamingPlatform] season sync: ' . $e->getMessage());
        return [];
    }
}

/** Meldungstext für neu freigeschaltete Saison-Sets. */
function game_season_unlock_message(array $unlocks): string
{
    if (!$unlocks) return '';
    $parts = [];
    foreach ($unlocks as $unlock) {
        $parts[] = trim((string)($unlock['icon'] ?? '') . ' ' . (string)($unlock['name'] ?? ''))
            . ' (' . implode(', ', (array)($unlock['items'] ?? [])) . ')';
    }
    return 'Saison-Look freigeschaltet: ' . implode(' · ', $parts) . '.';
}
