<?php
/**
 * Gemeinsame 1v1-Spielwahl für Profil und Freundesliste.
 * ============================================================================
 * Beide Einstiege zeigen dieselben vier Spiele und öffnen denselben Dialog
 * (assets/js/versus-picker.js). Die Freischaltungen beider Spieler werden hier
 * geprüft, damit gesperrte Spiele gar nicht erst als Einladung rausgehen.
 */

/** Spiele, die 1v1-Herausforderungen unterstützen (Reihenfolge = Anzeige). */
function versus_pick_keys(): array
{
    return ['tic-tac-toe', 'chess', 'connect-four', 'reversi'];
}

/**
 * Spielwahl-Daten für eine Herausforderung von $meId an $otherId.
 *
 * @return array<int, array{key:string,name:string,art:string,meta:string,rated:bool,available:bool,reason:string}>
 */
function versus_pick_games(int $meId, int $otherId, string $otherName = ''): array
{
    $keys = versus_pick_keys();
    $rows = dbq(
        'SELECT * FROM games
          WHERE is_active = 1 AND game_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')
          ORDER BY sort_order',
        $keys
    )->fetchAll();

    // Gewertetes Schach nur, wenn beide eine Elo-Schätzung haben – sonst
    // scheitert die Annahme beim Mitspieler am Elo-Gate der Einladungs-API.
    $chessRated = chess_rating_has_assessment($meId) && chess_rating_has_assessment($otherId);

    $name = $otherName !== '' ? $otherName : 'Dein Mitspieler';
    $out = [];
    foreach ($rows as $game) {
        $mine = store_game_unlocked($meId, $game);
        $theirs = store_game_unlocked($otherId, $game);
        $meta = (string)$game['category'];
        if ($game['game_key'] === 'chess') {
            $meta = '5 Min + 3 Sek · ' . ($chessRated ? 'gewertet' : 'Freundschaftsspiel (Elo-Schätzung fehlt)');
        }
        $out[] = [
            'key'       => (string)$game['game_key'],
            'name'      => (string)$game['name'],
            'art'       => game_art((string)$game['cover_key']),
            'meta'      => $meta,
            'rated'     => $game['game_key'] === 'chess' && $chessRated,
            'available' => $mine && $theirs,
            'reason'    => !$mine
                ? 'Du hast dieses Spiel noch nicht freigeschaltet.'
                : $name . ' hat dieses Spiel noch nicht freigeschaltet.',
        ];
    }
    return $out;
}

/**
 * Einmaliger Dialog. Das Ziel kommt aus dem auslösenden Button
 * (data-versus-pick="<user-id>" + data-versus-name="<username>").
 */
function versus_picker_modal(): string
{
    return '<div class="modal-backdrop" id="vs-picker" role="dialog" aria-modal="true" aria-labelledby="vs-picker-label" aria-hidden="true" inert>'
        . '<div class="modal-box challenge-picker-box">'
        . '<div class="profile-edit-head">'
        . '<div><h3 id="vs-picker-title">1v1 gegen <span class="vs-picker-opponent" data-vs-picker-opponent><span data-vs-picker-name>diesen Spieler</span></span></h3>'
        . '<span class="sr-only" id="vs-picker-label">1v1 gegen diesen Spieler</span>'
        . '<p class="text-muted" style="margin:4px 0 0; font-size:.88rem;">Wähle ein Spiel – die Herausforderung geht direkt an deinen Freund.</p></div>'
        . '<button type="button" class="btn btn-ghost btn-sm" data-vs-picker-close aria-label="Schließen">' . icon('close', 15) . '</button>'
        . '</div>'
        . '<div class="vs-pick-grid" id="vs-picker-grid" aria-live="polite"><p class="text-muted mb-0">Wird geladen…</p></div>'
        . '<div class="modal-actions">'
        . '<button type="button" class="btn btn-ghost" data-vs-picker-close>Abbrechen</button>'
        . '</div>'
        . '</div></div>';
}
