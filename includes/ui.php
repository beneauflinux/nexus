<?php
/**
 * UI-Helfer des Design-Systems: Logo, Icon-Set und Spiele-Grafiken.
 *
 * Die Grafiken sind bewusst aus den Mechaniken der Spiele abgeleitet:
 * ein Sudoku-Gitter, ein Schachbrett, vier gewinnt-Scheiben usw. So braucht
 * die Plattform keine erfundenen Screenshots und bleibt trotzdem visuell
 * konkret. Alle SVG-Klassen sind in assets/css/style.css definiert.
 */

/** Einheitliches Strich-Icon (24er-Raster). */
function icon(string $name, int $size = 18, string $class = ''): string
{
    static $paths = [
        'search' => '<circle cx="11" cy="11" r="6.4"/><path d="m15.8 15.8 4.6 4.6"/>',
        'play' => '<path d="M8 5.5v13l10.5-6.5z" fill="currentColor" stroke="none"/>',
        'arrow-right' => '<path d="M4.5 12h15M13 5.5l6.5 6.5-6.5 6.5"/>',
        'arrow-left' => '<path d="M19.5 12h-15M11 5.5 4.5 12l6.5 6.5"/>',
        'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'close' => '<path d="m6 6 12 12M18 6 6 18"/>',
        'user' => '<circle cx="12" cy="8" r="3.4"/><path d="M5.2 20c.8-4 3.3-6 6.8-6s6 2 6.8 6"/>',
        'users' => '<circle cx="9" cy="8" r="3"/><path d="M3 19c.6-3.4 2.8-5 6-5s5.4 1.6 6 5"/><path d="M16 5.5a3 3 0 0 1 0 5.8M18 14c2 .7 3.2 2.3 3.6 5"/>',
        'trophy' => '<path d="M8 4h8v5a4 4 0 0 1-8 0z"/><path d="M8 5H4.5v2.5A3.5 3.5 0 0 0 8 11M16 5h3.5v2.5A3.5 3.5 0 0 1 16 11"/><path d="M12 13v3M9 20h6M10 20v-2h4v2"/>',
        'target' => '<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="4"/><circle cx="12" cy="12" r="1" fill="currentColor" stroke="none"/>',
        'flame' => '<path d="M12 3c3.5 3.5 5.5 6.2 5.5 9.2A5.5 5.5 0 0 1 12 18a5.5 5.5 0 0 1-5.5-5.8C6.5 9.2 8.5 6.5 12 3Z"/><path d="M12 10c1.3 1.2 2 2.2 2 3.4a2 2 0 1 1-4 0c0-1.2.7-2.2 2-3.4Z"/>',
        'clock' => '<circle cx="12" cy="12" r="8"/><path d="M12 7.5V12l3 2"/>',
        'lock' => '<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7.5a4 4 0 0 1 8 0V10"/>',
        'unlock' => '<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7.5a4 4 0 0 1 7.5-2"/>',
        'check' => '<path d="m5 12.5 4.5 4.5L19 6.5"/>',
        'settings' => '<path d="M4 7h9M18 7h2M4 12h3M12 12h8M4 17h11M20 17h0"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="17" r="2"/>',
        'logout' => '<path d="M14 5H6v14h8M10 12h10M17 9l3 3-3 3"/>',
        'shield' => '<path d="M12 3 5 6v6c0 4 3 7 7 9 4-2 7-5 7-9V6z"/><path d="m9 12 2 2 4-4"/>',
        'spark' => '<path d="M12 3.5 13.7 9l5.5 1.7-5.5 1.7L12 18l-1.7-5.6L4.8 10.7 10.3 9z"/>',
        'gamepad' => '<path d="M7.5 7h9A4.5 4.5 0 0 1 21 11l-.6 5a2.5 2.5 0 0 1-4.2 1.5L14 15h-4l-2.2 2.5A2.5 2.5 0 0 1 3.6 16L3 11a4.5 4.5 0 0 1 4.5-4Z"/><path d="M8 10v3M6.5 11.5h3M16 10.5h.01M18 12.5h.01"/>',
        'coin' => '<path d="m12 3.8 6.2 4.6L12 20.2 5.8 8.4z"/><path d="M5.8 8.4h12.4M12 3.8v16.4M9.2 12h5.6"/>',
        'calendar' => '<rect x="4" y="5.5" width="16" height="14" rx="2"/><path d="M4 9.5h16M8 3.5v4M16 3.5v4"/>',
        'chart' => '<path d="M5 20V11M12 20V5M19 20v-6"/>',
        'store' => '<path d="M5 8h14l-1 12H6z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/>',
        'mail' => '<rect x="3.5" y="5.5" width="17" height="13" rx="2"/><path d="m4.5 7 7.5 6 7.5-6"/>',
        'home' => '<path d="m3.5 11 8.5-7 8.5 7"/><path d="M6 9.5V20h12V9.5"/>',
        'grid' => '<rect x="4" y="4" width="6.5" height="6.5" rx="1"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1"/>',
        'alert' => '<path d="M12 4 21 20H3z"/><path d="M12 9v5M12 17h.01"/>',
        'refresh' => '<path d="M20 11a8 8 0 1 0-2.3 5.7M20 5v6h-6"/>',
        'info' => '<circle cx="12" cy="12" r="8"/><path d="M12 11v5M12 7.8h.01"/>',
        'trash' => '<path d="M4 7h16M9 7V4.5h6V7M6 7l1 13h10l1-13M10 11v5M14 11v5"/>',
        'key' => '<circle cx="8" cy="8" r="4"/><path d="m11 11 9 9M16.5 16.5l2-2M14 14l2-2"/>',
        'save' => '<path d="M5 4h11l3 3v13H5z"/><path d="M8 4v5h7V4M8 20v-6h8v6"/>',
        'pencil' => '<path d="m5 19 1-4L17 4l3 3L9 18z"/><path d="M14 6l3 3"/>',
        'bolt' => '<path d="M13 3 5 14h6l-1 7 8-11h-6z"/>',
        'external' => '<path d="M14 5h5v5M19 5l-8 8M18 14v5H5V6h5"/>',
        'filter' => '<path d="M4 6h16M7 12h10M10 18h4"/>',
        'pause' => '<path d="M9 5v14M15 5v14"/>',
        'crown' => '<path d="m4 8 4 3 4-6 4 6 4-3-1.5 10h-13z"/><path d="M6.5 21h11"/>',
    ];
    $body = $paths[$name] ?? $paths['spark'];
    $classes = 'icon' . ($class !== '' ? ' ' . $class : '');
    return '<svg class="' . e($classes) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24"'
        . ' fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"'
        . ' aria-hidden="true" focusable="false">' . $body . '</svg>';
}

/** Markenzeichen: Hexagon mit N. */
function logo_mark(int $size = 28, string $class = ''): string
{
    $classes = 'brand-mark' . ($class !== '' ? ' ' . $class : '');
    return '<svg class="' . e($classes) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 32 32"'
        . ' fill="none" aria-hidden="true" focusable="false">'
        . '<path d="M16 2.9 27.2 9.3v13.4L16 29.1 4.8 22.7V9.3Z" stroke="currentColor" stroke-width="1.5" opacity=".55"/>'
        . '<path d="M11.6 21.2V10.8l8.8 10.4V10.8" stroke="#36d399" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>'
        . '</svg>';
}

/**
 * Spielgrafik als SVG. Die Formen erzählen die Mechanik, nicht das Genre.
 */
function game_art(string $coverKey): string
{
    $art = '';
    $grid = static function (float $x, float $y, float $w, float $h, int $cols, int $rows, string $class = 'ga-line-soft'): string {
        $out = '';
        for ($i = 1; $i < $cols; $i++) {
            $px = $x + ($w / $cols) * $i;
            $out .= '<path d="M' . round($px, 2) . ' ' . $y . 'v' . $h . '" class="' . $class . '"/>';
        }
        for ($i = 1; $i < $rows; $i++) {
            $py = $y + ($h / $rows) * $i;
            $out .= '<path d="M' . $x . ' ' . round($py, 2) . 'h' . $w . '" class="' . $class . '"/>';
        }
        return $out;
    };

    switch ($coverKey) {
        case 'sudoku':
            $art = '<rect x="46" y="12" width="68" height="76" rx="3" class="ga-fill"/>'
                . '<path d="M68.7 12v76M91.3 12v76M46 37.3h68M46 62.7h68" class="ga-line"/>'
                . $grid(46, 12, 68, 76, 9, 9)
                . '<rect x="47" y="13" width="7" height="7" class="ga-primary"/>'
                . '<rect x="70" y="63" width="7" height="7" class="ga-secondary"/>'
                . '<rect x="100" y="38" width="7" height="7" class="ga-primary"/>'
                . '<rect x="60" y="50" width="7" height="7" class="ga-primary" opacity=".38"/>';
            break;

        case 'tic-tac-toe':
            $art = '<path d="M69 14v72M93 14v72M44 38.7h74M44 62.3h74" class="ga-line"/>'
                . '<path d="m50 20 12 12M62 20 50 32" class="ga-primary-line"/>'
                . '<circle cx="104" cy="27" r="7" class="ga-secondary-line"/>'
                . '<circle cx="56" cy="56" r="7" class="ga-secondary-line"/>'
                . '<path d="m104 72 12 12M116 72l-12 12" class="ga-primary-line"/>';
            break;

        case 'memory':
            $art = '<rect x="24" y="27" width="26" height="36" rx="3" class="ga-line"/>'
                . '<rect x="56" y="27" width="26" height="36" rx="3" class="ga-fill-strong"/>'
                . '<rect x="88" y="27" width="26" height="36" rx="3" class="ga-fill-strong"/>'
                . '<rect x="120" y="27" width="26" height="36" rx="3" class="ga-line"/>'
                . '<path d="M61 42h16M61 48h16" class="ga-primary-line"/>'
                . '<path d="M93 42h16M93 48h16" class="ga-secondary-line"/>'
                . '<circle cx="37" cy="45" r="4" class="ga-primary"/>';
            break;

        case 'g2048':
            $vals = [2, 4, 8, 16, 32, 64];
            $pos = 0;
            for ($r = 0; $r < 4; $r++) {
                for ($c = 0; $c < 4; $c++) {
                    $x = 38 + $c * 22;
                    $y = 10 + $r * 20;
                    $filled = $pos < count($vals);
                    $art .= '<rect x="' . $x . '" y="' . $y . '" width="18" height="17" rx="2" class="' . ($filled ? 'ga-fill-strong' : 'ga-line') . '"/>';
                    if ($filled) {
                        $art .= '<text x="' . ($x + 9) . '" y="' . ($y + 12) . '" text-anchor="middle" class="ga-text">' . $vals[$pos] . '</text>';
                    }
                    $pos++;
                }
            }
            $art .= '<rect x="82" y="30" width="18" height="17" rx="2" class="ga-primary"/>'
                . '<text x="91" y="42" text-anchor="middle" class="ga-text" fill="#08130e">16</text>';
            break;

        case 'chess':
            for ($r = 0; $r < 4; $r++) {
                for ($c = 0; $c < 4; $c++) {
                    if (($r + $c) % 2 === 1) {
                        $art .= '<rect x="' . (46 + $c * 18) . '" y="' . (10 + $r * 18) . '" width="18" height="18" class="ga-fill-strong"/>';
                    }
                }
            }
            $art .= '<rect x="46" y="10" width="72" height="72" rx="2" class="ga-line"/>'
                . '<circle cx="82" cy="38" r="7" class="ga-primary"/>'
                . '<path d="M71 66c0-10 4-14 11-19 7 5 11 9 11 19z" class="ga-primary"/>'
                . '<rect x="69" y="67" width="26" height="4" rx="1" class="ga-primary"/>';
            break;

        case 'blockfill':
            $art = $grid(36, 14, 88, 68, 5, 4, 'ga-line-soft');
            for ($r = 0; $r < 4; $r++) {
                for ($c = 0; $c < 5; $c++) {
                    $art .= '<rect x="' . (36.6 + $c * 17.6) . '" y="' . (14.6 + $r * 17) . '" width="16.8" height="16.6" fill="none"/>';
                }
            }
            $art .= '<rect x="36" y="14" width="88" height="68" rx="2" class="ga-line"/>'
                . '<path d="M45 23h35v17H80v34h35" class="ga-primary-line"/>'
                . '<circle cx="45" cy="23" r="4" class="ga-primary"/>'
                . '<circle cx="115" cy="74" r="4" class="ga-secondary"/>';
            break;

        case 'maze':
            $art = '<path d="M30 14h100v18H53v18h77v18H50v16" class="ga-line"/>'
                . '<path d="M38 22h84v10H61v22h69v10H42v18" class="ga-line-soft"/>'
                . '<circle cx="36" cy="22" r="4" class="ga-primary"/>'
                . '<circle cx="128" cy="76" r="4" class="ga-secondary"/>';
            break;

        case 'blockblast':
            $blocks = [[0, 2], [1, 2], [2, 2], [3, 2], [1, 1], [2, 1], [2, 0], [4, 3], [5, 3], [5, 2]];
            foreach ($blocks as $i => [$c, $r]) {
                $art .= '<rect x="' . (40 + $c * 14) . '" y="' . (14 + $r * 14) . '" width="12" height="12" rx="2" class="' . ($i < 4 ? 'ga-primary' : ($i < 7 ? 'ga-secondary' : 'ga-fill-strong')) . '"/>';
            }
            $art .= '<path d="M39 39h84" class="ga-amber-line"/>';
            break;

        case 'flappy':
            $art = '<rect x="84" y="10" width="14" height="28" rx="3" class="ga-fill-strong"/>'
                . '<rect x="84" y="49" width="14" height="41" rx="3" class="ga-fill-strong"/>'
                . '<rect x="118" y="10" width="14" height="38" rx="3" class="ga-fill-strong"/>'
                . '<rect x="118" y="59" width="14" height="31" rx="3" class="ga-fill-strong"/>'
                . '<path d="M49 50h27M49 50l-8-5v10z" class="ga-primary-line"/>'
                . '<circle cx="52" cy="50" r="7" class="ga-primary"/>'
                . '<circle cx="50" cy="48" r="1.2" fill="#08130e"/>'
                . '<path d="M32 72c14-5 22-4 32-8" class="ga-line-soft"/>';
            break;

        case 'wordle':
            $tiles = [['W', 'ga-primary-line'], ['O', 'ga-fill-strong'], ['R', 'ga-amber-line'], ['T', 'ga-fill-strong'], ['E', 'ga-fill-strong']];
            foreach ($tiles as $i => [$letter, $class]) {
                $x = 28 + $i * 22;
                $art .= '<rect x="' . $x . '" y="36" width="18" height="18" rx="2" class="' . ($class === 'ga-fill-strong' ? 'ga-fill-strong' : 'ga-line') . '"/>'
                    . '<text x="' . ($x + 9) . '" y="49" text-anchor="middle" class="ga-text">' . $letter . '</text>';
            }
            $art .= '<rect x="28" y="36" width="18" height="18" rx="2" class="ga-primary"/>'
                . '<rect x="72" y="36" width="18" height="18" rx="2" class="ga-amber"/>';
            break;

        case 'connect-four':
            for ($r = 0; $r < 5; $r++) {
                for ($c = 0; $c < 7; $c++) {
                    $x = 31 + $c * 15;
                    $y = 18 + $r * 15;
                    $class = 'ga-line';
                    if (($c === 1 && $r === 4) || ($c === 2 && $r === 3) || ($c === 3 && $r === 2) || ($c === 4 && $r === 1)) {
                        $class = 'ga-primary';
                    }
                    $art .= '<circle cx="' . $x . '" cy="' . $y . '" r="5.4" class="' . $class . '"/>';
                }
            }
            break;

        case 'reversi':
            for ($r = 0; $r < 4; $r++) {
                for ($c = 0; $c < 4; $c++) {
                    $x = 49 + $c * 20;
                    $y = 20 + $r * 20;
                    $filled = ($r + $c) % 2 === 0;
                    $art .= '<circle cx="' . $x . '" cy="' . $y . '" r="7" class="' . ($filled ? 'ga-primary' : 'ga-fill-strong') . '"/>';
                }
            }
            $art .= '<circle cx="109" cy="60" r="7" class="ga-secondary"/>';
            break;

        case 'stack':
            $art = '<rect x="48" y="72" width="64" height="10" rx="2" class="ga-fill-strong"/>'
                . '<rect x="54" y="58" width="52" height="10" rx="2" class="ga-fill-strong"/>'
                . '<rect x="61" y="44" width="39" height="10" rx="2" class="ga-fill-strong"/>'
                . '<rect x="68" y="30" width="27" height="10" rx="2" class="ga-primary"/>'
                . '<rect x="75" y="16" width="15" height="10" rx="2" class="ga-amber"/>'
                . '<path d="M106 12v18" class="ga-line-soft"/>';
            break;

        case 'connect-tracks':
            $art = '<rect x="42" y="10" width="76" height="76" rx="4" class="ga-fill"/>'
                . $grid(42, 10, 76, 76, 4, 4, 'ga-line-soft')
                . '<path d="M61 10v19h19v19h19v19H80v10" class="ga-primary-line"/>'
                . '<circle cx="61" cy="10" r="3.4" class="ga-primary"/>'
                . '<circle cx="80" cy="86" r="3.4" class="ga-secondary"/>'
                . '<text x="61" y="21" text-anchor="middle" class="ga-text">A</text>'
                . '<text x="80" y="80" text-anchor="middle" class="ga-text">B</text>'
                . '<path d="M99 29v19h19" class="ga-amber-line"/>';
            break;

        case 'meowdoku':
            $art = '<rect x="42" y="12" width="76" height="76" rx="3" class="ga-fill"/>'
                . $grid(42, 12, 76, 76, 5, 5, 'ga-line-soft')
                . '<rect x="43" y="13" width="14" height="14" class="ga-secondary" opacity=".16"/>'
                . '<rect x="73" y="43" width="14" height="14" class="ga-primary" opacity=".14"/>'
                . '<path d="M59 30v-7l4 3 5-5 5 5 4-3v7z" class="ga-primary"/>'
                . '<path d="M94 75v-7l4 3 5-5 5 5 4-3v7z" class="ga-amber"/>';
            break;

        case 'minesweeper':
            $art = '<rect x="34" y="10" width="92" height="80" rx="4" class="ga-fill"/>'
                . $grid(34, 10, 92, 80, 8, 7, 'ga-line-soft')
                . '<rect x="35" y="11" width="11" height="11" class="ga-fill-strong"/>'
                . '<rect x="57" y="11" width="11" height="11" class="ga-fill-strong"/>'
                . '<rect x="80" y="11" width="11" height="11" class="ga-fill-strong"/>'
                . '<rect x="103" y="11" width="11" height="11" class="ga-fill-strong"/>'
                . '<circle cx="74" cy="48" r="8" class="ga-primary"/>'
                . '<path d="M74 36v-5M74 65v-5M62 48h-5M91 48h-5M66 40l-4-4M86 60l-4-4M82 40l4-4M62 60l4-4" class="ga-primary-line"/>'
                . '<path d="M112 34v24" class="ga-secondary-line"/>'
                . '<path d="M112 34h15l-4 6 4 6h-15z" class="ga-secondary"/>';
            break;

        case 'pong':
            $art = '<rect x="30" y="14" width="100" height="72" rx="4" class="ga-fill"/>'
                . '<path d="M80 18v64" class="ga-line-soft" stroke-dasharray="4 5"/>'
                . '<rect x="38" y="38" width="6" height="24" rx="2" class="ga-primary"/>'
                . '<rect x="116" y="28" width="6" height="24" rx="2" class="ga-secondary"/>'
                . '<circle cx="72" cy="58" r="4" class="ga-amber"/>'
                . '<rect x="30" y="14" width="100" height="72" rx="4" class="ga-line"/>';
            break;

        case 'snake':
            $art = '<rect x="38" y="10" width="84" height="80" rx="5" class="ga-fill"/>'
                . $grid(38, 10, 84, 80, 6, 6, 'ga-line-soft')
                . '<path d="M50 70h18V54h14V38h18" class="ga-primary-line"/>'
                . '<circle cx="50" cy="70" r="6" class="ga-primary"/>'
                . '<circle cx="100" cy="38" r="4" class="ga-secondary"/>'
                . '<circle cx="113" cy="61" r="5" class="ga-amber"/>';
            break;

        case 'default':
        default:
            $art = '<path d="M80 12 122 36v28L80 88 38 64V36Z" class="ga-line"/>'
                . '<path d="M66 66V34l28 32V34" class="ga-primary-line"/>';
            break;
    }

    return '<svg class="game-art" viewBox="0 0 160 100" aria-hidden="true" focusable="false">' . $art . '</svg>';
}

/**
 * Linke Marken-Spalte der Anmelde- und Registrierungsseiten.
 * Auf kleinen Bildschirmen wird sie per CSS ausgeblendet; die Formulare
 * bleiben dort ohne zusätzliche Deko vollständig nutzbar.
 */
function auth_aside(): string
{
    ob_start(); ?>
    <aside class="auth-aside">
        <a class="brand" href="<?= url('index.php') ?>" aria-label="NEXUS Arcade – Startseite">
            <?= logo_mark(26) ?>
            <span class="brand-name">NEXUS <em>ARCADE</em></span>
        </a>
        <div>
            <h2>Achtzehn Spiele. Ein Konto.</h2>
            <p>Bestwerte, Spielstände und Ranglisten bleiben bei dir – auf jedem Gerät.</p>
        </div>
        <ul class="auth-points">
            <li><?= icon('check', 15) ?> Kein Download, direkt im Browser</li>
            <li><?= icon('check', 15) ?> Fortschritt bleibt im Konto</li>
            <li><?= icon('check', 15) ?> Tägliche Challenges und Ranglisten</li>
        </ul>
        <p class="auth-aside-foot">NEXUS Arcade · Browserspiele mit Fortschritt</p>
    </aside>
    <?php return ob_get_clean();
}

/** Einheitliche Admin-Navigation; die aktive Seite ist kein Link. */
function admin_subnav(string $active): string
{
    $items = [
        ['index', 'Übersicht', 'home', 'admin/index.php'],
        ['users', 'Nutzer', 'users', 'admin/users.php'],
        ['contact', 'Kontakt', 'mail', 'admin/kontakt.php'],
        ['newsletter', 'Newsletter', 'mail', 'admin/newsletter.php'],
        ['analytics', 'Analyse', 'chart', 'admin/analytics.php'],
        ['store', 'Shop', 'store', 'admin/store.php'],
        ['games', 'Spiele', 'gamepad', 'admin/games.php'],
        ['check', 'System-Check', 'shield', 'admin/check.php'],
    ];
    $newContacts = contact_new_count();
    $html = '<div class="admin-subnav">';
    foreach ($items as [$key, $label, $ico, $path]) {
        $inner = icon($ico, 14) . ' ' . e($label);
        if ($key === 'contact' && $newContacts > 0) {
            $inner .= ' <span class="admin-subnav-count" aria-label="'
                . e(nf($newContacts)) . ' neue Kontaktanfragen">' . nf($newContacts) . '</span>';
        }
        // Reine Tabs statt Buttons: Ein Button-Rahmen wird von der
        // Grundlinie der Leiste unten abgeschnitten.
        $html .= $key === $active
            ? '<span class="admin-subnav-active">' . $inner . '</span>'
            : '<a href="' . url($path) . '">' . $inner . '</a>';
    }
    return $html . '</div>';
}

/**
 * Start-Gate für Solo-Runden. Bleibt versteckt, bis platform.js entscheidet,
 * ob die Runde automatisch beginnt oder auf einen bewussten Klick wartet.
 */
function game_start_gate(): string
{
    $settingsUrl = e(url('settings.php#spiele'));
    return '<section class="card game-start-gate" data-game-start-gate hidden aria-labelledby="game-start-title">'
        . '<div class="game-start-gate-copy">'
        . '<span class="game-start-gate-kicker">' . icon('play', 12) . ' Rundenstart</span>'
        . '<h2 id="game-start-title" data-game-start-title>Bereit für eine neue Runde?</h2>'
        . '<p data-game-start-text>Du hast eingestellt, dass neue Runden erst auf deinen Klick starten.</p>'
        . '</div>'
        . '<div class="game-start-gate-actions">'
        . '<button type="button" class="btn btn-primary" data-game-start>Runde starten</button>'
        . '<a class="btn btn-ghost btn-sm" href="' . $settingsUrl . '">Einstellungen</a>'
        . '</div>'
        . '</section>';
}
