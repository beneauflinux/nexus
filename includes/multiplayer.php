<?php
/**
 * Gemeinsame Regeln für laufende 1v1-Partien (multiplayer_matches).
 * ============================================================================
 * api/invites.php lehnt neue Herausforderungen ab, solange zwischen zwei
 * Spielern eine aktive Partie besteht. Ohne Verfallsregel wären zwei Freunde
 * nach einer angefangenen, aber verlassenen Partie dauerhaft gesperrt.
 *
 * Fristen: 2 Stunden ohne ersten Zug, Schach 1 Tag, sonst 3 Tage ohne Zug.
 * "Letzter Zug" ist state.updated_at (api/match.php setzt es bei jedem Zug);
 * fehlt es, gilt der Spielstart.
 */

const MP_ABORT_NO_MOVES = 7200;      // 2 Stunden ohne ersten Zug
const MP_ABORT_CHESS    = 86400;     // Schach: 1 Tag ohne Zug
const MP_ABORT_DEFAULT  = 259200;    // sonst: 3 Tage ohne Zug

/** Ist die Partie verwaist und soll abgebrochen werden? */
function mp_match_is_stale(string $gameKey, array $state, ?string $createdAt): bool
{
    $created = $createdAt ? (int)strtotime($createdAt) : 0;
    $moves = $gameKey === 'chess' ? count($state['moves'] ?? []) : (int)($state['moves'] ?? 0);

    if ($moves === 0) {
        return $created > 0 && $created < time() - MP_ABORT_NO_MOVES;
    }

    $last = (int)($state['updated_at'] ?? 0) ?: $created;
    return $last > 0 && $last < time() - ($gameKey === 'chess' ? MP_ABORT_CHESS : MP_ABORT_DEFAULT);
}

/** Zustand für den Abbruch markieren (gemeinsamer Text für alle Spiele). */
function mp_aborted_state(array $state): array
{
    $state['result_reason'] = 'aborted';
    $state['result_text'] = chess_reason_text('aborted');
    $state['turn'] = null;
    $state['draw_offer'] = null;
    return $state;
}

/**
 * Verwaiste Partien eines Spiels zwischen zwei Spielern beenden.
 * Wird vor dem Senden einer Herausforderung aufgerufen, damit eine verlassene
 * Partie nicht als Sperre wirkt. Gibt die Anzahl abgebrochener Partien zurück.
 */
function mp_abort_stale_matches(int $gameId, int $userA, int $userB): int
{
    if ($gameId <= 0 || $userA === $userB) return 0;

    $rows = dbq(
        'SELECT m.id, m.state, m.created_at, g.game_key
           FROM multiplayer_matches m
           JOIN game_rooms r ON r.id = m.room_id
           JOIN games g ON g.id = m.game_id
          WHERE m.status = "active" AND r.game_id = ?
            AND EXISTS (SELECT 1 FROM game_participants p WHERE p.room_id = r.id AND p.user_id = ?)
            AND EXISTS (SELECT 1 FROM game_participants q WHERE q.room_id = r.id AND q.user_id = ?)',
        [$gameId, $userA, $userB]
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
