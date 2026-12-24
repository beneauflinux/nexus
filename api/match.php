<?php
/** API: 1v1-Partien – Zustand laden, Zug machen, Aufgeben, Remis.
 *
 *  GET  ?action=state&match_id=…  → kompletter Partie-Zustand (Polling ~2,5 s)
 *  POST action=move               → Tic-Tac-Toe: { cell }
 *                                   Schach: { from, to, promo? }  (z. B. "e2","e4")
 *  POST action=resign             → { match_id }         aufgeben → Gegner gewinnt
 *  POST action=draw               → { match_id, response: offer|accept|decline }
 *
 *  Der Spielzustand liegt serverseitig in multiplayer_matches.state (JSON).
 *  Beim Schach prüft includes/chess.php jeden Zug vollständig (Rochade,
 *  en passant, Umwandlung, Matt/Patt/Remis). JavaScript sendet nur Ziele.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/chess.php';
require_once __DIR__ . '/../includes/connect_four.php';
require_once __DIR__ . '/../includes/reversi.php';
require_once __DIR__ . '/../includes/multiplayer.php';

header('Content-Type: application/json; charset=utf-8');
require_login();

$user = current_user();
$me = (int)$user['id'];

/** Alle 8 Gewinnlinien von Tic-Tac-Toe. */
function ttt_lines(): array
{
    return [[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]];
}

/** Partie laden und Teilnahme prüfen. $forUpdate = innerhalb einer Transaktion sperren. */
function load_participant_match(int $matchId, int $me, bool $forUpdate = false): array
{
    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT m.*, r.host_id, r.game_id, g.game_key, g.name AS game_name
           FROM multiplayer_matches m
           JOIN game_rooms r ON r.id = m.room_id
           JOIN games g ON g.id = r.game_id
          WHERE m.id = ?' . ($forUpdate ? ' FOR UPDATE' : '')
    );
    $stmt->execute([$matchId]);
    $m = $stmt->fetch();
    if (!$m) json_error('Partie nicht gefunden.', 404);

    $isHost = (int)$m['host_id'] === $me;
    if (!$isHost) {
        $part = db_row('SELECT id FROM game_participants WHERE room_id = ? AND user_id = ?', [(int)$m['room_id'], $me]);
        if (!$part) json_error('Du nimmst nicht an dieser Partie teil.', 403);
    }
    $m['is_host'] = $isHost;
    $m['my_symbol'] = $isHost ? 'X' : 'O';          // Tic-Tac-Toe
    $m['my_color'] = $isHost ? 'w' : 'b';           // Schach (Host = Weiß)
    return $m;
}

/** Zustand-JSON dekodieren (mit spielspezifischem Fallback). */
function match_state(array $m): array
{
    $s = json_decode((string)($m['state'] ?? ''), true);
    if (!is_array($s)) $s = [];
    if (($m['game_key'] ?? '') === 'chess') {
        return array_merge(chess_initial_state(), $s);
    }
    if (($m['game_key'] ?? '') === 'connect-four') {
        return array_merge(cf_pvp_initial_state(), $s);
    }
    if (($m['game_key'] ?? '') === 'reversi') {
        return array_merge(rv_pvp_initial_state(), $s);
    }
    return array_merge([
        'board' => '.........',
        'turn' => 'X',
        'moves' => 0,
        'last' => -1,
        'awards' => [],
    ], $s);
}

/** Öffentliche Nutzerdaten (identische Preset-Logik wie api/friends.php). */
function match_public_user(array $row, array $miniShowcase = [], array $nameCosmetics = []): array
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
        'title' => (string)($nameCosmetics['title'] ?? ''),
        'name_effect' => (string)($nameCosmetics['name_effect'] ?? ''),
        'mini_showcase' => mini_showcase_payload($miniShowcase, (string)$row['username']),
    ];
}

/** Beide Spieler einer Partie laden (Tic-Tac-Toe: X/O, Schach: w/b). */
function match_players(array $m, ?int $viewerId = null): array
{
    $stmt = dbq(
        'SELECT u.id, u.username, u.avatar, u.last_seen, s.level, s.total_points
           FROM game_participants p
           JOIN users u ON u.id = p.user_id
      LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE p.room_id = ?',
        [(int)$m['room_id']]
    );
    $rows = $stmt->fetchAll();
    $showcases = mini_showcase_for_users(array_column($rows, 'id'), $viewerId);
    $nameCosmetics = store_name_cosmetics_for_users(array_column($rows, 'id'));
    $players = [];
    $chess = ($m['game_key'] ?? '') === 'chess';
    foreach ($rows as $row) {
        $isHost = (int)$row['id'] === (int)$m['host_id'];
        $key = $chess ? ($isHost ? 'w' : 'b') : ($isHost ? 'X' : 'O');
        $players[$key] = match_public_user(
            $row,
            $showcases[(int)$row['id']] ?? [],
            $nameCosmetics[(int)$row['id']] ?? []
        );
        $players[$key]['ratings'] = chess_ratings_public((int)$row['id']);
    }
    return $players;
}

/** Grunddaten einer Partie für das Frontend. */
function match_payload(array $m, int $me): array
{
    $state = match_state($m);
    $players = match_players($m, $me);
    $active = $m['status'] === 'active';
    $chess = ($m['game_key'] ?? '') === 'chess';

    $opponentId = null;
    foreach ($players as $p) {
        if ((int)$p['id'] !== $me) $opponentId = (int)$p['id'];
    }

    $payload = [
        'id' => (int)$m['id'],
        'status' => $m['status'],
        'game_key' => $m['game_key'],
        'game_name' => $m['game_name'],
        'my_symbol' => $m['my_symbol'],
        'winner_user_id' => $m['winner_user_id'] !== null ? (int)$m['winner_user_id'] : null,
        'awards' => is_array($state['awards'] ?? null) ? $state['awards'] : [],
        'players' => $players,
        'opponent_id' => $opponentId,
        'result' => $state['result'] ?? null,
        'result_reason' => $state['result_reason'] ?? null,
        'result_text' => $state['result_text'] ?? null,
    ];

    if ($chess) {
        $pos = chess_parse_fen((string)$state['fen']);
        $last = $state['last'] ?? null;
        $tc = is_array($state['time_control'] ?? null) ? $state['time_control'] : null;
        $payload += [
            'fen' => (string)$state['fen'],
            'moves' => is_array($state['moves']) ? $state['moves'] : [],
            'last' => is_array($last) ? [
                'from' => chess_square_index((string)$last['from']),
                'to' => chess_square_index((string)$last['to']),
            ] : null,
            'my_color' => $m['my_color'],
            'turn' => $active ? $pos['turn'] : null,
            'my_turn' => $active && $pos['turn'] === $m['my_color'],
            'in_check' => $active ? chess_in_check($pos) : false,
            'draw_offer' => isset($state['draw_offer']) && $state['draw_offer'] !== null ? (int)$state['draw_offer'] : null,
            'time_control' => $tc,
            'rated' => !empty($state['rated']),
            'clock' => chess_clock_view($state),
            'elo' => is_array($state['elo'] ?? null) ? $state['elo'] : [],
            'my_ratings' => chess_ratings_public($me),
        ];
    } elseif (($m['game_key'] ?? '') === 'connect-four') {
        $payload += [
            'board' => (string)$state['board'],
            'turn' => $active ? $state['turn'] : null,
            'moves' => (int)$state['moves'],
            'last' => isset($state['last']) ? (int)$state['last'] : null,
            'win_line' => is_array($state['win_line'] ?? null) ? $state['win_line'] : null,
            'my_turn' => $active && $state['turn'] === $m['my_symbol'],
        ];
    } elseif (($m['game_key'] ?? '') === 'reversi') {
        $boardStr = (string)$state['board'];
        $board = rv_board_parse($boardStr);
        $payload += [
            'board'  => $boardStr,
            'turn'   => $active ? $state['turn'] : null,
            'moves'  => (int)$state['moves'],
            'last'   => isset($state['last']) ? (int)$state['last'] : null,
            'flips'  => is_array($state['flips'] ?? null) ? $state['flips'] : [],
            'pass'   => $state['pass'] ?? null,
            'winner' => $state['winner'] ?? null,
            'counts' => rv_counts($board),
            'legal'  => ($active && $state['turn'] === $m['my_symbol'])
                ? rv_legal_moves($board, (string)$m['my_symbol'])
                : [],
            'my_turn' => $active && $state['turn'] === $m['my_symbol'],
        ];
    } else {
        $payload += [
            'board' => (string)$state['board'],
            'turn' => $active ? $state['turn'] : null,
            'moves' => (int)$state['moves'],
            'last' => (int)$state['last'],
            'my_turn' => $active && $state['turn'] === $m['my_symbol'],
        ];
    }
    return $payload;
}

/** Partie beenden: Status + Teilnehmer-Ergebnisse (in Transaktion). */
function finish_match(PDO $pdo, array $m, string $stateJson, ?int $winnerUserId): void
{
    $pdo->prepare('UPDATE multiplayer_matches
                      SET state = ?, status = "finished", winner_user_id = ?, finished_at = NOW()
                    WHERE id = ?')
        ->execute([$stateJson, $winnerUserId, (int)$m['id']]);

    $participants = dbq('SELECT user_id FROM game_participants WHERE room_id = ?', [(int)$m['room_id']]);
    foreach ($participants as $p) {
        $uid = (int)$p['user_id'];
        if ($winnerUserId === null) {
            $result = 'draw';
        } else {
            $result = $uid === $winnerUserId ? 'win' : 'loss';
        }
        $pdo->prepare('UPDATE game_participants SET result = ? WHERE room_id = ? AND user_id = ?')
            ->execute([$result, (int)$m['room_id'], $uid]);
    }
}

/**
 * Schach-Partie abschließen: State anreichern, Punkte vergeben, Match beenden.
 * Muss in einer laufenden Transaktion aufgerufen werden.
 */
function finish_chess_match(PDO $pdo, array $m, array $state, ?int $winnerUserId, string $reason): void
{
    $result = $reason === 'checkmate'
        ? ($state['_result'] ?? null)
        : ($winnerUserId === null ? '1/2-1/2' : (($winnerUserId === (int)$m['host_id']) ? '1-0' : '0-1'));

    $state['result_reason'] = $reason;
    $state['result'] = $result;
    $state['result_text'] = chess_reason_text($reason);
    $state['draw_offer'] = null;
    if (isset($state['clock']) && is_array($state['clock'])) {
        $state['clock']['running'] = null;
    }

    // Elo nur bei gewerteten Partien (nicht bei Freundschaftsspielen).
    $state['elo'] = chess_apply_match_ratings($pdo, $m, $state, $winnerUserId);

    $ids = array_map(static function ($r) {
        return (int)$r['user_id'];
    }, dbq('SELECT user_id FROM game_participants WHERE room_id = ?', [(int)$m['room_id']])->fetchAll());

    // Sonderzüge je Farbe (Bitmaske) für die Schach-Achievements
    $flagColor = is_array($state['flags'] ?? null) ? $state['flags'] : [];
    $hostId = (int)$m['host_id'];
    $auxByUser = [];
    foreach ($ids as $uid) {
        $color = $uid === $hostId ? 'w' : 'b';
        $auxByUser[$uid] = (int)($flagColor[$color] ?? 0);
    }

    $meta = [
        'record'      => true,
        'difficulty'  => 'medium',
        'aux_by_user' => $auxByUser,
        'detail'      => [
            'reason' => $reason,
            'moves'  => count($state['moves'] ?? []),
            'rated'  => !empty($state['rated']),
            'time_control' => is_array($state['time_control'] ?? null) ? $state['time_control'] : null,
        ],
    ];

    $awards = award_multiplayer_result($pdo, (int)$m['game_id'], $m['game_key'], $m['game_name'], $ids, $winnerUserId, $meta);
    $state['awards'] = $awards;
    unset($state['_result']);

    finish_match($pdo, $m, json_encode($state, JSON_UNESCAPED_UNICODE), $winnerUserId);
}

/**
 * Zeitablauf verbuchen. Bei unzureichendem Material des Gegners ist es Remis.
 */
function finish_chess_timeout(PDO $pdo, array $m, array $state, string $flaggedColor): void
{
    $pos = chess_parse_fen((string)$state['fen']);
    $winnerColor = chess_other($flaggedColor);
    $winnerUserId = null;

    if (chess_has_mating_material($pos, $winnerColor)) {
        $winnerUserId = $winnerColor === 'w'
            ? (int)$m['host_id']
            : (int)db_val(
                'SELECT user_id FROM game_participants WHERE room_id = ? AND user_id <> ?',
                [(int)$m['room_id'], (int)$m['host_id']]
            );
    }

    finish_chess_match($pdo, $m, $state, $winnerUserId, 'timeout');
}

/** Lazy-Timeout: prüft die Uhr und beendet die Partie bei Bedarf. */
function settle_chess_timeout(int $matchId, int $me): bool
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $m = load_participant_match($matchId, $me, true);
        if (($m['game_key'] ?? '') !== 'chess' || $m['status'] !== 'active') {
            $pdo->rollBack();
            return false;
        }
        $state = match_state($m);
        if (empty($state['clock'])) {
            $pdo->rollBack();
            return false;
        }
        $flag = chess_clock_check($state);
        if ($flag === null) {
            $pdo->rollBack();
            return false;
        }
        finish_chess_timeout($pdo, $m, $state, $flag);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] chess timeout: ' . $e->getMessage());
        return false;
    }
}

$action = $_GET['action'] ?? '';
$input = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    if (!$action) $action = (string)($input['action'] ?? '');
}

// ------------------------------------------------------------ GET: state
if ($action === 'state' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $matchId = validate_int($_GET['match_id'] ?? null, 1, 9223372036854775807, 'Partie');
    $m = load_participant_match($matchId, $me);
    $chess = ($m['game_key'] ?? '') === 'chess';

    // Uhr zuerst prüfen (auch ohne Zug/Request eines Spielers).
    if ($chess && $m['status'] === 'active' && settle_chess_timeout($matchId, $me)) {
        $m = load_participant_match($matchId, $me);
    }

    if ($m['status'] === 'active') {
        $state = match_state($m);
        // Verwaiste Partien (kein Zug mehr) beenden, damit sie nicht ewig laufen.
        if (mp_match_is_stale((string)$m['game_key'], $state, (string)$m['created_at'])) {
            dbq('UPDATE multiplayer_matches SET state = ?, status = "aborted", finished_at = NOW() WHERE id = ? AND status = "active"',
                [json_encode(mp_aborted_state($state), JSON_UNESCAPED_UNICODE), (int)$m['id']]);
            $m['status'] = 'aborted';
        }
    }

    json_out(['ok' => true, 'match' => match_payload($m, $me)]);
}

// ------------------------------------------------------------ POST-Aktionen
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Nur POST für diese Aktion erlaubt.', 405);
}
csrf_check();

// ---------------------------------------------------------------- Tic-Tac-Toe
if ($action === 'move' && ($m0 = load_participant_match(validate_int($input['match_id'] ?? null, 1, 9223372036854775807, 'Partie'), $me))
    && ($m0['game_key'] ?? '') === 'tic-tac-toe') {
    $m = $m0;
    if ($m['status'] !== 'active') json_error('Diese Partie ist bereits beendet.', 409);
    $cell = validate_int($input['cell'] ?? null, 0, 8, 'Feld');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $m = load_participant_match((int)$m['id'], $me, true);
        if ($m['status'] !== 'active') {
            $pdo->rollBack();
            json_error('Diese Partie ist bereits beendet.', 409);
        }

        $state = match_state($m);
        $board = str_split((string)$state['board']);
        if (count($board) !== 9) {
            $pdo->rollBack();
            json_error('Partie-Zustand beschädigt.', 500);
        }
        if (($state['turn'] ?? '') !== $m['my_symbol']) {
            $pdo->rollBack();
            json_error('Nicht dein Zug.', 409);
        }
        if ($board[$cell] !== '.') {
            $pdo->rollBack();
            json_error('Dieses Feld ist bereits belegt.');
        }

        $mySymbol = $m['my_symbol'];
        $board[$cell] = $mySymbol;
        $state['board'] = implode('', $board);
        $state['moves'] = (int)$state['moves'] + 1;
        $state['last'] = $cell;
        $state['updated_at'] = time();

        $winnerSymbol = null;
        $winLine = null;
        foreach (ttt_lines() as $line) {
            if ($board[$line[0]] !== '.' && $board[$line[0]] === $board[$line[1]] && $board[$line[0]] === $board[$line[2]]) {
                $winnerSymbol = $board[$line[0]];
                $winLine = $line;
                break;
            }
        }
        $isDraw = $winnerSymbol === null && $state['moves'] >= 9;

        if ($winnerSymbol === null && !$isDraw) {
            $state['turn'] = $mySymbol === 'X' ? 'O' : 'X';
            $pdo->prepare('UPDATE multiplayer_matches SET state = ? WHERE id = ?')
                ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$m['id']]);
            $pdo->commit();

            $fresh = load_participant_match((int)$m['id'], $me);
            json_out(['ok' => true, 'match' => match_payload($fresh, $me)]);
        }

        $opponentId = (int)db_val(
            'SELECT user_id FROM game_participants WHERE room_id = ? AND user_id <> ?',
            [(int)$m['room_id'], $me]
        );
        $hostId = (int)$m['host_id'];
        $winnerUserId = null;
        if ($winnerSymbol !== null) {
            $winnerUserId = $winnerSymbol === 'X' ? $hostId : $opponentId;
        }

        $awards = award_multiplayer_result($pdo, (int)$m['game_id'], $m['game_key'], $m['game_name'], [$me, $opponentId], $winnerUserId);
        $state['awards'] = $awards;
        $state['turn'] = null;

        finish_match($pdo, $m, json_encode($state, JSON_UNESCAPED_UNICODE), $winnerUserId);
        $pdo->commit();

        $fresh = load_participant_match((int)$m['id'], $me);
        json_out([
            'ok' => true,
            'match' => match_payload($fresh, $me),
            'awarded' => $awards[$me] ?? null,
            'win_line' => $winLine,
        ]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] match/move: ' . $e->getMessage());
        json_error('Zug konnte nicht verarbeitet werden.', 500);
    }
}

// -------------------------------------------------------------- Vier gewinnt
if ($action === 'move' && ($m0 = load_participant_match(validate_int($input['match_id'] ?? null, 1, 9223372036854775807, 'Partie'), $me))
    && ($m0['game_key'] ?? '') === 'connect-four') {
    $column = validate_int($input['column'] ?? null, 0, CF_COLS - 1, 'Spalte');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $m = load_participant_match((int)$m0['id'], $me, true);
        if ($m['status'] !== 'active') {
            $pdo->rollBack();
            json_error('Diese Partie ist bereits beendet.', 409);
        }

        $state = match_state($m);
        $board = cf_board_parse((string)$state['board']);
        if (($state['turn'] ?? '') !== $m['my_symbol']) {
            $pdo->rollBack();
            json_error('Nicht dein Zug.', 409);
        }

        $idx = cf_drop($board, $column, (string)$m['my_symbol']);
        if ($idx < 0) {
            $pdo->rollBack();
            json_error('Diese Spalte ist voll.', 409);
        }

        $state['board'] = cf_board_string($board);
        $state['moves'] = (int)$state['moves'] + 1;
        $state['last'] = $idx;
        $state['updated_at'] = time();

        $win = cf_winning_line($board);
        $boardFull = !cf_free_columns($board);

        // Noch kein Ende: nur Zugrecht wechseln.
        if ($win === null && !$boardFull) {
            $state['turn'] = $m['my_symbol'] === 'X' ? 'O' : 'X';
            $pdo->prepare('UPDATE multiplayer_matches SET state = ? WHERE id = ?')
                ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$m['id']]);
            $pdo->commit();

            $fresh = load_participant_match((int)$m['id'], $me);
            json_out(['ok' => true, 'match' => match_payload($fresh, $me)]);
        }

        $opponentId = (int)db_val(
            'SELECT user_id FROM game_participants WHERE room_id = ? AND user_id <> ?',
            [(int)$m['room_id'], $me]
        );

        $winnerUserId = null;
        if ($win !== null) {
            $winnerUserId = $win['symbol'] === 'X' ? (int)$m['host_id'] : $opponentId;
            $state['win_line'] = $win['line'];
        }

        $awards = award_multiplayer_result($pdo, (int)$m['game_id'], $m['game_key'], $m['game_name'], [$me, $opponentId], $winnerUserId);
        $state['awards'] = $awards;
        $state['turn'] = null;

        finish_match($pdo, $m, json_encode($state, JSON_UNESCAPED_UNICODE), $winnerUserId);
        $pdo->commit();

        $fresh = load_participant_match((int)$m['id'], $me);
        json_out([
            'ok' => true,
            'match' => match_payload($fresh, $me),
            'awarded' => $awards[$me] ?? null,
        ]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] match/connect-four: ' . $e->getMessage());
        json_error('Zug konnte nicht verarbeitet werden.', 500);
    }
}

// -------------------------------------------------------------- Reversi
if ($action === 'move' && ($m0 = load_participant_match(validate_int($input['match_id'] ?? null, 1, 9223372036854775807, 'Partie'), $me))
    && ($m0['game_key'] ?? '') === 'reversi') {
    $cell = validate_int($input['cell'] ?? null, 0, RV_CELLS - 1, 'Feld');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $m = load_participant_match((int)$m0['id'], $me, true);
        if ($m['status'] !== 'active') {
            $pdo->rollBack();
            json_error('Diese Partie ist bereits beendet.', 409);
        }

        $state = match_state($m);
        $mySymbol = (string)$m['my_symbol'];
        $board = rv_board_parse((string)$state['board']);
        if (($state['turn'] ?? '') !== $mySymbol) {
            $pdo->rollBack();
            json_error('Nicht dein Zug.', 409);
        }

        $flips = rv_apply_move($board, $cell, $mySymbol);
        if (!$flips) {
            $pdo->rollBack();
            json_error('Dieses Feld ist nicht spielbar.', 409);
        }

        $state['board'] = rv_board_string($board);
        $state['moves'] = (int)$state['moves'] + 1;
        $state['last'] = $cell;
        $state['flips'] = $flips;
        $state['updated_at'] = time();

        // Aussetzen: Kann der Gegner nicht ziehen, bleibt die ziehende Seite
        // am Zug; kann niemand mehr ziehen, ist die Partie beendet.
        $oppSymbol = rv_opponent($mySymbol);
        $state['pass'] = null;
        if (rv_legal_moves($board, $oppSymbol)) {
            $state['turn'] = $oppSymbol;
        } elseif (rv_legal_moves($board, $mySymbol)) {
            $state['turn'] = $mySymbol;
            $state['pass'] = $oppSymbol;
        } else {
            $state['turn'] = null;
        }

        if ($state['turn'] !== null) {
            $pdo->prepare('UPDATE multiplayer_matches SET state = ? WHERE id = ?')
                ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$m['id']]);
            $pdo->commit();

            $fresh = load_participant_match((int)$m['id'], $me);
            json_out(['ok' => true, 'match' => match_payload($fresh, $me)]);
        }

        $winnerSymbol = rv_winner($board);
        $state['winner'] = $winnerSymbol;

        // X gehört immer dem Host – unabhängig davon, wer den letzten Zug machte.
        $hostId = (int)$m['host_id'];
        $guestId = (int)db_val(
            'SELECT user_id FROM game_participants WHERE room_id = ? AND user_id <> ?',
            [(int)$m['room_id'], $hostId]
        );
        $opponentId = $me === $hostId ? $guestId : $hostId;
        $winnerUserId = $winnerSymbol === 'draw'
            ? null
            : ($winnerSymbol === 'X' ? $hostId : $guestId);

        $awards = award_multiplayer_result($pdo, (int)$m['game_id'], $m['game_key'], $m['game_name'], [$me, $opponentId], $winnerUserId);
        $state['awards'] = $awards;

        finish_match($pdo, $m, json_encode($state, JSON_UNESCAPED_UNICODE), $winnerUserId);
        $pdo->commit();

        $fresh = load_participant_match((int)$m['id'], $me);
        json_out([
            'ok' => true,
            'match' => match_payload($fresh, $me),
            'awarded' => $awards[$me] ?? null,
        ]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] match/reversi: ' . $e->getMessage());
        json_error('Zug konnte nicht verarbeitet werden.', 500);
    }
}

// ------------------------------------------------------------------- Schach
if ($action === 'move' && ($m0 = load_participant_match(validate_int($input['match_id'] ?? null, 1, 9223372036854775807, 'Partie'), $me))
    && ($m0['game_key'] ?? '') === 'chess') {

    $from = chess_square_index((string)($input['from'] ?? ''));
    $to = chess_square_index((string)($input['to'] ?? ''));
    if ($from < 0 || $to < 0) json_error('Ungültiges Zielfeld.');
    $promo = isset($input['promo']) && $input['promo'] !== null ? strtoupper(substr((string)$input['promo'], 0, 1)) : null;
    if ($promo !== null && !in_array($promo, ['Q', 'R', 'B', 'N'], true)) $promo = null;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $m = load_participant_match((int)$m0['id'], $me, true);
        if ($m['status'] !== 'active') {
            $pdo->rollBack();
            json_error('Diese Partie ist bereits beendet.', 409);
        }

        $state = match_state($m);
        $pos = chess_parse_fen((string)$state['fen']);
        if ($pos['turn'] !== $m['my_color']) {
            $pdo->rollBack();
            json_error('Nicht dein Zug.', 409);
        }

        // Ist die eigene Uhr schon abgelaufen? Dann die Partie sofort beenden.
        $flagged = chess_clock_check($state);
        if ($flagged !== null) {
            finish_chess_timeout($pdo, $m, $state, $flagged);
            $pdo->commit();
            $fresh = load_participant_match((int)$m['id'], $me);
            json_out(['ok' => true, 'match' => match_payload($fresh, $me)]);
        }

        $move = chess_find_move($pos, $from, $to, $promo);
        if (!$move) {
            $pdo->rollBack();
            json_error('Dieser Zug ist nicht erlaubt.', 422);
        }

        $next = chess_apply($pos, $move);
        $state['fen'] = chess_to_fen($next);
        $state['moves'][] = chess_move_record($move);
        $state['last'] = ['from' => chess_square_name($from), 'to' => chess_square_name($to)];
        $state['keys'][] = chess_position_key($next);
        $state['draw_offer'] = null;
        $state['updated_at'] = time();

        // Uhr: Zeit abbuchen, Inkrement geben, Gegner am Zug.
        $clockFlag = chess_clock_apply_move($state, $m['my_color']);
        if ($clockFlag !== null) {
            finish_chess_timeout($pdo, $m, $state, $clockFlag);
            $pdo->commit();
            $fresh = load_participant_match((int)$m['id'], $me);
            json_out(['ok' => true, 'match' => match_payload($fresh, $me)]);
        }

        // Sonderzüge je Farbe mitschreiben (für die Schach-Achievements)
        $flags = is_array($state['flags'] ?? null) ? $state['flags'] : ['w' => 0, 'b' => 0];
        $mine = $m['my_color'];
        if (!empty($move['ep'])) $flags[$mine] = (int)($flags[$mine] ?? 0) | 1;
        if (!empty($move['castle'])) $flags[$mine] = (int)($flags[$mine] ?? 0) | 2;
        if (!empty($move['promotion'])) $flags[$mine] = (int)($flags[$mine] ?? 0) | 4;
        $state['flags'] = $flags;

        $status = chess_status($next, $state['keys']);
        if (!$status['over']) {
            $pdo->prepare('UPDATE multiplayer_matches SET state = ? WHERE id = ?')
                ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$m['id']]);
            $pdo->commit();

            $fresh = load_participant_match((int)$m['id'], $me);
            json_out(['ok' => true, 'match' => match_payload($fresh, $me)]);
        }

        // Partie beenden
        $winnerUserId = null;
        if ($status['winner'] !== null) {
            $winnerUserId = $status['winner'] === 'w' ? (int)$m['host_id'] : (int)db_val(
                'SELECT user_id FROM game_participants WHERE room_id = ? AND user_id <> ?',
                [(int)$m['room_id'], (int)$m['host_id']]
            );
        }
        $state['_result'] = $status['result'];

        // Matt-Flag für den Sieger (Achievement "Sieg durch Schachmatt")
        if ($status['reason'] === 'checkmate' && $status['winner'] !== null) {
            $f = is_array($state['flags'] ?? null) ? $state['flags'] : ['w' => 0, 'b' => 0];
            $f[$status['winner']] = (int)($f[$status['winner']] ?? 0) | 8;
            $state['flags'] = $f;
        }

        finish_chess_match($pdo, $m, $state, $winnerUserId, $status['reason']);
        $pdo->commit();

        $fresh = load_participant_match((int)$m['id'], $me);
        json_out(['ok' => true, 'match' => match_payload($fresh, $me), 'awarded' => null]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] match/chess-move: ' . $e->getMessage());
        json_error('Zug konnte nicht verarbeitet werden.', 500);
    }
}

// --------------------------------------------------------------- Remis-Angebot
if ($action === 'draw') {
    $matchId = validate_int($input['match_id'] ?? null, 1, 9223372036854775807, 'Partie');
    $response = (string)($input['response'] ?? '');
    if (!in_array($response, ['offer', 'accept', 'decline'], true)) json_error('Ungültige Remis-Aktion.');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $m = load_participant_match($matchId, $me, true);
        if (($m['game_key'] ?? '') !== 'chess') {
            $pdo->rollBack();
            json_error('Remis-Angebote gibt es nur im Schach.', 400);
        }
        if ($m['status'] !== 'active') {
            $pdo->rollBack();
            json_error('Diese Partie ist bereits beendet.', 409);
        }

        $state = match_state($m);
        $offer = isset($state['draw_offer']) && $state['draw_offer'] !== null ? (int)$state['draw_offer'] : null;

        if ($response === 'offer') {
            if ($offer !== null) {
                $pdo->rollBack();
                json_error('Es liegt bereits ein Remis-Angebot vor.', 409);
            }
            $state['draw_offer'] = $me;
            $state['updated_at'] = time();
            $pdo->prepare('UPDATE multiplayer_matches SET state = ? WHERE id = ?')
                ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$m['id']]);
            $pdo->commit();
            json_out(['ok' => true, 'match' => match_payload(load_participant_match($matchId, $me), $me)]);
        }

        if ($response === 'decline') {
            if ($offer === null || $offer === $me) {
                $pdo->rollBack();
                json_error('Kein offenes Remis-Angebot des Gegners.', 409);
            }
            $state['draw_offer'] = null;
            $state['updated_at'] = time();
            $pdo->prepare('UPDATE multiplayer_matches SET state = ? WHERE id = ?')
                ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), (int)$m['id']]);
            $pdo->commit();
            json_out(['ok' => true, 'match' => match_payload(load_participant_match($matchId, $me), $me)]);
        }

        // accept
        if ($offer === null || $offer === $me) {
            $pdo->rollBack();
            json_error('Kein offenes Remis-Angebot des Gegners.', 409);
        }

        finish_chess_match($pdo, $m, $state, null, 'draw');
        $pdo->commit();
        json_out(['ok' => true, 'match' => match_payload(load_participant_match($matchId, $me), $me)]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] match/draw: ' . $e->getMessage());
        json_error('Remis-Angebot fehlgeschlagen.', 500);
    }
}

// Aufgeben
if ($action === 'resign') {
    $matchId = validate_int($input['match_id'] ?? null, 1, 9223372036854775807, 'Partie');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $m = load_participant_match($matchId, $me, true);
        if ($m['status'] !== 'active') {
            $pdo->rollBack();
            json_error('Diese Partie ist bereits beendet.', 409);
        }

        $opponentId = (int)db_val(
            'SELECT user_id FROM game_participants WHERE room_id = ? AND user_id <> ?',
            [(int)$m['room_id'], $me]
        );

        $state = match_state($m);
        if (($m['game_key'] ?? '') === 'chess') {
            finish_chess_match($pdo, $m, $state, $opponentId, 'resign');
        } else {
            $awards = award_multiplayer_result($pdo, (int)$m['game_id'], $m['game_key'], $m['game_name'], [$me, $opponentId], $opponentId);
            $state['awards'] = $awards;
            $state['turn'] = null;
            finish_match($pdo, $m, json_encode($state, JSON_UNESCAPED_UNICODE), $opponentId);
        }
        $pdo->commit();

        $fresh = load_participant_match($matchId, $me);
        json_out(['ok' => true, 'match' => match_payload($fresh, $me)]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] match/resign: ' . $e->getMessage());
        json_error('Aufgeben fehlgeschlagen.', 500);
    }
}

json_error('Unbekannte Aktion.');
