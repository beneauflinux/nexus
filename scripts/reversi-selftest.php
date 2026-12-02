<?php
/**
 * NEXUS Arcade – Selbsttest für Reversi / Othello
 * ============================================================================
 * Prüft die Regel-Engine und die serverseitige Wertung ohne Browser und ohne
 * Datenbank:
 *
 *   1. Startstellung, erlaubte erste Züge, Umdrehen in alle Richtungen
 *   2. Aussetzen (Pass) und Partieende
 *   3. Komplette Partien gegen alle drei KI-Stufen (Zuginvarianten)
 *   4. Punktevergabe aus einer beendeten Serverstellung (Sieg, Remis)
 *
 * Aufruf:
 *   php scripts/reversi-selftest.php
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

$failures = 0;
$checks   = 0;

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

function section(string $title): void
{
    echo "\n{$title}\n";
}

// ---------------------------------------------------------------- Startstellung
section('Startstellung');

$initial = rv_initial_board();
$expectString = str_repeat('........', 3) . '...OX...' . '...XO...' . str_repeat('........', 3);

check(rv_board_string($initial) === $expectString, 'Brett entspricht der Standardstellung (d4/e4/d5/e5)');
check(rv_counts($initial) === ['X' => 2, 'O' => 2], 'je zwei Steine pro Seite');

$legalX = rv_legal_moves($initial, 'X');
sort($legalX);
check($legalX === [19, 26, 37, 44], 'vier erlaubte Eröffnungszüge für X', implode(',', $legalX));
$legalO = rv_legal_moves($initial, 'O');
check(count($legalO) === 4 && $legalO !== $legalX,
    'Startstellung ist gespiegelt – auch O hat vier Züge', implode(',', $legalO));
check(!rv_game_over($initial), 'Startstellung ist nicht beendet');

// ---------------------------------------------------------------- Züge und Umdrehen
section('Züge und Umdrehen');

$allSingle = true;
foreach ($legalX as $idx) {
    $b = $initial;
    $flips = rv_apply_move($b, $idx, 'X');
    $counts = rv_counts($b);
    if (count($flips) !== 1 || $counts['X'] !== 4 || $counts['O'] !== 1) {
        $allSingle = false;
        echo "    Feld {$idx}: " . count($flips) . " Umdrehungen, "
            . $counts['X'] . ':' . $counts['O'] . "\n";
    }
}
check($allSingle, 'jeder Eröffnungszug dreht genau einen Stein');

$illegalOk = true;
foreach ([-1, 0, 27, 63, 64] as $idx) {
    $b = $initial;
    if (rv_apply_move($b, $idx, 'X') !== [] || $b !== $initial) $illegalOk = false;
}
check($illegalOk, 'besetzte und ungültige Felder werden abgelehnt, Brett bleibt unverändert');

// Ein Zug, der waagerecht und senkrecht zugleich umdreht.
$multi = rv_empty_board();
$multi[rv_index(3, 4)] = 'O';
$multi[rv_index(3, 5)] = 'X';
$multi[rv_index(4, 3)] = 'O';
$multi[rv_index(5, 3)] = 'X';
$multiFlips = rv_apply_move($multi, rv_index(3, 3), 'X');
sort($multiFlips);
check($multiFlips === [rv_index(3, 4), rv_index(4, 3)],
    'Zug dreht in zwei Richtungen gleichzeitig', implode(',', $multiFlips));

$blocked = rv_empty_board();
$blocked[rv_index(0, 0)] = 'X';
check(rv_flips($blocked, rv_index(0, 1), 'X') === [], 'ohne eingeschlossene Steine kein Zug');

// ---------------------------------------------------------------- Partieende
section('Partieende');

$full = array_fill(0, RV_CELLS, 'X');
for ($i = 0; $i < 4; $i++) $full[$i] = 'O';
check(rv_game_over($full), 'volles Brett ist beendet');
check(rv_winner($full) === 'X', 'Sieger wird nach Steinzahl bestimmt');

$drawBoard = [];
for ($i = 0; $i < RV_CELLS; $i++) $drawBoard[] = ($i % 2 === 0) ? 'X' : 'O';
check(rv_winner($drawBoard) === 'draw', 'gleiche Steinzahl ergibt Remis');

// ---------------------------------------------------------------- Komplette Partien
section('Komplette Partien gegen die KI');

foreach (['easy', 'medium', 'hard'] as $difficulty) {
    $state = rv_initial_state($difficulty);
    $passes = 0;
    $bad = '';
    $guard = 0;

    while ($state['status'] === 'active' && $guard++ < 200) {
        if ($state['turn'] === 'player') {
            $legal = rv_legal_moves($state['board'], $state['player']);
            if (!$legal) { $bad = 'Spieler am Zug ohne erlaubten Zug'; break; }
            // Immer der erste erlaubte Zug – deterministisch und schnell.
            if (!rv_apply_player_move($state, $legal[0])) { $bad = 'erlaubter Zug abgelehnt'; break; }
        } else {
            $legal = rv_legal_moves($state['board'], $state['ai']);
            $before = (int)$state['moves'];
            rv_apply_ai_move($state);
            if (!$legal) {
                $passes++;
                if ((int)$state['moves'] !== $before) { $bad = 'KI-Zug trotz fehlendem Zug'; break; }
            } elseif ((int)$state['moves'] !== $before + 1) {
                $bad = 'KI hat nicht gezogen'; break;
            } elseif (!in_array($state['last'], $legal, true)) {
                $bad = 'KI-Zug war nicht erlaubt'; break;
            }
        }

        $stones = rv_counts($state['board']);
        if ($stones['X'] + $stones['O'] !== 4 + (int)$state['moves']) {
            $bad = 'Steinzahl passt nicht zur Zugzahl';
            break;
        }
    }

    if ($state['pass'] === 'ai' || $state['pass'] === 'player') $passes++;

    $counts = rv_counts($state['board']);
    check($bad === '' && $state['status'] === 'finished',
        "Partie ({$difficulty}) läuft bis zum Ende", $bad);
    check($guard < 200, "Partie ({$difficulty}) endet in endlicher Zeit");
    check(!rv_legal_moves($state['board'], 'X') && !rv_legal_moves($state['board'], 'O'),
        "Partie ({$difficulty}) endet ohne offene Züge");
    check($state['winner'] === rv_winner($state['board']),
        "Sieger ({$difficulty}) passt zur Endstellung", (string)$state['winner']);
    check($counts['X'] + $counts['O'] === 64 || $state['winner'] !== 'draw',
        "Remis ({$difficulty}) nur bei vollem Brett");
}

// ---------------------------------------------------------------- KI-Laufzeit
section('KI-Laufzeit');

$mid = rv_initial_board();
$applied = 0;
// Ein paar Züge weiterspielen, damit die Stellung realistisch ist.
while ($applied < 12) {
    $moves = rv_legal_moves($mid, $applied % 2 === 0 ? 'X' : 'O');
    if (!$moves) break;
    rv_apply_move($mid, $moves[0], $applied % 2 === 0 ? 'X' : 'O');
    $applied++;
}
$start = microtime(true);
$move = rv_ai_move($mid, 'X', 'O', 'hard');
$elapsed = (microtime(true) - $start) * 1000;

check(rv_is_legal_move($mid, $move, 'X') || rv_legal_moves($mid, 'X') === [],
    'Schwer-KI liefert einen erlaubten Zug');
printf("    Schwer-KI: %.0f ms für einen Zug\n", $elapsed);

// ---------------------------------------------------------------- Wertung
section('Serverseitige Wertung');

function finished_state(array $board, string $player, string $difficulty): array
{
    $stones = 0;
    foreach ($board as $cell) if ($cell === 'X' || $cell === 'O') $stones++;

    return [
        'board'      => $board,
        'player'     => $player,
        'ai'         => rv_opponent($player),
        'turn'       => null,
        'status'     => 'finished',
        'winner'     => rv_winner($board),
        'moves'      => $stones - 4,
        'last'       => null,
        'flips'      => [],
        'ai_move'    => null,
        'pass'       => null,
        'difficulty' => $difficulty,
    ];
}

$winSession = ['difficulty' => 'medium', 'state_json' => json_encode(finished_state($full, 'X', 'medium'))];
$winEval = score_reversi($winSession, [], 120);
check($winEval['points'] === 50 && $winEval['won'] === true && $winEval['outcome'] === 'win',
    'Sieg auf Mittel ergibt 50 Punkte');
check($winEval['score_value'] === 50, 'Leaderboard-Wert übernimmt die Punkte');
check($winEval['detail']['verified'] === 'server', 'Wertung ist als serverseitig markiert');
check($winEval['detail']['counts'] === ['X' => 60, 'O' => 4], 'Steinzahl landet im Detail');

$lossEval = score_reversi(['difficulty' => 'hard', 'state_json' => json_encode(finished_state($full, 'O', 'hard'))], [], 120);
check($lossEval['outcome'] === 'loss' && $lossEval['points'] === 7, 'Niederlage auf Schwer ergibt 7 Punkte');

$drawEval = score_reversi(['difficulty' => 'easy', 'state_json' => json_encode(finished_state($drawBoard, 'X', 'easy'))], [], 120);
check($drawEval['outcome'] === 'draw' && $drawEval['points'] === 8 && $drawEval['won'] === false,
    'Remis ergibt 8 Punkte und keinen Sieg');

// ---------------------------------------------------------------- Ergebnis
echo "\n";
if ($failures > 0) {
    echo "FEHLGESCHLAGEN: {$failures} von {$checks} Prüfungen.\n";
    exit(1);
}
echo "Alle {$checks} Prüfungen bestanden.\n";
exit(0);
