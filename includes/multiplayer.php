<?php
/**
 * Gemeinsame Regeln für laufende 1v1-Partien (multiplayer_matches).
 * ============================================================================
 * Eine Partie, in der niemand mehr zieht, darf nicht ewig "active" bleiben:
 * api/invites.php lehnt neue Herausforderungen ab, solange zwischen zwei
 * Spielern eine aktive Partie besteht. Ohne Verfallsregel wären zwei Freunde
 * nach einer angefangenen, aber verlassenen Partie dauerhaft gesperrt.
 *
 * Regeln:
 *   - ohne ersten Zug:        2 Stunden nach dem Spielstart
 *   - Schach mit Zügen:       1 Tag ohne Aktivität
 *   - sonst mit Zügen:        3 Tage ohne Aktivität
 *
 * "Aktivität" ist der Zeitpunkt des letzten Zuges (state.updated_at, von
 * api/match.php bei jedem Zug gesetzt); fehlt er, gilt der Spielstart.
 */

const MP_ABORT_NO_MOVES = 7200;      // 2 Stunden ohne ersten Zug
const MP_ABORT_CHESS    = 86400;     // Schach: 1 Tag ohne Zug
const MP_ABORT_DEFAULT  = 259200;    // sonst: 3 Tage ohne Zug

/** Inaktivitätsfrist einer angefangenen Partie in Sekunden. */
function mp_idle_timeout(string $gameKey): int
{
    return $gameKey === 'chess' ? MP_ABORT_CHESS : MP_ABORT_DEFAULT;
}

/** Zeitpunkt der letzten Aktivität (Zug, Remis-Angebot), sonst Spielstart. */
function mp_last_activity(array $state, ?string $createdAt): int
{
    $ts = (int)($state['updated_at'] ?? 0);
    if ($ts <= 0 && $createdAt) $ts = (int)strtotime($createdAt);
    return $ts;
}

/** Zugzahl aus dem Zustand (Schach: Halbzüge, sonst der Zähler). */
function mp_move_count(string $gameKey, array $state): int
{
    return $gameKey === 'chess' ? count($state['moves'] ?? []) : (int)($state['moves'] ?? 0);
}

/** Ist die Partie verwaist und soll abgebrochen werden? */
function mp_match_is_stale(string $gameKey, array $state, ?string $createdAt, ?int $moveCount = null): bool
{
    $moveCount = $moveCount ?? mp_move_count($gameKey, $state);
    $created = $createdAt ? (int)strtotime($createdAt) : 0;

    if ($moveCount === 0) {
        return $created > 0 && $created < time() - MP_ABORT_NO_MOVES;
    }

    $last = mp_last_activity($state, $createdAt);
    return $last > 0 && $last < time() - mp_idle_timeout($gameKey);
}

/** Zustand für den Abbruch markieren (gemeinsamer Text für alle Spiele). */
function mp_aborted_state(array $state): array
{
    $state['result_reason'] = 'aborted';
    $state['result_text'] = function_exists('chess_reason_text')
        ? chess_reason_text('aborted')
        : 'Partie abgebrochen';
    $state['turn'] = null;
    $state['draw_offer'] = null;
    return $state;
}

/**
 * Verwaiste Partien eines Spiels zwischen den genannten Spielern beenden.
 * Gibt die Anzahl abgebrochener Partien zurück.
 *
 * Wird vor dem Senden einer Herausforderung aufgerufen, damit eine verlassene
 * Partie nicht als Sperre wirkt.
 */
function mp_abort_stale_matches(int $gameId, array $userIds): int
{
    $userIds = array_values(array_unique(array_map('intval', $userIds)));
    if ($gameId <= 0 || !$userIds) return 0;

    $in = implode(', ', array_fill(0, count($userIds), '?'));
    $rows = dbq(
        'SELECT m.id, m.state, m.created_at, g.game_key
           FROM multiplayer_matches m
           JOIN game_rooms r ON r.id = m.room_id
           JOIN games g ON g.id = m.game_id
           JOIN game_participants p ON p.room_id = r.id
          WHERE m.status = "active" AND r.game_id = ? AND p.user_id IN (' . $in . ')
          GROUP BY m.id, m.state, m.created_at, g.game_key
         HAVING COUNT(DISTINCT p.user_id) = ' . count($userIds),
        array_merge([$gameId], $userIds)
    )->fetchAll();

    $upd = db()->prepare('UPDATE multiplayer_matches
                             SET state = ?, status = "aborted", finished_at = NOW()
                           WHERE id = ? AND status = "active"');

    $aborted = 0;
    foreach ($rows as $row) {
        $state = json_decode((string)$row['state'], true);
        if (!is_array($state)) continue;
        if (!mp_match_is_stale((string)$row['game_key'], $state, (string)$row['created_at'])) continue;

        $upd->execute([json_encode(mp_aborted_state($state), JSON_UNESCAPED_UNICODE), (int)$row['id']]);
        $aborted += $upd->rowCount();
    }
    return $aborted;
}
