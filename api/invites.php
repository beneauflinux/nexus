<?php
/** API: Spieleinladungen (1v1) – Senden, Annehmen, Ablehnen, Abbrechen, Listen, Poll.
 *
 *  Baut auf der vorhandenen Multiplayer-Architektur auf:
 *    game_rooms (Warteschlange/Partie-Container) → game_invitations → game_participants
 *    → multiplayer_matches (eigentlicher Spielzustand).
 *
 *  GET  ?action=list   → eingehende Einladungen + eigene Herausforderungen (+ bereits angenommene)
 *  GET  ?action=poll   → Badge-Zähler + laufende Partien (für Navbar-Banner)
 *  POST action=send    → { user_id, game_key }  Herausforderung an Freund senden
 *  POST action=accept  → { invitation_id }       annehmen → Partie anlegen
 *  POST action=decline → { invitation_id }       ablehnen
 *  POST action=cancel  → { invitation_id }       eigene Herausforderung zurückziehen
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/chess.php';
require_once __DIR__ . '/../includes/connect_four.php';
require_once __DIR__ . '/../includes/reversi.php';
require_once __DIR__ . '/../includes/multiplayer.php';
require_once __DIR__ . '/../includes/versus_picker.php';

header('Content-Type: application/json; charset=utf-8');
require_login();

$user = current_user();
$me = (int)$user['id'];

/** Spiele, die 1v1-Herausforderungen unterstützen (game_key-Whitelist). */
function versus_games(): array
{
    return versus_pick_keys();
}

/** Veraltete Einladungen/Warteschlangen Lazy-Cleanup (10 Minuten). */
function expire_stale(): void
{
    dbq('UPDATE game_invitations SET status = "expired", responded_at = NOW()
          WHERE status = "pending" AND created_at < (NOW() - INTERVAL 10 MINUTE)');
    dbq('UPDATE game_rooms SET status = "cancelled"
          WHERE status = "waiting" AND created_at < (NOW() - INTERVAL 10 MINUTE)');
}

/** Öffentliche Nutzerdaten für Karten (identische Preset-Logik wie api/friends.php). */
function inv_user(array $row, array $miniShowcase = [], array $nameCosmetics = []): array
{
    $preset = $row['avatar'] ?? '';
    if (!in_array($preset, avatar_presets(), true)) {
        $preset = 'a' . ((crc32($row['username']) % 6) + 1);
    }
    return [
        'id' => (int)$row['id'],
        'username' => $row['username'],
        'avatar' => $row['avatar'] ?? '',
        'preset' => $preset,
        'level' => (int)($row['level'] ?? 1),
        'points' => (int)($row['total_points'] ?? 0),
        'online' => is_online($row['last_seen'] ?? null),
        'ratings' => chess_ratings_public((int)$row['id']),
        'title' => (string)($nameCosmetics['title'] ?? ''),
        'name_effect' => (string)($nameCosmetics['name_effect'] ?? ''),
        'mini_showcase' => mini_showcase_payload($miniShowcase, (string)$row['username']),
    ];
}

/** Zeitkontrolle + Wertung aus game_rooms.settings_json lesen. */
function inv_settings(array $row): array
{
    $raw = json_decode((string)($row['settings_json'] ?? ''), true);
    if (!is_array($raw)) $raw = [];

    $tc = null;
    if (is_array($raw['time_control'] ?? null)) {
        try {
            $tc = chess_time_from_input($raw['time_control']);
        } catch (Throwable $e) {
            $tc = null;
        }
    }
    return [
        'time_control' => $tc,
        'rated' => !empty($raw['rated']),
    ];
}

/** Spielerdaten per SQL-Row (JOIN users + user_stats). */
function inv_user_by_id(int $uid, ?int $viewerId = null): ?array
{
    $row = db_row(
        'SELECT u.id, u.username, u.avatar, u.last_seen, s.level, s.total_points
           FROM users u LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE u.id = ?',
        [$uid]
    );
    if (!$row) return null;
    $showcases = mini_showcase_for_users([$uid], $viewerId);
    $nameCosmetics = store_name_cosmetics_for_users([$uid]);
    return inv_user($row, $showcases[$uid] ?? [], $nameCosmetics[$uid] ?? []);
}

/** Pretty-URL zu einer laufenden/angefangenen Partie. */
function match_url(string $gameKey, int $matchId): string
{
    return game_url($gameKey) . '?match=' . $matchId;
}

/** Eingehende Einladungen (offen, wartender Raum). */
function list_incoming(int $me): array
{
    $rows = dbq(
        'SELECT i.id AS inv_id, i.room_id, i.created_at, r.game_id, r.settings_json,
                g.game_key, g.name AS game_name,
                u.id, u.username, u.avatar, u.last_seen, s.level, s.total_points
           FROM game_invitations i
           JOIN game_rooms r ON r.id = i.room_id
           JOIN games g ON g.id = r.game_id
           JOIN users u ON u.id = i.from_user
      LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE i.to_user = ? AND i.status = "pending" AND r.status = "waiting"
          ORDER BY i.created_at DESC',
        [$me]
    )->fetchAll();
    $showcases = mini_showcase_for_users(array_column($rows, 'id'), $me);
    $nameCosmetics = store_name_cosmetics_for_users(array_column($rows, 'id'));
    $out = [];
    foreach ($rows as $r) {
        $u = inv_user($r, $showcases[(int)$r['id']] ?? [], $nameCosmetics[(int)$r['id']] ?? []);
        $settings = inv_settings($r);
        $out[] = [
            'invitation_id' => (int)$r['inv_id'],
            'game_key' => $r['game_key'],
            'game_name' => $r['game_name'],
            'from' => $u,
            'time_control' => $settings['time_control'],
            'rated' => $settings['rated'],
        ];
    }
    return $out;
}

/** Eigene Herausforderungen (offen + bereits angenommene mit Partie-Link). */
function list_outgoing(int $me): array
{
    $rows = dbq(
        'SELECT i.id AS inv_id, i.status, i.room_id, i.created_at, m.id AS match_id,
                r.settings_json, g.game_key, g.name AS game_name,
                u.id, u.username, u.avatar, u.last_seen, s.level, s.total_points
           FROM game_invitations i
           JOIN game_rooms r ON r.id = i.room_id
           JOIN games g ON g.id = r.game_id
           JOIN users u ON u.id = i.to_user
      LEFT JOIN user_stats s ON s.user_id = u.id
      LEFT JOIN multiplayer_matches m ON m.room_id = r.id AND m.status = "active"
          WHERE i.from_user = ? AND (i.status = "pending" OR i.status = "accepted")
          ORDER BY i.created_at DESC',
        [$me]
    )->fetchAll();
    $showcases = mini_showcase_for_users(array_column($rows, 'id'), $me);
    $nameCosmetics = store_name_cosmetics_for_users(array_column($rows, 'id'));
    $pending = [];
    $accepted = [];
    foreach ($rows as $r) {
        $u = inv_user($r, $showcases[(int)$r['id']] ?? [], $nameCosmetics[(int)$r['id']] ?? []);
        $settings = inv_settings($r);
        $row = [
            'invitation_id' => (int)$r['inv_id'],
            'game_key' => $r['game_key'],
            'game_name' => $r['game_name'],
            'to' => $u,
            'time_control' => $settings['time_control'],
            'rated' => $settings['rated'],
        ];
        if ($r['status'] === 'pending') {
            $pending[] = $row;
        } elseif ($r['status'] === 'accepted' && $r['match_id']) {
            $row['match_id'] = (int)$r['match_id'];
            $row['url'] = match_url($r['game_key'], (int)$r['match_id']);
            $accepted[] = $row;
        }
    }
    return [$pending, $accepted];
}

/** Aktive Partien, an denen ich teilnehme (für das Navbar-Banner). */
function list_active_matches(int $me): array
{
    $stmt = dbq(
        'SELECT m.id AS match_id, m.state, m.created_at, g.game_key, g.name AS game_name,
                popp.user_id AS opponent_id, u.username AS opponent_name
           FROM multiplayer_matches m
           JOIN game_rooms r ON r.id = m.room_id
           JOIN games g ON g.id = m.game_id
           JOIN game_participants pme ON pme.room_id = r.id AND pme.user_id = ?
           JOIN game_participants popp ON popp.room_id = r.id AND popp.user_id <> ?
           JOIN users u ON u.id = popp.user_id
          WHERE m.status = "active"
          ORDER BY m.created_at DESC',
        [$me, $me]
    );
    $valid = [];
    foreach ($stmt as $r) {
        // Verwaiste Partien nicht als laufend anzeigen (sie verfallen beim Öffnen).
        $state = json_decode((string)$r['state'], true);
        if (!is_array($state)) $state = [];
        if (mp_match_is_stale((string)$r['game_key'], $state, (string)$r['created_at'])) continue;
        $valid[] = $r;
    }
    $showcases = mini_showcase_for_users(array_column($valid, 'opponent_id'), $me);
    $nameCosmetics = store_name_cosmetics_for_users(array_column($valid, 'opponent_id'));
    $out = [];
    foreach ($valid as $r) {
        $opponentId = (int)$r['opponent_id'];
        $opponentName = (string)$r['opponent_name'];
        $opponentCosmetics = $nameCosmetics[$opponentId] ?? [];
        $out[] = [
            'match_id' => (int)$r['match_id'],
            'game_key' => $r['game_key'],
            'game_name' => $r['game_name'],
            'opponent_name' => $opponentName,
            'opponent' => [
                'id' => $opponentId,
                'username' => $opponentName,
                'title' => (string)($opponentCosmetics['title'] ?? ''),
                'name_effect' => (string)($opponentCosmetics['name_effect'] ?? ''),
                'mini_showcase' => mini_showcase_payload($showcases[$opponentId] ?? [], $opponentName),
            ],
            'url' => match_url($r['game_key'], (int)$r['match_id']),
        ];
    }
    return $out;
}

$action = $_GET['action'] ?? '';
$input = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    if (!$action) $action = (string)($input['action'] ?? '');
}

// ------------------------------------------------------------ GET: list
if ($action === 'list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    expire_stale();
    [$outgoingPending, $outgoingAccepted] = list_outgoing($me);
    json_out([
        'ok' => true,
        'incoming' => list_incoming($me),
        'outgoing' => $outgoingPending,
        'outgoing_accepted' => $outgoingAccepted,
        'games' => versus_games(),
    ]);
}

// ------------------------------------------------------------ GET: poll
if ($action === 'poll' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    expire_stale();
    $count = (int)db_val(
        'SELECT COUNT(*) FROM game_invitations i
           JOIN game_rooms r ON r.id = i.room_id
          WHERE i.to_user = ? AND i.status = "pending" AND r.status = "waiting"',
        [$me]
    );
    json_out([
        'ok' => true,
        'incoming_count' => $count,
        'active_matches' => list_active_matches($me),
    ]);
}

// ------------------------------------------------------- GET: Spielwahl
// Dieselbe Auswahl für Profil und Freundesliste: alle vier 1v1-Spiele samt
// Freischaltungsstatus beider Spieler.
if ($action === 'pick' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $targetId = validate_int($_GET['user_id'] ?? null, 1, 4294967295, 'Benutzer');
    if ($targetId === $me) json_error('Du kannst dich nicht selbst herausfordern.');

    $target = db_row('SELECT id, username, is_active FROM users WHERE id = ?', [$targetId]);
    if (!$target || !(int)$target['is_active']) json_error('Dieser Spieler existiert nicht (mehr).', 404);

    $friendship = db_row(
        'SELECT id FROM friendships
          WHERE status = "accepted"
            AND ((user_id_a = ? AND user_id_b = ?) OR (user_id_a = ? AND user_id_b = ?))',
        [$me, $targetId, $targetId, $me]
    );
    if (!$friendship) json_error('Ihr seid noch keine Freunde – schickt erst eine Freundschaftsanfrage.', 403);

    $showcases = mini_showcase_for_users([$targetId], $me);
    $nameCosmetics = store_name_cosmetics_for_users([$targetId]);
    $targetCosmetics = $nameCosmetics[$targetId] ?? [];
    json_out([
        'ok'           => true,
        'user_id'      => $targetId,
        'username'     => $target['username'],
        'title'        => (string)($targetCosmetics['title'] ?? ''),
        'name_effect'  => (string)($targetCosmetics['name_effect'] ?? ''),
        'mini_showcase' => mini_showcase_payload($showcases[$targetId] ?? [], (string)$target['username']),
        'games'        => versus_pick_games($me, $targetId, (string)$target['username']),
    ]);
}

// ------------------------------------------------------------ POST-Aktionen
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST für diese Aktion erlaubt.', 405);
}
csrf_check();

// Herausforderung senden
if ($action === 'send') {
    $targetId = validate_int($input['user_id'] ?? null, 1, 4294967295, 'Benutzer');
    $gameKey = trim((string)($input['game_key'] ?? ''));

    if (!in_array($gameKey, versus_games(), true)) {
        json_error('Dieses Spiel unterstützt noch keine 1v1-Partien.');
    }
    $game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
    if (!$game) json_error('Unbekanntes Spiel.');
    if (!store_game_unlocked($me, $game)) {
        json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
    }

    // Schach: Zeitkontrolle + gewertet/Freundschaftsspiel an der Einladung speichern.
    $settingsJson = null;
    if ($gameKey === 'chess') {
        $tc = null;
        if (isset($input['time_control'])) {
            $tc = chess_time_from_input($input['time_control']);
            if (!$tc) json_error('Ungültige Bedenkzeit (1–60 Minuten, Inkrement 0–60 Sekunden).');
        }
        if (!$tc) $tc = chess_time_normalize(300, 3);
        $rated = array_key_exists('rated', $input) ? (bool)$input['rated'] : true;
        if ($rated && !chess_rating_has_assessment($me)) {
            json_error('Bitte schätze zuerst deine Spielstärke ein (100–2000 Elo) – danach kannst du gewertete Partien spielen.', 409);
        }
        $settingsJson = json_encode([
            'time_control' => $tc,
            'rated' => $rated,
        ], JSON_UNESCAPED_UNICODE);
    }

    if ($targetId === $me) json_error('Du kannst dich nicht selbst herausfordern.');
    $target = db_row('SELECT id, is_active FROM users WHERE id = ?', [$targetId]);
    if (!$target || !(int)$target['is_active']) json_error('Dieser Spieler existiert nicht (mehr).');
    if (!store_game_unlocked((int)$target['id'], $game)) {
        json_error('Dein Mitspieler hat dieses Premium-Spiel noch nicht freigeschaltet.', 409);
    }

    $friendship = db_row(
        'SELECT id FROM friendships
          WHERE status = "accepted"
            AND ((user_id_a = ? AND user_id_b = ?) OR (user_id_a = ? AND user_id_b = ?))',
        [$me, $targetId, $targetId, $me]
    );
    if (!$friendship) json_error('Ihr seid noch keine Freunde – schickt erst eine Freundschaftsanfrage.');

    expire_stale();

    // Verwaiste Partien beenden – sonst sperrt eine verlassene Partie dauerhaft.
    mp_abort_stale_matches((int)$game['id'], $me, $targetId);

    $dupe = db_row(
        'SELECT i.id FROM game_invitations i
           JOIN game_rooms r ON r.id = i.room_id
          WHERE r.game_id = ? AND i.status = "pending"
            AND ((i.from_user = ? AND i.to_user = ?) OR (i.from_user = ? AND i.to_user = ?))',
        [$game['id'], $me, $targetId, $targetId, $me]
    );
    if ($dupe) json_error('Es liegt bereits eine offene Herausforderung zwischen euch vor.');

    $active = db_row(
        'SELECT m.id FROM multiplayer_matches m
           JOIN game_rooms r ON r.id = m.room_id
           JOIN game_participants p ON p.room_id = r.id
          WHERE m.status = "active" AND r.game_id = ? AND p.user_id IN (?, ?)
          GROUP BY m.id HAVING COUNT(DISTINCT p.user_id) = 2',
        [$game['id'], $me, $targetId]
    );
    if ($active) json_error('Ihr habt bereits eine laufende Partie – schau auf der Spiel-Seite vorbei!');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $joinCode = substr(bin2hex(random_bytes(4)), 0, 8);
        $pdo->prepare('INSERT INTO game_rooms (game_id, host_id, join_code, title, settings_json, is_private, max_players, status, created_at)
                       VALUES (?, ?, ?, "", ?, 1, 2, "waiting", NOW())')
            ->execute([$game['id'], $me, $joinCode, $settingsJson]);
        $roomId = (int)$pdo->lastInsertId();

        $pdo->prepare('INSERT INTO game_participants (room_id, user_id, is_host) VALUES (?, ?, 1)')
            ->execute([$roomId, $me]);

        $pdo->prepare('INSERT INTO game_invitations (room_id, from_user, to_user, status, created_at)
                       VALUES (?, ?, ?, "pending", NOW())')
            ->execute([$roomId, $me, $targetId]);
        $invitationId = (int)$pdo->lastInsertId();

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] invites/send: ' . $e->getMessage());
        json_error('Herausforderung konnte nicht gesendet werden.', 500);
    }

    json_out([
        'ok' => true,
        'invitation_id' => $invitationId,
        'message' => 'Herausforderung gesendet – wartet auf Annahme!',
    ]);
}

// Einladung annehmen → Partie anlegen
if ($action === 'accept') {
    $invId = validate_int($input['invitation_id'] ?? null, 1, 9223372036854775807, 'Einladung');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM game_invitations WHERE id = ? FOR UPDATE');
        $stmt->execute([$invId]);
        $inv = $stmt->fetch();
        if (!$inv || (int)$inv['to_user'] !== $me) {
            $pdo->rollBack();
            json_error('Einladung nicht gefunden.', 404);
        }
        if ($inv['status'] !== 'pending') {
            $pdo->rollBack();
            json_error('Diese Einladung ist nicht mehr gültig.', 409);
        }

        $stmt = $pdo->prepare('SELECT * FROM game_rooms WHERE id = ? FOR UPDATE');
        $stmt->execute([(int)$inv['room_id']]);
        $room = $stmt->fetch();
        if (!$room || $room['status'] !== 'waiting') {
            $pdo->rollBack();
            json_error('Diese Herausforderung ist nicht mehr aktiv.', 409);
        }

        $pdo->prepare('UPDATE game_invitations SET status = "accepted", responded_at = NOW() WHERE id = ?')
            ->execute([$invId]);
        $pdo->prepare('UPDATE game_rooms SET status = "playing" WHERE id = ?')
            ->execute([(int)$inv['room_id']]);
        $pdo->prepare('INSERT INTO game_participants (room_id, user_id, is_host) VALUES (?, ?, 0)')
            ->execute([(int)$inv['room_id'], $me]);

        // Partie anlegen (idempotent, falls Accept parallel doppelt durchrutscht)
        $gameKey = (string)db_val('SELECT game_key FROM games WHERE id = ?', [(int)$room['game_id']]);
        $roomGame = db_row('SELECT * FROM games WHERE id = ?', [(int)$room['game_id']]);
        if (!$roomGame) {
            $pdo->rollBack();
            json_error('Dieses Spiel ist nicht mehr verfügbar.', 409);
        }
        // Beide Teilnehmer müssen das Spiel besitzen: Der Host kann seine
        // Freischaltung verloren haben, während die Einladung offen war.
        foreach (array_unique([(int)$room['host_id'], $me]) as $participantId) {
            if (!store_game_unlocked((int)$participantId, $roomGame)) {
                $pdo->rollBack();
                json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
            }
        }
        $settings = inv_settings(['settings_json' => $room['settings_json'] ?? null]);
        if ($gameKey === 'chess' && $settings['rated'] && !chess_rating_has_assessment($me)) {
            $pdo->rollBack();
            json_error('Bitte schätze zuerst deine Spielstärke ein (100–2000 Elo) – danach kannst du gewertete Partien annehmen.', 409);
        }
        $existing = db_row('SELECT id FROM multiplayer_matches WHERE room_id = ? FOR UPDATE', [(int)$inv['room_id']]);
        if ($existing) {
            $matchId = (int)$existing['id'];
        } else {
            $state = $gameKey === 'chess'
                ? json_encode(chess_initial_state($settings['time_control'], $settings['rated']), JSON_UNESCAPED_UNICODE)
                : ($gameKey === 'connect-four'
                    ? json_encode(cf_pvp_initial_state(), JSON_UNESCAPED_UNICODE)
                    : ($gameKey === 'reversi'
                        ? json_encode(rv_pvp_initial_state(), JSON_UNESCAPED_UNICODE)
                        : json_encode([
                        'board' => '.........',
                        'turn' => 'X',
                        'moves' => 0,
                        'last' => -1,
                        'awards' => [],
                    ], JSON_UNESCAPED_UNICODE)));
            $pdo->prepare('INSERT INTO multiplayer_matches (room_id, game_id, status, state, created_at)
                           VALUES (?, ?, "active", ?, NOW())')
                ->execute([(int)$inv['room_id'], (int)$room['game_id'], $state]);
            $matchId = (int)$pdo->lastInsertId();
        }

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] invites/accept: ' . $e->getMessage());
        json_error('Einladung konnte nicht angenommen werden.', 500);
    }

    json_out([
        'ok' => true,
        'match_id' => $matchId,
        'game_key' => $gameKey,
        'url' => match_url($gameKey, $matchId),
        'message' => 'Partie gestartet!',
        'time_control' => $settings['time_control'],
        'rated' => $settings['rated'],
    ]);
}

// Einladung ablehnen
if ($action === 'decline') {
    $invId = validate_int($input['invitation_id'] ?? null, 1, 9223372036854775807, 'Einladung');

    $inv = db_row('SELECT * FROM game_invitations WHERE id = ?', [$invId]);
    if (!$inv || (int)$inv['to_user'] !== $me || $inv['status'] !== 'pending') {
        json_error('Einladung nicht gefunden oder bereits beantwortet.', 404);
    }
    dbq('UPDATE game_invitations SET status = "declined", responded_at = NOW() WHERE id = ?', [$invId]);
    dbq('UPDATE game_rooms SET status = "cancelled" WHERE id = ? AND status = "waiting"', [(int)$inv['room_id']]);

    json_out(['ok' => true, 'message' => 'Einladung abgelehnt.']);
}

// Eigene Herausforderung zurückziehen
// (Hinweis: ENUM von game_invitations enthält kein "cancelled" – wir nutzen "declined";
//  der zugehörige Raum wird auf "cancelled" gesetzt.)
if ($action === 'cancel') {
    $invId = validate_int($input['invitation_id'] ?? null, 1, 9223372036854775807, 'Einladung');

    $inv = db_row('SELECT * FROM game_invitations WHERE id = ?', [$invId]);
    if (!$inv || (int)$inv['from_user'] !== $me || $inv['status'] !== 'pending') {
        json_error('Herausforderung nicht gefunden oder bereits beantwortet.', 404);
    }
    dbq('UPDATE game_invitations SET status = "declined", responded_at = NOW() WHERE id = ?', [$invId]);
    dbq('UPDATE game_rooms SET status = "cancelled" WHERE id = ? AND status = "waiting"', [(int)$inv['room_id']]);

    json_out(['ok' => true, 'message' => 'Herausforderung zurückgezogen.']);
}

json_error('Unbekannte Aktion.');
