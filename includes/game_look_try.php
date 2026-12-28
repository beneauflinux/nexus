<?php
/**
 * Spiel-Looks: Anprobe für alle Spiele
 * ============================================================================
 * Baut die Anprobe im Looks-Tab für jedes Spiel mit mindestens zwei Farb-Slots:
 *   - Auswahl je Farb-Slot (Standard, kaufbar, verdient), Effekte bleiben außen vor
 *   - Prüfregeln je Spiel (Kontrast, Farbabstand) und Warnmatrix aller
 *     Kombinationen inklusive Standard, zwischengespeichert in storage/cache
 *   - Konfiguration für das Skript (Paletten/CSS-Werte, Prüfwerte, Warnungen)
 *   - Szenen-Markup der DOM-Spiele und Abschnitts-Markup des Shops
 *
 * Schwellen wie in scripts/look-contrast-test.php: Text 4,5:1, Grafik 3:1,
 * Linien/Ränder 1,5:1 (teils 1,3:1 für Flächen), Stack-Farbabstand ΔE >= 19.
 * CSS-Filter werden wie im Browser auf die Grundfarbe angewendet
 * (hue-rotate, saturate, sepia, brightness, contrast, grayscale, invert).
 */

require_once __DIR__ . '/game_cosmetics.php';

/** Steigerungsstand der Regeln; ändert sich eine Regel, neu cachen. */
const GAME_LOOK_TRY_METHOD = 'look-try-v1';

/** Standard-Tokens der Seite für DOM-Rückfallwerte. */
function game_look_try_tokens(): array
{
    return [
        'surface' => '#1d2026', 'surface-2' => '#23262e', 'surface-3' => '#2a2d35',
        'border' => '#2a2d35', 'border-strong' => '#3a3f4a',
        'text' => '#f2f3f5', 'accent' => '#36d399', 'accent-2' => '#58a6ff',
        'bg' => '#101114',
    ];
}

// ---------------------------------------------------------------- Farbmathematik

/** Gültige Hex-Farbe (#rrggbb) oder null. */
function game_look_try_hex(?string $value): ?string
{
    if (!is_string($value)) return null;
    $value = trim($value);
    return preg_match('/^#[0-9a-f]{6}$/i', $value) === 1 ? strtolower($value) : null;
}

/** Farbe als [r, g, b, a] (0..255, a 0..1): Hex oder rgba()/rgb(). */
function game_look_try_rgba(?string $value): ?array
{
    if (!is_string($value)) return null;
    $value = trim($value);
    $hex = game_look_try_hex($value);
    if ($hex !== null) {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)), 1.0];
    }
    if (preg_match('/^rgba?\(\s*([0-9.]+)\s*,\s*([0-9.]+)\s*,\s*([0-9.]+)(?:\s*,\s*([0-9.]+)\s*)?\)$/i', $value, $m) === 1) {
        return [
            max(0.0, min(255.0, (float)$m[1])),
            max(0.0, min(255.0, (float)$m[2])),
            max(0.0, min(255.0, (float)$m[3])),
            isset($m[4]) ? max(0.0, min(1.0, (float)$m[4])) : 1.0,
        ];
    }
    return null;
}

/** Deckt eine Farbe (Hex oder rgba) über einem Hex-Hintergrund ab. */
function game_look_try_over(string $foreground, string $background): string
{
    $bg = game_look_try_hex($background);
    $fg = game_look_try_rgba($foreground);
    if ($bg === null) $bg = '#000000';
    if ($fg === null) return $bg;
    $back = [hexdec(substr($bg, 1, 2)), hexdec(substr($bg, 3, 2)), hexdec(substr($bg, 5, 2))];
    $out = '#';
    for ($i = 0; $i < 3; $i++) {
        $channel = (int)round($fg[$i] * $fg[3] + $back[$i] * (1.0 - $fg[3]));
        $out .= str_pad(dechex(max(0, min(255, $channel))), 2, '0', STR_PAD_LEFT);
    }
    return $out;
}

/**
 * Farbstopps eines CSS-Werts: Hex-Liste bei #rrggbb, sonst alle Hex-Stopps
 * eines Verlaufs. rgba()/rgb()-Werte werden nicht als Stopps geliefert.
 *
 * @return array<int, string>
 */
function game_look_try_stops(?string $value): array
{
    if (!is_string($value)) return [];
    $hex = game_look_try_hex($value);
    if ($hex !== null) return [$hex];
    if (preg_match_all('/#[0-9a-f]{6}/i', $value, $m) > 0) {
        return array_map('strtolower', $m[0]);
    }
    return [];
}

/** CSS-Filterkette auf eine Hex-Farbe anwenden (Filter Effects, sRGB). */
function game_look_try_filter_apply(string $hex, string $filter): string
{
    $hex = game_look_try_hex($hex) ?? '#000000';
    $filter = trim($filter);
    if ($filter === '' || strtolower($filter) === 'none') return $hex;
    $rgb = [hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255];
    if (preg_match_all('/([a-z-]+)\(\s*([^)]*)\)/i', $filter, $matches, PREG_SET_ORDER) === 0) return $hex;
    foreach ($matches as $match) {
        $name = strtolower($match[1]);
        $arg = trim($match[2]);
        $num = preg_match('/^-?[0-9]*\.?[0-9]+/', $arg, $nm) === 1 ? (float)$nm[0] : null;
        if ($num === null) continue;
        $matrix = null;
        switch ($name) {
            case 'hue-rotate':
                $deg = str_ends_with(strtolower($arg), 'rad') ? rad2deg($num)
                    : (str_ends_with(strtolower($arg), 'turn') ? $num * 360.0 : $num);
                $rad = deg2rad($deg);
                $cos = cos($rad);
                $sin = sin($rad);
                $matrix = [
                    [0.213 + $cos * 0.787 - $sin * 0.213, 0.715 - $cos * 0.715 - $sin * 0.715, 0.072 - $cos * 0.072 + $sin * 0.928],
                    [0.213 - $cos * 0.213 + $sin * 0.143, 0.715 + $cos * 0.285 + $sin * 0.140, 0.072 - $cos * 0.072 - $sin * 0.283],
                    [0.213 - $cos * 0.213 - $sin * 0.787, 0.715 - $cos * 0.715 + $sin * 0.715, 0.072 + $cos * 0.928 + $sin * 0.072],
                ];
                break;
            case 'saturate':
                $s = max(0.0, $num);
                $matrix = [
                    [0.213 + 0.787 * $s, 0.715 - 0.715 * $s, 0.072 - 0.072 * $s],
                    [0.213 - 0.213 * $s, 0.715 + 0.285 * $s, 0.072 - 0.072 * $s],
                    [0.213 - 0.213 * $s, 0.715 - 0.715 * $s, 0.072 + 0.928 * $s],
                ];
                break;
            case 'sepia':
                $a = max(0.0, min(1.0, $num));
                $b = 1.0 - $a;
                $matrix = [
                    [0.393 + 0.607 * $b, 0.769 - 0.769 * $b, 0.189 - 0.189 * $b],
                    [0.349 - 0.349 * $b, 0.686 + 0.314 * $b, 0.168 - 0.168 * $b],
                    [0.272 - 0.272 * $b, 0.534 - 0.534 * $b, 0.131 + 0.869 * $b],
                ];
                break;
            case 'grayscale':
                $a = max(0.0, min(1.0, $num));
                $b = 1.0 - $a;
                $matrix = [
                    [0.2126 + 0.7874 * $b, 0.7152 - 0.7152 * $b, 0.0722 - 0.0722 * $b],
                    [0.2126 - 0.2126 * $b, 0.7152 + 0.2848 * $b, 0.0722 - 0.0722 * $b],
                    [0.2126 - 0.2126 * $b, 0.7152 - 0.7152 * $b, 0.0722 + 0.9278 * $b],
                ];
                break;
            case 'invert':
                $a = max(0.0, min(1.0, $num));
                $b = 1.0 - 2.0 * $a;
                $matrix = [
                    [$b, 0.0, 0.0, $a],
                    [0.0, $b, 0.0, $a],
                    [0.0, 0.0, $b, $a],
                ];
                break;
            case 'brightness':
                $n = max(0.0, $num);
                $matrix = [[$n, 0.0, 0.0], [0.0, $n, 0.0], [0.0, 0.0, $n]];
                break;
            case 'contrast':
                $n = max(0.0, $num);
                $o = 0.5 - 0.5 * $n;
                $matrix = [[$n, 0.0, 0.0, $o], [0.0, $n, 0.0, $o], [0.0, 0.0, $n, $o]];
                break;
            default:
                continue 2;
        }
        $next = [0.0, 0.0, 0.0];
        for ($row = 0; $row < 3; $row++) {
            $value = $rgb[0] * $matrix[$row][0] + $rgb[1] * $matrix[$row][1] + $rgb[2] * $matrix[$row][2];
            if (isset($matrix[$row][3])) $value += $matrix[$row][3];
            $next[$row] = max(0.0, min(1.0, $value));
        }
        $rgb = $next;
    }
    return sprintf('#%02x%02x%02x', (int)round($rgb[0] * 255), (int)round($rgb[1] * 255), (int)round($rgb[2] * 255));
}

/** Filter auf mehrere Farben anwenden. @param array<int,string> $colors */
function game_look_try_filter_all(array $colors, string $filter): array
{
    $out = [];
    foreach ($colors as $color) {
        $hex = game_look_try_hex($color);
        if ($hex !== null) $out[] = game_look_try_filter_apply($hex, $filter);
    }
    return $out;
}

/** Kleinster WCAG-Kontrast zwischen zwei Farblisten. @param array<int,string> $fg @param array<int,string> $bg */
function game_look_try_min_ratio(array $fg, array $bg): ?float
{
    $min = null;
    foreach ($fg as $f) {
        if (game_look_try_hex($f) === null) continue;
        foreach ($bg as $b) {
            if (game_look_try_hex($b) === null) continue;
            $ratio = game_palette_ratio($f, $b);
            if ($min === null || $ratio < $min) $min = $ratio;
        }
    }
    return $min;
}

/** Kleinster CIELAB-Farbabstand zwischen zwei Farblisten. @param array<int,string> $a @param array<int,string> $b */
function game_look_try_min_delta(array $a, array $b): ?float
{
    $min = null;
    foreach ($a as $x) {
        if (game_look_try_hex($x) === null) continue;
        foreach ($b as $y) {
            if (game_look_try_hex($y) === null) continue;
            $delta = game_palette_delta_e($x, $y);
            if ($min === null || $delta < $min) $min = $delta;
        }
    }
    return $min;
}

/** Wert aus CSS oder Rückfall; nur Hex/rgba oder Verlauf. */
function game_look_try_css(array $css, string $name, ?string $fallback = null): ?string
{
    $value = $css[$name] ?? null;
    if (is_string($value) && trim($value) !== '') return $value;
    return $fallback;
}

/** Erste Hex-Farbe eines CSS-Werts (oder null). */
function game_look_try_css_hex(array $css, string $name, ?string $fallback = null): ?string
{
    $stops = game_look_try_stops(game_look_try_css($css, $name, $fallback));
    return $stops[0] ?? null;
}

// ---------------------------------------------------------------- Definitionen

/**
 * Regeln und Texte je Spiel. Jedes Spiel hat mindestens zwei Farb-Slots;
 * `effect` bleibt außen vor. `checks` ist die Reihenfolge der Prüfwerte.
 *
 * @return array<string, array{
 *   canvas:bool, slots:array<int,string>, std:array<string,string>, checks:array<int,array{label:string,unit:string,min:float}>,
 *   ok_text:string, warn_text:string, intro:string, hint:string
 * }>
 */
function game_look_try_defs(): array
{
    static $defs = null;
    if ($defs !== null) return $defs;
    $warn = 'Zu wenig Kontrast bei: {parts}. Wähle einen anderen Look.';
    $hint = '„Anprobe“ auf einer Karte zeigt den Look direkt hier. Die Prüfwerte zeigen den gemessenen Kontrast jeder Regel. Verdiente Looks lassen sich ebenfalls ansehen.';
    $mk = static function (string $label, string $unit, float $min): array {
        return ['label' => $label, 'unit' => $unit, 'min' => $min];
    };
    $defs = [
        'flappy' => [
            'canvas' => true, 'slots' => ['bird', 'pipes', 'sky'],
            'std' => ['bird' => 'Standard-Vogel', 'pipes' => 'Standard-Röhren', 'sky' => 'Standard-Himmel'],
            'checks' => [$mk('Vogel vor Himmel', 'ratio', 3.0), $mk('Röhren vor Himmel', 'ratio', 3.0)],
            'ok_text' => 'Vogel und Röhren heben sich überall vom Himmel ab.', 'warn_text' => $warn,
            'intro' => 'Vogel, Röhren und Himmel zusammen im echten Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft wird der ganze Himmelsverlauf: Vogel und Röhren brauchen an jeder Stelle mindestens 3:1. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'snake' => [
            'canvas' => true, 'slots' => ['skin', 'food', 'board'],
            'std' => ['skin' => 'Standard-Schlange', 'food' => 'Standard-Futter', 'board' => 'Standard-Feld'],
            'checks' => [$mk('Schlange vor Feld', 'ratio', 3.0), $mk('Futter vor Feld', 'ratio', 3.0), $mk('Wand vor Feld', 'ratio', 1.5)],
            'ok_text' => 'Schlange, Futter und Wand heben sich klar vom Feld ab.', 'warn_text' => $warn,
            'intro' => 'Schlange, Futter und Feld zusammen im echten Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden Schlange, Futter und Wand vor dem Feldgrund an allen drei Himmelsstufen. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'stack' => [
            'canvas' => true, 'slots' => ['blocks', 'sky'],
            'std' => ['blocks' => 'Standard-Blöcke', 'sky' => 'Standard-Himmel'],
            'checks' => [$mk('Blockfarben vor Himmel', 'delta', 19.0)],
            'ok_text' => 'Alle Blockfarben heben sich klar ab.',
            'warn_text' => 'Manche Blockfarben liegen zu nah am Himmel. Im Turm kommen alle 46 vor; die Anprobe zeigt nur einen Ausschnitt. Wähle einen anderen Look.',
            'intro' => 'Block- und Himmel-Look zusammen im echten Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => '„Anprobe“ auf einer Karte zeigt den Look direkt hier. Die Kontrastwarnung prüft alle 46 Blockfarben des Turms, nicht nur das gezeigte Bild. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'pong' => [
            'canvas' => true, 'slots' => ['board', 'paddles', 'ball'],
            'std' => ['board' => 'Standard-Spielfeld', 'paddles' => 'Standard-Schläger', 'ball' => 'Standard-Ball'],
            'checks' => [
                $mk('Linker Schläger vor Feld', 'ratio', 3.0), $mk('Rechter Schläger vor Feld', 'ratio', 3.0),
                $mk('Ball vor Feld', 'ratio', 3.0), $mk('Linke Schlägerkante', 'ratio', 3.0),
                $mk('Rechte Schlägerkante', 'ratio', 3.0), $mk('Ballkante', 'ratio', 3.0),
                $mk('Spielfeldlinie', 'ratio', 1.5), $mk('Spielfeldrand', 'ratio', 1.5),
            ],
            'ok_text' => 'Schläger, Ball und Linien sind auf dem Spielfeld klar erkennbar.', 'warn_text' => $warn,
            'intro' => 'Spielfeld, Schläger und Ball zusammen im echten Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Schläger und Ball werden vor dem gewählten Spielfeld geprüft, Kanten und Linien gegen ihre Fläche. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'sudoku' => [
            'canvas' => false, 'slots' => ['grid', 'numbers'],
            'std' => ['grid' => 'Standard-Gitter', 'numbers' => 'Standard-Zahlen'],
            'checks' => [$mk('Zahl auf Zellfläche', 'ratio', 4.5), $mk('Vorgabe auf Gitterfläche', 'ratio', 4.5)],
            'ok_text' => 'Zahlen und Vorgaben sind auf dem Gitter gut lesbar.', 'warn_text' => $warn,
            'intro' => 'Gitter und Zahlen zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Helle Gitter brauchen dunkle Zahlen, dunkle Gitter helle; die Prüfung nutzt dieselbe Helligkeitsstufe wie das Spiel. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'minesweeper' => [
            'canvas' => false, 'slots' => ['tiles', 'flags', 'board'],
            'std' => ['tiles' => 'Standard-Kacheln', 'flags' => 'Standard-Fahnen', 'board' => 'Standard-Feld'],
            'checks' => [$mk('Zahl auf offener Kachel', 'ratio', 4.5), $mk('Fahne vor Kachel', 'ratio', 3.0), $mk('Mine auf offener Kachel', 'ratio', 2.0)],
            'ok_text' => 'Zahlen, Fahnen und Minen sind auf den Kacheln gut erkennbar.', 'warn_text' => $warn,
            'intro' => 'Kacheln, Fahnen und Feld zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden Zahl und Mine auf offenen Kacheln und die Fahne auf geschlossenen Kacheln. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'g2048' => [
            'canvas' => false, 'slots' => ['tiles', 'board'],
            'std' => ['tiles' => 'Standard-Kacheln', 'board' => 'Standard-Feld'],
            'checks' => [$mk('Kacheln vor Feld', 'delta', 19.0)],
            'ok_text' => 'Die Kacheln heben sich klar vom Feld ab.', 'warn_text' => $warn,
            'intro' => 'Kacheln und Feld zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden die Kacheln 2, 8, 128 und 2048 samt Kachelfilter vor der sichtbaren Feldfläche. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'blockblast' => [
            'canvas' => false, 'slots' => ['blocks', 'board'],
            'std' => ['blocks' => 'Standard-Blöcke', 'board' => 'Standard-Hintergrund'],
            'checks' => [$mk('Blöcke vor Hintergrund', 'delta', 19.0)],
            'ok_text' => 'Alle Blockfarben heben sich klar vom Hintergrund ab.', 'warn_text' => $warn,
            'intro' => 'Blöcke und Hintergrund zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden alle acht Blockfarben samt Blockfilter vor dem Hintergrund. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'blockfill' => [
            'canvas' => false, 'slots' => ['blocks', 'board'],
            'std' => ['blocks' => 'Standard-Steine', 'board' => 'Standard-Feld'],
            'checks' => [$mk('Steine vor Feld', 'delta', 10.0)],
            'ok_text' => 'Steine und Feld heben sich klar voneinander ab.', 'warn_text' => $warn,
            'intro' => 'Steine und Feld zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden die Steinflächen samt Filter vor dem Feldgrund. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'maze' => [
            'canvas' => false, 'slots' => ['walls', 'path'],
            'std' => ['walls' => 'Standard-Wände', 'path' => 'Standard-Weg'],
            'checks' => [$mk('Wände vor Weg', 'ratio', 1.3), $mk('Weg vor Feldgrund', 'ratio', 1.3)],
            'ok_text' => 'Wände und Weg lassen sich klar unterscheiden.', 'warn_text' => $warn,
            'intro' => 'Wände und Weg zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden alle Farbstufen von Wänden und Weg samt Filter. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'meowdoku' => [
            'canvas' => false, 'slots' => ['board', 'crowns'],
            'std' => ['board' => 'Standard-Brett', 'crowns' => 'Standard-Kronen'],
            'checks' => [$mk('Kronen vor Regionen', 'ratio', 3.0), $mk('Regionen vor Brett', 'ratio', 1.3)],
            'ok_text' => 'Kronen und Regionen sind klar erkennbar.', 'warn_text' => $warn,
            'intro' => 'Brett und Kronen zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden die Krone vor allen 16 Regionenfarben und die Regionen vor dem Brett. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'connect-tracks' => [
            'canvas' => false, 'slots' => ['tracks', 'board'],
            'std' => ['tracks' => 'Standard-Gleise', 'board' => 'Standard-Brett'],
            'checks' => [$mk('Gleis vor Zelle', 'ratio', 3.0), $mk('Vorgabe vor Zelle', 'ratio', 3.0), $mk('Ende vor Zelle', 'ratio', 3.0)],
            'ok_text' => 'Gleise, Vorgaben und Enden sind auf dem Brett klar erkennbar.', 'warn_text' => $warn,
            'intro' => 'Gleise und Brett zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Gleis, Vorgabe und Ende werden vor der gewählten Zellfläche geprüft. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'chess' => [
            'canvas' => false, 'slots' => ['board', 'pieces'],
            'std' => ['board' => 'Standard-Brett', 'pieces' => 'Standard-Figuren'],
            'checks' => [$mk('Helle vor dunkler Fläche', 'ratio', 2.2), $mk('Figuren vor den Feldern', 'delta', 13.0)],
            'ok_text' => 'Figuren und Felder lassen sich klar unterscheiden.', 'warn_text' => $warn,
            'intro' => 'Brett und Figuren zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden helle gegen dunkle Fläche und beide Figurenfarben samt Figurenfilter vor beiden Flächen. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'connect-four' => [
            'canvas' => false, 'slots' => ['board', 'tokens'],
            'std' => ['board' => 'Standard-Brett', 'tokens' => 'Standard-Steine'],
            'checks' => [$mk('X vor Zelle', 'ratio', 3.0), $mk('O vor Zelle', 'ratio', 3.0), $mk('X gegen O', 'delta', 19.0)],
            'ok_text' => 'Steine und Brett lassen sich klar unterscheiden.', 'warn_text' => $warn,
            'intro' => 'Brett und Steine zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'X und O werden vor der Zellfläche und gegeneinander geprüft. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'reversi' => [
            'canvas' => false, 'slots' => ['board', 'discs'],
            'std' => ['board' => 'Standard-Brett', 'discs' => 'Standard-Scheiben'],
            'checks' => [$mk('Heller Stein vor Brett', 'ratio', 3.0), $mk('Dunkler Stein vor Brett', 'ratio', 2.0), $mk('Stein-Rand vor Brett', 'ratio', 3.0)],
            'ok_text' => 'Scheiben und Brett lassen sich klar unterscheiden.', 'warn_text' => $warn,
            'intro' => 'Brett und Scheiben zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Heller und dunkler Stein werden vor dem Brett geprüft; ein vorhandener Stein-Rand zusätzlich. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'memory' => [
            'canvas' => false, 'slots' => ['cards', 'table'],
            'std' => ['cards' => 'Standard-Karten', 'table' => 'Standard-Tisch'],
            'checks' => [$mk('Kartenrand vor Kartenrücken', 'ratio', 2.0), $mk('Kartenrand vor Tisch', 'ratio', 1.5)],
            'ok_text' => 'Karten und Tisch lassen sich klar unterscheiden.', 'warn_text' => $warn,
            'intro' => 'Karten und Tisch zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft wird der Kartenrand vor dem Kartenrücken und vor dem Tisch. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'tic-tac-toe' => [
            'canvas' => false, 'slots' => ['board', 'marks'],
            'std' => ['board' => 'Standard-Brett', 'marks' => 'Standard-Zeichen'],
            'checks' => [$mk('X vor Zelle', 'ratio', 3.0), $mk('O vor Zelle', 'ratio', 3.0), $mk('Linie vor Zelle', 'ratio', 1.3)],
            'ok_text' => 'X und O sind auf dem Brett klar erkennbar.', 'warn_text' => $warn,
            'intro' => 'Brett und Zeichen zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'X und O werden vor der Zellfläche und die Linie gegen die Zelle geprüft. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
        'wordle' => [
            'canvas' => false, 'slots' => ['tiles', 'keyboard'],
            'std' => ['tiles' => 'Standard-Kacheln', 'keyboard' => 'Standard-Tastatur'],
            'checks' => [
                $mk('Grüne Kachel: Schrift', 'ratio', 4.5), $mk('Gelbe Kachel: Schrift', 'ratio', 4.5),
                $mk('Graue Kachel: Schrift', 'ratio', 4.5), $mk('Grüne Taste: Schrift', 'ratio', 4.5),
                $mk('Gelbe Taste: Schrift', 'ratio', 4.5), $mk('Graue Taste: Schrift', 'ratio', 4.5),
                $mk('Tastenschrift auf Taste', 'ratio', 4.5), $mk('Tastenrand auf Taste', 'ratio', 1.3),
            ],
            'ok_text' => 'Kacheln, Tastatur und Schrift sind gut lesbar.', 'warn_text' => $warn,
            'intro' => 'Kacheln und Tastatur zusammen im Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.',
            'hint' => 'Geprüft werden Buchstaben auf grünen, gelben und grauen Kacheln und Tasten sowie die Tastenschrift. Verdiente Looks lassen sich ebenfalls ansehen.',
        ],
    ];
    return $defs;
}

/** Gibt es für dieses Spiel eine Anprobe? */
function game_look_try_supported(string $gameKey): bool
{
    return isset(game_look_try_defs()[$gameKey]);
}

// ---------------------------------------------------------------- Auswahl und Zusammenführen

/**
 * Auswahlmöglichkeiten je Farb-Slot: Standard, kaufbare Looks, verdiente Looks.
 * Effekte und unbekannte Slots bleiben außen vor.
 *
 * @param array $gameInfo Eintrag aus $lookGames (items, earned)
 * @return array<string, array<string, array>>
 */
function game_look_try_choices(string $gameKey, array $gameInfo): array
{
    $def = game_look_try_defs()[$gameKey] ?? null;
    if ($def === null) return [];
    $slots = $def['slots'];
    $slotLabels = (array)(game_cosmetic_games()[$gameKey]['slots'] ?? []);
    $choices = [];
    foreach ($slots as $slot) {
        $choices[$slot] = ['' => [
            'name' => (string)($def['std'][$slot] ?? ('Standard-' . ($slotLabels[$slot] ?? $slot))),
            'label' => 'Standard',
            'palette' => [], 'css' => [], 'tone' => '', 'group' => '',
        ]];
    }
    foreach (['items' => 'Kaufbar', 'earned' => 'Verdient'] as $bucket => $groupLabel) {
        foreach ((array)($gameInfo[$bucket] ?? []) as $key => $item) {
            $slot = (string)($item['slot'] ?? '');
            if (!isset($choices[$slot]) || isset($choices[$slot][(string)$key])) continue;
            if (($item['game_key'] ?? '') !== $gameKey) continue;
            $choices[$slot][(string)$key] = [
                'name' => (string)($item['name'] ?? (string)$key),
                'label' => (string)($item['name'] ?? (string)$key),
                'palette' => (array)($item['palette'] ?? []),
                'css' => (array)($item['css'] ?? []),
                'tone' => in_array((string)($item['tone'] ?? ''), ['light', 'dark'], true) ? (string)$item['tone'] : '',
                'group' => $groupLabel,
            ];
        }
    }
    return $choices;
}

/**
 * Aktuelle Auswahl: angelegte Looks, überschrieben durch GET `try_<slot>`.
 * Explizit leer bedeutet Standard; fehlend oder ungültig bleibt beim Angelegten.
 *
 * @return array<string, string>
 */
function game_look_try_selection(string $gameKey, array $choices, array $equipped, array $get): array
{
    $selection = [];
    foreach (array_keys($choices) as $slot) {
        $selection[(string)$slot] = '';
        $equippedKey = (string)($equipped[$gameKey . '.' . $slot] ?? '');
        if ($equippedKey !== '' && isset($choices[$slot][$equippedKey])) $selection[(string)$slot] = $equippedKey;
        $param = 'try_' . $slot;
        if (array_key_exists($param, $get)) {
            $raw = is_string($get[$param]) ? trim((string)$get[$param]) : null;
            if ($raw === '') $selection[(string)$slot] = '';
            elseif ($raw !== null && isset($choices[$slot][$raw])) $selection[(string)$slot] = $raw;
        }
    }
    return $selection;
}

/**
 * Ausgewählte Katalogartikel in Katalogreihenfolge (wie game_cosmetic_state()).
 *
 * @return array<int, array>
 */
function game_look_try_selected_items(string $gameKey, array $choices, array $selection): array
{
    $out = [];
    foreach (game_cosmetic_items() as $key => $item) {
        if (($item['game_key'] ?? '') !== $gameKey) continue;
        $slot = (string)($item['slot'] ?? '');
        if (!isset($selection[$slot]) || $selection[$slot] !== (string)$key) continue;
        if (!isset($choices[$slot][(string)$key])) continue;
        $out[] = $item;
    }
    return $out;
}

/** Palette der Auswahl: Standardwerte + Paletten der Looks in Katalogreihenfolge. */
function game_look_try_palette(string $gameKey, array $choices, array $selection): array
{
    $palette = game_cosmetic_default_palette($gameKey);
    foreach (game_look_try_selected_items($gameKey, $choices, $selection) as $item) {
        $palette = array_merge($palette, (array)($item['palette'] ?? []));
    }
    return $palette;
}

/** CSS-Werte und Helligkeitsstufe der Auswahl (Katalogreihenfolge). @return array{0:array,1:string} */
function game_look_try_merged_css(string $gameKey, array $choices, array $selection): array
{
    $css = [];
    $tone = '';
    foreach (game_look_try_selected_items($gameKey, $choices, $selection) as $item) {
        $css = array_merge($css, (array)($item['css'] ?? []));
        $itemTone = (string)($item['tone'] ?? '');
        if (in_array($itemTone, ['light', 'dark'], true)) $tone = $itemTone;
    }
    return [$css, $tone];
}

// ---------------------------------------------------------------- Prüfregeln

/**
 * Prüft eine Auswahl und liefert die Messwerte in der Reihenfolge der
 * Definition. null bedeutet: Regel in dieser Kombination nicht anwendbar.
 *
 * @return array<int, ?float>
 */
function game_look_try_values(string $gameKey, array $choices, array $selection): array
{
    $def = game_look_try_defs()[$gameKey] ?? null;
    if ($def === null) return [];
    $values = [];
    $push = static function (?float $value) use (&$values): void {
        $values[] = $value === null ? null : round($value, 2);
    };
    if ($def['canvas']) return game_look_try_values_canvas($gameKey, $choices, $selection);
    [$css, $tone] = game_look_try_merged_css($gameKey, $choices, $selection);
    $tok = game_look_try_tokens();

    switch ($gameKey) {
        case 'sudoku':
            $surface = game_look_try_css_hex($css, 'board-surface', $tok['surface']);
            $boardBg = game_look_try_css_hex($css, 'board-bg', $tok['surface-2']);
            if ($tone === 'dark') {
                $number = game_look_try_hex($css['accent-2-on-dark'] ?? null) ?? game_look_try_hex($css['accent-2'] ?? null) ?? $tok['accent-2'];
                $given = game_look_try_hex($css['accent-on-dark'] ?? null) ?? game_look_try_hex($css['accent'] ?? null) ?? $tok['text'];
            } elseif ($tone === 'light') {
                $number = game_look_try_hex($css['accent-2-on-light'] ?? null) ?? game_look_try_hex($css['accent-2'] ?? null) ?? $tok['accent-2'];
                $given = game_look_try_hex($css['accent-on-light'] ?? null) ?? game_look_try_hex($css['accent'] ?? null) ?? $tok['text'];
            } else {
                $number = game_look_try_hex($css['accent-2'] ?? null) ?? $tok['accent-2'];
                $given = game_look_try_hex($css['accent'] ?? null) ?? $tok['text'];
            }
            $push($surface && $number ? game_palette_ratio($number, $surface) : null);
            $push($boardBg && $given ? game_palette_ratio($given, $boardBg) : null);
            break;

        case 'minesweeper':
            $tileOpen = game_look_try_css_hex($css, 'tile-open', $tok['surface']);
            $number = game_look_try_css_hex($css, 'number', $tok['text']);
            $tileBg = game_look_try_css_hex($css, 'tile-bg', $tok['surface-3']);
            $flag = game_look_try_css_hex($css, 'flag', '#f87171');
            $push($tileOpen && $number ? game_palette_ratio($number, $tileOpen) : null);
            $push($tileBg && $flag ? game_palette_ratio($flag, $tileBg) : null);
            $push($tileOpen ? game_palette_ratio('#f87171', $tileOpen) : null);
            break;

        case 'g2048':
            $filter = (string)game_look_try_css($css, 'tile-filter', '');
            $boardBg = game_look_try_css_hex($css, 'board-bg', $tok['surface-2']);
            $surface = game_look_try_css_hex($css, 'board-surface', $tok['surface-3']);
            $cell = ($boardBg && $surface) ? game_palette_mix($boardBg, $surface, 0.55) : null;
            $tiles = game_look_try_filter_all(['#eee4da', '#f2b179', '#edcf72', '#edc22e'], $filter);
            $push($cell ? game_look_try_min_delta($tiles, [$cell]) : null);
            break;

        case 'blockblast':
            $filter = (string)game_look_try_css($css, 'block-filter', '');
            $boardBg = game_look_try_css_hex($css, 'board-bg', $tok['surface-2']);
            $base = [
                '#fb7185', '#e11d48', '#fbbf24', '#d97706', '#34d399', '#059669', '#58a6ff', '#0891b2',
                '#58a6ff', '#1d4ed8', '#f0b45b', '#b45309', '#fb923c', '#c2410c', '#a3e635', '#4d7c0f',
            ];
            $blocks = game_look_try_filter_all($base, $filter);
            $push($boardBg ? game_look_try_min_delta($blocks, [$boardBg]) : null);
            break;

        case 'blockfill':
            $boardBg = game_look_try_css_hex($css, 'board-bg', $tok['surface-2']);
            $stoneValue = game_look_try_css($css, 'block-bg') ?? game_look_try_css($css, 'board-surface');
            $stones = game_look_try_stops($stoneValue);
            if ($stones === []) $stones = ['#5a6488', '#3b4464'];
            $stones = game_look_try_filter_all($stones, (string)game_look_try_css($css, 'block-filter', ''));
            $push($boardBg ? game_look_try_min_delta($stones, [$boardBg]) : null);
            break;

        case 'maze':
            $boardBg = game_look_try_css_hex($css, 'board-bg', $tok['surface-2']);
            $wallValue = game_look_try_css($css, 'wall-bg');
            $walls = $wallValue !== null ? game_look_try_stops($wallValue) : ['#202638', '#111522'];
            $walls = game_look_try_filter_all($walls, (string)game_look_try_css($css, 'wall-filter', ''));
            $pathValue = game_look_try_css($css, 'board-surface');
            $paths = $pathValue !== null ? game_look_try_stops($pathValue) : ['#596384', '#3b4563'];
            $paths = game_look_try_filter_all($paths, (string)game_look_try_css($css, 'path-filter', ''));
            $push(game_look_try_min_ratio($walls, $paths));
            $push($boardBg ? game_look_try_min_ratio($paths, [$boardBg]) : null);
            break;

        case 'meowdoku':
            $boardBg = game_look_try_css_hex($css, 'board-bg', '#0b0d14');
            $boardFilter = (string)game_look_try_css($css, 'board-filter', '');
            $crownFilter = (string)game_look_try_css($css, 'crown-filter', '');
            $regions = [];
            $regionCss = (string)@file_get_contents(APP_ROOT . '/games/meowdoku/style.css');
            if (preg_match_all('/\.gp-meowdoku\s+\.rg-\d+\s*\{[^}]*background:\s*([^;]+);/', $regionCss, $rm) > 0) {
                foreach ($rm[1] as $gradient) {
                    foreach (game_look_try_stops($gradient) as $hex) $regions[] = $hex;
                }
            }
            if ($regions === []) $regions = ['#1f5c4a', '#164437'];
            $regions = game_look_try_filter_all($regions, $boardFilter);
            $crown = game_look_try_filter_apply('#fbbf24', $crownFilter);
            $push(game_look_try_min_ratio([$crown], $regions));
            $push($boardBg ? game_look_try_min_ratio($regions, [$boardBg]) : null);
            break;

        case 'connect-tracks':
            $cellBg = game_look_try_css($css, 'cell-bg') ?? 'linear-gradient(145deg, #1b2430, #141b25)';
            $cellStops = game_look_try_stops($cellBg);
            if ($cellStops === []) $cellStops = ['#1b2430', '#141b25'];
            $track = game_look_try_css_hex($css, 'track', '#34d399');
            $given = game_look_try_css_hex($css, 'track-given', '#60a5fa');
            $alt = game_look_try_css_hex($css, 'track-alt', '#fbbf24');
            $push($track ? game_look_try_min_ratio([$track], $cellStops) : null);
            $push($given ? game_look_try_min_ratio([$given], $cellStops) : null);
            $push($alt ? game_look_try_min_ratio([$alt], $cellStops) : null);
            break;

        case 'chess':
            $light = game_look_try_css_hex($css, 'square-light', '#f0d9b5');
            $dark = game_look_try_css_hex($css, 'square-dark', '#b58863');
            $filter = (string)game_look_try_css($css, 'piece-filter', '');
            $pieces = game_look_try_filter_all(['#f8fafc', '#12151f'], $filter);
            $push($light && $dark ? game_palette_ratio($light, $dark) : null);
            $push(game_look_try_min_delta($pieces, array_values(array_filter([$light, $dark]))));
            break;

        case 'connect-four':
            $x = game_look_try_css_hex($css, 'cf-x', '#facc15');
            $o = game_look_try_css_hex($css, 'cf-o', '#ef4444');
            $cell = game_look_try_css_hex($css, 'cf-board-2', '#0a0f22');
            $push($x && $cell ? game_palette_ratio($x, $cell) : null);
            $push($o && $cell ? game_palette_ratio($o, $cell) : null);
            $push($x && $o ? game_palette_delta_e($x, $o) : null);
            break;

        case 'reversi':
            $board = game_look_try_css_hex($css, 'rv-board', '#2f7355');
            $black = game_look_try_css_hex($css, 'rv-black', '#141821');
            $white = game_look_try_css_hex($css, 'rv-white', '#f2f5fb');
            $ring = game_look_try_css_hex($css, 'rv-ring', null);
            $push($white && $board ? game_palette_ratio($white, $board) : null);
            // Ein heller Stein-Rand umrahmt den Stein; dann trägt der Rand die
            // Erkennbarkeit und der dunkle Stein wird nicht zusätzlich gemessen.
            $push(($ring === null && $black && $board) ? game_palette_ratio($black, $board) : null);
            $push($ring && $board ? game_palette_ratio($ring, $board) : null);
            break;

        case 'memory':
            $back = game_look_try_css_hex($css, 'card-back', $tok['surface-2']);
            $edgeRaw = game_look_try_css($css, 'card-edge', 'rgba(88, 166, 255, .42)');
            $edge = ($back && $edgeRaw !== null) ? game_look_try_over($edgeRaw, $back) : null;
            $tableBg = game_look_try_css_hex($css, 'table-bg', $tok['bg']);
            $tableSurface = game_look_try_css_hex($css, 'table-surface', null);
            $table = $tableSurface ?? $tableBg;
            $push($back && $edge ? game_palette_ratio($edge, $back) : null);
            $push($edge && $table ? game_palette_ratio($edge, $table) : null);
            break;

        case 'tic-tac-toe':
            $markX = game_look_try_css_hex($css, 'mark-x', $tok['accent']);
            $markO = game_look_try_css_hex($css, 'mark-o', $tok['accent-2']);
            $surface = game_look_try_css_hex($css, 'board-surface', $tok['surface-2']);
            $line = game_look_try_css_hex($css, 'line', $tok['border-strong']);
            $push($markX && $surface ? game_palette_ratio($markX, $surface) : null);
            $push($markO && $surface ? game_palette_ratio($markO, $surface) : null);
            $push($line && $surface ? game_palette_ratio($line, $surface) : null);
            break;

        case 'wordle':
            $g = game_look_try_css_hex($css, 'wd-g', '#22c55e');
            $y = game_look_try_css_hex($css, 'wd-y', '#eab308');
            $x = game_look_try_css_hex($css, 'wd-x', '#3a4152');
            $gText = game_look_try_css_hex($css, 'wd-g-text', '#06230f');
            $yText = game_look_try_css_hex($css, 'wd-y-text', '#241a00');
            $keyBg = game_look_try_css_hex($css, 'key-bg', $tok['surface-2']);
            $keyText = game_look_try_css_hex($css, 'key-text', $tok['text']);
            $keyBorder = game_look_try_css_hex($css, 'key-border', $tok['border-strong']);
            $push($g && $gText ? game_palette_ratio($gText, $g) : null);
            $push($y && $yText ? game_palette_ratio($yText, $y) : null);
            $push($x ? game_palette_ratio('#e7e9f3', $x) : null);
            $push($g && $gText ? game_palette_ratio($gText, $g) : null);
            $push($y && $yText ? game_palette_ratio($yText, $y) : null);
            $push($x ? game_palette_ratio('#b9bfd0', $x) : null);
            $push($keyBg && $keyText ? game_palette_ratio($keyText, $keyBg) : null);
            $push($keyBg && $keyBorder ? game_palette_ratio($keyBorder, $keyBg) : null);
            break;
    }
    return $values;
}

/** Prüfwerte der Canvas-Spiele (Palette). @return array<int, ?float> */
function game_look_try_values_canvas(string $gameKey, array $choices, array $selection): array
{
    $palette = game_look_try_palette($gameKey, $choices, $selection);
    $values = [];
    switch ($gameKey) {
        case 'flappy':
            $stops = game_flappy_sky_stops($palette);
            if ($stops === []) return [null, null];
            [$bird] = game_flappy_min_contrast((string)$palette['bird_body'], $stops);
            [$pipes] = game_flappy_min_contrast((string)$palette['pipe_body'], $stops);
            return [round($bird, 2), round($pipes, 2)];

        case 'snake':
            $sky = [(string)$palette['board_sky_top'], (string)$palette['board_sky_mid'], (string)$palette['board_sky_bottom']];
            $boards = [];
            foreach ($sky as $skyColor) {
                $boards[] = game_look_try_over((string)$palette['board_bg'], game_look_try_hex($skyColor) ?? '#000000');
            }
            $values[] = game_look_try_min_ratio([(string)$palette['snake_mid']], $boards);
            $values[] = game_look_try_min_ratio([(string)$palette['food_body']], $boards);
            $wallRatios = [];
            foreach ($boards as $boardColor) {
                $wall = game_look_try_over((string)$palette['board_wall'], $boardColor);
                $wallRatios[] = game_palette_ratio($wall, $boardColor);
            }
            $values[] = $wallRatios ? min($wallRatios) : null;
            return array_map(static fn(?float $v): ?float => $v === null ? null : round($v, 2), $values);

        case 'stack':
            $visibility = game_stack_visibility($palette);
            $values[] = round((float)$visibility['min'], 2);
            return $values;

        case 'pong':
            $vals = [
                game_palette_ratio((string)$palette['paddle_left'], (string)$palette['board_bg']),
                game_palette_ratio((string)$palette['paddle_right'], (string)$palette['board_bg']),
                game_palette_ratio((string)$palette['ball'], (string)$palette['board_bg']),
                game_palette_ratio((string)$palette['paddle_edge'], (string)$palette['paddle_left']),
                game_palette_ratio((string)$palette['paddle_edge'], (string)$palette['paddle_right']),
                game_palette_ratio((string)$palette['ball_edge'], (string)$palette['ball']),
                game_palette_ratio((string)$palette['board_line'], (string)$palette['board_bg']),
                game_palette_ratio((string)$palette['board_edge'], (string)$palette['board_bg']),
            ];
            return array_map(static fn(float $v): float => round($v, 2), $vals);
    }
    return $values;
}

/** Kombinationsschlüssel: gewählte Schlüssel in Slot-Reihenfolge, mit | getrennt. */
function game_look_try_combo_key(array $selection): string
{
    return implode('|', array_map('strval', array_values($selection)));
}

/** Ist eine Kombination lesbar? @param array<int,array{min:float}> $checks @param array<int,?float> $values */
function game_look_try_ok(array $checks, array $values): bool
{
    foreach ($checks as $i => $check) {
        $value = $values[$i] ?? null;
        if ($value !== null && $value < (float)$check['min']) return false;
    }
    return true;
}

/**
 * Prüft alle Kombinationen und liefert die zwischengespeicherte Matrix.
 *
 * @return array{checks:array<int,array{label:string,unit:string,min:float}>, results:array<string,array<int,?float>>, warnings:array<int,array<int,string>>}
 */
function game_look_try_matrix(string $gameKey, array $choices): array
{
    $def = game_look_try_defs()[$gameKey];
    $slots = $def['slots'];
    $signatureData = [
        'method' => GAME_LOOK_TRY_METHOD,
        'game' => $gameKey,
        'checks' => $def['checks'],
        'choices' => [],
    ];
    foreach ($slots as $slot) {
        foreach ($choices[$slot] as $key => $choice) {
            $signatureData['choices'][$slot][(string)$key] = [$choice['palette'], $choice['css'], $choice['tone']];
        }
    }
    if ($gameKey === 'meowdoku') {
        // Regionsfarben kommen aus dem Spiel-Stylesheet und gehören in die Signatur.
        $regionCss = APP_ROOT . '/games/meowdoku/style.css';
        $signatureData['region_css'] = is_file($regionCss) ? md5((string)@file_get_contents($regionCss)) : '';
    }
    $signature = hash('sha256', (string)json_encode($signatureData));
    $file = APP_ROOT . '/storage/cache/look-try-' . preg_replace('/[^a-z0-9-]/', '', $gameKey) . '.json';
    $cached = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (is_array($cached) && ($cached['signature'] ?? '') === $signature
        && is_array($cached['results'] ?? null) && ($cached['checks'] ?? null) === $def['checks']) {
        $results = [];
        $valid = true;
        foreach ($cached['results'] as $comboKey => $values) {
            if (!is_array($values)) { $valid = false; break; }
            $clean = [];
            foreach (array_keys($def['checks']) as $i) {
                $v = $values[$i] ?? null;
                $clean[] = is_int($v) || is_float($v) ? (float)$v : null;
            }
            $results[(string)$comboKey] = $clean;
        }
        if ($valid) return game_look_try_matrix_result($def['checks'], $results);
    }

    $results = [];
    $walk = static function (int $index, array $selection) use (&$walk, &$results, $slots, $choices, $gameKey, $def): void {
        if ($index >= count($slots)) {
            $results[game_look_try_combo_key($selection)] = game_look_try_values($gameKey, $choices, $selection);
            return;
        }
        $slot = $slots[$index];
        foreach (array_keys($choices[$slot]) as $key) {
            $next = $selection;
            $next[$slot] = (string)$key;
            $walk($index + 1, $next);
        }
    };
    $walk(0, []);
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (is_dir($dir)) {
        @file_put_contents($file, (string)json_encode(['signature' => $signature, 'checks' => $def['checks'], 'results' => $results]), LOCK_EX);
    }
    return game_look_try_matrix_result($def['checks'], $results);
}

/** Leitet aus den Ergebnissen Warnungen und Werte ab. */
function game_look_try_matrix_result(array $checks, array $results): array
{
    $warnings = [];
    foreach ($results as $comboKey => $values) {
        if (game_look_try_ok($checks, $values)) continue;
        $parts = explode('|', (string)$comboKey);
        $warnings[] = $parts;
    }
    return ['checks' => $checks, 'results' => $results, 'warnings' => $warnings];
}

/** Konfiguration für das Anprobe-Skript. */
function game_look_try_config(string $gameKey, array $choices, array $selection): array
{
    $def = game_look_try_defs()[$gameKey];
    $matrix = game_look_try_matrix($gameKey, $choices);
    $slots = $def['slots'];
    $slotLabels = (array)(game_cosmetic_games()[$gameKey]['slots'] ?? []);
    $config = [
        'game' => $gameKey,
        'kind' => $def['canvas'] ? 'canvas' : 'dom',
        'slots' => $slots,
        'labels' => array_map(static fn(string $s): string => (string)($slotLabels[$s] ?? $s), $slots),
        'checks' => $matrix['checks'],
        'results' => $matrix['results'],
        'warnings' => $matrix['warnings'],
        'texts' => [
            'ok_badge' => 'Gut lesbar', 'ok_text' => $def['ok_text'],
            'warn_badge' => 'Kontrast gering', 'warn_text' => $def['warn_text'],
        ],
    ];
    $order = [];
    foreach ($slots as $slot) {
        $config[$slot] = [];
        foreach ($choices[$slot] as $key => $choice) {
            $config[$slot][(string)$key] = [
                'name' => $choice['name'],
                'palette' => $choice['palette'],
                'css' => $choice['css'],
                'tone' => $choice['tone'],
            ];
        }
    }
    foreach (game_cosmetic_items() as $key => $item) {
        if (($item['game_key'] ?? '') !== $gameKey) continue;
        $slot = (string)($item['slot'] ?? '');
        if (!isset($choices[$slot][(string)$key])) continue;
        $order[] = [$slot, (string)$key];
    }
    $config['order'] = $order;
    return $config;
}

/** Status einer Kombination: Warnung, verletzte Regeln, Texte, Werte. */
function game_look_try_status(array $config, array $selection): array
{
    $comboKey = game_look_try_combo_key($selection);
    $values = $config['results'][$comboKey] ?? [];
    $checks = $config['checks'] ?? [];
    $failed = [];
    $list = [];
    foreach ($checks as $i => $check) {
        $value = $values[$i] ?? null;
        $ok = $value === null || $value >= (float)$check['min'];
        if (!$ok) $failed[] = (string)$check['label'];
        $list[] = ['label' => (string)$check['label'], 'unit' => (string)$check['unit'], 'min' => (float)$check['min'], 'value' => $value, 'ok' => $ok];
    }
    $warn = !game_look_try_ok($checks, $values);
    $texts = (array)($config['texts'] ?? []);
    $badge = $warn ? (string)($texts['warn_badge'] ?? 'Kontrast gering') : (string)($texts['ok_badge'] ?? 'Gut lesbar');
    $text = $warn
        ? str_replace('{parts}', implode(', ', $failed), (string)($texts['warn_text'] ?? ''))
        : (string)($texts['ok_text'] ?? '');
    return ['warn' => $warn, 'failed' => $failed, 'badge' => $badge, 'text' => $text, 'list' => $list];
}

/** Messwert formatieren, z. B. „6,2:1“ oder „ΔE 24,1“. */
function game_look_try_format_value(?float $value, string $unit): string
{
    if ($value === null) return '–';
    $number = number_format($value, 1, ',', '.');
    return $unit === 'delta' ? 'ΔE ' . $number : $number . ':1';
}

/** Kleinsten Wert einer Regel formatieren, z. B. „mind. 3,0:1“ oder „mind. ΔE 19“. */
function game_look_try_format_min(float $min, string $unit): string
{
    if ($unit === 'delta') return 'mind. ΔE ' . rtrim(rtrim(number_format($min, 1, ',', ''), '0'), ',');
    return 'mind. ' . number_format($min, 1, ',', '') . ':1';
}

/** Beschriftung der Anprobe für das Bild (aria-label). */
function game_look_try_aria_label(array $choices, array $selection): string
{
    $names = [];
    foreach ($selection as $slot => $key) {
        $names[] = (string)($choices[$slot][$key]['name'] ?? $key);
    }
    return 'Anprobe: ' . implode(' mit ', $names);
}

// ---------------------------------------------------------------- Szenen der DOM-Spiele

/** Szenen-Markup eines DOM-Spiels (Farben kommen aus den --look-Variablen). */
function game_look_try_scene_html(string $gameKey): string
{
    switch ($gameKey) {
        case 'sudoku':
            // Einfaches 9×9-Muster: Vorgaben in der oberen Hälfte, Eingaben darunter.
            $givens = [
                0 => '5', 1 => '3', 4 => '7', 9 => '6', 12 => '1', 14 => '5',
                19 => '9', 20 => '8', 25 => '6', 27 => '8', 31 => '6', 35 => '3',
            ];
            $entries = [10 => '4', 13 => '2', 16 => '7', 21 => '6', 22 => '1', 28 => '3', 30 => '9', 33 => '2',
                36 => '4', 39 => '8', 41 => '3', 43 => '1', 38 => '7', 18 => '4', 24 => '2', 32 => '5', 34 => '9'];
            $html = '<div class="lt-sudoku" aria-hidden="true">';
            for ($i = 0; $i < 81; $i++) {
                if (isset($givens[$i])) $html .= '<span class="lt-su-cell is-given">' . $givens[$i] . '</span>';
                elseif (isset($entries[$i])) $html .= '<span class="lt-su-cell">' . $entries[$i] . '</span>';
                else $html .= '<span class="lt-su-cell"></span>';
            }
            return $html . '</div>';

        case 'minesweeper':
            $cells = [
                ['open', '1'], ['open', '2'], ['closed', ''], ['flag', ''], ['closed', ''],
                ['open', '2'], ['flag', ''], ['closed', ''], ['open', '1'], ['closed', ''],
                ['closed', ''], ['open', '1'], ['flag', ''], ['closed', ''], ['mine', ''],
                ['flag', ''], ['closed', ''], ['open', '2'], ['closed', ''], ['closed', ''],
            ];
            $html = '<div class="lt-ms-board" aria-hidden="true">';
            foreach ($cells as [$kind, $label]) {
                if ($kind === 'open') $html .= '<span class="lt-ms-cell is-open">' . $label . '</span>';
                elseif ($kind === 'closed') $html .= '<span class="lt-ms-cell"></span>';
                elseif ($kind === 'flag') $html .= '<span class="lt-ms-cell is-flag"><i class="lt-ms-pole"></i><i class="lt-ms-flag"></i></span>';
                else $html .= '<span class="lt-ms-cell is-open is-mine"><i class="lt-ms-mine"></i></span>';
            }
            return $html . '</div>';

        case 'g2048':
            $tiles = [2 => '2', 6 => '8', 9 => '128', 14 => '2048'];
            $html = '<div class="lt-2048" aria-hidden="true">';
            for ($i = 0; $i < 16; $i++) {
                if (isset($tiles[$i])) {
                    $value = $tiles[$i];
                    $html .= '<span class="lt-tile t' . $value . '">' . $value . '</span>';
                } else {
                    $html .= '<span class="lt-cell"></span>';
                }
            }
            return $html . '</div>';

        case 'blockblast':
            $board = ['c0', '', 'c2', '', '', 'c5', '', '', '', 'c7', '', 'c1', '', '', '', 'c4'];
            $html = '<div class="lt-blast" aria-hidden="true"><div class="lt-blast-board">';
            foreach ($board as $class) {
                $html .= $class === '' ? '<span class="lt-blast-cell"></span>' : '<span class="lt-blast-cell"><i class="lt-blast-block ' . $class . '"></i></span>';
            }
            $html .= '</div><div class="lt-blast-tray">';
            for ($i = 0; $i < 8; $i++) $html .= '<i class="lt-blast-block c' . $i . '"></i>';
            return $html . '</div></div>';

        case 'blockfill':
            $cells = [
                'gap', 'stone', 'path', 'path', 'finish', 'gap',
                'gap', 'stone', 'stone', 'path', 'stone', 'stone',
                'stone', 'stone', 'gap', 'path', 'stone', 'stone',
                'stone', 'stone', 'stone', 'path', 'stone', 'stone',
                'gap', 'stone', 'stone', 'stone', 'stone', 'gap',
                'gap', 'gap', 'stone', 'stone', 'gap', 'gap',
            ];
            $html = '<div class="lt-bf-board" aria-hidden="true">';
            foreach ($cells as $kind) {
                $class = match ($kind) { 'gap' => 'is-gap', 'path' => 'is-path', 'finish' => 'is-finish', default => 'is-stone' };
                $html .= '<span class="lt-bf-cell ' . $class . '"></span>';
            }
            return $html . '</div>';

        case 'maze':
            $cells = [
                'w', 'w', 'w', 'w', 'w', 'w',
                'w', 'f', 'f', 'f', 'w', 'w',
                'w', 'f', 'w', 'f', 'f', 'w',
                'w', 'f', 'w', 'w', 'f', 'w',
                'w', 'f', 'f', 'f', 'f', 'w',
                'w', 'w', 'w', 'w', 'w', 'w',
            ];
            $html = '<div class="lt-maze" aria-hidden="true">';
            foreach ($cells as $i => $kind) {
                if ($kind === 'w') $html .= '<span class="lt-maze-tile is-wall"></span>';
                elseif ($i === 20) $html .= '<span class="lt-maze-tile is-floor is-player"></span>';
                else $html .= '<span class="lt-maze-tile is-floor"></span>';
            }
            return $html . '</div>';

        case 'meowdoku':
            $crowns = [5, 14];
            $html = '<div class="lt-mk-board" aria-hidden="true">';
            for ($i = 0; $i < 16; $i++) {
                $html .= '<span class="lt-mk-cell rg-' . $i . '"><i class="mk-bg"></i>'
                    . (in_array($i, $crowns, true) ? '<span class="mk-glyph">👑</span>' : '') . '</span>';
            }
            return $html . '</div>';

        case 'connect-tracks':
            $cells = [
                'track', 'track', 'given', 'endpoint',
                '', 'track', '', '',
                'given', 'track', 'track', 'track',
                'endpoint', '', '', 'given',
            ];
            $html = '<div class="lt-gw-board" aria-hidden="true">';
            foreach ($cells as $kind) {
                if ($kind === '') { $html .= '<span class="lt-gw-cell"></span>'; continue; }
                $class = match ($kind) { 'given' => ' is-given', 'endpoint' => ' is-endpoint', default => '' };
                $line = $kind === 'endpoint' ? 'is-dot' : ($kind === 'given' ? 'is-vertical' : 'is-horizontal');
                $html .= '<span class="lt-gw-cell' . $class . '"><i class="lt-gw-line ' . $line . '"></i></span>';
            }
            return $html . '</div>';

        case 'chess':
            $squares = [
                ['l', '♜', 'b'], ['d', '♞', 'b'], ['l', '', ''], ['d', '♚', 'b'],
                ['d', '', ''], ['l', '♟', 'b'], ['d', '', ''], ['l', '', ''],
                ['l', '', ''], ['d', '', ''], ['l', '♙', 'w'], ['d', '', ''],
                ['d', '♔', 'w'], ['l', '', ''], ['d', '', ''], ['l', '♕', 'w'],
            ];
            $html = '<div class="lt-chess" aria-hidden="true">';
            foreach ($squares as [$shade, $glyph, $color]) {
                $html .= '<span class="lt-chess-sq ' . ($shade === 'l' ? 'is-light' : 'is-dark') . '">';
                if ($glyph !== '') $html .= '<span class="lt-chess-piece ' . $color . '">' . $glyph . '</span>';
                $html .= '</span>';
            }
            return $html . '</div>';

        case 'connect-four':
            $cells = [
                '', '', 'o', 'x', '',
                '', 'x', 'o', 'x', '',
                'o', 'x', 'o', '', '',
                'x', 'o', 'x', 'o', 'x',
            ];
            $html = '<div class="lt-cf-board" aria-hidden="true">';
            foreach ($cells as $cell) {
                $html .= '<span class="lt-cf-cell">' . ($cell === 'x' ? '<i class="lt-cf-token cf-x"></i>' : ($cell === 'o' ? '<i class="lt-cf-token cf-o"></i>' : '')) . '</span>';
            }
            return $html . '</div>';

        case 'reversi':
            $cells = [
                '', '', '', '', '', '',
                '', 'b', 'w', '', '', '',
                '', 'w', 'b', 'w', '', '',
                '', '', 'b', '', '', '',
            ];
            $html = '<div class="lt-rv-board" aria-hidden="true">';
            foreach ($cells as $cell) {
                $stone = $cell === 'b' ? '<i class="lt-rv-stone is-black"></i>' : ($cell === 'w' ? '<i class="lt-rv-stone is-white"></i>' : '');
                $html .= '<span class="lt-rv-cell">' . $stone . '</span>';
            }
            return $html . '</div>';

        case 'memory':
            $html = '<div class="lt-mem-table" aria-hidden="true"><div class="lt-mem-grid">';
            for ($i = 0; $i < 6; $i++) $html .= '<span class="lt-mem-card"></span>';
            return $html . '</div></div>';

        case 'tic-tac-toe':
            $marks = ['x', '', 'o', '', 'x', 'o', 'o', '', 'x'];
            $html = '<div class="lt-ttt-board" aria-hidden="true">';
            foreach ($marks as $mark) {
                $html .= '<span class="lt-ttt-cell">' . ($mark === 'x' ? '<i class="lt-ttt-x">X</i>' : ($mark === 'o' ? '<i class="lt-ttt-o">O</i>' : '')) . '</span>';
            }
            return $html . '</div>';

        case 'wordle':
            $tiles = [['W', 'g'], ['O', 'y'], ['R', 'x'], ['T', 'g'], ['E', 'x']];
            $keys = [['Q', ''], ['W', 'g'], ['E', 'y'], ['R', 'x'], ['T', ''], ['Z', '']];
            $html = '<div class="lt-wordle" aria-hidden="true"><div class="lt-wd-row">';
            foreach ($tiles as [$letter, $state]) $html .= '<span class="lt-wd-tile ' . $state . '">' . $letter . '</span>';
            $html .= '</div><div class="lt-wd-keys">';
            foreach ($keys as [$letter, $state]) {
                $class = $state === '' ? '' : ' ' . $state;
                $html .= '<span class="lt-wd-key' . $class . '">' . $letter . '</span>';
            }
            return $html . '</div></div>';
    }
    return '';
}

/** Abschnitt „Anprobe“ im Looks-Tab. */
function game_look_try_render_section(string $gameKey, array $anprobe): string
{
    $def = game_look_try_defs()[$gameKey];
    $choices = $anprobe['choices'];
    $current = $anprobe['current'];
    $config = $anprobe['config'];
    $status = $anprobe['status'];
    $warn = $status['warn'];
    $configJson = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $labels = $config['labels'];
    $slotCount = count($def['slots']);
    $ariaLabel = game_look_try_aria_label($choices, $current);
    $okCount = 0;
    foreach ($status['list'] as $item) if ($item['ok']) $okCount++;
    $totalCount = count($status['list']);
    $class = 'look-try look-try--' . e($gameKey) . ($slotCount >= 3 ? ' look-try--cols-' . $slotCount : '');
    ob_start();
    ?>
      <section class="<?= $class ?>" data-look-preview="<?= e((string)$configJson) ?>" aria-labelledby="look-try-title">
        <div class="look-try-head">
          <h3 class="looks-subtitle" id="look-try-title" tabindex="-1">Anprobe <span>kostenlos</span></h3>
          <p><?= e((string)$def['intro']) ?></p>
        </div>
        <div class="look-try-body">
          <div class="look-try-stage">
            <?php if ($def['canvas']): ?>
            <canvas class="look-try-canvas look-try-canvas--<?= e($gameKey) ?>" id="look-try-canvas" width="<?= $gameKey === 'pong' ? '480' : '360' ?>" height="<?= $gameKey === 'pong' ? '360' : '640' ?>" role="img"
                    aria-label="<?= e($ariaLabel) ?>" data-try-visual data-warn="<?= $warn ? '1' : '0' ?>">Dein Browser kann die Anprobe nicht als Bild anzeigen.</canvas>
            <?php else:
                [$sceneCss, $sceneTone] = game_look_try_merged_css($gameKey, $choices, $current);
                $style = game_cosmetic_style($sceneCss);
            ?>
            <div class="look-try-dom" data-try-scene data-try-game="<?= e($gameKey) ?>" role="img"
                 aria-label="<?= e($ariaLabel) ?>" data-warn="<?= $warn ? '1' : '0' ?>"<?= $sceneTone !== '' ? ' data-look-tone="' . e($sceneTone) . '"' : '' ?><?= $style !== '' ? ' style="' . e($style) . '"' : '' ?>>
              <?= game_look_try_scene_html($gameKey) ?>
            </div>
            <?php endif; ?>
          </div>
          <div class="look-try-panel">
            <form class="look-try-form" method="get" action="<?= e(url('shop.php')) ?>#anprobe">
              <input type="hidden" name="tab" value="looks">
              <input type="hidden" name="game" value="<?= e($gameKey) ?>">
              <?php foreach ($def['slots'] as $slot): ?>
              <label class="look-try-field" for="look-try-<?= e($slot) ?>">
                <span><?= e((string)($labels[$slot] ?? $slot)) ?></span>
                <select class="input" id="look-try-<?= e($slot) ?>" name="try_<?= e($slot) ?>" data-try-slot-select="<?= e($slot) ?>" data-try-<?= e($slot) ?>="">
                  <option value=""<?= $current[$slot] === '' ? ' selected' : '' ?>>Standard</option>
                  <?php foreach (['Kaufbar', 'Verdient'] as $groupLabel): ?>
                  <optgroup label="<?= e($groupLabel) ?>">
                    <?php foreach ($choices[$slot] as $choiceKey => $choice): if (($choice['group'] ?? '') !== $groupLabel) continue; ?>
                    <option value="<?= e((string)$choiceKey) ?>"<?= $current[$slot] === (string)$choiceKey ? ' selected' : '' ?>><?= e((string)($choice['label'] ?? $choice['name'])) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                  <?php endforeach; ?>
                </select>
              </label>
              <?php endforeach; ?>
              <noscript><button class="btn btn-secondary btn-sm" type="submit">Anprobe laden</button></noscript>
            </form>
            <div class="look-try-status <?= $warn ? 'is-warn' : 'is-ok' ?>" data-try-status data-warn="<?= $warn ? '1' : '0' ?>" role="status" aria-live="polite">
              <span class="look-try-badge" data-try-badge><?= e($status['badge']) ?></span>
              <span class="look-try-text" data-try-text><?= e($status['text']) ?></span>
            </div>
            <details class="look-try-checks" data-try-checks>
              <summary>Prüfwerte <span data-try-checks-summary><?= $okCount ?> von <?= $totalCount ?> Regeln erfüllt</span></summary>
              <ul data-try-check-list>
                <?php foreach ($status['list'] as $item): ?>
                <li data-ok="<?= $item['ok'] ? '1' : '0' ?>">
                  <span class="look-try-check-label"><?= e($item['label']) ?></span>
                  <strong data-try-check-value><?= e(game_look_try_format_value($item['value'], $item['unit'])) ?></strong>
                  <small><?= e(game_look_try_format_min($item['min'], $item['unit'])) ?></small>
                </li>
                <?php endforeach; ?>
              </ul>
            </details>
            <p class="look-try-hint"><?= e((string)$def['hint']) ?></p>
          </div>
        </div>
      </section>
    <?php
    return trim((string)ob_get_clean());
}

/** Anprobe-Daten für ein Spiel vorbereiten (null, wenn nicht unterstützt). */
function game_look_try_build(string $gameKey, array $gameInfo, array $equipped, array $get): ?array
{
    if (!game_look_try_supported($gameKey)) return null;
    $choices = game_look_try_choices($gameKey, $gameInfo);
    $current = game_look_try_selection($gameKey, $choices, $equipped, $get);
    $config = game_look_try_config($gameKey, $choices, $current);
    return [
        'choices' => $choices,
        'current' => $current,
        'config' => $config,
        'status' => game_look_try_status($config, $current),
    ];
}
