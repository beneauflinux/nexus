<?php
/**
 * UI-Helfer des Design-Systems: Logo, Icon-Set und Spiele-Grafiken.
 *
 * Die Grafiken sind bewusst aus den Mechaniken der Spiele abgeleitet:
 * ein Sudoku-Gitter, ein Schachbrett, vier gewinnt-Scheiben usw. So braucht
 * die Plattform keine erfundenen Screenshots und bleibt trotzdem visuell
 * konkret. Alle SVG-Klassen sind in assets/css/style.css definiert.
 */

/** Pfade des allgemeinen Strich-Icon-Satzes (24er-Raster). */
function ui_icon_paths(): array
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
    return $paths;
}

/** Einheitliches Strich-Icon (24er-Raster). */
function icon(string $name, int $size = 18, string $class = ''): string
{
    $paths = ui_icon_paths();
    $body = $paths[$name] ?? $paths['spark'];
    $classes = 'icon' . ($class !== '' ? ' ' . $class : '');
    return '<svg class="' . e($classes) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24"'
        . ' fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"'
        . ' aria-hidden="true" focusable="false">' . $body . '</svg>';
}

/**
 * Fester eigener Symbolsatz für Erfolgs-Icons.
 *
 * Die früheren Emoji-Icons der Erfolge werden durch diese Strichsymbole im
 * 24er-Raster ersetzt. So sieht jeder Erfolg auf jedem Gerät gleich aus.
 * Die Namen stehen in `achievements.icon`; alte Emoji-Werte ordnet
 * achievement_icon_name() weiterhin einem Symbol zu.
 *
 * @return array<string,string> Symbolname => SVG-Innenteil
 */
function achievement_icon_paths(): array
{
    $ui = ui_icon_paths();
    $paths = [];
    foreach (['gamepad', 'crown', 'calendar', 'flame', 'bolt', 'target', 'trophy', 'users', 'search'] as $shared) {
        $paths[$shared] = $ui[$shared];
    }
    return $paths + [
        'joystick' => '<path d="M5.5 20h13"/><path d="M12 20v-7.5"/><circle cx="12" cy="8.5" r="3.4"/><path d="M7.5 16.2h9"/>',
        'rosette' => '<circle cx="12" cy="9" r="5.2"/><circle cx="12" cy="9" r="2.1"/><path d="m9.3 13.2-1 6.6 3.7-1.9 3.7 1.9-1-6.6"/>',
        'medal' => '<path d="M8.5 3.5h7L12 9z"/><circle cx="12" cy="15" r="5"/><circle cx="12" cy="15" r="1.7"/>',
        'diamond' => '<path d="M4.5 9 8 5h8l3.5 4L12 20z"/><path d="M4.5 9h15M9 9l3 11 3-11M8 5l1 4 3-4 3 4 1-4"/>',
        'chart' => '<path d="M4 20V5M4 20h16"/><path d="m7 15 4-4 3 2 5-6"/><path d="M15.5 7H19v3.5"/>',
        'star' => '<path d="m12 3.6 2.6 5.3 5.9.9-4.3 4.1 1 5.9L12 17l-5.2 2.8 1-5.9-4.3-4.1 5.9-.9z"/>',
        'abacus' => '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M4 9.3h16M4 14.7h16M8.5 4v5.3M15.5 9.3v5.4M11 14.7V20"/><circle cx="8.5" cy="7" r="1.2" fill="currentColor" stroke="none"/><circle cx="15.5" cy="12" r="1.2" fill="currentColor" stroke="none"/><circle cx="11" cy="17.3" r="1.2" fill="currentColor" stroke="none"/>',
        'puzzle' => '<path d="M4 7h3a1 1 0 0 0 1-1v-1a2 2 0 0 1 4 0v1a1 1 0 0 0 1 1h3a1 1 0 0 1 1 1v3a1 1 0 0 0 1 1h1a2 2 0 0 1 0 4h-1a1 1 0 0 0-1 1v3a1 1 0 0 1-1 1h-3a1 1 0 0 1-1-1v-1a2 2 0 0 0-4 0v1a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1h1a2 2 0 0 0 0-4H4a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1z"/>',
        'cards' => '<rect x="5.5" y="4" width="10" height="13" rx="2" transform="rotate(-8 10.5 10.5)"/><rect x="8.5" y="7" width="10" height="13" rx="2"/><path d="m13.5 10.4 2 2.7-2 2.7-2-2.7z"/>',
        'rocket' => '<path d="M12 3c2.8 1.8 4.2 4.6 4.2 7.8 0 2.1-.7 3.9-2 5.4h-4.4c-1.3-1.5-2-3.3-2-5.4C7.8 7.6 9.2 4.8 12 3Z"/><circle cx="12" cy="9.3" r="1.6"/><path d="M9.8 15.8 7 18l1.2 2 2.2-.8M14.2 15.8 17 18l-1.2 2-2.2-.8"/><path d="M10.4 17.6c.4 1.2 1 2 1.6 2.9.6-.9 1.2-1.7 1.6-2.9"/>',
        'heart' => '<path d="M12 20.3C8.2 17.5 4 13.8 4 9.7A4.3 4.3 0 0 1 12 7a4.3 4.3 0 0 1 8 2.7c0 4.1-4.2 7.8-8 10.6Z"/>',
        'chess-pawn' => '<circle cx="12" cy="6.6" r="2.6"/><path d="M9.8 9.8h4.4M9.8 10c0 2.9 1.3 4.3 1.3 6.5h1.8c0-2.2 1.3-3.6 1.3-6.5"/><path d="M7.5 20.5h9l-1.2-4h-6.6z"/>',
        'chess-rook' => '<path d="M7 20.5V9.5H5V5h3v2.2h2.2V5h3.6v2.2H16V5h3v4.5h-2v11z"/><path d="M5.5 20.5h13M9.5 13.5h5"/>',
        'robot' => '<rect x="5" y="7.5" width="14" height="11" rx="3"/><path d="M12 7.5V4.5"/><circle cx="12" cy="3.6" r="0.9"/><circle cx="9.3" cy="12.5" r="1" fill="currentColor" stroke="none"/><circle cx="14.7" cy="12.5" r="1" fill="currentColor" stroke="none"/><path d="M9 15.5h6M2.6 11.5v3M21.4 11.5v3"/>',
        'ghost' => '<path d="M5 20V10a7 7 0 0 1 14 0v10l-2.4-1.9L14.3 20 12 18.2 9.7 20 7.4 18.1z"/><circle cx="9.5" cy="10.3" r="1.1" fill="currentColor" stroke="none"/><circle cx="14.5" cy="10.3" r="1.1" fill="currentColor" stroke="none"/>',
        'castle' => '<path d="M5 20.5V8.5h3v2.5h3V8.5h2v2.5h3V8.5h3v12"/><path d="M3.5 20.5h17M10 20.5v-3.8a2 2 0 0 1 4 0v3.8"/>',
        'swords' => '<path d="M14.5 17.5 3 6V3h3l11.5 11.5"/><path d="M13 19l6-6"/><path d="M16 16l4 4"/><path d="M19 21l2-2"/><path d="M14.5 6.5 18 3h3v3l-3.5 3.5"/><path d="M5 14l4 4"/><path d="M7 17l-3 3"/><path d="M3 19l2 2"/>',
        'bricks' => '<rect x="4" y="5" width="16" height="14" rx="1"/><path d="M4 9.7h16M4 14.3h16M9.3 5v4.7M14.7 5v4.7M6.8 9.7v4.6M12 9.7v4.6M17.2 9.7v4.6M9.3 14.3V19M14.7 14.3V19"/>',
        'blocks' => '<rect x="4" y="4" width="16" height="16" rx="2"/><rect x="8.5" y="8.5" width="7" height="7" rx="1"/>',
        'checkered' => '<rect x="6" y="5" width="4" height="4.5" fill="currentColor" stroke="none"/><rect x="14" y="5" width="4" height="4.5" fill="currentColor" stroke="none"/><rect x="10" y="9.5" width="4" height="4.5" fill="currentColor" stroke="none"/><path d="M10 5v9M14 5v9M6 9.5h12"/><path d="M6 5h12v9H6z"/><path d="M6 21V4"/>',
        'bulb' => '<path d="M9 17.5h6M10 20.5h4"/><path d="M8.2 14.6a6 6 0 1 1 7.6 0c-.8.7-1.3 1.6-1.3 2.4h-5c0-.8-.5-1.7-1.3-2.4Z"/><path d="M10 11.6c.5-.7 1.2-1.1 2-1.1s1.5.4 2 1.1"/>',
        'palette' => '<path d="M12 3.5a8.5 8.5 0 1 0 0 17c1.4 0 2.2-.8 2.2-1.8 0-.7-.3-1.2-.3-1.8 0-.9.7-1.4 1.7-1.4h1.6a3.8 3.8 0 0 0 3.8-3.8c0-4.5-4-8.2-9-8.2Z"/><circle cx="7.8" cy="10.2" r="1" fill="currentColor" stroke="none"/><circle cx="11.4" cy="7.6" r="1" fill="currentColor" stroke="none"/><circle cx="15.5" cy="9" r="1" fill="currentColor" stroke="none"/><circle cx="7.6" cy="14" r="1" fill="currentColor" stroke="none"/>',
        'brush' => '<path d="m9.1 11.9 8-8a2.85 2.85 0 1 1 4 4l-8 8.1"/><path d="M7.1 15c-1.7 0-3 1.3-3 3 0 1.3-2.5 1.5-2 2 1.1 1.1 2.5 2 4 2 2.2 0 4-1.8 4-4a3 3 0 0 0-3-3Z"/>',
        'burst' => '<path d="M12 2.5 13.7 7.8 18.7 5.3 16.2 10.3 21.5 12 16.2 13.7 18.7 18.7 13.7 16.2 12 21.5 10.3 16.2 5.3 18.7 7.8 13.7 2.5 12 7.8 10.3 5.3 5.3 10.3 7.8Z"/><circle cx="12" cy="12" r="1.4"/>',
        'double' => '<rect x="3.5" y="6" width="13" height="5" rx="1.5"/><rect x="7.5" y="13" width="13" height="5" rx="1.5"/><path d="M19 4v3M17.5 5.5h3"/>',
        'bomb' => '<circle cx="10.5" cy="14.5" r="6"/><path d="M14.8 10.2 17.8 7.2"/><path d="m17.8 7.2 2.7-1.3M17.8 7.2l.3-2.8M17.8 7.2 20 8.6"/>',
        'bird' => '<circle cx="12.5" cy="12.5" r="5.8"/><path d="M18.3 12.2h2.7l-2.4 1.8"/><circle cx="14.2" cy="10.8" r="0.9" fill="currentColor" stroke="none"/><path d="M8.5 11.2c1.8-.3 3.4.4 4.4 1.9-1.7.7-3.3.3-4.4-1.9ZM11 18.2v2.6M14.2 18.2v2.6M9.5 20.8h3M12.7 20.8h3"/>',
        'feather' => '<path d="M20.2 12.2a6 6 0 0 0-8.5-8.5L5 10.5V19h8.5z"/><path d="M16 8 2 22M17.5 15H9"/>',
        'wind' => '<path d="M3.5 8h10a2.5 2.5 0 1 0-2.4-3.2"/><path d="M3.5 12.2h14.2a2.5 2.5 0 1 1-2.3 3.4"/><path d="M3.5 16.4h7.3a2.1 2.1 0 1 1-1.8 2.8"/>',
        'letter' => '<rect x="3.5" y="4" width="17" height="16" rx="2.5"/><path d="m7.5 16 4.5-9 4.5 9M9.2 12.8h5.6"/>',
        'note' => '<rect x="4" y="3.5" width="11" height="16" rx="2"/><path d="M7 8h5M7 11.5h5M7 15h3"/><path d="m13.3 18.2 6.2-6.2 2 2-6.2 6.2-2.6.6z"/>',
        'pen' => '<path d="M12 3.5 5.2 10.5l2.5 8.4L12 21l4.3-2.1 2.5-8.4z"/><path d="M12 3.5v9.2M8.7 19.2 12 15.8l3.3 3.4"/><circle cx="12" cy="15.8" r="1.1" fill="currentColor" stroke="none"/>',
        'crane' => '<path d="M4.5 20.5h6M7.5 20.5V5h11.5"/><path d="M7.5 5 4.5 8M15.5 5v5.5"/><path d="M15.5 10.5v3a1.6 1.6 0 1 0 2.2 1.6"/><path d="M10 20.5V13h5.5v7.5M7.5 8.5h8"/>',
        'disc' => '<circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="4.3"/>',
        'city' => '<path d="M3.5 20.5V11h5v9.5M8.5 20.5V7h6.5v13.5M15 20.5V12.5h5.5v8M3.5 20.5h17"/><path d="M11 10.5h1.5M11 14h1.5M11 17.5h1.5M17 15.5h1.5M17 18.2h1.5M5.5 14h1M5.5 17.2h1"/>',
        'sparkles' => '<path d="m10 3.8 1.7 4.5 4.5 1.7-4.5 1.7L10 16.2l-1.7-4.5L3.8 10l4.5-1.7z"/><path d="m17.6 12.5 1 2.4 2.4 1-2.4 1-1 2.4-1-2.4-2.4-1 2.4-1z"/><path d="M17.5 4v2.4M16.3 5.2h2.4"/>',
        'sprout' => '<path d="M12 21v-8"/><path d="M12 13c0-3.5 2.5-5.5 6.5-5.5 0 4-2.5 6-6.5 5.5ZM12 16c0-2.8-2-4.5-5.5-4.5 0 3.3 2 5 5.5 4.5Z"/><path d="M7.5 21h9"/>',
        'brain' => '<path d="M12 5.5a3 3 0 0 0-5.2-1.5A3 3 0 0 0 4 9a3 3 0 0 0 1.3 5.5A3 3 0 0 0 12 18.5a3 3 0 0 0 6.7-4A3 3 0 0 0 20 9a3 3 0 0 0-2.8-5A3 3 0 0 0 12 5.5Z"/><path d="M12 5.5v13M7.5 9.5c1.3 0 2 .8 2 2M16.5 9.5c-1.3 0-2 .8-2 2M8 14c1.2 0 2 .5 2.5 1.3M16 14c-1.2 0-2 .5-2.5 1.3"/>',
        'leaf' => '<path d="M19.5 4.5C11 4.5 5 8.8 5 15.2c0 2 1.3 3.8 3.5 3.8 6.4 0 10.5-6.5 11-14.5Z"/><path d="M4.5 20c2.8-4.8 6.5-8.3 11-10.5"/>',
        'ring' => '<circle cx="12" cy="12" r="7.5"/>',
        'cross' => '<path d="m6.5 6.5 11 11M17.5 6.5l-11 11"/>',
        'reversi' => '<path d="M12 3.5a8.5 8.5 0 0 1 0 17Z" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="8.5"/>',
        'tiles' => '<rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><rect x="13" y="13" width="7" height="7" rx="1.5" fill="currentColor" stroke="none"/>',
        'rails' => '<path d="M7 3.5v17M17 3.5v17"/><path d="M5 7h14M5 12h14M5 17h14"/>',
        'mask' => '<path d="M5 5c1.7 1 3.2 1.2 4.4.5.9.6 1.7.9 2.6.9s1.7-.3 2.6-.9c1.2.7 2.7.5 4.4-.5.4 3.6-.1 6.7-1.5 9.3-1.1 2-2.9 3.6-5.5 5.2-2.6-1.6-4.4-3.2-5.5-5.2C4.1 11.7 4.6 8.6 5 5Z"/><path d="m8 10.3 2.5 1.2-1.3 1.7M16 10.3l-2.5 1.2 1.3 1.7"/><path d="M9.5 16c1.6.8 3.4.8 5 0"/>',
        'snake' => '<path d="M9.6 7.5h5c3 0 5.4 2 5.4 4.7 0 2.6-2.3 4.3-5.4 4.3H9.6c-2.1 0-3.6 1.1-3.6 2.7 0 1.3 1 2.3 2.6 2.3h6.6"/><circle cx="7" cy="7.5" r="2.6"/><circle cx="6.3" cy="6.8" r="0.7" fill="currentColor" stroke="none"/><path d="M4.4 7.5 2.5 6.5M4.4 7.5 2.5 8.5"/>',
        'apple' => '<path d="M12 7.5c-1.5-1.5-4-1.3-5.5.5-2 2.4-1.5 6.8 1 10.2 1.1 1.5 2.5 2 4 1.2.3-.2.7-.2 1 0 1.5.8 2.9.3 4-1.2 2.5-3.4 3-7.8 1-10.2-1.5-1.8-4-2-5.5-.5Z"/><path d="M12 7.5c0-2.2 1.3-3.7 3.4-4.2M12 7.5c-.2-1.5-.9-2.7-2.2-3.5"/>',
        'rainbow' => '<path d="M3.5 20.2h17M5 19.5a7 7 0 0 1 14 0M8 19.5a4 4 0 0 1 8 0M10.6 19.5a1.4 1.4 0 0 1 2.8 0"/>',
        'box' => '<path d="M4 8.5 12 4l8 4.5v8L12 21l-8-4.5z"/><path d="M4 8.5 12 13l8-4.5M12 13v8M8 6.2l8 4.6"/>',
        'flag' => '<path d="M6 21V4M6 5h12l-2.5 3.5L18 12H6"/>',
        'broom' => '<path d="m19.5 4.5-7 7"/><path d="M9.3 10.2c2.2-.2 4.2.6 5.3 3.1L8.2 20.8l-4.5-4.5z"/><path d="m6.4 15 4.5 4.5M9.7 12.6l4.3 4.3"/>',
        'ban' => '<circle cx="12" cy="12" r="8.5"/><path d="m6 6 12 12"/>',
        'paddle' => '<circle cx="14" cy="10" r="6.5"/><path d="M9.6 14.2 4.5 20.5"/><circle cx="5" cy="5.5" r="1.8"/>',
        'building' => '<rect x="6.5" y="4" width="11" height="16.5" rx="1"/><path d="M3.5 20.5h17M9.5 8H11M13 8h1.5M9.5 11.7H11M13 11.7h1.5M9.5 15.4H11M13 15.4h1.5M11 20.5v-2.2h2v2.2"/>',
        'tower' => '<path d="M12 3.5 6.5 20.5h11z"/><path d="M12 3.5V2M10.2 9h3.6M8.8 13.5h6.4M9.7 17h4.6"/>',
        'gear' => '<circle cx="12" cy="12" r="3.2"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1.08-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1.08 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h.08a1.65 1.65 0 0 0 .92-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v.08a1.65 1.65 0 0 0 1.51.92H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'tree' => '<path d="M12 3.5 17 10h-3l3.5 5h-4V21h-3v-6h-4l3.5-5h-3z"/><path d="M8 21h8"/>',
        'planet' => '<circle cx="12" cy="12" r="5.2"/><ellipse cx="12" cy="12" rx="9.5" ry="3.4" transform="rotate(-24 12 12)"/><circle cx="18.5" cy="4.5" r="0.8" fill="currentColor" stroke="none"/><circle cx="5.5" cy="6" r="0.6" fill="currentColor" stroke="none"/>',
        'flask' => '<path d="M9.5 3.5h5M10 3.5v5.2L5.3 18a2 2 0 0 0 1.8 3h9.8a2 2 0 0 0 1.8-3L14 8.7V3.5"/><path d="M7.5 15h9"/><circle cx="14.5" cy="17.5" r="0.9" fill="currentColor" stroke="none"/>',
        'museum' => '<path d="M3 10 12 4.5 21 10z"/><path d="M5.5 10v8.5M10 10v8.5M14 10v8.5M18.5 10v8.5M4 18.5h16M3 21h18"/>',
    ];
}

/** Alte Emoji-Werte aus achievements.icon → Symbolname des eigenen Satzes. */
function achievement_icon_legacy_map(): array
{
    return [
        '🎮' => 'gamepad', '🕹️' => 'joystick', '💯' => 'rosette', '🥇' => 'medal',
        '🏅' => 'medal', '👑' => 'crown', '💠' => 'diamond', '💎' => 'diamond',
        '📈' => 'chart', '⭐' => 'star', '🌟' => 'star', '🔢' => 'abacus',
        '🧩' => 'puzzle', '🃏' => 'cards', '🎴' => 'cards', '🐘' => 'cards',
        '🚀' => 'rocket', '🤝' => 'heart', '👥' => 'users', '♟️' => 'chess-pawn',
        '🏆' => 'trophy', '♜' => 'chess-rook', '🤖' => 'robot', '👻' => 'ghost',
        '🏰' => 'castle', '⚔️' => 'swords', '🧱' => 'bricks', '🔲' => 'blocks',
        '🏁' => 'checkered', '💡' => 'bulb', '🎨' => 'palette', '🖌️' => 'brush',
        '💥' => 'burst', '✌️' => 'double', '🔥' => 'flame', '💣' => 'bomb',
        '📅' => 'calendar', '🐤' => 'bird', '🪶' => 'feather', '💨' => 'wind',
        '🅰️' => 'letter', '📝' => 'note', '🖋️' => 'pen', '⚡' => 'bolt',
        '🎯' => 'target', '🏗️' => 'crane', '🔴' => 'disc', '🟡' => 'disc',
        '🏙️' => 'city', '✨' => 'sparkles', '💫' => 'sparkles', '🌱' => 'sprout',
        '🌿' => 'leaf', '🍃' => 'leaf', '🌳' => 'tree', '🧮' => 'abacus',
        '🧠' => 'brain', '⭕' => 'ring', '❌' => 'cross', '🔟' => 'rosette',
        '⚫' => 'reversi', '⚪' => 'reversi', '🔍' => 'search', '🟩' => 'tiles',
        '🟦' => 'tiles', '🟪' => 'tiles', '🟨' => 'tiles', '🚆' => 'rails',
        '🛤️' => 'rails', '👹' => 'mask', '🐍' => 'snake', '🍎' => 'apple',
        '🍏' => 'apple', '📏' => 'apple', '🌈' => 'rainbow', '📦' => 'box',
        '🚩' => 'flag', '🧹' => 'broom', '🚫' => 'ban', '🏓' => 'paddle',
        '🏢' => 'building', '🗼' => 'tower', '⚙️' => 'gear', '🌌' => 'planet',
        '🧪' => 'flask', '🥈' => 'medal', '🏛️' => 'museum',
    ];
}

/** Symbolname für einen gespeicherten Icon-Wert; Unbekanntes fällt auf die Trophäe zurück. */
function achievement_icon_name(string $value): string
{
    $value = trim($value);
    if ($value !== '' && array_key_exists($value, achievement_icon_paths())) return $value;
    $legacy = achievement_icon_legacy_map();
    if (isset($legacy[$value])) return $legacy[$value];
    static $normalized = null;
    if ($normalized === null) {
        $normalized = [];
        foreach ($legacy as $emoji => $name) {
            $normalized[str_replace("\u{FE0F}", '', (string)$emoji)] = $name;
        }
    }
    $withoutVariation = str_replace("\u{FE0F}", '', $value);
    if ($withoutVariation !== '' && isset($normalized[$withoutVariation])) return $normalized[$withoutVariation];
    return 'trophy';
}

/** Erfolgs-Symbol als SVG; nutzt das feste Symbol im Seiten-Sprite. */
function achievement_icon(string $value, int $size = 18, string $class = ''): string
{
    $name = achievement_icon_name($value);
    $classes = 'icon ach-symbol' . ($class !== '' ? ' ' . $class : '');
    return '<svg class="' . e($classes) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24"'
        . ' aria-hidden="true" focusable="false" data-ach-icon="' . e($name) . '">'
        . '<use href="#ach-sym-' . e($name) . '"></use></svg>';
}

/** Alle Symbole des Erfolgs-Satzes einmal als verstecktes SVG-Sprite. */
function achievement_icon_sprite(): string
{
    $symbols = [];
    foreach (achievement_icon_paths() as $name => $body) {
        $symbols[] = '<symbol id="ach-sym-' . e($name) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
            . ' stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . $body . '</symbol>';
    }
    return '<svg class="ach-sprite" aria-hidden="true" focusable="false" width="0" height="0">'
        . implode('', $symbols) . '</svg>';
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
