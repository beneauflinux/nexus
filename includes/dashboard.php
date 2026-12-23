<?php
/**
 * Persönliches Dashboard auf dem eigenen Profil
 * ============================================================
 * Das eigene Profil zeigt vier Karten (Tages-Challenge, Quests,
 * Lieblingsspiele, Freunde). Der Nutzer legt die Reihenfolge fest; sie steht
 * als kommagetrennte Schlüsselliste in `user_dashboard_layout`.
 */

/**
 * Karten des Dashboards in Standardreihenfolge.
 *
 * @return array<string, array{label:string, icon:string}>
 */
function dashboard_card_definitions(): array
{
    return [
        'daily' => [
            'label' => 'Tages-Challenge',
            'icon'  => 'calendar',
        ],
        'quests' => [
            'label' => 'Quests',
            'icon'  => 'target',
        ],
        'favorites' => [
            'label' => 'Lieblingsspiele',
            'icon'  => 'star',
        ],
        'friends' => [
            'label' => 'Freunde',
            'icon'  => 'users',
        ],
    ];
}

/** Ist die Tabelle für die Dashboard-Reihenfolge vorhanden? */
function dashboard_layout_ready(): bool
{
    return db_table_exists('user_dashboard_layout');
}

/**
 * Reihenfolge auf die bekannten Karten begrenzen: Unbekanntes, Doppeltes und
 * Leeres fällt weg; fehlende Karten kommen in Standardreihenfolge ans Ende.
 *
 * @param string|array<int,string> $order
 * @return array<int,string>
 */
function dashboard_layout_normalize($order): array
{
    $definitions = dashboard_card_definitions();
    $parts = is_array($order) ? $order : explode(',', (string)$order);
    $out = [];
    foreach ($parts as $part) {
        $key = trim((string)$part);
        if (isset($definitions[$key]) && !in_array($key, $out, true)) {
            $out[] = $key;
        }
    }
    foreach (array_keys($definitions) as $key) {
        if (!in_array($key, $out, true)) {
            $out[] = $key;
        }
    }
    return $out;
}

/**
 * Gespeicherte Reihenfolge eines Nutzers; ohne Eintrag oder ohne Tabelle die
 * Standardreihenfolge.
 *
 * @return array<int,string>
 */
function dashboard_layout(int $userId): array
{
    if ($userId <= 0 || !dashboard_layout_ready()) {
        return dashboard_layout_normalize([]);
    }
    $stored = (string)(db_val(
        'SELECT card_order FROM user_dashboard_layout WHERE user_id = ?',
        [$userId]
    ) ?? '');
    return dashboard_layout_normalize($stored);
}

/**
 * Reihenfolge speichern.
 *
 * @param string|array<int,string> $order
 * @return array{ok:bool, order?:array<int,string>, message?:string, error?:string}
 */
function dashboard_layout_save(int $userId, $order): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Nicht angemeldet.'];
    }
    if (!dashboard_layout_ready()) {
        return ['ok' => false, 'error' => 'Die Dashboard-Reihenfolge ist noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }
    $normalized = dashboard_layout_normalize($order);
    dbq(
        'INSERT INTO user_dashboard_layout (user_id, card_order)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE card_order = VALUES(card_order)',
        [$userId, implode(',', $normalized)]
    );
    return ['ok' => true, 'order' => $normalized, 'message' => 'Dashboard-Reihenfolge gespeichert.'];
}

/**
 * Eine Karte in der gespeicherten Reihenfolge um eine Position verschieben.
 *
 * @return array{ok:bool, order?:array<int,string>, message?:string, error?:string}
 */
function dashboard_layout_move(int $userId, string $card, string $direction): array
{
    $card = trim($card);
    $direction = trim($direction);
    $definitions = dashboard_card_definitions();
    if (!isset($definitions[$card])) {
        return ['ok' => false, 'error' => 'Unbekannte Dashboard-Karte.'];
    }
    $delta = $direction === 'up' ? -1 : ($direction === 'down' ? 1 : 0);
    if ($delta === 0) {
        return ['ok' => false, 'error' => 'Unbekannte Richtung.'];
    }

    $order = dashboard_layout($userId);
    $index = array_search($card, $order, true);
    if ($index === false) {
        return ['ok' => false, 'error' => 'Unbekannte Dashboard-Karte.'];
    }
    $target = (int)$index + $delta;
    if ($target < 0) {
        return ['ok' => false, 'error' => $definitions[$card]['label'] . ' steht schon oben.'];
    }
    if ($target >= count($order)) {
        return ['ok' => false, 'error' => $definitions[$card]['label'] . ' steht schon unten.'];
    }

    [$order[$index], $order[$target]] = [$order[$target], $order[$index]];
    return dashboard_layout_save($userId, $order);
}

/**
 * Lieblingsspiele eines Nutzers: zuerst das angeheftete Lieblingsspiel (nur
 * mit ausgerüstetem Pin), danach die übrigen Spiele nach eigenen Runden.
 * Ohne Runden und ohne Pin bleibt die Liste leer.
 *
 * @param array<string,string>|null $equipped Ausgerüstete Kosmetik (sonst wird sie geladen)
 * @return array<int, array{id:int, game_key:string, name:string, cover_key:string, rounds:int, favorite:bool}>
 */
function dashboard_favorite_games(int $userId, int $limit = 4, ?array $equipped = null): array
{
    if ($userId <= 0) {
        return [];
    }
    $limit = max(1, min(12, $limit));
    if ($equipped === null) {
        $equipped = store_equipped($userId);
    }

    $favoriteId = 0;
    if (($equipped['showcase'] ?? '') === 'showcase_pin') {
        $showcase = store_showcase_game($userId);
        if ($showcase) {
            $favoriteId = (int)$showcase['id'];
        }
    }

    $rows = dbq(
        'SELECT g.id, g.game_key, g.name, g.cover_key,
                COUNT(gs.id) AS rounds, MAX(gs.created_at) AS last_played
           FROM games g
           LEFT JOIN game_scores gs ON gs.game_id = g.id AND gs.user_id = ?
          WHERE g.is_active = 1
          GROUP BY g.id, g.game_key, g.name, g.cover_key, g.sort_order
          ORDER BY rounds DESC, last_played DESC, g.sort_order ASC, g.name ASC',
        [$userId]
    )->fetchAll();

    $games = [];
    $favorite = null;
    foreach ($rows as $row) {
        $entry = [
            'id'       => (int)$row['id'],
            'game_key' => (string)$row['game_key'],
            'name'     => (string)$row['name'],
            'cover_key'=> (string)$row['cover_key'],
            'rounds'   => (int)$row['rounds'],
            'favorite' => false,
        ];
        if ($favoriteId > 0 && $entry['id'] === $favoriteId) {
            $entry['favorite'] = true;
            $favorite = $entry;
            continue;
        }
        if ($entry['rounds'] > 0) {
            $games[] = $entry;
        }
    }
    if ($favorite !== null) {
        array_unshift($games, $favorite);
    }
    return array_slice($games, 0, $limit);
}

/**
 * Bestätigte Freunde (Online zuerst) mit Gesamtzahl und offenen Anfragen.
 *
 * @return array{friends:array<int,array<string,mixed>>, total:int, incoming:int}
 */
function dashboard_friends_overview(int $userId, int $limit = 6): array
{
    $empty = ['friends' => [], 'total' => 0, 'incoming' => 0];
    if ($userId <= 0 || !db_table_exists('friendships')) {
        return $empty;
    }
    $limit = max(1, min(20, $limit));
    $onlineMinutes = max(1, (int)ONLINE_THRESHOLD_MINUTES);
    $from = 'FROM friendships f
             JOIN users u ON u.id = (CASE WHEN f.user_id_a = ? THEN f.user_id_b ELSE f.user_id_a END)
             LEFT JOIN user_stats s ON s.user_id = u.id
            WHERE f.status = "accepted" AND u.is_active = 1 AND (f.user_id_a = ? OR f.user_id_b = ?)';
    $params = [$userId, $userId, $userId];

    $friends = dbq(
        'SELECT u.id, u.username, u.avatar, u.last_seen,
                COALESCE(s.level, 1) AS level, COALESCE(s.total_points, 0) AS total_points
           ' . $from . '
          ORDER BY (u.last_seen IS NOT NULL AND u.last_seen >= DATE_SUB(NOW(), INTERVAL ' . $onlineMinutes . ' MINUTE)) DESC, u.username ASC
          LIMIT ' . $limit,
        $params
    )->fetchAll();
    $total = (int)db_val('SELECT COUNT(*) ' . $from, $params);
    $incoming = (int)db_val(
        'SELECT COUNT(*)
           FROM friendships f
           JOIN users u ON u.id = f.user_id_a
          WHERE f.user_id_b = ? AND f.status = "pending" AND u.is_active = 1',
        [$userId]
    );

    return ['friends' => $friends, 'total' => $total, 'incoming' => $incoming];
}
