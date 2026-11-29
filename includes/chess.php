<?php
/**
 * Schach-Regel-Engine (PHP) – serverseitige Autorität für 1v1-Partien.
 *
 * Spiegel der Client-Logik aus games/chess/chess-core.js:
 * vollständige Zugerzeugung inkl. Rochade, en passant, Umwandlung sowie
 * Matt/Patt/50-Züge/unzureichendes Material/3-fache Wiederholung.
 *
 * Brett: Liste mit 64 Feldern, Index 0 = a8 … 63 = h1.
 * Figuren: PNBRQK (weiß), pnbrqk (schwarz), "." = leer.
 */

const CHESS_START_FEN = 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1';
const CHESS_FILES = 'abcdefgh';

function chess_start_fen(): string
{
    return CHESS_START_FEN;
}

function chess_square_name(int $i): string
{
    if ($i < 0 || $i > 63) return '';
    return CHESS_FILES[$i & 7] . (8 - intdiv($i, 8));
}

function chess_square_index(string $name): int
{
    $name = strtolower(trim($name));
    if (strlen($name) < 2) return -1;
    $c = strpos(CHESS_FILES, $name[0]);
    $r = 8 - (int)$name[1];
    if ($c === false || $r < 0 || $r > 7) return -1;
    return $r * 8 + $c;
}

function chess_color(?string $p): ?string
{
    if ($p === null || $p === '.' || $p === '') return null;
    return strtoupper($p) === $p ? 'w' : 'b';
}

function chess_other(string $color): string
{
    return $color === 'w' ? 'b' : 'w';
}

/** FEN → Position */
function chess_parse_fen(string $fen): array
{
    $parts = preg_split('/\s+/', trim($fen !== '' ? $fen : CHESS_START_FEN));
    $board = array_fill(0, 64, '.');
    $r = 0; $c = 0;
    $placement = $parts[0] ?? '';
    for ($i = 0, $n = strlen($placement); $i < $n; $i++) {
        $ch = $placement[$i];
        if ($ch === '/') { $r++; $c = 0; continue; }
        if (ctype_digit($ch)) { $c += (int)$ch; continue; }
        if ($r < 8 && $c < 8) $board[$r * 8 + $c] = $ch;
        $c++;
    }
    return [
        'board'    => $board,
        'turn'     => (($parts[1] ?? 'w') === 'b') ? 'b' : 'w',
        'castling' => (isset($parts[2]) && $parts[2] !== '-') ? $parts[2] : '',
        'ep'       => (isset($parts[3]) && $parts[3] !== '-') ? strtolower($parts[3]) : '',
        'half'     => (int)($parts[4] ?? 0),
        'full'     => max(1, (int)($parts[5] ?? 1)),
    ];
}

function chess_to_fen(array $p): string
{
    $out = '';
    for ($r = 0; $r < 8; $r++) {
        $empty = 0;
        for ($c = 0; $c < 8; $c++) {
            $piece = $p['board'][$r * 8 + $c];
            if ($piece === '.') { $empty++; continue; }
            if ($empty) { $out .= $empty; $empty = 0; }
            $out .= $piece;
        }
        if ($empty) $out .= $empty;
        if ($r < 7) $out .= '/';
    }
    return $out . ' ' . $p['turn'] . ' ' . ($p['castling'] !== '' ? $p['castling'] : '-')
        . ' ' . ($p['ep'] !== '' ? $p['ep'] : '-') . ' ' . (int)$p['half'] . ' ' . (int)$p['full'];
}

/** Stellungsschlüssel für Wiederholungsprüfung */
function chess_position_key(array $p): string
{
    $parts = explode(' ', chess_to_fen($p));
    return implode(' ', array_slice($parts, 0, 4));
}

function chess_path_clear(array $p, int $from, int $to): bool
{
    $fr = intdiv($from, 8); $fc = $from & 7;
    $tr = intdiv($to, 8);   $tc = $to & 7;
    $dr = $tr <=> $fr;      $dc = $tc <=> $fc;
    $r = $fr + $dr; $c = $fc + $dc;
    while ($r !== $tr || $c !== $tc) {
        if ($p['board'][$r * 8 + $c] !== '.') return false;
        $r += $dr; $c += $dc;
    }
    return true;
}

/** Greift die Figur auf $from das Feld $to an? */
function chess_attacks(array $p, int $from, int $to, ?string $piece = null): bool
{
    $pc = $piece ?? $p['board'][$from];
    if ($pc === null || $pc === '.') return false;
    $fr = intdiv($from, 8); $fc = $from & 7;
    $tr = intdiv($to, 8);   $tc = $to & 7;
    $dr = $tr - $fr;        $dc = $tc - $fc;
    $adr = abs($dr);        $adc = abs($dc);
    $type = strtoupper($pc);
    $color = chess_color($pc);

    switch ($type) {
        case 'P':
            return $adc === 1 && $dr === ($color === 'w' ? -1 : 1);
        case 'N':
            return ($adr === 2 && $adc === 1) || ($adr === 1 && $adc === 2);
        case 'K':
            return $adr <= 1 && $adc <= 1 && ($adr + $adc) > 0;
        case 'B':
            return $adr === $adc && $adr > 0 && chess_path_clear($p, $from, $to);
        case 'R':
            return (($adr === 0 && $adc > 0) || ($adc === 0 && $adr > 0)) && chess_path_clear($p, $from, $to);
        case 'Q':
            $diag = ($adr === $adc && $adr > 0);
            $straight = (($adr === 0 && $adc > 0) || ($adc === 0 && $adr > 0));
            return ($diag || $straight) && chess_path_clear($p, $from, $to);
    }
    return false;
}

function chess_attacked(array $p, int $square, string $byColor): bool
{
    for ($i = 0; $i < 64; $i++) {
        $pc = $p['board'][$i];
        if ($pc === '.' || chess_color($pc) !== $byColor) continue;
        if (chess_attacks($p, $i, $square, $pc)) return true;
    }
    return false;
}

function chess_king_index(array $p, string $color): int
{
    $k = $color === 'w' ? 'K' : 'k';
    for ($i = 0; $i < 64; $i++) if ($p['board'][$i] === $k) return $i;
    return -1;
}

function chess_in_check(array $p, ?string $color = null): bool
{
    $color = $color ?? $p['turn'];
    $k = chess_king_index($p, $color);
    if ($k < 0) return false;
    return chess_attacked($p, $k, chess_other($color));
}

/** Pseudo-legale Züge erzeugen */
function chess_pseudo_moves(array $p): array
{
    $moves = [];
    $me = $p['turn'];
    $them = chess_other($me);
    $epIdx = $p['ep'] !== '' ? chess_square_index($p['ep']) : -1;

    $push = function (int $from, int $to, ?string $promo = null, bool $capture = false, bool $ep = false, ?string $castle = null, bool $double = false) use (&$moves) {
        $moves[] = [
            'from' => $from, 'to' => $to,
            'promo' => $promo,
            'capture' => $capture, 'ep' => $ep,
            'castle' => $castle, 'promotion' => $promo !== null,
            'double' => $double,
        ];
    };

    for ($from = 0; $from < 64; $from++) {
        $pc = $p['board'][$from];
        if ($pc === '.' || chess_color($pc) !== $me) continue;
        $r = intdiv($from, 8); $c = $from & 7;
        $type = strtoupper($pc);

        if ($type === 'P') {
            $dir = $me === 'w' ? -1 : 1;
            $startRow = $me === 'w' ? 6 : 1;
            $promoRow = $me === 'w' ? 0 : 7;

            if ($r + $dir >= 0 && $r + $dir <= 7 && $p['board'][($r + $dir) * 8 + $c] === '.') {
                $one = ($r + $dir) * 8 + $c;
                if ($r + $dir === $promoRow) {
                    foreach (['Q', 'R', 'B', 'N'] as $q) $push($from, $one, $q);
                } else {
                    $push($from, $one);
                    $two = ($r + 2 * $dir) * 8 + $c;
                    if ($r === $startRow && $p['board'][$two] === '.') $push($from, $two, null, false, false, null, true);
                }
            }

            foreach ([-1, 1] as $dc) {
                $nr = $r + $dir; $nc = $c + $dc;
                if ($nr < 0 || $nr > 7 || $nc < 0 || $nc > 7) continue;
                $to = $nr * 8 + $nc;
                $target = $p['board'][$to];
                if ($target !== '.' && chess_color($target) === $them) {
                    if ($nr === $promoRow) {
                        foreach (['Q', 'R', 'B', 'N'] as $q) $push($from, $to, $q, true);
                    } else {
                        $push($from, $to, null, true);
                    }
                } elseif ($target === '.' && $to === $epIdx) {
                    $push($from, $to, null, true, true);
                }
            }
            continue;
        }

        if ($type === 'N' || $type === 'K') {
            $deltas = $type === 'N'
                ? [[-2, -1], [-2, 1], [-1, -2], [-1, 2], [1, -2], [1, 2], [2, -1], [2, 1]]
                : [[-1, -1], [-1, 0], [-1, 1], [0, -1], [0, 1], [1, -1], [1, 0], [1, 1]];
            foreach ($deltas as [$dr, $dc]) {
                $nr = $r + $dr; $nc = $c + $dc;
                if ($nr < 0 || $nr > 7 || $nc < 0 || $nc > 7) continue;
                $to = $nr * 8 + $nc;
                $target = $p['board'][$to];
                if ($target === '.' || chess_color($target) === $them) {
                    $push($from, $to, null, $target !== '.');
                }
            }

            if ($type === 'K') {
                $kingIdx = $me === 'w' ? 60 : 4;
                if ($from === $kingIdx && !chess_attacked($p, $kingIdx, $them)) {
                    $rights = $p['castling'];
                    $rank = $me === 'w' ? 7 : 0;
                    $kSide = $me === 'w' ? 'K' : 'k';
                    $qSide = $me === 'w' ? 'Q' : 'q';
                    $rook = $me === 'w' ? 'R' : 'r';

                    if (strpos($rights, $kSide) !== false
                        && $p['board'][$rank * 8 + 5] === '.' && $p['board'][$rank * 8 + 6] === '.'
                        && $p['board'][$rank * 8 + 7] === $rook
                        && !chess_attacked($p, $rank * 8 + 5, $them)
                        && !chess_attacked($p, $rank * 8 + 6, $them)) {
                        $push($from, $rank * 8 + 6, null, false, false, 'k');
                    }
                    if (strpos($rights, $qSide) !== false
                        && $p['board'][$rank * 8 + 1] === '.' && $p['board'][$rank * 8 + 2] === '.'
                        && $p['board'][$rank * 8 + 3] === '.'
                        && $p['board'][$rank * 8 + 0] === $rook
                        && !chess_attacked($p, $rank * 8 + 3, $them)
                        && !chess_attacked($p, $rank * 8 + 2, $them)) {
                        $push($from, $rank * 8 + 2, null, false, false, 'q');
                    }
                }
            }
            continue;
        }

        $dirs = $type === 'B'
            ? [[-1, -1], [-1, 1], [1, -1], [1, 1]]
            : ($type === 'R'
                ? [[-1, 0], [1, 0], [0, -1], [0, 1]]
                : [[-1, -1], [-1, 1], [1, -1], [1, 1], [-1, 0], [1, 0], [0, -1], [0, 1]]);

        foreach ($dirs as [$dr, $dc]) {
            $nr = $r + $dr; $nc = $c + $dc;
            while ($nr >= 0 && $nr <= 7 && $nc >= 0 && $nc <= 7) {
                $to = $nr * 8 + $nc;
                $target = $p['board'][$to];
                if ($target === '.') {
                    $push($from, $to);
                } else {
                    if (chess_color($target) === $them) $push($from, $to, null, true);
                    break;
                }
                $nr += $dr; $nc += $dc;
            }
        }
    }
    return $moves;
}

/** Zug auf eine Kopie anwenden (keine Legalitätsprüfung). */
function chess_apply(array $p, array $move): array
{
    $from = (int)$move['from'];
    $to = (int)$move['to'];
    $piece = $p['board'][$from];
    if ($piece === '.' || $piece === '') return $p;
    $color = chess_color($piece);
    $type = strtoupper($piece);
    $captured = $p['board'][$to];
    $isCapture = ($captured !== '.') || !empty($move['ep']);

    if (!empty($move['ep'])) {
        $capRow = intdiv($to, 8) + ($color === 'w' ? 1 : -1);
        $p['board'][$capRow * 8 + ($to & 7)] = '.';
    }

    $p['board'][$to] = $piece;
    $p['board'][$from] = '.';

    if ($type === 'P' && (intdiv($to, 8) === 0 || intdiv($to, 8) === 7)) {
        $q = strtoupper((string)($move['promo'] ?? 'Q'));
        if (!in_array($q, ['Q', 'R', 'B', 'N'], true)) $q = 'Q';
        $p['board'][$to] = $color === 'w' ? $q : strtolower($q);
    }

    if (!empty($move['castle'])) {
        $rank = $color === 'w' ? 7 : 0;
        if ($move['castle'] === 'k') {
            $p['board'][$rank * 8 + 5] = $p['board'][$rank * 8 + 7];
            $p['board'][$rank * 8 + 7] = '.';
        } else {
            $p['board'][$rank * 8 + 3] = $p['board'][$rank * 8 + 0];
            $p['board'][$rank * 8 + 0] = '.';
        }
    }

    $rights = $p['castling'];
    if ($type === 'K') {
        $rights = str_replace($color === 'w' ? ['K', 'Q'] : ['k', 'q'], '', $rights);
    }
    if ($from === 63 || $to === 63) $rights = str_replace('K', '', $rights);
    if ($from === 56 || $to === 56) $rights = str_replace('Q', '', $rights);
    if ($from === 7  || $to === 7)  $rights = str_replace('k', '', $rights);
    if ($from === 0  || $to === 0)  $rights = str_replace('q', '', $rights);
    $p['castling'] = $rights;

    $p['ep'] = '';
    if ($type === 'P' && abs(intdiv($to, 8) - intdiv($from, 8)) === 2) {
        $p['ep'] = chess_square_name((int)(($to + $from) / 2));
    }

    $p['half'] = ($type === 'P' || $isCapture) ? 0 : ((int)$p['half'] + 1);
    if ($color === 'b') $p['full'] = (int)$p['full'] + 1;
    $p['turn'] = chess_other($color);
    return $p;
}

/** Legalitätsprüfung über Königssicherheit */
function chess_is_legal(array $p, array $move): bool
{
    $color = $p['turn'];
    $next = chess_apply($p, $move);
    $k = chess_king_index($next, $color);
    if ($k < 0) return false;
    return !chess_attacked($next, $k, chess_other($color));
}

function chess_legal_moves(array $p): array
{
    $out = [];
    foreach (chess_pseudo_moves($p) as $m) {
        if (chess_is_legal($p, $m)) $out[] = $m;
    }
    return $out;
}

/** Zug finden (aus/via Feldindizes, optional Umwandlungsfigur). */
function chess_find_move(array $p, int $from, int $to, ?string $promo = null): ?array
{
    $promo = $promo !== null ? strtoupper(trim($promo)) : '';
    foreach (chess_legal_moves($p) as $m) {
        if ($m['from'] !== $from || $m['to'] !== $to) continue;
        if ($m['promotion']) {
            if ($promo !== '' && $m['promo'] !== $promo) continue;
        } elseif ($promo !== '') {
            continue;
        }
        return $m;
    }
    return null;
}

function chess_insufficient_material(array $p): bool
{
    $pieces = [];
    for ($i = 0; $i < 64; $i++) {
        $pc = $p['board'][$i];
        if ($pc === '.' || strtoupper($pc) === 'K') continue;
        $pieces[] = [
            'type' => strtoupper($pc),
            'dark' => ((intdiv($i, 8) + ($i & 7)) % 2) === 1,
        ];
        if (count($pieces) > 2) return false;
    }
    if (count($pieces) === 0) return true;
    if (count($pieces) === 1) return in_array($pieces[0]['type'], ['B', 'N'], true);
    return $pieces[0]['type'] === 'B' && $pieces[1]['type'] === 'B' && $pieces[0]['dark'] === $pieces[1]['dark'];
}

/**
 * Spielstatus bestimmen.
 * @param string[] $keys Stellungsschlüssel inkl. aktueller Stellung
 * @return array{over:bool,winner:?string,reason:string,result:?string}
 */
function chess_status(array $p, array $keys = []): array
{
    $moves = chess_legal_moves($p);
    $check = chess_in_check($p, $p['turn']);

    if (count($moves) === 0) {
        if ($check) {
            return [
                'over' => true,
                'winner' => chess_other($p['turn']),
                'reason' => 'checkmate',
                'result' => $p['turn'] === 'w' ? '0-1' : '1-0',
            ];
        }
        return ['over' => true, 'winner' => null, 'reason' => 'stalemate', 'result' => '1/2-1/2'];
    }
    if ((int)$p['half'] >= 100) {
        return ['over' => true, 'winner' => null, 'reason' => 'fifty', 'result' => '1/2-1/2'];
    }
    if (chess_insufficient_material($p)) {
        return ['over' => true, 'winner' => null, 'reason' => 'material', 'result' => '1/2-1/2'];
    }
    if ($keys) {
        $key = chess_position_key($p);
        $count = 0;
        foreach ($keys as $k) if ($k === $key) $count++;
        if ($count >= 3) {
            return ['over' => true, 'winner' => null, 'reason' => 'repetition', 'result' => '1/2-1/2'];
        }
    }
    return ['over' => false, 'winner' => null, 'reason' => $check ? 'check' : '', 'result' => null];
}

/** Zuginformationen kompakt für den Match-State (JSON). */
function chess_move_record(array $move): array
{
    return [
        'from' => chess_square_name((int)$move['from']),
        'to' => chess_square_name((int)$move['to']),
        'promo' => $move['promo'] ?? null,
        'castle' => !empty($move['castle']) ? $move['castle'] : null,
        'ep' => !empty($move['ep']),
    ];
}

/**
 * Startzustand einer 1v1-Partie.
 * $timeControl = null bedeutet: keine Uhr (alte Partien / ungewertet).
 */
function chess_initial_state(?array $timeControl = null, bool $rated = false): array
{
    $pos = chess_parse_fen(CHESS_START_FEN);
    return [
        'fen' => chess_to_fen($pos),
        'moves' => [],
        'keys' => [chess_position_key($pos)],
        'last' => null,
        'draw_offer' => null,
        'flags' => ['w' => 0, 'b' => 0],
        'awards' => [],
        'time_control' => $timeControl,
        'rated' => $rated,
        'clock' => $timeControl ? chess_clock_new($timeControl) : null,
        'elo' => [],
        'updated_at' => time(),
    ];
}

/** Hat diese Seite genug Material, um (theoretisch) mattzusetzen? */
function chess_has_mating_material(array $p, string $color): bool
{
    $bishops = [];
    $knights = 0;
    for ($i = 0; $i < 64; $i++) {
        $pc = $p['board'][$i];
        if ($pc === '.' || chess_color($pc) !== $color) continue;
        $type = strtoupper($pc);
        if (in_array($type, ['P', 'R', 'Q'], true)) return true;
        if ($type === 'B') $bishops[] = ((intdiv($i, 8) + ($i & 7)) % 2);
        if ($type === 'N') $knights++;
    }
    // Zwei Läufer (verschiedenfarbig) oder Läufer + Springer können mattsetzen.
    if (count($bishops) >= 2 && count(array_unique($bishops)) === 2) return true;
    if (count($bishops) >= 1 && $knights >= 1) return true;
    return false;
}

/** Deutsche Begründung fürs Frontend. */
function chess_reason_text(string $reason): string
{
    $map = [
        'checkmate' => 'Schachmatt',
        'stalemate' => 'Patt – Remis',
        'fifty' => 'Remis: 50-Züge-Regel',
        'repetition' => 'Remis: dreifache Stellungswiederholung',
        'material' => 'Remis: unzureichendes Material',
        'resign' => 'Aufgabe',
        'draw' => 'Remis vereinbart',
        'timeout' => 'Zeit abgelaufen',
        'aborted' => 'Partie abgebrochen',
    ];
    return $map[$reason] ?? $reason;
}
