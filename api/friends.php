<?php
/** API: Freundessystem – Suche, Anfragen, Annehmen/Ablehnen, Entfernen, Liste. */
require_once __DIR__ . '/../includes/init.php';

header('Content-Type: application/json; charset=utf-8');
require_login();

$user = current_user();
$me = (int)$user['id'];

/** Beziehung zwischen zwei Nutzern bestimmen */
function friend_relation(int $me, int $other): string
{
    $row = db_row(
        'SELECT user_id_a, user_id_b, status FROM friendships
          WHERE (user_id_a = ? AND user_id_b = ?) OR (user_id_a = ? AND user_id_b = ?)',
        [$me, $other, $other, $me]
    );
    if (!$row) return 'none';
    if ($row['status'] === 'accepted') return 'friends';
    if ($row['status'] === 'pending') return ((int)$row['user_id_a'] === $me) ? 'outgoing' : 'incoming';
    return 'none';
}

/** Öffentliche Nutzerdaten für Karten/Listen */
function public_user(array $row, array $miniShowcase = [], array $nameCosmetics = []): array
{
    $preset = $row['avatar'] ?? '';
    if (!in_array($preset, avatar_presets(), true)) {
        $preset = 'a' . ((crc32($row['username']) % 6) + 1);
    }
    return [
        'id'       => (int)$row['id'],
        'username' => $row['username'],
        'avatar'   => $row['avatar'],
        'preset'   => $preset,
        'level'    => (int)$row['level'],
        'points'   => (int)$row['total_points'],
        'online'   => is_online($row['last_seen'] ?? null),
        'last_seen'=> $row['last_seen'] ?? null,
        'ratings'  => chess_ratings_public((int)$row['id']),
        'title'    => (string)($nameCosmetics['title'] ?? ''),
        'name_effect' => (string)($nameCosmetics['name_effect'] ?? ''),
        'mini_showcase' => mini_showcase_payload($miniShowcase, (string)$row['username']),
    ];
}

$method = $_SERVER['REQUEST_METHOD'];
$input = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?? []) : [];

if ($method === 'GET' && ($_GET['action'] ?? '') === 'list') {
    csrf_check();
    $friends = dbq(
        'SELECT u.id, u.username, u.avatar, u.last_seen,
                COALESCE(s.level, 1) AS level, COALESCE(s.total_points, 0) AS total_points
           FROM friendships f
           JOIN users u ON u.id = (CASE WHEN f.user_id_a = ? THEN f.user_id_b ELSE f.user_id_a END)
      LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE f.status = "accepted" AND (f.user_id_a = ? OR f.user_id_b = ?)
          ORDER BY u.username',
        [$me, $me, $me]
    )->fetchAll();

    $incoming = dbq(
        'SELECT u.id, u.username, u.avatar, u.last_seen,
                COALESCE(s.level, 1) AS level, COALESCE(s.total_points, 0) AS total_points, f.created_at
           FROM friendships f
           JOIN users u ON u.id = f.user_id_a
      LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE f.user_id_b = ? AND f.status = "pending"
          ORDER BY f.created_at DESC',
        [$me]
    )->fetchAll();

    $outgoing = dbq(
        'SELECT u.id, u.username, u.avatar, u.last_seen,
                COALESCE(s.level, 1) AS level, COALESCE(s.total_points, 0) AS total_points, f.created_at
           FROM friendships f
           JOIN users u ON u.id = f.user_id_b
      LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE f.user_id_a = ? AND f.status = "pending"
          ORDER BY f.created_at DESC',
        [$me]
    )->fetchAll();

    $showcases = mini_showcase_for_users(array_merge(
        array_column($friends, 'id'),
        array_column($incoming, 'id'),
        array_column($outgoing, 'id')
    ), $me);
    $nameCosmetics = store_name_cosmetics_for_users(array_merge(
        array_column($friends, 'id'),
        array_column($incoming, 'id'),
        array_column($outgoing, 'id')
    ));
    $public = static function (array $row) use ($showcases, $nameCosmetics): array {
        return public_user(
            $row,
            $showcases[(int)$row['id']] ?? [],
            $nameCosmetics[(int)$row['id']] ?? []
        );
    };
    json_out([
        'ok'       => true,
        'friends'  => array_map($public, $friends),
        'incoming' => array_map($public, $incoming),
        'outgoing' => array_map($public, $outgoing),
    ]);
}

if ($method !== 'POST') json_error('Nur POST/GET erlaubt.', 405);
csrf_check();
$action = (string)($input['action'] ?? '');

switch ($action) {

    case 'search': {
        $q = trim((string)($input['q'] ?? ''));
        if (mb_strlen($q) < 2) json_error('Bitte mindestens 2 Zeichen eingeben.');

        $rows = dbq(
            'SELECT u.id, u.username, u.avatar, u.last_seen,
                    COALESCE(s.level, 1) AS level, COALESCE(s.total_points, 0) AS total_points
               FROM users u LEFT JOIN user_stats s ON s.user_id = u.id
              WHERE u.username LIKE ? AND u.id != ? AND u.is_active = 1
              ORDER BY u.username LIMIT 12',
            ['%' . $q . '%', $me]
        )->fetchAll();

        $showcases = mini_showcase_for_users(array_column($rows, 'id'), $me);
        $nameCosmetics = store_name_cosmetics_for_users(array_column($rows, 'id'));
        $results = array_map(function ($row) use ($me, $showcases, $nameCosmetics) {
            $u = public_user(
                $row,
                $showcases[(int)$row['id']] ?? [],
                $nameCosmetics[(int)$row['id']] ?? []
            );
            $u['relation'] = friend_relation($me, (int)$row['id']);
            return $u;
        }, $rows);

        json_out(['ok' => true, 'results' => $results]);
    }

    case 'send': {
        $target = (int)($input['user_id'] ?? 0);
        if ($target <= 0 || $target === $me) json_error('Ungültiger Benutzer.');
        $targetUser = db_row('SELECT id FROM users WHERE id = ? AND is_active = 1', [$target]);
        if (!$targetUser) json_error('Benutzer nicht gefunden.');

        if (friend_relation($me, $target) !== 'none') {
            json_error('Es besteht bereits eine Anfrage oder Freundschaft.');
        }

        // Gegenanfrage vorhanden? → direkt befreunden
        $reverse = db_val(
            'SELECT id FROM friendships WHERE user_id_a = ? AND user_id_b = ? AND status = "pending"',
            [$target, $me]
        );
        if ($reverse) {
            dbq('UPDATE friendships SET status = "accepted", responded_at = NOW() WHERE id = ?', [$reverse]);
            json_out(['ok' => true, 'status' => 'friends', 'message' => 'Ihr seid jetzt Freunde!']);
        }

        dbq(
            'INSERT IGNORE INTO friendships (user_id_a, user_id_b, status) VALUES (?, ?, "pending")',
            [$me, $target]
        );
        json_out(['ok' => true, 'status' => 'outgoing', 'message' => 'Freundschaftsanfrage gesendet.']);
    }

    case 'accept': {
        // Anfrage von user_id annehmen
        $from = (int)($input['user_id'] ?? 0);
        $upd = dbq(
            'UPDATE friendships SET status = "accepted", responded_at = NOW()
              WHERE user_id_a = ? AND user_id_b = ? AND status = "pending"',
            [$from, $me]
        );
        if ($upd->rowCount() === 0) json_error('Anfrage nicht gefunden.');

        // Achievements (z. B. "Erste Freundschaft") direkt prüfen
        try { check_achievements(db(), $me); } catch (Throwable $e) {
            error_log('[GamingPlatform] Achievement-Check nach Freundschaft: ' . $e->getMessage());
        }

        json_out(['ok' => true, 'status' => 'friends', 'message' => 'Freundschaft angenommen.']);
    }

    case 'decline': {
        // Anfrage löschen (kann später erneut angefragt werden)
        $from = (int)($input['user_id'] ?? 0);
        dbq('DELETE FROM friendships WHERE user_id_a = ? AND user_id_b = ? AND status = "pending"', [$from, $me]);
        json_out(['ok' => true, 'status' => 'none', 'message' => 'Anfrage abgelehnt.']);
    }

    case 'cancel': {
        $to = (int)($input['user_id'] ?? 0);
        dbq('DELETE FROM friendships WHERE user_id_a = ? AND user_id_b = ? AND status = "pending"', [$me, $to]);
        json_out(['ok' => true, 'status' => 'none', 'message' => 'Anfrage zurückgezogen.']);
    }

    case 'remove': {
        $other = (int)($input['user_id'] ?? 0);
        dbq(
            'DELETE FROM friendships
              WHERE status = "accepted"
                AND ((user_id_a = ? AND user_id_b = ?) OR (user_id_a = ? AND user_id_b = ?))',
            [$me, $other, $other, $me]
        );
        json_out(['ok' => true, 'status' => 'none', 'message' => 'Freund entfernt.']);
    }

    default:
        json_error('Unbekannte Aktion.');
}
