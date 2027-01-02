<?php
/**
 * Spiel-Cosmetics („Looks“)
 * ============================================================================
 * Looks gelten nur in einem Spiel. Der Katalog liegt vollständig auf dem
 * Server; Formulare und Spielseiten liefern nur Item-Schlüssel. Jedes Item
 * gehört über game_key und slot zu genau einer Spielfläche.
 *
 * Jedes Spiel hat eigene Slots: Flattervogel die drei sichtbaren Teile Vogel,
 * Röhren und Himmel, Pong Spielfeld, Schläger und Ball, die übrigen Spiele
 * zwei bis drei. Sechs Spiele (Pong, Schlange, 2048, Stack Tower, Block Blast,
 * Blockfill) haben zusätzlich den Slot „Effekt“ für rein sichtbare Effekte.
 * Jeder Slot hat mindestens zwei kaufbare Looks und einen verdienten Look;
 * jedes Spiel bündelt zwei bis vier Sets. Sets bündeln kaufbare Farb-Teile
 * eines Spiels; spieleübergreifende Pakete führen Teile aus mehreren Spielen
 * in `games`. Verdiente Looks tragen earned_only und nennen den Erfolg
 * in unlock_achievement; sie sind nie käuflich.
 *
 * Looks ändern ausschließlich das Aussehen: Farben und rein sichtbare Effekte.
 * Geometrie, Physik und Wertung bleiben unverändert.
 *
 * Saison-Looks (season) sind verdiente Looks mit festem Zeitfenster: Sie
 * werden über eine Tages-Serie oder Saison-Aktionen freigeschaltet
 * (includes/game_seasons.php) und haben kein unlock_achievement.
 */

require_once __DIR__ . '/game_seasons.php';

/** Spiele mit Looks, ihre Slots und die Anzeigenamen. */
function game_cosmetic_games(): array
{
    return [
        'flappy' => [
            'name' => 'Flattervogel', 'cover_key' => 'flappy', 'icon' => '🐤',
            'description' => 'Vogel, Röhren und Himmel für deinen Flug.',
            'slots' => ['bird' => 'Vogel', 'pipes' => 'Röhren', 'sky' => 'Himmel'],
        ],
        'snake' => [
            'name' => 'Schlange', 'cover_key' => 'snake', 'icon' => '🐍',
            'description' => 'Schuppen, Futter und Spielfeld für die Schlange.',
            'slots' => ['skin' => 'Schlange', 'food' => 'Futter', 'board' => 'Feld', 'effect' => 'Effekt'],
        ],
        'stack' => [
            'name' => 'Stack Tower', 'cover_key' => 'stack', 'icon' => '🧱',
            'description' => 'Blockfarben und Himmel für den Turm.',
            'slots' => ['blocks' => 'Blöcke', 'sky' => 'Himmel', 'effect' => 'Effekt'],
        ],
        'sudoku' => [
            'name' => 'Sudoku', 'cover_key' => 'sudoku', 'icon' => '🧩',
            'description' => 'Gitter und Zahlen für ruhige Runden.',
            'slots' => ['grid' => 'Gitter', 'numbers' => 'Zahlen'],
        ],
        'minesweeper' => [
            'name' => 'Minesweeper', 'cover_key' => 'minesweeper', 'icon' => '💣',
            'description' => 'Kacheln, Fahnen und Feld für die Minensuche.',
            'slots' => ['tiles' => 'Kacheln', 'flags' => 'Fahnen', 'board' => 'Feld'],
        ],
        'g2048' => [
            'name' => '2048', 'cover_key' => 'g2048', 'icon' => '🔢',
            'description' => 'Kacheln und Spielfeld für die Zahlenjagd.',
            'slots' => ['tiles' => 'Kacheln', 'board' => 'Feld', 'effect' => 'Effekt'],
        ],
        'blockblast' => [
            'name' => 'Block Blast', 'cover_key' => 'blockblast', 'icon' => '💥',
            'description' => 'Blockfarben und Hintergrund für das Räumen.',
            'slots' => ['blocks' => 'Blöcke', 'board' => 'Hintergrund', 'effect' => 'Effekt'],
        ],
        'blockfill' => [
            'name' => 'Blockfill', 'cover_key' => 'blockfill', 'icon' => '🧱',
            'description' => 'Steine und Brett für die Linie.',
            'slots' => ['blocks' => 'Steine', 'board' => 'Feld', 'effect' => 'Effekt'],
        ],
        'maze' => [
            'name' => 'Labyrinth malen', 'cover_key' => 'maze', 'icon' => '🌀',
            'description' => 'Wände und Weg für jede Route.',
            'slots' => ['walls' => 'Wände', 'path' => 'Weg'],
        ],
        'meowdoku' => [
            'name' => 'Kronendoku', 'cover_key' => 'meowdoku', 'icon' => '👑',
            'description' => 'Brett und Kronen für königliche Logik.',
            'slots' => ['board' => 'Brett', 'crowns' => 'Kronen'],
        ],
        'connect-tracks' => [
            'name' => 'Gleiswerk', 'cover_key' => 'connect-tracks', 'icon' => '🚆',
            'description' => 'Gleise und Brett für die perfekte Strecke.',
            'slots' => ['tracks' => 'Gleise', 'board' => 'Brett'],
        ],
        'chess' => [
            'name' => 'Schach', 'cover_key' => 'chess', 'icon' => '♟️',
            'description' => 'Brett und Figuren für deine Partie.',
            'slots' => ['board' => 'Brett', 'pieces' => 'Figuren'],
        ],
        'connect-four' => [
            'name' => 'Vier gewinnt', 'cover_key' => 'connect-four', 'icon' => '🔴',
            'description' => 'Brett und Steine für die Viererreihe.',
            'slots' => ['board' => 'Brett', 'tokens' => 'Steine'],
        ],
        'reversi' => [
            'name' => 'Reversi', 'cover_key' => 'reversi', 'icon' => '⚫',
            'description' => 'Brett und Scheiben für jede Drehung.',
            'slots' => ['board' => 'Brett', 'discs' => 'Scheiben'],
        ],
        'memory' => [
            'name' => 'Memory', 'cover_key' => 'memory', 'icon' => '🃏',
            'description' => 'Karten und Tisch für das Paarfest.',
            'slots' => ['cards' => 'Karten', 'table' => 'Tisch'],
        ],
        'tic-tac-toe' => [
            'name' => 'Tic-Tac-Toe', 'cover_key' => 'tic-tac-toe', 'icon' => '⭕',
            'description' => 'Brett und Zeichen für jede Runde.',
            'slots' => ['board' => 'Brett', 'marks' => 'Zeichen'],
        ],
        'wordle' => [
            'name' => 'Wörtle', 'cover_key' => 'wordle', 'icon' => '🅰️',
            'description' => 'Kacheln und Tastatur für das Worträtsel.',
            'slots' => ['tiles' => 'Kacheln', 'keyboard' => 'Tastatur'],
        ],
        'pong' => [
            'name' => 'Pong', 'cover_key' => 'pong', 'icon' => '🏓',
            'description' => 'Spielfeld, Schläger und Ball für deine Partie.',
            'slots' => ['board' => 'Spielfeld', 'paddles' => 'Schläger', 'ball' => 'Ball', 'effect' => 'Effekt'],
        ],
    ];
}

/**
 * Alle Spiel-Looks. kind=cosmetic für die bestehende Besitz- und
 * Ausrüstungslogik. `palette` steuert Canvas-Spiele, `css` die DOM-Spiele.
 * `flags` sind zusätzliche Schalter (z. B. Regenbogen-Futter).
 */
function game_cosmetic_items(): array
{
    return [
        // ------------------------------------------------------------ Flattervogel
        'flappy_bird_neon' => [
            'key' => 'flappy_bird_neon', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'bird',
            'name' => 'Neon-Vogel', 'description' => 'Türkiser Vogel mit pinkem Schnabel.',
            'price' => 250, 'min_level' => 5, 'icon' => '🐤',
            'palette' => [
                'bird_body' => '#67e8f9', 'bird_belly' => '#0891b2',
                'bird_eye' => '#0b1026', 'bird_beak' => '#f472b6',
            ],
        ],
        'flappy_pipes_neon' => [
            'key' => 'flappy_pipes_neon', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'pipes',
            'name' => 'Neon-Röhren', 'description' => 'Violette Röhren mit heller Kante.',
            'price' => 300, 'min_level' => 7, 'icon' => '🟣',
            'palette' => ['pipe_body' => '#c4b5fd', 'pipe_cap' => '#f5f3ff'],
        ],
        'flappy_sky_night' => [
            'key' => 'flappy_sky_night', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'sky',
            'name' => 'Nachtflug', 'description' => 'Dunkler Nachthimmel mit tiefblauem Boden.',
            'price' => 300, 'min_level' => 6, 'icon' => '🌙',
            'palette' => [
                'sky_top' => '#020617', 'sky_mid' => '#1e1b4b', 'sky_bottom' => '#312e81',
                'ground' => '#0b1026', 'ground_edge' => '#4338ca',
            ],
        ],
        'flappy_bird_desert' => [
            'key' => 'flappy_bird_desert', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'bird',
            'name' => 'Wüstenvogel', 'description' => 'Rostbrauner Vogel mit goldenem Schnabel.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌵',
            'palette' => [
                'bird_body' => '#5b2409', 'bird_belly' => '#7c2d12',
                'bird_eye' => '#fef3c7', 'bird_beak' => '#fbbf24',
            ],
        ],
        'flappy_pipes_sandstone' => [
            'key' => 'flappy_pipes_sandstone', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'pipes',
            'name' => 'Sandstein-Röhren', 'description' => 'Dunkle Sandstein-Röhren mit heller Kante.',
            'price' => 300, 'min_level' => 8, 'icon' => '🏜️',
            'palette' => ['pipe_body' => '#3f1d0b', 'pipe_cap' => '#fde68a'],
        ],
        'flappy_sky_desert' => [
            'key' => 'flappy_sky_desert', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'sky',
            'name' => 'Wüstenhimmel', 'description' => 'Heller Himmel über warmem Sand.',
            'price' => 300, 'min_level' => 9, 'icon' => '☀️',
            'palette' => [
                'sky_top' => '#fef3c7', 'sky_mid' => '#fdba74', 'sky_bottom' => '#f97316',
                'ground' => '#b45309', 'ground_edge' => '#fde68a',
            ],
        ],
        'flappy_bird_rose' => [
            'key' => 'flappy_bird_rose', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'bird',
            'name' => 'Rosé-Vogel', 'description' => 'Zartes Rosé mit tiefem Beerenschnabel.',
            'price' => 400, 'min_level' => 12, 'icon' => '🌸',
            'palette' => [
                'bird_body' => '#f9a8d4', 'bird_belly' => '#ec4899',
                'bird_eye' => '#2a0714', 'bird_beak' => '#9f1239',
            ],
        ],
        'flappy_pipes_rose' => [
            'key' => 'flappy_pipes_rose', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'pipes',
            'name' => 'Rosé-Röhren', 'description' => 'Helle Rosé-Röhren mit fast weißen Kappen.',
            'price' => 400, 'min_level' => 12, 'icon' => '🌷',
            'palette' => ['pipe_body' => '#f472b6', 'pipe_cap' => '#ffe4e6'],
        ],
        'flappy_sky_rose' => [
            'key' => 'flappy_sky_rose', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'sky',
            'name' => 'Rosé-Himmel', 'description' => 'Dunkler Rosé-Verlauf mit hellem Horizont.',
            'price' => 400, 'min_level' => 12, 'icon' => '🌅',
            'palette' => [
                'sky_top' => '#2a0714', 'sky_mid' => '#6b0f2b', 'sky_bottom' => '#831843',
                'ground' => '#2a0714', 'ground_edge' => '#f9a8d4',
            ],
        ],
        'flappy_bird_violet' => [
            'key' => 'flappy_bird_violet', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'bird',
            'name' => 'Dunkellila-Vogel', 'description' => 'Tiefvioletter Vogel mit hellem Auge und Rosé-Schnabel.',
            'price' => 450, 'min_level' => 16, 'icon' => '🟣',
            'palette' => [
                'bird_body' => '#6d28d9', 'bird_belly' => '#4c1d95',
                'bird_eye' => '#f5f3ff', 'bird_beak' => '#f472b6',
            ],
        ],
        'flappy_pipes_violet' => [
            'key' => 'flappy_pipes_violet', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'pipes',
            'name' => 'Dunkellila-Röhren', 'description' => 'Tiefviolette Röhren mit abgesetzter Kappe.',
            'price' => 450, 'min_level' => 16, 'icon' => '🟪',
            'palette' => ['pipe_body' => '#581c87', 'pipe_cap' => '#7c3aed'],
        ],
        'flappy_sky_violet' => [
            'key' => 'flappy_sky_violet', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'sky',
            'name' => 'Lavendellicht', 'description' => 'Lavendelblauer Himmel mit rosigem Horizont.',
            'price' => 450, 'min_level' => 16, 'icon' => '🌌',
            'palette' => [
                'sky_top' => '#c7d2fe', 'sky_mid' => '#d8b4fe', 'sky_bottom' => '#fbcfe8',
                'ground' => '#2e1065', 'ground_edge' => '#a78bfa',
            ],
        ],
        'flappy_bird_ember' => [
            'key' => 'flappy_bird_ember', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'bird',
            'name' => 'Glut-Vogel', 'description' => 'Belohnung für 50 Röhren in einer Runde.',
            'price' => 1000, 'min_level' => 1, 'icon' => '🔥',
            'palette' => [
                'bird_body' => '#fb923c', 'bird_belly' => '#dc2626',
                'bird_eye' => '#1c1917', 'bird_beak' => '#fde047',
            ],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'flappy_50', 'reward_hint' => 'Erfolg „Röhrenlegende“: 50 Röhren in einer Runde',
        ],
        'flappy_pipes_gold' => [
            'key' => 'flappy_pipes_gold', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'pipes',
            'name' => 'Gold-Röhren', 'description' => 'Belohnung für den Sieg im Flattervogel-Boss.',
            'price' => 1200, 'min_level' => 1, 'icon' => '🏅',
            'palette' => ['pipe_body' => '#b45309', 'pipe_cap' => '#fde68a'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_flappy', 'reward_hint' => 'Boss: Flattervogel besiegen',
        ],
        'flappy_sky_boss' => [
            'key' => 'flappy_sky_boss', 'kind' => 'cosmetic', 'game_key' => 'flappy', 'slot' => 'sky',
            'name' => 'Boss-Himmel', 'description' => 'Roter Boss-Himmel für 100 Röhren im Boss-Modus.',
            'price' => 1500, 'min_level' => 1, 'icon' => '👹',
            'palette' => [
                'sky_top' => '#450a0a', 'sky_mid' => '#7f1d1d', 'sky_bottom' => '#1c1917',
                'ground' => '#1c1917', 'ground_edge' => '#b91c1c',
            ],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss100_flappy', 'reward_hint' => 'Boss-Meister: 100 Röhren im Flattervogel-Boss',
        ],

        // ----------------------------------------------------------------- Schlange
        'snake_skin_neon' => [
            'key' => 'snake_skin_neon', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'skin',
            'name' => 'Neon-Schlange', 'description' => 'Cyanfarbene Schlange mit heller Rückenlinie.',
            'price' => 250, 'min_level' => 5, 'icon' => '🐍',
            'palette' => [
                'snake_light' => '#a5f3fc', 'snake_mid' => '#22d3ee', 'snake_dark' => '#0891b2',
                'snake_head' => '#67e8f9', 'snake_outline' => '#164e63',
            ],
        ],
        'snake_food_berry' => [
            'key' => 'snake_food_berry', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'food',
            'name' => 'Beeren-Futter', 'description' => 'Pinkes Futter mit grünem Blatt.',
            'price' => 200, 'min_level' => 4, 'icon' => '🫐',
            'palette' => [
                'food_light' => '#fbcfe8', 'food_body' => '#f472b6',
                'food_dark' => '#9d174d', 'food_stem' => '#78350f', 'food_leaf' => '#4ade80',
            ],
        ],
        'snake_food_frost' => [
            'key' => 'snake_food_frost', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'food',
            'name' => 'Frost-Futter', 'description' => 'Eisblaues Futter mit hellem Glanz.',
            'price' => 250, 'min_level' => 6, 'icon' => '❄️',
            'palette' => [
                'food_light' => '#e0f2fe', 'food_body' => '#7dd3fc',
                'food_dark' => '#0369a1', 'food_stem' => '#0c4a6e', 'food_leaf' => '#bae6fd',
            ],
        ],
        'snake_board_moss' => [
            'key' => 'snake_board_moss', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'board',
            'name' => 'Moos-Feld', 'description' => 'Tiefgrünes Feld mit weichen Linien.',
            'price' => 250, 'min_level' => 6, 'icon' => '🟩',
            'palette' => [
                'board_sky_top' => '#031a0d', 'board_sky_mid' => '#052e16', 'board_sky_bottom' => '#02140a',
                'board_bg' => 'rgba(2, 24, 12, .94)', 'board_check' => 'rgba(34, 197, 94, .05)',
                'board_line' => 'rgba(34, 197, 94, .10)', 'board_wall' => 'rgba(34, 197, 94, .45)',
            ],
        ],
        'snake_skin_ice' => [
            'key' => 'snake_skin_ice', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'skin',
            'name' => 'Eis-Schlange', 'description' => 'Helle Schuppen in Eisblau.',
            'price' => 300, 'min_level' => 9, 'icon' => '🧊',
            'palette' => [
                'snake_light' => '#e0f2fe', 'snake_mid' => '#38bdf8', 'snake_dark' => '#0369a1',
                'snake_head' => '#7dd3fc', 'snake_outline' => '#0c4a6e',
            ],
        ],
        'snake_board_ice' => [
            'key' => 'snake_board_ice', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'board',
            'name' => 'Eis-Feld', 'description' => 'Dunkles Feld mit eisblauen Linien.',
            'price' => 300, 'min_level' => 9, 'icon' => '❄️',
            'palette' => [
                'board_sky_top' => '#020617', 'board_sky_mid' => '#0c4a6e', 'board_sky_bottom' => '#020617',
                'board_bg' => 'rgba(2, 12, 27, .94)', 'board_check' => 'rgba(56, 189, 248, .05)',
                'board_line' => 'rgba(56, 189, 248, .10)', 'board_wall' => 'rgba(56, 189, 248, .45)',
            ],
        ],
        'snake_skin_boss' => [
            'key' => 'snake_skin_boss', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'skin',
            'name' => 'Boss-Schuppen', 'description' => 'Goldene Schuppen für den Snake-Boss-Sieg.',
            'price' => 1200, 'min_level' => 1, 'icon' => '👑',
            'palette' => [
                'snake_light' => '#fef3c7', 'snake_mid' => '#fbbf24', 'snake_dark' => '#b45309',
                'snake_head' => '#fde68a', 'snake_outline' => '#78350f',
            ],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_snake', 'reward_hint' => 'Boss: Schlange besiegen',
        ],
        'snake_food_rainbow' => [
            'key' => 'snake_food_rainbow', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'food',
            'name' => 'Regenbogen-Futter', 'description' => 'Jedes Futter leuchtet in allen Farben.',
            'price' => 1000, 'min_level' => 1, 'icon' => '🌈',
            'palette' => [
                'food_light' => '#fbcfe8', 'food_body' => '#f472b6',
                'food_dark' => '#7c3aed', 'food_stem' => '#4c1d95', 'food_leaf' => '#22d3ee',
            ],
            'flags' => ['rainbow_food' => true],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'snake_rainbow', 'reward_hint' => 'Erfolg „Regenbogen“: Regenbogen-Frucht sammeln',
        ],
        // Effekt-Slot: Schweif hinter der Schlange.
        'snake_effect_neon' => [
            'key' => 'snake_effect_neon', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'effect',
            'name' => 'Neon-Schweif', 'description' => 'Kurzer türkiser Schweif folgt dem Schlangenkopf.',
            'price' => 250, 'min_level' => 6, 'icon' => '💫', 'effect' => 'trail',
            'palette' => ['effect_glow' => '#22d3ee', 'effect_core' => '#a5f3fc'],
        ],
        'snake_effect_glitter' => [
            'key' => 'snake_effect_glitter', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'effect',
            'name' => 'Glitzer-Schweif', 'description' => 'Goldener Schweif mit kleinen Glitzerpunkten.',
            'price' => 350, 'min_level' => 12, 'icon' => '✨', 'effect' => 'sparkle',
            'palette' => ['effect_glow' => '#fbbf24', 'effect_core' => '#fef3c7'],
        ],
        'snake_effect_stars' => [
            'key' => 'snake_effect_stars', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'effect',
            'name' => 'Sternen-Schweif', 'description' => 'Violetter Schweif mit kleinen Sternen für 25 Futter in einer Runde.',
            'price' => 900, 'min_level' => 1, 'icon' => '🌟', 'effect' => 'stars',
            'palette' => ['effect_glow' => '#c4b5fd', 'effect_core' => '#f5f3ff'],
            'preview' => ['#c4b5fd', '#f5f3ff', '#7c3aed'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'snake_25', 'reward_hint' => 'Erfolg „Lange Schlange“: 25 Futter in einer Runde',
        ],

        'snake_board_master' => [
            'key' => 'snake_board_master', 'kind' => 'cosmetic', 'game_key' => 'snake', 'slot' => 'board',
            'name' => 'Meister-Feld', 'description' => 'Schwarz-Goldenes Feld für 100 Futter im Boss-Modus.',
            'price' => 1500, 'min_level' => 1, 'icon' => '👑',
            'palette' => [
                'board_sky_top' => '#0b1026', 'board_sky_mid' => '#1e1b4b', 'board_sky_bottom' => '#020617',
                'board_bg' => 'rgba(8, 12, 30, .94)', 'board_check' => 'rgba(250, 204, 21, .05)',
                'board_line' => 'rgba(250, 204, 21, .14)', 'board_wall' => 'rgba(250, 204, 21, .5)',
            ],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss100_snake', 'reward_hint' => 'Boss-Meister: 100 Futter im Snake-Boss',
        ],

        // ------------------------------------------------------------- Stack Tower
        'stack_blocks_sunset' => [
            'key' => 'stack_blocks_sunset', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'blocks',
            'name' => 'Sonnenuntergangs-Blöcke', 'description' => 'Warme Blöcke mit goldenem Farbton.',
            'price' => 250, 'min_level' => 5, 'icon' => '🌇',
            'palette' => ['block_hue_shift' => 38, 'block_saturation' => 1.08],
        ],
        'stack_sky_sunset' => [
            'key' => 'stack_sky_sunset', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'sky',
            'name' => 'Abendhimmel', 'description' => 'Orange und rosé statt Blau.',
            'price' => 250, 'min_level' => 5, 'icon' => '🌅',
            'palette' => ['sky_inner' => '#fde68a', 'sky_mid' => '#fb923c', 'sky_outer' => '#7c2d12'],
        ],
        'stack_blocks_neon' => [
            'key' => 'stack_blocks_neon', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'blocks',
            'name' => 'Neon-Blöcke', 'description' => 'Kräftige Blöcke mit kühlem Neonstich.',
            'price' => 300, 'min_level' => 8, 'icon' => '🟩',
            'palette' => ['block_hue_shift' => 150, 'block_saturation' => 1.25],
            'preview' => ['#34d399', '#22d3ee', '#a78bfa'],
        ],
        'stack_sky_neon' => [
            'key' => 'stack_sky_neon', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'sky',
            'name' => 'Neon-Himmel', 'description' => 'Türkis und Violett hinter dem Turm.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌃',
            'palette' => ['sky_inner' => '#22d3ee', 'sky_mid' => '#7c3aed', 'sky_outer' => '#020617'],
        ],
        'stack_blocks_forest' => [
            'key' => 'stack_blocks_forest', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'blocks',
            'name' => 'Wald-Blöcke', 'description' => 'Tiefgrüne Blöcke mit hellem Laubton.',
            'price' => 350, 'min_level' => 10, 'icon' => '🌲',
            'palette' => ['block_hue_shift' => 225, 'block_saturation' => 1.08],
            'preview' => ['#4ade80', '#16a34a', '#14532d'],
        ],
        'stack_sky_forest' => [
            'key' => 'stack_sky_forest', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'sky',
            'name' => 'Waldhimmel', 'description' => 'Helles Grün über dunklem Waldgrün.',
            'price' => 350, 'min_level' => 10, 'icon' => '🌳',
            'palette' => ['sky_inner' => '#bef264', 'sky_mid' => '#3f6212', 'sky_outer' => '#052e16'],
        ],
        'stack_blocks_ice' => [
            'key' => 'stack_blocks_ice', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'blocks',
            'name' => 'Eis-Blöcke', 'description' => 'Kühle Blöcke in Eisblau und hellem Türkis.',
            'price' => 400, 'min_level' => 14, 'icon' => '🧊',
            'palette' => ['block_hue_shift' => 300, 'block_saturation' => 1.12],
            'preview' => ['#67e8f9', '#38bdf8', '#0369a1'],
        ],
        'stack_sky_ice' => [
            'key' => 'stack_sky_ice', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'sky',
            'name' => 'Polarhimmel', 'description' => 'Helles Eisblau mit tiefem Nachtblau.',
            'price' => 400, 'min_level' => 14, 'icon' => '❄️',
            'palette' => ['sky_inner' => '#38bdf8', 'sky_mid' => '#0369a1', 'sky_outer' => '#082f49'],
        ],
        'stack_blocks_boss' => [
            'key' => 'stack_blocks_boss', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'blocks',
            'name' => 'Boss-Blöcke', 'description' => 'Violette Blöcke für den Stack-Boss-Sieg.',
            'price' => 1200, 'min_level' => 1, 'icon' => '👹',
            'palette' => ['block_hue_shift' => 300, 'block_saturation' => 1.2],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_stack', 'reward_hint' => 'Boss: Stack Tower besiegen',
        ],
        'stack_blocks_aurora' => [
            'key' => 'stack_blocks_aurora', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'blocks',
            'name' => 'Aurora-Blöcke', 'description' => 'Grün-türkise Blöcke für 50 Blöcke in einer Runde.',
            'price' => 900, 'min_level' => 1, 'icon' => '🌌',
            'palette' => ['block_hue_shift' => 255, 'block_saturation' => 1.28],
            'preview' => ['#5eead4', '#34d399', '#0f766e'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'stack_50', 'reward_hint' => 'Erfolg „Fünfzig Stockwerke“: 50 Blöcke in einer Runde',
        ],
        'stack_sky_storm' => [
            'key' => 'stack_sky_storm', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'sky',
            'name' => 'Gewitterhimmel', 'description' => 'Dunkler Gewitterhimmel für 100 Blöcke in einer Runde.',
            'price' => 1000, 'min_level' => 1, 'icon' => '⛈️',
            'palette' => ['sky_inner' => '#4c1d95', 'sky_mid' => '#1e1b4b', 'sky_outer' => '#020617'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'stack_100', 'reward_hint' => 'Erfolg „Hundertturm“: 100 Blöcke in einer Runde',
        ],
        'stack_sky_dawn' => [
            'key' => 'stack_sky_dawn', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'sky',
            'name' => 'Wolken-Himmel', 'description' => 'Belohnung für 25 Blöcke in einer Runde.',
            'price' => 900, 'min_level' => 1, 'icon' => '☁️',
            'palette' => ['sky_inner' => '#f8fafc', 'sky_mid' => '#93c5fd', 'sky_outer' => '#1d4ed8'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'stack_25', 'reward_hint' => 'Erfolg „Wolkenkratzer“: 25 Blöcke in einer Runde',
        ],

        'stack_blocks_phoenix' => [
            'key' => 'stack_blocks_phoenix', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'blocks',
            'name' => 'Phönix-Blöcke', 'description' => 'Glühende Blöcke für fünfzehn perfekte Treffer in Folge.',
            'price' => 1100, 'min_level' => 1, 'icon' => '🔥',
            'palette' => ['block_hue_shift' => 140, 'block_saturation' => 1.45],
            'preview' => ['#fde68a', '#f97316', '#b91c1c'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'stack_streak15', 'reward_hint' => 'Erfolg „Perfekte Breite“: 15 perfekte Treffer in Folge',
        ],
        // Effekt-Slot: Staub beim Aufsetzen, verstärkt bei perfekten Treffern.
        'stack_effect_dust' => [
            'key' => 'stack_effect_dust', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'effect',
            'name' => 'Staub', 'description' => 'Kleine Staubwolke an der Auflagekante beim Aufsetzen.',
            'price' => 250, 'min_level' => 6, 'icon' => '💨', 'effect' => 'dust',
            'palette' => ['effect_glow' => '#fde68a', 'effect_core' => '#ffffff'],
        ],
        'stack_effect_ember' => [
            'key' => 'stack_effect_ember', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'effect',
            'name' => 'Glutstaub', 'description' => 'Warme Funken stieben beim Aufsetzen des Blocks.',
            'price' => 350, 'min_level' => 12, 'icon' => '🔥', 'effect' => 'ember',
            'palette' => ['effect_glow' => '#fb923c', 'effect_core' => '#fde047'],
        ],
        'stack_effect_perfect' => [
            'key' => 'stack_effect_perfect', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'effect',
            'name' => 'Perfekt-Staub', 'description' => 'Goldener Staub, besonders kräftig bei perfekten Treffern.',
            'price' => 900, 'min_level' => 1, 'icon' => '🌟', 'effect' => 'gold',
            'palette' => ['effect_glow' => '#fde68a', 'effect_core' => '#f59e0b'],
            'preview' => ['#fde68a', '#f59e0b', '#ffffff'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'stack_perfect', 'reward_hint' => 'Erfolg „Perfekt gestapelt“: drei perfekte Treffer in einer Runde',
        ],
        'stack_sky_expert' => [
            'key' => 'stack_sky_expert', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'sky',
            'name' => 'Tiefraum-Himmel', 'description' => 'Sternenklarer Nachthimmel für 1.000 Blöcke auf Experte.',
            'price' => 1500, 'min_level' => 1, 'icon' => '🌠',
            'palette' => ['sky_inner' => '#701a75', 'sky_mid' => '#3b0764', 'sky_outer' => '#020617'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'stack_expert_1000', 'reward_hint' => 'Erfolg „Tausend auf Experte“: 1.000 Blöcke auf Experte',
        ],

        'stack_blocks_master' => [
            'key' => 'stack_blocks_master', 'kind' => 'cosmetic', 'game_key' => 'stack', 'slot' => 'blocks',
            'name' => 'Meister-Blöcke', 'description' => 'Goldene Blöcke für 100 Blöcke im Boss-Modus.',
            'price' => 1500, 'min_level' => 1, 'icon' => '👑',
            'palette' => ['block_hue_shift' => 45, 'block_saturation' => 1.35],
            'preview' => ['#fde68a', '#f59e0b', '#78350f'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss100_stack', 'reward_hint' => 'Boss-Meister: 100 Blöcke im Stack-Tower-Boss',
        ],

        // ------------------------------------------------------------------- Sudoku
        'sudoku_grid_parchment' => [
            'key' => 'sudoku_grid_parchment', 'kind' => 'cosmetic', 'game_key' => 'sudoku', 'slot' => 'grid',
            'name' => 'Papier-Gitter', 'description' => 'Warmes Papier mit weichen Trennlinien.',
            'price' => 200, 'min_level' => 4, 'icon' => '📜',
            'css' => [
                'board-bg' => '#f5f0e1', 'board-surface' => '#fffdf5', 'board-line' => '#c8b89a',
                'accent' => '#111827', 'accent-2' => '#1d4ed8',
            ],
            'tone' => 'light',
        ],
        'sudoku_numbers_ink' => [
            'key' => 'sudoku_numbers_ink', 'kind' => 'cosmetic', 'game_key' => 'sudoku', 'slot' => 'numbers',
            'name' => 'Tinten-Zahlen', 'description' => 'Tiefblaue Zahlen auf hellem, kühlem Papier.',
            'price' => 250, 'min_level' => 6, 'icon' => '🖋️',
            'css' => [
                'board-bg' => '#e8eef9', 'board-surface' => '#f8fbff', 'board-line' => '#a9bdd9',
                'accent' => '#1e3a8a', 'accent-2' => '#1e3a8a',
                'accent-on-dark' => '#93c5fd', 'accent-2-on-dark' => '#93c5fd',
            ],
            'tone' => 'light',
        ],
        'sudoku_grid_midnight' => [
            'key' => 'sudoku_grid_midnight', 'kind' => 'cosmetic', 'game_key' => 'sudoku', 'slot' => 'grid',
            'name' => 'Mitternachts-Gitter', 'description' => 'Dunkles Gitter mit kühlen Linien.',
            'price' => 250, 'min_level' => 8, 'icon' => '🌌',
            'css' => [
                'board-bg' => '#0b1026', 'board-surface' => '#151a33', 'board-line' => '#475569',
                'accent' => '#e2e8f0', 'accent-2' => '#38bdf8',
            ],
            'tone' => 'dark',
        ],
        'sudoku_numbers_ice' => [
            'key' => 'sudoku_numbers_ice', 'kind' => 'cosmetic', 'game_key' => 'sudoku', 'slot' => 'numbers',
            'name' => 'Eis-Zahlen', 'description' => 'Helle Blautöne für klare Zahlen.',
            'price' => 250, 'min_level' => 9, 'icon' => '❄️',
            'css' => [
                'accent' => '#38bdf8', 'accent-2' => '#7dd3fc',
                'accent-on-light' => '#0369a1', 'accent-2-on-light' => '#0369a1',
            ],
        ],
        'sudoku_grid_boss' => [
            'key' => 'sudoku_grid_boss', 'kind' => 'cosmetic', 'game_key' => 'sudoku', 'slot' => 'grid',
            'name' => 'Boss-Gitter', 'description' => 'Dunkles Gitter für den Sudoku-Boss-Sieg.',
            'price' => 1200, 'min_level' => 1, 'icon' => '👹',
            'css' => ['board-bg' => '#1c1917', 'board-surface' => '#292524', 'board-line' => '#b91c1c'],
            'tone' => 'dark',
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_sudoku', 'reward_hint' => 'Boss: Sudoku besiegen',
        ],
        'sudoku_numbers_master' => [
            'key' => 'sudoku_numbers_master', 'kind' => 'cosmetic', 'game_key' => 'sudoku', 'slot' => 'numbers',
            'name' => 'Meister-Zahlen', 'description' => 'Goldene Zahlen für schwere Sudokus.',
            'price' => 900, 'min_level' => 1, 'icon' => '🏆',
            'css' => [
                'accent' => '#f59e0b', 'accent-2' => '#fbbf24',
                'accent-on-light' => '#92400e', 'accent-2-on-light' => '#92400e',
            ],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'sudoku_hard', 'reward_hint' => 'Erfolg „Sudoku-Meister“: ein schweres Sudoku lösen',
        ],

        // --------------------------------------------------------------------- 2048
        'g2048_tiles_candy' => [
            'key' => 'g2048_tiles_candy', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'tiles',
            'name' => 'Bonbon-Kacheln', 'description' => 'Rosé und Pink über allen Kacheln.',
            'price' => 250, 'min_level' => 5, 'icon' => '🍬',
            'css' => ['tile-filter' => 'hue-rotate(300deg) saturate(1.2)'],
            'preview' => ['#f9a8d4', '#ec4899', '#fbcfe8'],
        ],
        'g2048_board_dusk' => [
            'key' => 'g2048_board_dusk', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'board',
            'name' => 'Abendbrett', 'description' => 'Dunkles Blau für das Spielfeld.',
            'price' => 200, 'min_level' => 4, 'icon' => '🌆',
            'css' => ['board-bg' => '#1e1b4b', 'board-surface' => '#312e81'],
        ],
        'g2048_tiles_ocean' => [
            'key' => 'g2048_tiles_ocean', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'tiles',
            'name' => 'Meer-Kacheln', 'description' => 'Kühle Blautöne für alle Kacheln.',
            'price' => 300, 'min_level' => 7, 'icon' => '🐚',
            'css' => ['tile-filter' => 'hue-rotate(160deg) saturate(1.25)'],
            'preview' => ['#7dd3fc', '#0ea5e9', '#075985'],
        ],
        'g2048_board_ocean' => [
            'key' => 'g2048_board_ocean', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'board',
            'name' => 'Tiefsee-Brett', 'description' => 'Dunkles Blau für das Spielfeld.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌊',
            'css' => ['board-bg' => '#082f49', 'board-surface' => '#0c4a6e'],
            'preview' => ['#082f49', '#0c4a6e', '#38bdf8'],
        ],
        'g2048_tiles_gold' => [
            'key' => 'g2048_tiles_gold', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'tiles',
            'name' => 'Gold-Kacheln', 'description' => 'Goldener Glanz für die 2048-Kachel.',
            'price' => 900, 'min_level' => 1, 'icon' => '🟨',
            'css' => ['tile-filter' => 'sepia(.55) saturate(1.7) hue-rotate(-12deg)'],
            'preview' => ['#fde68a', '#f59e0b', '#b45309'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 't2048_reach', 'reward_hint' => 'Erfolg „Die 2048-Kachel“: 2048 erreichen',
        ],
        'g2048_board_1024' => [
            'key' => 'g2048_board_1024', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'board',
            'name' => '1024-Brett', 'description' => 'Dunkles Steinbrett für die 1024-Kachel.',
            'price' => 900, 'min_level' => 1, 'icon' => '🥇',
            'css' => ['board-bg' => '#1c1917', 'board-surface' => '#292524'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 't2048_1024', 'reward_hint' => 'Erfolg „1024-Kachel“: 1024 erreichen',
        ],
        // Saison-Look Sommer: über Tages-Serie oder Sommer-Aktionen verdient.
        'g2048_board_beach' => [
            'key' => 'g2048_board_beach', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'board',
            'name' => 'Strandbrett', 'description' => 'Türkises Wasser und Sandtöne für das Spielfeld.',
            'price' => 900, 'min_level' => 1, 'icon' => '🏖️',
            'css' => ['board-bg' => '#0e7490', 'board-surface' => '#155e75'],
            'preview' => ['#0e7490', '#155e75', '#fde68a'],
            'is_active' => false, 'earned_only' => true, 'season' => 'summer',
            'reward_hint' => game_season_reward_hint('summer'),
        ],
        // Effekt-Slot: Funken beim Verschmelzen zweier Kacheln.
        'g2048_effect_sparks' => [
            'key' => 'g2048_effect_sparks', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'effect',
            'name' => 'Funken', 'description' => 'Kleine goldene Funken sprühen beim Verschmelzen.',
            'price' => 250, 'min_level' => 6, 'icon' => '✨', 'effect' => 'sparks',
            'css' => ['effect-color' => '#fbbf24', 'effect-color-2' => '#fef3c7'],
            'preview' => ['#fbbf24', '#fef3c7', '#d97706'],
        ],
        'g2048_effect_stars' => [
            'key' => 'g2048_effect_stars', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'effect',
            'name' => 'Sternenfunken', 'description' => 'Helle Sternenfunken in Eisblau beim Verschmelzen.',
            'price' => 350, 'min_level' => 12, 'icon' => '🌟', 'effect' => 'stars',
            'css' => ['effect-color' => '#7dd3fc', 'effect-color-2' => '#f0f9ff'],
            'preview' => ['#7dd3fc', '#f0f9ff', '#0369a1'],
        ],
        'g2048_effect_gold' => [
            'key' => 'g2048_effect_gold', 'kind' => 'cosmetic', 'game_key' => 'g2048', 'slot' => 'effect',
            'name' => 'Gold-Funken', 'description' => 'Goldene Funken für die 512-Kachel.',
            'price' => 900, 'min_level' => 1, 'icon' => '🏅', 'effect' => 'gold',
            'css' => ['effect-color' => '#fde68a', 'effect-color-2' => '#f59e0b'],
            'preview' => ['#fde68a', '#f59e0b', '#ffffff'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 't2048_512', 'reward_hint' => 'Erfolg „512“: die Kachel 512 in 2048 erreichen',
        ],

        // --------------------------------------------------------------- Block Blast
        'blockblast_blocks_night' => [
            'key' => 'blockblast_blocks_night', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'blocks',
            'name' => 'Nacht-Blöcke', 'description' => 'Kühle Blautöne für alle Blöcke.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌙',
            'css' => ['block-filter' => 'hue-rotate(210deg) saturate(1.1)'],
            'preview' => ['#1e3a8a', '#312e81', '#0f172a'],
        ],
        'blockblast_board_void' => [
            'key' => 'blockblast_board_void', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'board',
            'name' => 'Leeres Feld', 'description' => 'Tiefer Hintergrund für klare Kontraste.',
            'price' => 200, 'min_level' => 4, 'icon' => '⬛',
            'css' => ['board-bg' => '#0b1026', 'board-surface' => '#151a33'],
        ],
        'blockblast_blocks_ember' => [
            'key' => 'blockblast_blocks_ember', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'blocks',
            'name' => 'Glut-Blöcke', 'description' => 'Warme Orange- und Rottöne für alle Blöcke.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌅',
            'css' => ['block-filter' => 'sepia(.5) saturate(1.9) hue-rotate(-20deg)'],
            'preview' => ['#fb923c', '#f43f5e', '#7c2d12'],
        ],
        'blockblast_board_ember' => [
            'key' => 'blockblast_board_ember', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'board',
            'name' => 'Glutfeld', 'description' => 'Warmes Dunkelbraun für kräftige Blockfarben.',
            'price' => 250, 'min_level' => 6, 'icon' => '🔥',
            'css' => ['board-bg' => '#1f120c', 'board-surface' => '#2e1c12'],
        ],
        'blockblast_blocks_blast' => [
            'key' => 'blockblast_blocks_blast', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'blocks',
            'name' => 'Blitz-Blöcke', 'description' => 'Kräftige Farben für Vierfach-Blasts.',
            'price' => 900, 'min_level' => 1, 'icon' => '💥',
            'css' => ['block-filter' => 'saturate(1.8) hue-rotate(-20deg)'],
            'preview' => ['#fb7185', '#f59e0b', '#22d3ee'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'blast_quad', 'reward_hint' => 'Erfolg „Vierfach-Blast“: 4 Reihen gleichzeitig räumen',
        ],
        'blockblast_board_veteran' => [
            'key' => 'blockblast_board_veteran', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'board',
            'name' => 'Veteran-Feld', 'description' => 'Dunkles Petrol für zehn Runden mit 20+ Reihen.',
            'price' => 1000, 'min_level' => 1, 'icon' => '🏅',
            'css' => ['board-bg' => '#0b1b22', 'board-surface' => '#12303b'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'blast_win', 'reward_hint' => 'Erfolg „Blast-Veteran“: 10 Runden Block Blast mit 20+ Reihen gewinnen',
        ],
        // Effekt-Slot: Staub beim Linienräumen. Nur Anzeige, nie Spielregel.
        'blockblast_effect_dust' => [
            'key' => 'blockblast_effect_dust', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'effect',
            'name' => 'Staub', 'description' => 'Sanfte Staubwolke, wenn Reihen und Spalten verschwinden.',
            'price' => 250, 'min_level' => 6, 'icon' => '💨', 'effect' => 'dust',
            'css' => ['effect-color' => '#fde68a', 'effect-color-2' => '#ffffff'],
            'preview' => ['#fde68a', '#ffffff', '#f59e0b'],
        ],
        'blockblast_effect_ember' => [
            'key' => 'blockblast_effect_ember', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'effect',
            'name' => 'Glutstaub', 'description' => 'Warme Funken wirbeln beim Räumen über das Feld.',
            'price' => 350, 'min_level' => 12, 'icon' => '🔥', 'effect' => 'ember',
            'css' => ['effect-color' => '#fb923c', 'effect-color-2' => '#fde047'],
            'preview' => ['#fb923c', '#fde047', '#c2410c'],
        ],
        'blockblast_effect_gold' => [
            'key' => 'blockblast_effect_gold', 'kind' => 'cosmetic', 'game_key' => 'blockblast', 'slot' => 'effect',
            'name' => 'Goldstaub', 'description' => 'Goldener Staub für drei gleichzeitig geräumte Reihen.',
            'price' => 900, 'min_level' => 1, 'icon' => '✨', 'effect' => 'gold',
            'css' => ['effect-color' => '#fde68a', 'effect-color-2' => '#f59e0b'],
            'preview' => ['#fde68a', '#f59e0b', '#ffffff'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'blast_triple', 'reward_hint' => 'Erfolg „Triple-Threat“: 3 Reihen gleichzeitig räumen',
        ],

        // ----------------------------------------------------------------- Blockfill
        'blockfill_blocks_paper' => [
            'key' => 'blockfill_blocks_paper', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'blocks',
            'name' => 'Papier-Steine', 'description' => 'Sanfte Steine wie auf altem Papier.',
            'price' => 200, 'min_level' => 4, 'icon' => '📄',
            'css' => ['block-bg' => 'linear-gradient(145deg, #e7e5e4, #d6d3d1 48%, #a8a29e)'],
            'preview' => ['#e7e5e4', '#d6d3d1', '#a8a29e'],
        ],
        'blockfill_board_slate' => [
            'key' => 'blockfill_board_slate', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'board',
            'name' => 'Schieferbrett', 'description' => 'Graues Brett mit ruhiger Fläche.',
            'price' => 250, 'min_level' => 6, 'icon' => '🪨',
            'css' => ['board-bg' => '#1e293b', 'board-surface' => '#334155'],
        ],
        'blockfill_blocks_ocean' => [
            'key' => 'blockfill_blocks_ocean', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'blocks',
            'name' => 'Meer-Steine', 'description' => 'Türkise und blaue Steine für klare Linien.',
            'price' => 300, 'min_level' => 7, 'icon' => '🐚',
            'css' => ['block-bg' => 'linear-gradient(145deg, #38bdf8, #22d3ee 48%, #0e7490)'],
            'preview' => ['#38bdf8', '#22d3ee', '#0e7490'],
        ],
        'blockfill_board_ocean' => [
            'key' => 'blockfill_board_ocean', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'board',
            'name' => 'Tiefsee-Brett', 'description' => 'Dunkles Blau für das Spielfeld.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌊',
            'css' => ['board-bg' => '#082f49', 'board-surface' => '#0c4a6e'],
            'preview' => ['#082f49', '#0c4a6e', '#38bdf8'],
        ],
        'blockfill_blocks_perfect' => [
            'key' => 'blockfill_blocks_perfect', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'blocks',
            'name' => 'Perfekt-Steine', 'description' => 'Leuchtende Steine für Runden ohne Hinweis.',
            'price' => 900, 'min_level' => 1, 'icon' => '✨',
            'css' => ['block-bg' => 'linear-gradient(145deg, #a7f3d0, #34d399 62%, #22d3ee)'],
            'preview' => ['#34d399', '#22d3ee', '#a7f3d0'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'blockfill_nohint', 'reward_hint' => 'Erfolg „Ohne Hilfe“: 10 Level ohne Hinweis',
        ],
        'blockfill_board_tinkerer' => [
            'key' => 'blockfill_board_tinkerer', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'board',
            'name' => 'Tüftler-Brett', 'description' => 'Warmes Kupferbrett für fünf Level in einer Runde.',
            'price' => 900, 'min_level' => 1, 'icon' => '🛠️',
            'css' => ['board-bg' => '#1c1208', 'board-surface' => '#2f1f0f'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'blockfill_5', 'reward_hint' => 'Erfolg „Blockfill-Tüftler“: 5 Level in einer Runde füllen',
        ],
        // Effekt-Slot: Staub, wenn die Linie vollständig ist.
        'blockfill_effect_dust' => [
            'key' => 'blockfill_effect_dust', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'effect',
            'name' => 'Kreidestaub', 'description' => 'Heller Kreidestaub, wenn die Linie vollständig ist.',
            'price' => 250, 'min_level' => 6, 'icon' => '💨', 'effect' => 'dust',
            'css' => ['effect-color' => '#e7e5e4', 'effect-color-2' => '#ffffff'],
            'preview' => ['#e7e5e4', '#ffffff', '#a8a29e'],
        ],
        'blockfill_effect_ember' => [
            'key' => 'blockfill_effect_ember', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'effect',
            'name' => 'Glutstaub', 'description' => 'Warme Funken wirbeln über die fertige Linie.',
            'price' => 350, 'min_level' => 12, 'icon' => '🔥', 'effect' => 'ember',
            'css' => ['effect-color' => '#fb923c', 'effect-color-2' => '#fde047'],
            'preview' => ['#fb923c', '#fde047', '#c2410c'],
        ],
        'blockfill_effect_gold' => [
            'key' => 'blockfill_effect_gold', 'kind' => 'cosmetic', 'game_key' => 'blockfill', 'slot' => 'effect',
            'name' => 'Goldstaub', 'description' => 'Goldener Staub für zehn gemeisterte Level in einer Runde.',
            'price' => 900, 'min_level' => 1, 'icon' => '✨', 'effect' => 'gold',
            'css' => ['effect-color' => '#fde68a', 'effect-color-2' => '#f59e0b'],
            'preview' => ['#fde68a', '#f59e0b', '#ffffff'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'blockfill_all', 'reward_hint' => 'Erfolg „Alles voll“: 10 Blockfill-Level in einer Runde meistern',
        ],

        // ----------------------------------------------------------------- Labyrinth
        'maze_walls_neon' => [
            'key' => 'maze_walls_neon', 'kind' => 'cosmetic', 'game_key' => 'maze', 'slot' => 'walls',
            'name' => 'Neon-Wände', 'description' => 'Türkise Wände mit kräftigem Kontrast.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌀',
            'css' => ['wall-filter' => 'hue-rotate(-45deg) saturate(1.7)'],
            'preview' => ['#2dd4bf', '#0f766e', '#0f172a'],
        ],
        'maze_path_dusk' => [
            'key' => 'maze_path_dusk', 'kind' => 'cosmetic', 'game_key' => 'maze', 'slot' => 'path',
            'name' => 'Dämmerweg', 'description' => 'Dunkler Weg mit weichem Blau.',
            'price' => 200, 'min_level' => 4, 'icon' => '🌌',
            'css' => ['board-bg' => '#0f172a', 'board-surface' => '#1e293b'],
        ],
        'maze_walls_moss' => [
            'key' => 'maze_walls_moss', 'kind' => 'cosmetic', 'game_key' => 'maze', 'slot' => 'walls',
            'name' => 'Moos-Wände', 'description' => 'Grüne Wände mit frischem Kontrast.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌿',
            'css' => ['wall-filter' => 'hue-rotate(-95deg) saturate(1.3)'],
            'preview' => ['#4ade80', '#16a34a', '#14532d'],
        ],
        'maze_path_forest' => [
            'key' => 'maze_path_forest', 'kind' => 'cosmetic', 'game_key' => 'maze', 'slot' => 'path',
            'name' => 'Waldweg', 'description' => 'Dunkles Grün für Brett und Weg.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌲',
            'css' => ['board-bg' => '#052e16', 'board-surface' => '#14532d'],
        ],
        'maze_path_stars' => [
            'key' => 'maze_path_stars', 'kind' => 'cosmetic', 'game_key' => 'maze', 'slot' => 'path',
            'name' => 'Sternen-Weg', 'description' => 'Goldener Weg für zehn perfekte Labyrinthe.',
            'price' => 900, 'min_level' => 1, 'icon' => '⭐',
            'css' => ['board-bg' => '#0f172a', 'board-surface' => 'linear-gradient(145deg, #fef9c3, #fde68a)'],
            'preview' => ['#fef9c3', '#fde68a', '#0f172a'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'maze_perfect', 'reward_hint' => 'Erfolg „Sternenmeister“: 10 Labyrinthe mit 3 Sternen',
        ],
        'maze_walls_gold' => [
            'key' => 'maze_walls_gold', 'kind' => 'cosmetic', 'game_key' => 'maze', 'slot' => 'walls',
            'name' => 'Gold-Wände', 'description' => 'Goldene Wände für fünf Labyrinthe in einer Runde.',
            'price' => 900, 'min_level' => 1, 'icon' => '🖌️',
            'css' => ['wall-bg' => 'linear-gradient(145deg, #fbbf24, #92400e)'],
            'preview' => ['#fbbf24', '#92400e', '#78350f'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'maze_5', 'reward_hint' => 'Erfolg „Labyrinth-Maler“: 5 Labyrinthe in einer Runde meistern',
        ],
        // Saison-Look Winter: über Tages-Serie oder Winter-Aktionen verdient.
        'maze_path_snow' => [
            'key' => 'maze_path_snow', 'kind' => 'cosmetic', 'game_key' => 'maze', 'slot' => 'path',
            'name' => 'Schnee-Weg', 'description' => 'Heller Schnee-Weg auf dunklem Grund.',
            'price' => 900, 'min_level' => 1, 'icon' => '🌨️',
            'css' => ['board-bg' => '#0f172a', 'board-surface' => 'linear-gradient(145deg, #f8fafc, #dbeafe)'],
            'preview' => ['#f8fafc', '#dbeafe', '#0f172a'],
            'is_active' => false, 'earned_only' => true, 'season' => 'winter',
            'reward_hint' => game_season_reward_hint('winter'),
        ],

        // ---------------------------------------------------------------- Kronendoku
        'meowdoku_board_royal' => [
            'key' => 'meowdoku_board_royal', 'kind' => 'cosmetic', 'game_key' => 'meowdoku', 'slot' => 'board',
            'name' => 'Königsblau', 'description' => 'Blauer Farbton über allen Regionen.',
            'price' => 300, 'min_level' => 7, 'icon' => '👑',
            'css' => ['board-bg' => '#0b1226', 'board-filter' => 'hue-rotate(35deg) saturate(1.15)'],
        ],
        'meowdoku_crowns_gold' => [
            'key' => 'meowdoku_crowns_gold', 'kind' => 'cosmetic', 'game_key' => 'meowdoku', 'slot' => 'crowns',
            'name' => 'Gold-Kronen', 'description' => 'Warme Goldtöne für Brett und Kronen.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌟',
            'css' => ['crown-filter' => 'sepia(.35) saturate(1.5)'],
            'preview' => ['#fbbf24', '#fde68a', '#b45309'],
        ],
        'meowdoku_board_sakura' => [
            'key' => 'meowdoku_board_sakura', 'kind' => 'cosmetic', 'game_key' => 'meowdoku', 'slot' => 'board',
            'name' => 'Kirschblüten-Brett', 'description' => 'Rosiger Schleier über allen Regionen.',
            'price' => 350, 'min_level' => 9, 'icon' => '🌸',
            'css' => ['board-bg' => '#1a0b14', 'board-filter' => 'sepia(.95) saturate(2.5) hue-rotate(296deg) brightness(1.28) contrast(1.2)'],
            'preview' => ['#1a0b14', '#b85670', '#f3a6b8'],
        ],
        'meowdoku_crowns_rose' => [
            'key' => 'meowdoku_crowns_rose', 'kind' => 'cosmetic', 'game_key' => 'meowdoku', 'slot' => 'crowns',
            'name' => 'Rosé-Kronen', 'description' => 'Rosafarbene Kronen mit weichem Glanz.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌷',
            'css' => ['crown-filter' => 'hue-rotate(300deg) saturate(1.6)'],
            'preview' => ['#f472b6', '#fbcfe8', '#9d174d'],
        ],
        'meowdoku_board_perfect' => [
            'key' => 'meowdoku_board_perfect', 'kind' => 'cosmetic', 'game_key' => 'meowdoku', 'slot' => 'board',
            'name' => 'Makellos-Brett', 'description' => 'Smaragdgrüne Regionen für fehlerfreie Runden.',
            'price' => 900, 'min_level' => 1, 'icon' => '💎',
            'css' => ['board-bg' => '#02140f', 'board-filter' => 'hue-rotate(-25deg) saturate(1.3)'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'meowdoku_perfect', 'reward_hint' => 'Erfolg „Makellos“: ein Kronendoku ohne Herzverlust',
        ],
        'meowdoku_crowns_royal' => [
            'key' => 'meowdoku_crowns_royal', 'kind' => 'cosmetic', 'game_key' => 'meowdoku', 'slot' => 'crowns',
            'name' => 'Königskronen', 'description' => 'Saphirblaue Kronen für 25 gelöste Rätsel in einer Runde.',
            'price' => 1100, 'min_level' => 1, 'icon' => '💎',
            'css' => ['crown-filter' => 'hue-rotate(200deg) saturate(1.7)'],
            'preview' => ['#60a5fa', '#a78bfa', '#1e3a8a'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'meowdoku_25', 'reward_hint' => 'Erfolg „Königliche Logik“: 25 Kronendoku-Rätsel in einer Runde lösen',
        ],

        // ----------------------------------------------------------------- Gleiswerk
        'connect_tracks_tracks_night' => [
            'key' => 'connect_tracks_tracks_night', 'kind' => 'cosmetic', 'game_key' => 'connect-tracks', 'slot' => 'tracks',
            'name' => 'Nachtgleise', 'description' => 'Goldene Gleise auf dunklem Feld.',
            'price' => 250, 'min_level' => 6, 'icon' => '🚆',
            'css' => ['track' => '#f59e0b', 'track-alt' => '#fbbf24', 'track-given' => '#38bdf8'],
        ],
        'connect_tracks_board_dusk' => [
            'key' => 'connect_tracks_board_dusk', 'kind' => 'cosmetic', 'game_key' => 'connect-tracks', 'slot' => 'board',
            'name' => 'Dämmerbrett', 'description' => 'Dunkles Brett mit kühlen Zellen.',
            'price' => 200, 'min_level' => 4, 'icon' => '🌆',
            'css' => ['board-bg' => '#0f172a', 'cell-bg' => '#1e293b'],
        ],
        'connect_tracks_tracks_forest' => [
            'key' => 'connect_tracks_tracks_forest', 'kind' => 'cosmetic', 'game_key' => 'connect-tracks', 'slot' => 'tracks',
            'name' => 'Waldgleise', 'description' => 'Grüne Gleise mit gelben Enden auf dunklem Waldgrund.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌲',
            'css' => ['track' => '#4ade80', 'track-alt' => '#fde047', 'track-given' => '#a7f3d0'],
        ],
        'connect_tracks_board_forest' => [
            'key' => 'connect_tracks_board_forest', 'kind' => 'cosmetic', 'game_key' => 'connect-tracks', 'slot' => 'board',
            'name' => 'Waldbrett', 'description' => 'Dunkles Grün für Brett und Zellen.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌳',
            'css' => ['board-bg' => '#052e16', 'cell-bg' => '#14532d'],
        ],
        'connect_tracks_tracks_perfect' => [
            'key' => 'connect_tracks_tracks_perfect', 'kind' => 'cosmetic', 'game_key' => 'connect-tracks', 'slot' => 'tracks',
            'name' => 'Perfekte Gleise', 'description' => 'Türkis und Violett für fehlerfreie Strecken.',
            'price' => 900, 'min_level' => 1, 'icon' => '✨',
            'css' => ['track' => '#22d3ee', 'track-alt' => '#a78bfa', 'track-given' => '#f0abfc'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'connect_tracks_perfect', 'reward_hint' => 'Erfolg „Makellose Strecke“: ohne Fehler und Reset',
        ],
        'connect_tracks_board_switchyard' => [
            'key' => 'connect_tracks_board_switchyard', 'kind' => 'cosmetic', 'game_key' => 'connect-tracks', 'slot' => 'board',
            'name' => 'Stellwerk-Brett', 'description' => 'Dunkles Violett für 25 gelöste Gleiswerk-Rätsel.',
            'price' => 1000, 'min_level' => 1, 'icon' => '🚉',
            'css' => ['board-bg' => '#160f2e', 'cell-bg' => '#251a45'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'connect_tracks_25', 'reward_hint' => 'Erfolg „Weichensteller“: 25 Gleiswerk-Rätsel in einer Runde lösen',
        ],
        // Saison-Look Halloween: über Tages-Serie oder Halloween-Aktionen verdient.
        'connect_tracks_board_pumpkin' => [
            'key' => 'connect_tracks_board_pumpkin', 'kind' => 'cosmetic', 'game_key' => 'connect-tracks', 'slot' => 'board',
            'name' => 'Geisterbrett', 'description' => 'Dunkles Veilchen für nächtliche Gleise.',
            'price' => 900, 'min_level' => 1, 'icon' => '👻',
            'css' => ['board-bg' => '#1a0b24', 'cell-bg' => '#321a45'],
            'is_active' => false, 'earned_only' => true, 'season' => 'halloween',
            'reward_hint' => game_season_reward_hint('halloween'),
        ],

        // -------------------------------------------------------------------- Schach
        'chess_board_tournament' => [
            'key' => 'chess_board_tournament', 'kind' => 'cosmetic', 'game_key' => 'chess', 'slot' => 'board',
            'name' => 'Turnierbrett', 'description' => 'Grün und Creme wie auf einem Turnierbrett.',
            'price' => 300, 'min_level' => 7, 'icon' => '♟️',
            'css' => ['square-light' => '#eeeed2', 'square-dark' => '#769656'],
        ],
        'chess_pieces_marble' => [
            'key' => 'chess_pieces_marble', 'kind' => 'cosmetic', 'game_key' => 'chess', 'slot' => 'pieces',
            'name' => 'Marmor-Figuren', 'description' => 'Graue Figuren mit klaren Konturen.',
            'price' => 300, 'min_level' => 7, 'icon' => '🗿',
            'css' => ['piece-filter' => 'grayscale(1) contrast(1.08)'],
            'preview' => ['#e5e7eb', '#9ca3af', '#374151'],
        ],
        'chess_board_midnight' => [
            'key' => 'chess_board_midnight', 'kind' => 'cosmetic', 'game_key' => 'chess', 'slot' => 'board',
            'name' => 'Mitternachtsbrett', 'description' => 'Kühle Grautöne für späte Partien.',
            'price' => 350, 'min_level' => 9, 'icon' => '🌌',
            'css' => ['square-light' => '#e2e8f0', 'square-dark' => '#334155'],
        ],
        'chess_pieces_ice' => [
            'key' => 'chess_pieces_ice', 'kind' => 'cosmetic', 'game_key' => 'chess', 'slot' => 'pieces',
            'name' => 'Eis-Figuren', 'description' => 'Kühle Figuren mit eisigem Schimmer.',
            'price' => 350, 'min_level' => 9, 'icon' => '🧊',
            'css' => ['piece-filter' => 'invert(.18) sepia(1) saturate(2.5) hue-rotate(160deg) brightness(1.15)'],
            'preview' => ['#67e8f9', '#a5f3fc', '#0e7490'],
        ],
        'chess_pieces_stockfish' => [
            'key' => 'chess_pieces_stockfish', 'kind' => 'cosmetic', 'game_key' => 'chess', 'slot' => 'pieces',
            'name' => 'Stockfish-Figuren', 'description' => 'Bronzene Figuren für Siege gegen die KI.',
            'price' => 900, 'min_level' => 1, 'icon' => '🤖',
            'css' => ['piece-filter' => 'sepia(.5) saturate(1.5) hue-rotate(-10deg)'],
            'preview' => ['#d97706', '#fbbf24', '#78350f'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'chess_hard', 'reward_hint' => 'Erfolg „Stockfish-Bezwinger“: Schach auf Schwer gewinnen',
        ],

        'chess_board_castle' => [
            'key' => 'chess_board_castle', 'kind' => 'cosmetic', 'game_key' => 'chess', 'slot' => 'board',
            'name' => 'Rochade-Brett', 'description' => 'Warmes Brett für den Erfolg „Rochade-Meister“.',
            'price' => 900, 'min_level' => 1, 'icon' => '🏰',
            'css' => ['square-light' => '#f7edd0', 'square-dark' => '#8a6b3f'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'chess_castle', 'reward_hint' => 'Erfolg „Rochade-Meister“: eine Rochade ausführen',
        ],

        // --------------------------------------------------------------- Vier gewinnt
        'connect_four_tokens_glow' => [
            'key' => 'connect_four_tokens_glow', 'kind' => 'cosmetic', 'game_key' => 'connect-four', 'slot' => 'tokens',
            'name' => 'Glow-Steine', 'description' => 'Türkis und Pink für beide Seiten.',
            'price' => 250, 'min_level' => 6, 'icon' => '🔵',
            'css' => ['cf-x' => '#22d3ee', 'cf-o' => '#f472b6'],
        ],
        'connect_four_board_deep' => [
            'key' => 'connect_four_board_deep', 'kind' => 'cosmetic', 'game_key' => 'connect-four', 'slot' => 'board',
            'name' => 'Tiefes Blau', 'description' => 'Dunkelblaues Brett mit klaren Fächern.',
            'price' => 200, 'min_level' => 4, 'icon' => '🌊',
            'css' => ['cf-board' => '#0b1f3a', 'cf-board-2' => '#12315a'],
        ],
        'connect_four_tokens_ember' => [
            'key' => 'connect_four_tokens_ember', 'kind' => 'cosmetic', 'game_key' => 'connect-four', 'slot' => 'tokens',
            'name' => 'Glut-Steine', 'description' => 'Warme Orange- und Rottöne für beide Seiten.',
            'price' => 300, 'min_level' => 8, 'icon' => '🔥',
            'css' => ['cf-x' => '#fdba74', 'cf-o' => '#f43f5e'],
        ],
        'connect_four_board_ember' => [
            'key' => 'connect_four_board_ember', 'kind' => 'cosmetic', 'game_key' => 'connect-four', 'slot' => 'board',
            'name' => 'Vulkanbrett', 'description' => 'Warmes Dunkelbraun mit klaren Fächern.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌋',
            'css' => ['cf-board' => '#26140c', 'cf-board-2' => '#3b2114'],
        ],
        'connect_four_tokens_ai' => [
            'key' => 'connect_four_tokens_ai', 'kind' => 'cosmetic', 'game_key' => 'connect-four', 'slot' => 'tokens',
            'name' => 'KI-Steine', 'description' => 'Violette und rote Steine für Siege auf Schwer.',
            'price' => 900, 'min_level' => 1, 'icon' => '🤖',
            'css' => ['cf-x' => '#a78bfa', 'cf-o' => '#f87171'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'connect_four_hard', 'reward_hint' => 'Erfolg „KI-Besieger (Vier gewinnt)“: auf Schwer gewinnen',
        ],

        'connect_four_tokens_master' => [
            'key' => 'connect_four_tokens_master', 'kind' => 'cosmetic', 'game_key' => 'connect-four', 'slot' => 'tokens',
            'name' => 'Meister-Steine', 'description' => 'Gold und Violett für zehn gewonnene Partien.',
            'price' => 1100, 'min_level' => 1, 'icon' => '🟡',
            'css' => ['cf-x' => '#facc15', 'cf-o' => '#a78bfa'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'connect_four_10', 'reward_hint' => 'Erfolg „Reihenmeister“: zehn Partien Vier gewinnt gewinnen',
        ],
        'connect_four_board_victory' => [
            'key' => 'connect_four_board_victory', 'kind' => 'cosmetic', 'game_key' => 'connect-four', 'slot' => 'board',
            'name' => 'Sieger-Brett', 'description' => 'Dunkles Goldbraun für den ersten Sieg.',
            'price' => 1000, 'min_level' => 1, 'icon' => '🏆',
            'css' => ['cf-board' => '#1c1408', 'cf-board-2' => '#2e2210'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'connect_four_win', 'reward_hint' => 'Erfolg „Vier in einer Reihe“: die erste Partie Vier gewinnt gewinnen',
        ],
        // Saison-Look Sommer: über Tages-Serie oder Sommer-Aktionen verdient.
        'connect_four_board_sunset' => [
            'key' => 'connect_four_board_sunset', 'kind' => 'cosmetic', 'game_key' => 'connect-four', 'slot' => 'board',
            'name' => 'Sonnenuntergangs-Brett', 'description' => 'Dunkles Abendrot für die Viererreihe.',
            'price' => 900, 'min_level' => 1, 'icon' => '🌇',
            'css' => ['cf-board' => '#2e0f1c', 'cf-board-2' => '#4a1a2b'],
            'is_active' => false, 'earned_only' => true, 'season' => 'summer',
            'reward_hint' => game_season_reward_hint('summer'),
        ],

        // ------------------------------------------------------------------- Reversi
        'reversi_board_ice' => [
            'key' => 'reversi_board_ice', 'kind' => 'cosmetic', 'game_key' => 'reversi', 'slot' => 'board',
            'name' => 'Eisbrett', 'description' => 'Kühles Blau für Brett und Linien.',
            'price' => 250, 'min_level' => 6, 'icon' => '❄️',
            'css' => ['rv-board' => '#1e3a5f', 'rv-board-dark' => '#152a47', 'rv-ring' => '#cbd5e1'],
        ],
        'reversi_discs_ember' => [
            'key' => 'reversi_discs_ember', 'kind' => 'cosmetic', 'game_key' => 'reversi', 'slot' => 'discs',
            'name' => 'Glut-Scheiben', 'description' => 'Warme Scheiben mit Kontrast.',
            'price' => 200, 'min_level' => 4, 'icon' => '🔥',
            'css' => ['rv-black' => '#7f1d1d', 'rv-white' => '#fed7aa', 'rv-ring' => '#cbd5e1'],
        ],
        'reversi_board_wine' => [
            'key' => 'reversi_board_wine', 'kind' => 'cosmetic', 'game_key' => 'reversi', 'slot' => 'board',
            'name' => 'Weinbrett', 'description' => 'Tiefes Weinrot für Brett und Linien.',
            'price' => 350, 'min_level' => 9, 'icon' => '🍷',
            'css' => ['rv-board' => '#5c1a2b', 'rv-board-dark' => '#451222'],
        ],
        'reversi_discs_amber' => [
            'key' => 'reversi_discs_amber', 'kind' => 'cosmetic', 'game_key' => 'reversi', 'slot' => 'discs',
            'name' => 'Bernstein-Scheiben', 'description' => 'Warme Bernsteine mit hellem Rand.',
            'price' => 300, 'min_level' => 8, 'icon' => '🟠',
            'css' => ['rv-black' => '#78350f', 'rv-white' => '#fde68a', 'rv-ring' => '#fef3c7'],
        ],
        'reversi_discs_ai' => [
            'key' => 'reversi_discs_ai', 'kind' => 'cosmetic', 'game_key' => 'reversi', 'slot' => 'discs',
            'name' => 'KI-Scheiben', 'description' => 'Violette und helle Scheiben für Siege auf Schwer.',
            'price' => 900, 'min_level' => 1, 'icon' => '🤖',
            'css' => ['rv-black' => '#4c1d95', 'rv-white' => '#a78bfa', 'rv-ring' => '#cbd5e1'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'reversi_hard', 'reward_hint' => 'Erfolg „KI auf dem Brett“: Reversi auf Schwer gewinnen',
        ],
        'reversi_board_master' => [
            'key' => 'reversi_board_master', 'kind' => 'cosmetic', 'game_key' => 'reversi', 'slot' => 'board',
            'name' => 'Beherrscher-Brett', 'description' => 'Tiefviolettes Brett für zehn gewonnene Partien.',
            'price' => 1000, 'min_level' => 1, 'icon' => '🏆',
            'css' => ['rv-board' => '#2e1065', 'rv-board-dark' => '#1e0a44'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'reversi_10', 'reward_hint' => 'Erfolg „Brettbeherrscher“: zehn Partien Reversi gewinnen',
        ],

        // -------------------------------------------------------------------- Memory
        'memory_cards_space' => [
            'key' => 'memory_cards_space', 'kind' => 'cosmetic', 'game_key' => 'memory', 'slot' => 'cards',
            'name' => 'Weltraum-Karten', 'description' => 'Dunkle Karten mit violettem Rand.',
            'price' => 250, 'min_level' => 6, 'icon' => '🪐',
            'css' => ['card-back' => '#1e1b4b', 'card-edge' => '#a78bfa'],
        ],
        'memory_table_night' => [
            'key' => 'memory_table_night', 'kind' => 'cosmetic', 'game_key' => 'memory', 'slot' => 'table',
            'name' => 'Nachttisch', 'description' => 'Dunkler Tisch für ruhige Paare.',
            'price' => 200, 'min_level' => 4, 'icon' => '🌙',
            'css' => ['table-bg' => '#0b1026', 'table-surface' => '#151a33'],
        ],
        'memory_cards_garden' => [
            'key' => 'memory_cards_garden', 'kind' => 'cosmetic', 'game_key' => 'memory', 'slot' => 'cards',
            'name' => 'Garten-Karten', 'description' => 'Grüne Karten mit sonnigem Rand.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌻',
            'css' => ['card-back' => '#14532d', 'card-edge' => '#fde047'],
        ],
        'memory_table_meadow' => [
            'key' => 'memory_table_meadow', 'kind' => 'cosmetic', 'game_key' => 'memory', 'slot' => 'table',
            'name' => 'Wiesentisch', 'description' => 'Dunkles Grün für ruhige Paare.',
            'price' => 250, 'min_level' => 6, 'icon' => '🍀',
            'css' => ['table-bg' => '#0a1f12', 'table-surface' => '#16351f'],
        ],
        'memory_cards_elephant' => [
            'key' => 'memory_cards_elephant', 'kind' => 'cosmetic', 'game_key' => 'memory', 'slot' => 'cards',
            'name' => 'Elefanten-Karten', 'description' => 'Grüne Karten mit goldenem Rand.',
            'price' => 900, 'min_level' => 1, 'icon' => '🐘',
            'css' => ['card-back' => '#065f46', 'card-edge' => '#fbbf24'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'memory_hard', 'reward_hint' => 'Erfolg „Elefantengedächtnis“: Memory auf Schwer lösen',
        ],
        'memory_table_velvet' => [
            'key' => 'memory_table_velvet', 'kind' => 'cosmetic', 'game_key' => 'memory', 'slot' => 'table',
            'name' => 'Samttisch', 'description' => 'Dunkler Samt für zehn gelöste Memory-Runden.',
            'price' => 1000, 'min_level' => 1, 'icon' => '💜',
            'css' => ['table-bg' => '#260812', 'table-surface' => '#421426'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'memory_10', 'reward_hint' => 'Erfolg „Memory-Fan“: zehn Memory-Spiele lösen',
        ],
        // Saison-Look Winter: über Tages-Serie oder Winter-Aktionen verdient.
        'memory_cards_frost' => [
            'key' => 'memory_cards_frost', 'kind' => 'cosmetic', 'game_key' => 'memory', 'slot' => 'cards',
            'name' => 'Frost-Karten', 'description' => 'Eisblaue Karten mit hellem Frostrand.',
            'price' => 900, 'min_level' => 1, 'icon' => '🧊',
            'css' => ['card-back' => '#0c4a6e', 'card-edge' => '#a5f3fc'],
            'is_active' => false, 'earned_only' => true, 'season' => 'winter',
            'reward_hint' => game_season_reward_hint('winter'),
        ],

        // --------------------------------------------------------------- Tic-Tac-Toe
        'tic_tac_toe_marks_chalk' => [
            'key' => 'tic_tac_toe_marks_chalk', 'kind' => 'cosmetic', 'game_key' => 'tic-tac-toe', 'slot' => 'marks',
            'name' => 'Kreidezeichen', 'description' => 'Helle Kreide für X und O.',
            'price' => 200, 'min_level' => 4, 'icon' => '🖍️',
            'css' => ['mark-x' => '#f8fafc', 'mark-o' => '#fbbf24'],
        ],
        'tic_tac_toe_board_mint' => [
            'key' => 'tic_tac_toe_board_mint', 'kind' => 'cosmetic', 'game_key' => 'tic-tac-toe', 'slot' => 'board',
            'name' => 'Minzbrett', 'description' => 'Dunkles Grün mit frischer Kante.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌿',
            'css' => ['board-bg' => '#042f2e', 'board-surface' => '#064e3b', 'line' => '#10b981'],
        ],
        'tic_tac_toe_marks_ember' => [
            'key' => 'tic_tac_toe_marks_ember', 'kind' => 'cosmetic', 'game_key' => 'tic-tac-toe', 'slot' => 'marks',
            'name' => 'Glut-Zeichen', 'description' => 'Warme Orange- und Gelbtöne für X und O.',
            'price' => 300, 'min_level' => 8, 'icon' => '🔥',
            'css' => ['mark-x' => '#fb923c', 'mark-o' => '#fde047'],
        ],
        'tic_tac_toe_board_dusk' => [
            'key' => 'tic_tac_toe_board_dusk', 'kind' => 'cosmetic', 'game_key' => 'tic-tac-toe', 'slot' => 'board',
            'name' => 'Dämmerbrett', 'description' => 'Dunkles Violett mit heller Kante.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌆',
            'css' => ['board-bg' => '#1e1b4b', 'board-surface' => '#312e81', 'line' => '#818cf8'],
        ],
        'tic_tac_toe_marks_ai' => [
            'key' => 'tic_tac_toe_marks_ai', 'kind' => 'cosmetic', 'game_key' => 'tic-tac-toe', 'slot' => 'marks',
            'name' => 'KI-Zeichen', 'description' => 'Pink und Cyan für Siege gegen die KI.',
            'price' => 900, 'min_level' => 1, 'icon' => '🤖',
            'css' => ['mark-x' => '#f472b6', 'mark-o' => '#22d3ee'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'ttt_hard_win', 'reward_hint' => 'Erfolg „KI-Besieger“: Tic-Tac-Toe auf Schwer gewinnen',
        ],
        'tic_tac_toe_board_ten' => [
            'key' => 'tic_tac_toe_board_ten', 'kind' => 'cosmetic', 'game_key' => 'tic-tac-toe', 'slot' => 'board',
            'name' => 'Serienbrett', 'description' => 'Dunkles Goldbrett für zehn gewonnene Partien.',
            'price' => 1000, 'min_level' => 1, 'icon' => '🏆',
            'css' => ['board-bg' => '#1c1917', 'board-surface' => '#292524', 'line' => '#f59e0b'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'ttt_wins_10', 'reward_hint' => 'Erfolg „Dreier-Serie“: zehn Partien Tic-Tac-Toe gewinnen',
        ],
        // Saison-Look Halloween: über Tages-Serie oder Halloween-Aktionen verdient.
        'tic_tac_toe_marks_pumpkin' => [
            'key' => 'tic_tac_toe_marks_pumpkin', 'kind' => 'cosmetic', 'game_key' => 'tic-tac-toe', 'slot' => 'marks',
            'name' => 'Kürbis-Zeichen', 'description' => 'Orange und Violett für die Geisternacht.',
            'price' => 900, 'min_level' => 1, 'icon' => '🎃',
            'css' => ['mark-x' => '#fdba74', 'mark-o' => '#c4b5fd'],
            'is_active' => false, 'earned_only' => true, 'season' => 'halloween',
            'reward_hint' => game_season_reward_hint('halloween'),
        ],

        // --------------------------------------------------------------- Minesweeper
        'minesweeper_tiles_sand' => [
            'key' => 'minesweeper_tiles_sand', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'tiles',
            'name' => 'Sandstein-Kacheln', 'description' => 'Warme Kacheln mit dunkler Zahl.',
            'price' => 250, 'min_level' => 5, 'icon' => '🏜️',
            'css' => ['tile-bg' => '#d6c3a1', 'tile-open' => '#f7efdf', 'tile-line' => '#8a6f4a', 'number' => '#3f2f1c'],
        ],
        'minesweeper_tiles_neon' => [
            'key' => 'minesweeper_tiles_neon', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'tiles',
            'name' => 'Neon-Kacheln', 'description' => 'Dunkle Kacheln mit türkiser Kante.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌃',
            'css' => ['tile-bg' => '#1e293b', 'tile-open' => '#0f172a', 'tile-line' => '#38bdf8', 'number' => '#bae6fd'],
        ],
        'minesweeper_flags_coral' => [
            'key' => 'minesweeper_flags_coral', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'flags',
            'name' => 'Korallen-Fahnen', 'description' => 'Kräftige rote Fahnen für helle Felder.',
            'price' => 200, 'min_level' => 4, 'icon' => '🚩',
            'css' => ['flag' => '#be123c', 'flag-pole' => '#7f1d1d'],
        ],
        'minesweeper_flags_ice' => [
            'key' => 'minesweeper_flags_ice', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'flags',
            'name' => 'Eis-Fahnen', 'description' => 'Helle Fahnen für dunkle Felder.',
            'price' => 250, 'min_level' => 7, 'icon' => '❄️',
            'css' => ['flag' => '#7dd3fc', 'flag-pole' => '#e0f2fe'],
        ],
        'minesweeper_board_night' => [
            'key' => 'minesweeper_board_night', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'board',
            'name' => 'Nacht-Feld', 'description' => 'Tiefes Blau für späte Runden.',
            'price' => 200, 'min_level' => 4, 'icon' => '🌙',
            'css' => ['board-bg' => '#0b1026', 'board-surface' => '#151a33', 'tile-line' => '#64748b'],
        ],
        'minesweeper_board_paper' => [
            'key' => 'minesweeper_board_paper', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'board',
            'name' => 'Papier-Feld', 'description' => 'Helles Papier mit brauner Linie.',
            'price' => 250, 'min_level' => 6, 'icon' => '📜',
            'css' => ['board-bg' => '#e7e0cf', 'board-surface' => '#f7f2e7', 'tile-line' => '#8a6f4a'],
        ],
        'minesweeper_tiles_gold' => [
            'key' => 'minesweeper_tiles_gold', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'tiles',
            'name' => 'Gold-Kacheln', 'description' => 'Goldener Glanz für 50 geräumte Felder.',
            'price' => 900, 'min_level' => 1, 'icon' => '🟨',
            'css' => ['tile-bg' => '#fde68a', 'tile-open' => '#fffbeb', 'tile-line' => '#b45309', 'number' => '#78350f'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'minesweeper_50', 'reward_hint' => 'Erfolg „Feldveteran“: 50 Siege',
        ],
        'minesweeper_board_master' => [
            'key' => 'minesweeper_board_master', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'board',
            'name' => 'Meister-Feld', 'description' => 'Dunkles Feld mit goldener Linie für alle drei Stufen.',
            'price' => 900, 'min_level' => 1, 'icon' => '🏆',
            'css' => ['board-bg' => '#1c1917', 'board-surface' => '#292524', 'tile-line' => '#f59e0b'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'minesweeper_all', 'reward_hint' => 'Erfolg „Alle Stufen“: Leicht, Mittel und Schwer gewinnen',
        ],
        'minesweeper_tiles_boss' => [
            'key' => 'minesweeper_tiles_boss', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'tiles',
            'name' => 'Boss-Kacheln', 'description' => 'Rote Kacheln für den Boss-Sieg.',
            'price' => 1200, 'min_level' => 1, 'icon' => '👹',
            'css' => ['tile-bg' => '#3b0a0a', 'tile-open' => '#1c0a0a', 'tile-line' => '#ef4444', 'number' => '#fca5a5'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_minesweeper', 'reward_hint' => 'Boss: Minesweeper besiegen',
        ],
        'minesweeper_flags_gold' => [
            'key' => 'minesweeper_flags_gold', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'flags',
            'name' => 'Gold-Fahnen', 'description' => 'Goldene Fahnen für ein Feld mit allen markierten Minen.',
            'price' => 1100, 'min_level' => 1, 'icon' => '🏅',
            'css' => ['flag' => '#fbbf24', 'flag-pole' => '#78350f', 'flag-shadow' => 'drop-shadow(0 0 1.5px #78350f) drop-shadow(0 0 1.5px #78350f)'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'minesweeper_flags', 'reward_hint' => 'Erfolg „Alle Minen markiert“: alle Minen eines Feldes markieren und räumen',
        ],
        // Saison-Look Winter: über Tages-Serie oder Winter-Aktionen verdient.
        'minesweeper_tiles_frost' => [
            'key' => 'minesweeper_tiles_frost', 'kind' => 'cosmetic', 'game_key' => 'minesweeper', 'slot' => 'tiles',
            'name' => 'Frost-Kacheln', 'description' => 'Dunkelblaue Kacheln mit eisblauer Öffnung.',
            'price' => 900, 'min_level' => 1, 'icon' => '❄️',
            'css' => ['tile-bg' => '#172554', 'tile-open' => '#e0f2fe', 'tile-line' => '#7dd3fc', 'number' => '#0f172a'],
            'is_active' => false, 'earned_only' => true, 'season' => 'winter',
            'reward_hint' => game_season_reward_hint('winter'),
        ],

        // -------------------------------------------------------------------- Wörtle
        'wordle_tiles_night' => [
            'key' => 'wordle_tiles_night', 'kind' => 'cosmetic', 'game_key' => 'wordle', 'slot' => 'tiles',
            'name' => 'Nacht-Kacheln', 'description' => 'Dunkle Kacheln mit kräftigen Zustandsfarben.',
            'price' => 200, 'min_level' => 4, 'icon' => '🌙',
            'css' => [
                'wd-g' => '#15803d', 'wd-y' => '#a16207', 'wd-x' => '#1e293b',
                'wd-g-text' => '#f8fafc', 'wd-y-text' => '#f8fafc',
            ],
        ],
        'wordle_keyboard_cream' => [
            'key' => 'wordle_keyboard_cream', 'kind' => 'cosmetic', 'game_key' => 'wordle', 'slot' => 'keyboard',
            'name' => 'Creme-Tastatur', 'description' => 'Warme Tasten mit dunkler Schrift.',
            'price' => 250, 'min_level' => 6, 'icon' => '⌨️',
            'css' => ['key-bg' => '#e7e0cf', 'key-text' => '#292524', 'key-border' => '#c8bfa9'],
        ],
        'wordle_tiles_forest' => [
            'key' => 'wordle_tiles_forest', 'kind' => 'cosmetic', 'game_key' => 'wordle', 'slot' => 'tiles',
            'name' => 'Wald-Kacheln', 'description' => 'Tiefe Grün- und Bernsteintöne mit heller Schrift.',
            'price' => 300, 'min_level' => 8, 'icon' => '🌲',
            'css' => [
                'wd-g' => '#166534', 'wd-y' => '#854d0e', 'wd-x' => '#1c2a22',
                'wd-g-text' => '#f0fdf4', 'wd-y-text' => '#fefce8',
            ],
        ],
        'wordle_keyboard_forest' => [
            'key' => 'wordle_keyboard_forest', 'kind' => 'cosmetic', 'game_key' => 'wordle', 'slot' => 'keyboard',
            'name' => 'Wald-Tastatur', 'description' => 'Dunkle grüne Tasten mit hellem Rand.',
            'price' => 250, 'min_level' => 6, 'icon' => '🌿',
            'css' => ['key-bg' => '#1b3a2a', 'key-text' => '#ecfdf5', 'key-border' => '#4ade80'],
            'preview' => ['#1b3a2a', '#166534', '#4ade80'],
        ],
        'wordle_tiles_direct' => [
            'key' => 'wordle_tiles_direct', 'kind' => 'cosmetic', 'game_key' => 'wordle', 'slot' => 'tiles',
            'name' => 'Direkttreffer-Kacheln', 'description' => 'Goldene Kacheln für das Wort im ersten Versuch.',
            'price' => 900, 'min_level' => 1, 'icon' => '🎯',
            'css' => ['wd-g' => '#facc15', 'wd-y' => '#fb923c', 'wd-x' => '#292524'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'wordle_one', 'reward_hint' => 'Erfolg „Direkttreffer“: Wörtle im ersten Versuch lösen',
        ],
        // Saison-Look Halloween: über Tages-Serie oder Halloween-Aktionen verdient.
        'wordle_tiles_pumpkin' => [
            'key' => 'wordle_tiles_pumpkin', 'kind' => 'cosmetic', 'game_key' => 'wordle', 'slot' => 'tiles',
            'name' => 'Kürbis-Kacheln', 'description' => 'Olivgrün, Glutorange und dunkles Veilchen mit heller Schrift.',
            'price' => 900, 'min_level' => 1, 'icon' => '🎃',
            'css' => [
                'wd-g' => '#365314', 'wd-y' => '#9a3412', 'wd-x' => '#2e1065',
                'wd-g-text' => '#f7fee7', 'wd-y-text' => '#fff7ed',
            ],
            'is_active' => false, 'earned_only' => true, 'season' => 'halloween',
            'reward_hint' => game_season_reward_hint('halloween'),
        ],
        'wordle_keyboard_smith' => [
            'key' => 'wordle_keyboard_smith', 'kind' => 'cosmetic', 'game_key' => 'wordle', 'slot' => 'keyboard',
            'name' => 'Schmiede-Tastatur', 'description' => 'Dunkle Tasten mit glühendem Rand für zehn gelöste Wörter.',
            'price' => 1000, 'min_level' => 1, 'icon' => '⚒️',
            'css' => ['key-bg' => '#3b1d0e', 'key-text' => '#fde68a', 'key-border' => '#f59e0b'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'wordle_10', 'reward_hint' => 'Erfolg „Wortschmied“: zehn Wörtle lösen',
        ],
        // Saison-Look Sommer: über Tages-Serie oder Sommer-Aktionen verdient.
        'wordle_keyboard_sun' => [
            'key' => 'wordle_keyboard_sun', 'kind' => 'cosmetic', 'game_key' => 'wordle', 'slot' => 'keyboard',
            'name' => 'Sonnen-Tastatur', 'description' => 'Warme Sandtasten mit dunkler Schrift.',
            'price' => 900, 'min_level' => 1, 'icon' => '☀️',
            'css' => ['key-bg' => '#fef3c7', 'key-text' => '#78350f', 'key-border' => '#f59e0b'],
            'preview' => ['#fef3c7', '#fde68a', '#f59e0b'],
            'is_active' => false, 'earned_only' => true, 'season' => 'summer',
            'reward_hint' => game_season_reward_hint('summer'),
        ],

        // -------------------------------------------------------------------- Pong
        // Effekt-Slot: Leuchtspur am Ball (rein lokal, auch im 1v1).
        'pong_effect_trail' => [
            'key' => 'pong_effect_trail', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'effect',
            'name' => 'Neon-Spur', 'description' => 'Kurze türkise Leuchtspur folgt dem Ball.',
            'price' => 250, 'min_level' => 6, 'icon' => '💫', 'effect' => 'trail',
            'palette' => ['effect_glow' => '#38bdf8', 'effect_core' => '#e0f2fe'],
        ],
        'pong_effect_comet' => [
            'key' => 'pong_effect_comet', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'effect',
            'name' => 'Glut-Komet', 'description' => 'Langer oranger Kometenschweif mit kleinen Funken.',
            'price' => 350, 'min_level' => 12, 'icon' => '☄️', 'effect' => 'comet',
            'palette' => ['effect_glow' => '#fb923c', 'effect_core' => '#fde047'],
        ],
        'pong_effect_aurora' => [
            'key' => 'pong_effect_aurora', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'effect',
            'name' => 'Aurora-Spur', 'description' => 'Grün-türkise Spur für zehn gewonnene Pong-Partien.',
            'price' => 900, 'min_level' => 1, 'icon' => '🌌', 'effect' => 'aurora',
            'palette' => ['effect_glow' => '#34d399', 'effect_core' => '#22d3ee'],
            'preview' => ['#34d399', '#22d3ee', '#a78bfa'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'pong_10', 'reward_hint' => 'Erfolg „Ballkünstler“: 10 Partien in Pong gewinnen',
        ],
        'pong_board_court' => [
            'key' => 'pong_board_court', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'board',
            'name' => 'Court-Feld', 'description' => 'Dunkelgrünes Spielfeld mit klaren Linien.',
            'price' => 250, 'min_level' => 5, 'icon' => '🟩',
            'palette' => ['board_bg' => '#0b1f17', 'board_line' => '#1f4d3a', 'board_edge' => '#3f8f6b'],
        ],
        'pong_board_slate' => [
            'key' => 'pong_board_slate', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'board',
            'name' => 'Schieferfeld', 'description' => 'Ruhiges Schiefergrau mit kühlen Linien.',
            'price' => 300, 'min_level' => 7, 'icon' => '🪨',
            'palette' => ['board_bg' => '#111827', 'board_line' => '#334155', 'board_edge' => '#64748b'],
        ],
        'pong_paddles_amber' => [
            'key' => 'pong_paddles_amber', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'paddles',
            'name' => 'Bernstein-Schläger', 'description' => 'Warme bernsteinfarbene Schläger mit dunkler Kante.',
            'price' => 250, 'min_level' => 5, 'icon' => '🟠',
            'palette' => ['paddle_left' => '#fbbf24', 'paddle_right' => '#fb923c', 'paddle_edge' => '#1c1917'],
        ],
        'pong_paddles_ice' => [
            'key' => 'pong_paddles_ice', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'paddles',
            'name' => 'Eis-Schläger', 'description' => 'Helle eisblaue Schläger mit tiefer Kante.',
            'price' => 300, 'min_level' => 7, 'icon' => '🧊',
            'palette' => ['paddle_left' => '#7dd3fc', 'paddle_right' => '#38bdf8', 'paddle_edge' => '#082f49'],
        ],
        'pong_ball_ember' => [
            'key' => 'pong_ball_ember', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'ball',
            'name' => 'Glut-Ball', 'description' => 'Warmer oranger Ball mit dunkler Kante.',
            'price' => 200, 'min_level' => 4, 'icon' => '🔥',
            'palette' => ['ball' => '#fb923c', 'ball_edge' => '#7c2d12'],
        ],
        'pong_ball_cyan' => [
            'key' => 'pong_ball_cyan', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'ball',
            'name' => 'Cyan-Ball', 'description' => 'Klarer cyanfarbener Ball mit dunkler Kante.',
            'price' => 250, 'min_level' => 6, 'icon' => '🔵',
            'palette' => ['ball' => '#67e8f9', 'ball_edge' => '#164e63'],
        ],
        'pong_ball_gold' => [
            'key' => 'pong_ball_gold', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'ball',
            'name' => 'Gold-Ball', 'description' => 'Goldener Ball für 50 Siege in Pong.',
            'price' => 1000, 'min_level' => 1, 'icon' => '🏆',
            'palette' => ['ball' => '#fde047', 'ball_edge' => '#713f12'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'pong_50', 'reward_hint' => 'Erfolg „Pong-Veteran“: 50 Partien gewinnen',
        ],
        'pong_board_master' => [
            'key' => 'pong_board_master', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'board',
            'name' => 'Meister-Feld', 'description' => 'Dunkles Feld mit goldenen Linien für Siege auf allen Stufen.',
            'price' => 1200, 'min_level' => 1, 'icon' => '👑',
            'palette' => ['board_bg' => '#0b1026', 'board_line' => '#3b4a6b', 'board_edge' => '#fbbf24'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'pong_all', 'reward_hint' => 'Erfolg „Alle Stufen“: auf Leicht, Mittel und Schwer gewinnen',
        ],
        'pong_ball_ace' => [
            'key' => 'pong_ball_ace', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'ball',
            'name' => 'Ass-Ball', 'description' => 'Leuchtender limettengrüner Ball für eine lange Rallye.',
            'price' => 900, 'min_level' => 1, 'icon' => '⚡',
            'palette' => ['ball' => '#bef264', 'ball_edge' => '#365314'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'pong_rally', 'reward_hint' => 'Erfolg „Lange Rallye“: 15 Ballwechsel in einer Rallye',
        ],
        'pong_paddles_boss' => [
            'key' => 'pong_paddles_boss', 'kind' => 'cosmetic', 'game_key' => 'pong', 'slot' => 'paddles',
            'name' => 'Boss-Schläger', 'description' => 'Rote und goldene Schläger für den Boss-Sieg.',
            'price' => 1200, 'min_level' => 1, 'icon' => '👹',
            'palette' => ['paddle_left' => '#f87171', 'paddle_right' => '#fbbf24', 'paddle_edge' => '#450a0a'],
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_pong', 'reward_hint' => 'Boss: Pong besiegen',
        ],
    ];
}

/** Mindestkontrast für Vogel und Röhren vor dem Himmel (WCAG AA, Grafik). */
const GAME_FLAPPY_MIN_CONTRAST = 3.0;

/** Standard-Palette eines Canvas-Spiels. Muss zu den LOOKS-Defaults in den
 *  Spielskripten passen; die Prüfung braucht sie auch für leere Slots. */
function game_cosmetic_default_palette(string $gameKey): array
{
    return match ($gameKey) {
        'flappy' => [
            'sky_top' => '#0b1026', 'sky_mid' => '#17324d', 'sky_bottom' => '#0f2d1f',
            'pipe_body' => '#2f9e58', 'pipe_cap' => '#267a45',
            'ground' => '#14301f', 'ground_edge' => '#1d4a2f',
            'bird_body' => '#fde047', 'bird_belly' => '#f59e0b',
            'bird_eye' => '#0b1026', 'bird_beak' => '#fb923c',
        ],
        'snake' => [
            'snake_light' => '#a7f3d0', 'snake_mid' => '#4ade80', 'snake_dark' => '#22c55e',
            'snake_head' => '#86efac', 'snake_outline' => '#14532d',
            'food_light' => '#fca5a5', 'food_body' => '#ef4444', 'food_dark' => '#991b1b',
            'food_stem' => '#78350f', 'food_leaf' => '#4ade80',
            'board_sky_top' => '#071b14', 'board_sky_mid' => '#0a241a', 'board_sky_bottom' => '#04120d',
            'board_bg' => 'rgba(4, 26, 18, .92)', 'board_check' => 'rgba(134, 239, 172, .035)',
            'board_line' => 'rgba(134, 239, 172, .055)', 'board_wall' => 'rgba(74, 222, 128, .32)',
        ],
        'pong' => [
            'board_bg' => '#0b1220', 'board_line' => '#2a3b55', 'board_edge' => '#334155',
            'paddle_left' => '#34d399', 'paddle_right' => '#fbbf24', 'paddle_edge' => '#0b1220',
            'ball' => '#f8fafc', 'ball_edge' => '#0b1220',
        ],
        'stack' => [
            'block_hue_shift' => 0, 'block_saturation' => 1,
            'sky_inner' => '#5fd0ff', 'sky_mid' => '#2aa7ee', 'sky_outer' => '#0b3d91',
        ],
        default => [],
    };
}

/** Ein Spiel-Look nach Schlüssel. */
function game_cosmetic_item(string $key): ?array
{
    $items = game_cosmetic_items();
    return isset($items[$key]) && is_array($items[$key]) ? $items[$key] : null;
}

/** Relative Helligkeit einer Hex-Farbe (WCAG 2). */
function game_palette_luminance(string $hex): float
{
    $hex = ltrim($hex, '#');
    if (preg_match('/^[0-9a-f]{6}$/i', $hex) !== 1) return 0.0;
    $parts = [];
    foreach ([0, 2, 4] as $offset) {
        $channel = hexdec(substr($hex, $offset, 2)) / 255;
        $parts[] = $channel <= 0.03928
            ? $channel / 12.92
            : (($channel + 0.055) / 1.055) ** 2.4;
    }
    return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
}

/** Kontrastverhältnis zweier Hex-Farben. */
function game_palette_ratio(string $foreground, string $background): float
{
    $a = game_palette_luminance($foreground);
    $b = game_palette_luminance($background);
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
}

/** Himmelsstufen des Flattervogels wie im Canvas (0 = oben, 0,55 = Mitte, 1 = unten). */
function game_flappy_sky_stops(array $palette): array
{
    $stops = [];
    foreach ([[0.0, 'sky_top'], [0.55, 'sky_mid'], [1.0, 'sky_bottom']] as [$at, $name]) {
        $color = (string)($palette[$name] ?? '');
        if (preg_match('/^#[0-9a-f]{6}$/i', $color) !== 1) return [];
        $stops[] = ['at' => (float)$at, 'color' => $color];
    }
    return $stops;
}

/** Mischt zwei Hex-Farben wie ein linearer Canvas-Verlauf. */
function game_flappy_gradient_color(array $stops, float $position): string
{
    $position = max(0.0, min(1.0, $position));
    $previous = $stops[0];
    $next = $stops[count($stops) - 1];
    foreach ($stops as $stop) {
        if ($stop['at'] <= $position) $previous = $stop;
        if ($stop['at'] >= $position) { $next = $stop; break; }
    }
    if ($next['at'] === $previous['at']) return $previous['color'];
    $mix = ($position - $previous['at']) / ($next['at'] - $previous['at']);
    $from = ltrim($previous['color'], '#');
    $to = ltrim($next['color'], '#');
    $color = '#';
    for ($channel = 0; $channel < 3; $channel++) {
        $a = hexdec(substr($from, $channel * 2, 2));
        $b = hexdec(substr($to, $channel * 2, 2));
        $color .= str_pad(dechex((int)round($a + ($b - $a) * $mix)), 2, '0', STR_PAD_LEFT);
    }
    return $color;
}

/** Kleinster Kontrast einer Farbe über den ganzen Himmel; liefert [Wert, Stelle]. */
function game_flappy_min_contrast(string $color, array $stops): array
{
    if ($stops === []) return [0.0, 0.0];
    $minimum = INF;
    $at = 0.0;
    for ($step = 0; $step <= 200; $step++) {
        $position = $step / 200;
        $ratio = game_palette_ratio($color, game_flappy_gradient_color($stops, $position));
        if ($ratio < $minimum) {
            $minimum = $ratio;
            $at = $position;
        }
    }
    return [$minimum, $at];
}

/**
 * Prüft einen kompletten Flattervogel-Look: Vogel und Röhren müssen an jeder
 * Stelle des Himmels mindestens 3:1 erreichen. Fehlende Teile kommen aus dem
 * Standard-Look, damit auch ein einzelnes Teil geprüft werden kann.
 *
 * @return array{ok:bool,bird:float,bird_at:float,pipes:float,pipes_at:float}
 */
function game_flappy_visibility(array $palette): array
{
    $palette = array_merge(game_cosmetic_default_palette('flappy'), $palette);
    $stops = game_flappy_sky_stops($palette);
    if ($stops === []) {
        return ['ok' => false, 'bird' => 0.0, 'bird_at' => 0.0, 'pipes' => 0.0, 'pipes_at' => 0.0];
    }
    [$bird, $birdAt] = game_flappy_min_contrast((string)$palette['bird_body'], $stops);
    [$pipes, $pipeAt] = game_flappy_min_contrast((string)$palette['pipe_body'], $stops);
    return [
        'ok' => $bird >= GAME_FLAPPY_MIN_CONTRAST && $pipes >= GAME_FLAPPY_MIN_CONTRAST,
        'bird' => $bird, 'bird_at' => $birdAt,
        'pipes' => $pipes, 'pipes_at' => $pipeAt,
    ];
}

const GAME_STACK_MIN_VISIBILITY = 19.0;

/** Mischt zwei Hex-Farben linear wie ein Canvas-Verlauf. */
function game_palette_mix(string $from, string $to, float $mix): string
{
    $mix = max(0.0, min(1.0, $mix));
    $a = ltrim($from, '#');
    $b = ltrim($to, '#');
    if (preg_match('/^[0-9a-f]{6}$/i', $a) !== 1 || preg_match('/^[0-9a-f]{6}$/i', $b) !== 1) return '#000000';
    $out = '#';
    for ($channel = 0; $channel < 3; $channel++) {
        $start = hexdec(substr($a, $channel * 2, 2));
        $end = hexdec(substr($b, $channel * 2, 2));
        $out .= str_pad(dechex((int)round($start + ($end - $start) * $mix)), 2, '0', STR_PAD_LEFT);
    }
    return strtolower($out);
}

/** HSL-Farbe als Hex-Wert, wie sie der Stack-Canvas mit hsl(h sat% l%) zeichnet. */
function game_palette_hsl_hex(float $hue, float $saturationPercent, float $lightnessPercent): string
{
    $h = fmod($hue + 360.0, 360.0);
    $s = max(0.0, min(100.0, $saturationPercent)) / 100.0;
    $l = max(0.0, min(100.0, $lightnessPercent)) / 100.0;
    $c = (1.0 - abs(2.0 * $l - 1.0)) * $s;
    $x = $c * (1.0 - abs(fmod($h / 60.0, 2.0) - 1.0));
    $m = $l - $c / 2.0;
    if ($h < 60) [$r, $g, $b] = [$c, $x, 0.0];
    elseif ($h < 120) [$r, $g, $b] = [$x, $c, 0.0];
    elseif ($h < 180) [$r, $g, $b] = [0.0, $c, $x];
    elseif ($h < 240) [$r, $g, $b] = [0.0, $x, $c];
    elseif ($h < 300) [$r, $g, $b] = [$x, 0.0, $c];
    else [$r, $g, $b] = [$c, 0.0, $x];
    return sprintf('#%02x%02x%02x', (int)round(($r + $m) * 255), (int)round(($g + $m) * 255), (int)round(($b + $m) * 255));
}

/** CIELAB-Wert einer Hex-Farbe (Lichtart D65) für Farbabstände. */
function game_palette_lab(string $hex): array
{
    static $cache = [];
    $key = strtolower(trim($hex));
    if (isset($cache[$key])) return $cache[$key];
    if (preg_match('/^#[0-9a-f]{6}$/', $key) !== 1) return [0.0, 0.0, 0.0];
    $linear = [];
    foreach ([0, 2, 4] as $offset) {
        $channel = hexdec(substr($key, 1 + $offset, 2)) / 255.0;
        $linear[] = $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
    }
    [$r, $g, $b] = $linear;
    $x = (0.4124564 * $r + 0.3575761 * $g + 0.1804375 * $b) / 0.95047;
    $y = 0.2126729 * $r + 0.7151522 * $g + 0.0721750 * $b;
    $z = (0.0193339 * $r + 0.1191920 * $g + 0.9503041 * $b) / 1.08883;
    $f = static fn(float $t): float => $t > 0.008856 ? $t ** (1.0 / 3.0) : 7.787 * $t + 16.0 / 116.0;
    [$fx, $fy, $fz] = [$f($x), $f($y), $f($z)];
    $lab = [116.0 * $fy - 16.0, 500.0 * ($fx - $fy), 200.0 * ($fy - $fz)];
    $cache[$key] = $lab;
    return $lab;
}

/** Farbabstand zweier Hex-Farben (CIELAB ΔE76, 0 = gleich). */
function game_palette_delta_e(string $a, string $b): float
{
    [$l1, $a1, $b1] = game_palette_lab($a);
    [$l2, $a2, $b2] = game_palette_lab($b);
    return sqrt(($l1 - $l2) ** 2 + ($a1 - $a2) ** 2 + ($b1 - $b2) ** 2);
}

/** Himmelsfarbe des Stack-Tower-Canvas an einer Stelle (Hochformat 360×640). */
function game_stack_sky_color(array $palette, float $x, float $y, float $viewW = 360.0, float $viewH = 640.0): string
{
    $inner = (string)($palette['sky_inner'] ?? '');
    $mid = (string)($palette['sky_mid'] ?? '');
    $outer = (string)($palette['sky_outer'] ?? '');
    foreach ([$inner, $mid, $outer] as $color) {
        if (preg_match('/^#[0-9a-f]{6}$/i', $color) !== 1) return '#000000';
    }
    $cx = $viewW / 2.0;
    $cy = $viewH * 0.40;
    $radius = $viewH * 0.85;
    $distance = sqrt(($x - $cx) ** 2 + ($y - $cy) ** 2);
    $t = max(0.0, min(1.0, ($distance - 10.0) / max(1.0, $radius - 10.0)));
    return $t <= 0.45
        ? game_palette_mix($inner, $mid, $t / 0.45)
        : game_palette_mix($mid, $outer, ($t - 0.45) / 0.55);
}

/** Die drei Blockflächen (links, rechts, oben) wie drawBlock in games/stack/game.js. */
function game_stack_block_faces(array $palette, int $baseHue): array
{
    $shift = (float)($palette['block_hue_shift'] ?? 0);
    $saturation = max(0.1, (float)($palette['block_saturation'] ?? 1));
    $hue = fmod($baseHue + $shift + 360.0, 360.0);
    return [
        game_palette_hsl_hex($hue, (float)round(48 * $saturation), 32.0),
        game_palette_hsl_hex($hue, (float)round(52 * $saturation), 43.0),
        game_palette_hsl_hex($hue, (float)round(62 * $saturation), 64.0),
    ];
}

/**
 * Prüft, ob sich Stack-Blöcke überall vom Himmel abheben.
 *
 * Gemessen wird der kleinste Farbabstand (CIELAB ΔE) zwischen Himmel und der
 * besten der drei Blockflächen über alle 46 Blockfarbtöne (232..277) und
 * Stichproben im Turmbereich. ΔE erfasst auch reine Farbton-Unterschiede;
 * eine reine Helligkeitsregel würde helle Himmel wie Wald oder Polar ablehnen,
 * obwohl sich die Blöcke dort klar abheben. Im Spiel wandert der Farbton pro
 * Ebene um 13 Schritte weiter (13 ist teilerfremd zu 46); jede Runde durchläuft
 * deshalb alle 46 Blockfarben. Geprüft wird der schlechteste Fall über alle 46
 * und nicht nur die fünf Farbtöne des Anprobe-Ausschnitts.
 *
 * @return array{ok:bool,min:float,hue:int,x:float,y:float,face:string,sky:string}
 */
function game_stack_visibility(array $palette): array
{
    static $cache = [];
    static $skySamples = [];
    static $faceLabs = [];
    $defaults = game_cosmetic_default_palette('stack');
    $palette = array_merge($defaults, $palette);
    $shift = (float)$palette['block_hue_shift'];
    $saturation = max(0.1, (float)$palette['block_saturation']);
    $inner = strtolower((string)$palette['sky_inner']);
    $mid = strtolower((string)$palette['sky_mid']);
    $outer = strtolower((string)$palette['sky_outer']);
    $invalid = ['ok' => false, 'min' => 0.0, 'hue' => 0, 'x' => 0.0, 'y' => 0.0, 'face' => '', 'sky' => ''];
    foreach ([$inner, $mid, $outer] as $color) {
        if (preg_match('/^#[0-9a-f]{6}$/', $color) !== 1) return $invalid;
    }
    $cacheKey = sprintf('%.4f|%.4f|%s|%s|%s', $shift, $saturation, $inner, $mid, $outer);
    if (isset($cache[$cacheKey])) return $cache[$cacheKey];

    // Himmel und Blockflächen hängen nur von ihrem jeweiligen Look ab;
    // einmal berechnet, teilen sich alle Kombinationen die Stichproben.
    $skyKey = $inner . '|' . $mid . '|' . $outer;
    if (!isset($skySamples[$skyKey])) {
        $palette['sky_inner'] = $inner;
        $palette['sky_mid'] = $mid;
        $palette['sky_outer'] = $outer;
        $list = [];
        foreach ([110.0, 140.0, 170.0, 200.0, 230.0, 260.0] as $x) {
            foreach ([260.0, 300.0, 340.0, 380.0, 420.0, 460.0, 500.0, 540.0, 580.0, 610.0, 638.0] as $y) {
                $hex = game_stack_sky_color($palette, $x, $y);
                $list[] = ['x' => $x, 'y' => $y, 'hex' => $hex, 'lab' => game_palette_lab($hex)];
            }
        }
        $skySamples[$skyKey] = $list;
    }
    $faceKey = sprintf('%.4f|%.4f', $shift, $saturation);
    if (!isset($faceLabs[$faceKey])) {
        $byHue = [];
        for ($offset = 0; $offset <= 45; $offset++) {
            $hue = 232 + $offset;
            $colors = game_stack_block_faces(['block_hue_shift' => $shift, 'block_saturation' => $saturation], $hue);
            $byHue[] = ['hue' => $hue, 'colors' => $colors, 'labs' => array_map('game_palette_lab', $colors)];
        }
        $faceLabs[$faceKey] = $byHue;
    }

    $samples = $skySamples[$skyKey];
    $minimumSq = INF;
    $worst = null;
    foreach ($faceLabs[$faceKey] as $entry) {
        [$f0, $f1, $f2] = $entry['labs'];
        foreach ($samples as $sample) {
            [$sl, $sa, $sb] = $sample['lab'];
            $d0 = ($f0[0] - $sl) ** 2 + ($f0[1] - $sa) ** 2 + ($f0[2] - $sb) ** 2;
            $d1 = ($f1[0] - $sl) ** 2 + ($f1[1] - $sa) ** 2 + ($f1[2] - $sb) ** 2;
            $d2 = ($f2[0] - $sl) ** 2 + ($f2[1] - $sa) ** 2 + ($f2[2] - $sb) ** 2;
            if ($d1 > $d0) { $best = $d1; $index = 1; } else { $best = $d0; $index = 0; }
            if ($d2 > $best) { $best = $d2; $index = 2; }
            if ($best < $minimumSq) {
                $minimumSq = $best;
                $worst = [
                    'hue' => $entry['hue'], 'x' => $sample['x'], 'y' => $sample['y'],
                    'face' => $entry['colors'][$index], 'sky' => $sample['hex'],
                ];
            }
        }
    }

    $minimum = sqrt((float)$minimumSq);
    $result = [
        'ok' => $minimum >= GAME_STACK_MIN_VISIBILITY,
        'min' => round($minimum, 2),
        'hue' => (int)$worst['hue'], 'x' => (float)$worst['x'], 'y' => (float)$worst['y'],
        'face' => (string)$worst['face'], 'sky' => (string)$worst['sky'],
    ];
    $cache[$cacheKey] = $result;
    return $result;
}

/** Texte der Stack-Anprobe; Server und Skript nutzen dieselben Worte. */
function game_stack_visibility_texts(): array
{
    return [
        'ok_badge' => 'Gut lesbar',
        'ok_text' => 'Alle Blockfarben heben sich klar ab.',
        'warn_badge' => 'Kontrast gering',
        'warn_text' => 'Manche Blockfarben liegen zu nah am Himmel. Im Turm kommen alle 46 vor; die Anprobe zeigt nur einen Ausschnitt. Wähle einen anderen Look.',
    ];
}

/** Warnung für eine Block/Himmel-Kombination; null, wenn sie lesbar ist. */
function game_stack_combination_warning(array $blocksPalette, array $skyPalette): ?string
{
    $palette = array_merge(game_cosmetic_default_palette('stack'), $blocksPalette, $skyPalette);
    return game_stack_visibility($palette)['ok'] ? null : game_stack_visibility_texts()['warn_text'];
}

/**
 * Warnmatrix der Stack-Anprobe: alle Paare aus Block- und Himmel-Paletten,
 * deren Kontrast laut game_stack_visibility() zu gering ist. Das Ergebnis hängt
 * nur von Katalogstand, Schwelle und Messverfahren ab und wird deshalb in
 * storage/cache zwischengespeichert; bei veraltetem Stand oder Schreibfehler
 * wird neu gerechnet.
 *
 * @param array<string, array> $blocksPalettes Schlüssel => Palette
 * @param array<string, array> $skyPalettes    Schlüssel => Palette
 * @return array<int, array{0:string, 1:string}>
 */
function game_stack_warning_matrix(array $blocksPalettes, array $skyPalettes): array
{
    $signature = hash('sha256', (string)json_encode([
        'method' => 'stack-visibility-v1',
        'threshold' => GAME_STACK_MIN_VISIBILITY,
        'blocks' => $blocksPalettes,
        'sky' => $skyPalettes,
    ]));
    $file = APP_ROOT . '/storage/cache/stack-visibility.json';
    $cached = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    if (is_array($cached) && ($cached['signature'] ?? '') === $signature && is_array($cached['warnings'] ?? null)) {
        $pairs = [];
        foreach ($cached['warnings'] as $pair) {
            if (!is_array($pair) || !isset($pair[0], $pair[1]) || !is_string($pair[0]) || !is_string($pair[1])) {
                $pairs = null;
                break;
            }
            $pairs[] = [$pair[0], $pair[1]];
        }
        if ($pairs !== null) return $pairs;
    }

    $defaults = game_cosmetic_default_palette('stack');
    $warnings = [];
    foreach ($blocksPalettes as $blocksKey => $blocksPalette) {
        foreach ($skyPalettes as $skyKey => $skyPalette) {
            $palette = array_merge($defaults, (array)$blocksPalette, (array)$skyPalette);
            if (!game_stack_visibility($palette)['ok']) {
                $warnings[] = [(string)$blocksKey, (string)$skyKey];
            }
        }
    }
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (is_dir($dir)) {
        @file_put_contents($file, (string)json_encode(['signature' => $signature, 'warnings' => $warnings]), LOCK_EX);
    }
    return $warnings;
}

/** Sets und Pakete der Spiel-Looks. Sets enthalten kaufbare Teile eines Spiels, Pakete über `games` auch mehrere Spiele. */
function game_cosmetic_sets(): array
{
    return [
        'set_flappy_night' => [
            'key' => 'set_flappy_night', 'kind' => 'set', 'game_key' => 'flappy',
            'name' => 'Nachtflug-Set', 'description' => 'Neon-Vogel, Neon-Röhren und Nachtflug zusammen.',
            'discount' => 150, 'icon' => '🌙',
            'items' => ['flappy_bird_neon', 'flappy_pipes_neon', 'flappy_sky_night'],
        ],
        'set_flappy_desert' => [
            'key' => 'set_flappy_desert', 'kind' => 'set', 'game_key' => 'flappy',
            'name' => 'Wüsten-Set', 'description' => 'Wüstenvogel, Sandstein-Röhren und Wüstenhimmel.',
            'discount' => 150, 'icon' => '🌵',
            'items' => ['flappy_bird_desert', 'flappy_pipes_sandstone', 'flappy_sky_desert'],
        ],
        'set_flappy_rose' => [
            'key' => 'set_flappy_rose', 'kind' => 'set', 'game_key' => 'flappy',
            'name' => 'Rosé-Set', 'description' => 'Rosé-Vogel, Rosé-Röhren und Rosé-Himmel zusammen.',
            'discount' => 200, 'icon' => '🌸',
            'items' => ['flappy_bird_rose', 'flappy_pipes_rose', 'flappy_sky_rose'],
        ],
        'set_flappy_violet' => [
            'key' => 'set_flappy_violet', 'kind' => 'set', 'game_key' => 'flappy',
            'name' => 'Dunkellila-Set', 'description' => 'Dunkellila Vogel, Röhren und Lavendellicht zusammen.',
            'discount' => 220, 'icon' => '🟣',
            'items' => ['flappy_bird_violet', 'flappy_pipes_violet', 'flappy_sky_violet'],
        ],
        'set_snake_neon' => [
            'key' => 'set_snake_neon', 'kind' => 'set', 'game_key' => 'snake',
            'name' => 'Neon-Set', 'description' => 'Neon-Schlange, Beeren-Futter und Moos-Feld.',
            'discount' => 110, 'icon' => '🐍',
            'items' => ['snake_skin_neon', 'snake_food_berry', 'snake_board_moss'],
        ],
        'set_snake_ice' => [
            'key' => 'set_snake_ice', 'kind' => 'set', 'game_key' => 'snake',
            'name' => 'Eis-Set', 'description' => 'Eis-Schlange, Frost-Futter und Eis-Feld.',
            'discount' => 140, 'icon' => '🧊',
            'items' => ['snake_skin_ice', 'snake_food_frost', 'snake_board_ice'],
        ],
        'set_stack_sunset' => [
            'key' => 'set_stack_sunset', 'kind' => 'set', 'game_key' => 'stack',
            'name' => 'Sonnenuntergang-Set', 'description' => 'Warme Blöcke und Abendhimmel.',
            'discount' => 80, 'icon' => '🌇',
            'items' => ['stack_blocks_sunset', 'stack_sky_sunset'],
        ],
        'set_stack_neon' => [
            'key' => 'set_stack_neon', 'kind' => 'set', 'game_key' => 'stack',
            'name' => 'Neon-Set', 'description' => 'Neon-Blöcke und Neon-Himmel.',
            'discount' => 100, 'icon' => '🌃',
            'items' => ['stack_blocks_neon', 'stack_sky_neon'],
        ],
        'set_stack_forest' => [
            'key' => 'set_stack_forest', 'kind' => 'set', 'game_key' => 'stack',
            'name' => 'Wald-Set', 'description' => 'Wald-Blöcke und Waldhimmel.',
            'discount' => 110, 'icon' => '🌲',
            'items' => ['stack_blocks_forest', 'stack_sky_forest'],
        ],
        'set_stack_ice' => [
            'key' => 'set_stack_ice', 'kind' => 'set', 'game_key' => 'stack',
            'name' => 'Eis-Set', 'description' => 'Eis-Blöcke und Polarhimmel.',
            'discount' => 130, 'icon' => '🧊',
            'items' => ['stack_blocks_ice', 'stack_sky_ice'],
        ],
        'set_sudoku_paper' => [
            'key' => 'set_sudoku_paper', 'kind' => 'set', 'game_key' => 'sudoku',
            'name' => 'Papier & Tinte', 'description' => 'Papier-Gitter und Tinten-Zahlen.',
            'discount' => 80, 'icon' => '📜',
            'items' => ['sudoku_grid_parchment', 'sudoku_numbers_ink'],
        ],
        'set_sudoku_midnight' => [
            'key' => 'set_sudoku_midnight', 'kind' => 'set', 'game_key' => 'sudoku',
            'name' => 'Mitternachts-Set', 'description' => 'Mitternachts-Gitter und Eis-Zahlen.',
            'discount' => 80, 'icon' => '🌌',
            'items' => ['sudoku_grid_midnight', 'sudoku_numbers_ice'],
        ],
        'set_minesweeper_night' => [
            'key' => 'set_minesweeper_night', 'kind' => 'set', 'game_key' => 'minesweeper',
            'name' => 'Nacht-Set', 'description' => 'Neon-Kacheln, Eis-Fahnen und Nacht-Feld.',
            'discount' => 120, 'icon' => '🌙',
            'items' => ['minesweeper_tiles_neon', 'minesweeper_flags_ice', 'minesweeper_board_night'],
        ],
        'set_minesweeper_paper' => [
            'key' => 'set_minesweeper_paper', 'kind' => 'set', 'game_key' => 'minesweeper',
            'name' => 'Papier-Set', 'description' => 'Sandstein-Kacheln, Korallen-Fahnen und Papier-Feld.',
            'discount' => 110, 'icon' => '📜',
            'items' => ['minesweeper_tiles_sand', 'minesweeper_flags_coral', 'minesweeper_board_paper'],
        ],
        'set_g2048_candy' => [
            'key' => 'set_g2048_candy', 'kind' => 'set', 'game_key' => 'g2048',
            'name' => 'Bonbon-Set', 'description' => 'Bonbon-Kacheln und Abendbrett.',
            'discount' => 80, 'icon' => '🍬',
            'items' => ['g2048_tiles_candy', 'g2048_board_dusk'],
        ],
        'set_g2048_ocean' => [
            'key' => 'set_g2048_ocean', 'kind' => 'set', 'game_key' => 'g2048',
            'name' => 'Ozean-Set', 'description' => 'Meer-Kacheln und Tiefsee-Brett.',
            'discount' => 90, 'icon' => '🌊',
            'items' => ['g2048_tiles_ocean', 'g2048_board_ocean'],
        ],
        'set_blockblast_night' => [
            'key' => 'set_blockblast_night', 'kind' => 'set', 'game_key' => 'blockblast',
            'name' => 'Nacht-Set', 'description' => 'Nacht-Blöcke und leeres Feld.',
            'discount' => 80, 'icon' => '🌙',
            'items' => ['blockblast_blocks_night', 'blockblast_board_void'],
        ],
        'set_blockblast_ember' => [
            'key' => 'set_blockblast_ember', 'kind' => 'set', 'game_key' => 'blockblast',
            'name' => 'Glut-Set', 'description' => 'Glut-Blöcke und Glutfeld.',
            'discount' => 90, 'icon' => '🌅',
            'items' => ['blockblast_blocks_ember', 'blockblast_board_ember'],
        ],
        'set_blockfill_paper' => [
            'key' => 'set_blockfill_paper', 'kind' => 'set', 'game_key' => 'blockfill',
            'name' => 'Papier-Set', 'description' => 'Papier-Steine und Schieferbrett.',
            'discount' => 80, 'icon' => '📄',
            'items' => ['blockfill_blocks_paper', 'blockfill_board_slate'],
        ],
        'set_blockfill_ocean' => [
            'key' => 'set_blockfill_ocean', 'kind' => 'set', 'game_key' => 'blockfill',
            'name' => 'Ozean-Set', 'description' => 'Meer-Steine und Tiefsee-Brett.',
            'discount' => 90, 'icon' => '🌊',
            'items' => ['blockfill_blocks_ocean', 'blockfill_board_ocean'],
        ],
        'set_maze_neon' => [
            'key' => 'set_maze_neon', 'kind' => 'set', 'game_key' => 'maze',
            'name' => 'Neon-Labyrinth', 'description' => 'Neon-Wände und Dämmerweg.',
            'discount' => 80, 'icon' => '🌀',
            'items' => ['maze_walls_neon', 'maze_path_dusk'],
        ],
        'set_maze_forest' => [
            'key' => 'set_maze_forest', 'kind' => 'set', 'game_key' => 'maze',
            'name' => 'Wald-Set', 'description' => 'Moos-Wände und Waldweg.',
            'discount' => 90, 'icon' => '🌲',
            'items' => ['maze_walls_moss', 'maze_path_forest'],
        ],
        'set_meowdoku_royal' => [
            'key' => 'set_meowdoku_royal', 'kind' => 'set', 'game_key' => 'meowdoku',
            'name' => 'Königlich-Set', 'description' => 'Königsblau und Gold-Kronen.',
            'discount' => 85, 'icon' => '👑',
            'items' => ['meowdoku_board_royal', 'meowdoku_crowns_gold'],
        ],
        'set_meowdoku_sakura' => [
            'key' => 'set_meowdoku_sakura', 'kind' => 'set', 'game_key' => 'meowdoku',
            'name' => 'Sakura-Set', 'description' => 'Kirschblüten-Brett und Rosé-Kronen.',
            'discount' => 110, 'icon' => '🌸',
            'items' => ['meowdoku_board_sakura', 'meowdoku_crowns_rose'],
        ],
        'set_connect_tracks_night' => [
            'key' => 'set_connect_tracks_night', 'kind' => 'set', 'game_key' => 'connect-tracks',
            'name' => 'Nachtzug-Set', 'description' => 'Nachtgleise und Dämmerbrett.',
            'discount' => 80, 'icon' => '🚆',
            'items' => ['connect_tracks_tracks_night', 'connect_tracks_board_dusk'],
        ],
        'set_connect_tracks_forest' => [
            'key' => 'set_connect_tracks_forest', 'kind' => 'set', 'game_key' => 'connect-tracks',
            'name' => 'Wald-Set', 'description' => 'Waldgleise und Waldbrett.',
            'discount' => 90, 'icon' => '🌲',
            'items' => ['connect_tracks_tracks_forest', 'connect_tracks_board_forest'],
        ],
        'set_chess_tournament' => [
            'key' => 'set_chess_tournament', 'kind' => 'set', 'game_key' => 'chess',
            'name' => 'Turnier-Set', 'description' => 'Turnierbrett und Marmor-Figuren.',
            'discount' => 100, 'icon' => '♟️',
            'items' => ['chess_board_tournament', 'chess_pieces_marble'],
        ],
        'set_chess_midnight' => [
            'key' => 'set_chess_midnight', 'kind' => 'set', 'game_key' => 'chess',
            'name' => 'Mitternachts-Set', 'description' => 'Mitternachtsbrett und Eis-Figuren.',
            'discount' => 110, 'icon' => '🌌',
            'items' => ['chess_board_midnight', 'chess_pieces_ice'],
        ],
        'set_connect_four_glow' => [
            'key' => 'set_connect_four_glow', 'kind' => 'set', 'game_key' => 'connect-four',
            'name' => 'Glow-Set', 'description' => 'Glow-Steine und tiefes Blau.',
            'discount' => 80, 'icon' => '🔵',
            'items' => ['connect_four_tokens_glow', 'connect_four_board_deep'],
        ],
        'set_connect_four_ember' => [
            'key' => 'set_connect_four_ember', 'kind' => 'set', 'game_key' => 'connect-four',
            'name' => 'Glut-Set', 'description' => 'Glut-Steine und Vulkanbrett.',
            'discount' => 90, 'icon' => '🌋',
            'items' => ['connect_four_tokens_ember', 'connect_four_board_ember'],
        ],
        'set_reversi_ice' => [
            'key' => 'set_reversi_ice', 'kind' => 'set', 'game_key' => 'reversi',
            'name' => 'Eis-Set', 'description' => 'Eisbrett und Glut-Scheiben.',
            'discount' => 80, 'icon' => '❄️',
            'items' => ['reversi_board_ice', 'reversi_discs_ember'],
        ],
        'set_reversi_wine' => [
            'key' => 'set_reversi_wine', 'kind' => 'set', 'game_key' => 'reversi',
            'name' => 'Wein-Set', 'description' => 'Weinbrett und Bernstein-Scheiben.',
            'discount' => 110, 'icon' => '🍷',
            'items' => ['reversi_board_wine', 'reversi_discs_amber'],
        ],
        'set_memory_space' => [
            'key' => 'set_memory_space', 'kind' => 'set', 'game_key' => 'memory',
            'name' => 'Weltraum-Set', 'description' => 'Weltraum-Karten und Nachttisch.',
            'discount' => 80, 'icon' => '🪐',
            'items' => ['memory_cards_space', 'memory_table_night'],
        ],
        'set_memory_garden' => [
            'key' => 'set_memory_garden', 'kind' => 'set', 'game_key' => 'memory',
            'name' => 'Garten-Set', 'description' => 'Garten-Karten und Wiesentisch.',
            'discount' => 90, 'icon' => '🌻',
            'items' => ['memory_cards_garden', 'memory_table_meadow'],
        ],
        'set_tic_tac_toe_chalk' => [
            'key' => 'set_tic_tac_toe_chalk', 'kind' => 'set', 'game_key' => 'tic-tac-toe',
            'name' => 'Kreide-Set', 'description' => 'Kreidezeichen und Minzbrett.',
            'discount' => 80, 'icon' => '🖍️',
            'items' => ['tic_tac_toe_marks_chalk', 'tic_tac_toe_board_mint'],
        ],
        'set_tic_tac_toe_dusk' => [
            'key' => 'set_tic_tac_toe_dusk', 'kind' => 'set', 'game_key' => 'tic-tac-toe',
            'name' => 'Dämmer-Set', 'description' => 'Glut-Zeichen und Dämmerbrett.',
            'discount' => 90, 'icon' => '🌆',
            'items' => ['tic_tac_toe_marks_ember', 'tic_tac_toe_board_dusk'],
        ],
        'set_wordle_night' => [
            'key' => 'set_wordle_night', 'kind' => 'set', 'game_key' => 'wordle',
            'name' => 'Nacht-Set', 'description' => 'Nacht-Kacheln und Creme-Tastatur.',
            'discount' => 80, 'icon' => '🌙',
            'items' => ['wordle_tiles_night', 'wordle_keyboard_cream'],
        ],
        'set_wordle_forest' => [
            'key' => 'set_wordle_forest', 'kind' => 'set', 'game_key' => 'wordle',
            'name' => 'Wald-Set', 'description' => 'Wald-Kacheln und Wald-Tastatur.',
            'discount' => 90, 'icon' => '🌲',
            'items' => ['wordle_tiles_forest', 'wordle_keyboard_forest'],
        ],
        'set_pong_court' => [
            'key' => 'set_pong_court', 'kind' => 'set', 'game_key' => 'pong',
            'name' => 'Court-Set', 'description' => 'Court-Feld, Bernstein-Schläger und Cyan-Ball.',
            'discount' => 120, 'icon' => '🟩',
            'items' => ['pong_board_court', 'pong_paddles_amber', 'pong_ball_cyan'],
        ],
        'set_pong_slate' => [
            'key' => 'set_pong_slate', 'kind' => 'set', 'game_key' => 'pong',
            'name' => 'Schiefer-Set', 'description' => 'Schieferfeld, Eis-Schläger und Glut-Ball.',
            'discount' => 140, 'icon' => '🪨',
            'items' => ['pong_board_slate', 'pong_paddles_ice', 'pong_ball_ember'],
        ],
        // Spiele-übergreifendes Paket: Looks aus mehreren Spielen. Die Liste
        // `games` legt die erlaubten Spiele fest; `store_set_item()` prüft,
        // dass jedes davon mindestens ein Teil beisteuert.
        'set_winter' => [
            'key' => 'set_winter', 'kind' => 'set',
            'games' => ['snake', 'stack', 'sudoku', 'chess', 'reversi'],
            'name' => 'Winter-Paket',
            'description' => 'Fünf frostige Looks für fünf Spiele: Eis-Schlange, Eis-Blöcke, Eis-Zahlen, Eis-Figuren und Eisbrett.',
            'discount' => 300, 'icon' => '❄️',
            'items' => ['snake_skin_ice', 'stack_blocks_ice', 'sudoku_numbers_ice', 'chess_pieces_ice', 'reversi_board_ice'],
        ],
        'set_night' => [
            'key' => 'set_night', 'kind' => 'set',
            'games' => ['sudoku', 'minesweeper', 'chess', 'wordle', 'memory'],
            'name' => 'Nacht-Paket',
            'description' => 'Fünf dunkle Looks für fünf Spiele: Mitternachts-Gitter, Nacht-Feld, Mitternachtsbrett, Nacht-Kacheln und Nachttisch.',
            'discount' => 250, 'icon' => '🌙',
            'items' => ['sudoku_grid_midnight', 'minesweeper_board_night', 'chess_board_midnight', 'wordle_tiles_night', 'memory_table_night'],
        ],
        'set_paper' => [
            'key' => 'set_paper', 'kind' => 'set',
            'games' => ['sudoku', 'minesweeper', 'blockfill', 'tic-tac-toe', 'wordle'],
            'name' => 'Papier-Paket',
            'description' => 'Fünf Looks im Papier- und Tintenstil für fünf Spiele: Papier-Gitter, Papier-Feld, Papier-Steine, Kreidezeichen und Creme-Tastatur.',
            'discount' => 250, 'icon' => '📜',
            'items' => ['sudoku_grid_parchment', 'minesweeper_board_paper', 'blockfill_blocks_paper', 'tic_tac_toe_marks_chalk', 'wordle_keyboard_cream'],
        ],
        'set_neon' => [
            'key' => 'set_neon', 'kind' => 'set',
            'games' => ['flappy', 'snake', 'stack', 'minesweeper', 'maze'],
            'name' => 'Neon-Paket',
            'description' => 'Fünf leuchtende Looks für fünf Spiele: Neon-Vogel, Neon-Schlange, Neon-Blöcke, Neon-Kacheln und Neon-Wände.',
            'discount' => 250, 'icon' => '🌃',
            'items' => ['flappy_bird_neon', 'snake_skin_neon', 'stack_blocks_neon', 'minesweeper_tiles_neon', 'maze_walls_neon'],
        ],
        'set_glut' => [
            'key' => 'set_glut', 'kind' => 'set',
            'games' => ['stack', 'blockblast', 'connect-four', 'reversi', 'tic-tac-toe'],
            'name' => 'Glut-Paket',
            'description' => 'Fünf warme Looks für fünf Spiele: Sonnenuntergangs-Blöcke, Glut-Blöcke, Glut-Steine, Glut-Scheiben und Glut-Zeichen.',
            'discount' => 250, 'icon' => '🔥',
            'items' => ['stack_blocks_sunset', 'blockblast_blocks_ember', 'connect_four_tokens_ember', 'reversi_discs_ember', 'tic_tac_toe_marks_ember'],
        ],
    ];
}

/** Gültige Effekt-Kennung eines Artikels (nur a–z, Ziffern, Unterstrich). */
function game_cosmetic_effect_id(array $item): string
{
    $effect = (string)($item['effect'] ?? '');
    return preg_match('/^[a-z][a-z0-9_]*$/', $effect) === 1 ? $effect : '';
}

/** Ausrüstungs-Slot eines Artikels: global heißt er wie der Slot, im Spiel game.slot. */
function game_cosmetic_slot_key(array $item): string
{
    $gameKey = trim((string)($item['game_key'] ?? ''));
    $slot = trim((string)($item['slot'] ?? ''));
    if ($gameKey === '' || $slot === '') return $slot;
    return $gameKey . '.' . $slot;
}

/** Alle Looks eines Spiels, optional ohne verdiente Artikel. */
function game_cosmetic_items_for_game(string $gameKey, bool $includeEarned = true): array
{
    $out = [];
    foreach (game_cosmetic_items() as $key => $item) {
        if ((string)($item['game_key'] ?? '') !== $gameKey) continue;
        if (!$includeEarned && !empty($item['earned_only'])) continue;
        $effective = store_static_item((string)$key);
        $out[(string)$key] = $effective ?? $item;
    }
    return $out;
}

/** Nur verdiente Looks eines Spiels. */
function game_cosmetic_earned_items(string $gameKey): array
{
    $out = [];
    foreach (game_cosmetic_items_for_game($gameKey, true) as $key => $item) {
        if (!empty($item['earned_only'])) $out[(string)$key] = $item;
    }
    return $out;
}

/** Sets eines Spiels mit aufgelösten Teilen (ohne spieleübergreifende Pakete). */
function game_cosmetic_sets_for_game(string $gameKey): array
{
    $out = [];
    foreach (array_keys(game_cosmetic_sets()) as $setKey) {
        $set = store_set_item((string)$setKey);
        if ($set !== null && (string)($set['game_key'] ?? '') === $gameKey) {
            $out[(string)$setKey] = $set;
        }
    }
    return $out;
}

/**
 * Wählt aus ausgerüsteten Flattervogel-Teilen die größte lesbare Kombination.
 * Fehlende Slots ergänzt der Standard-Look. Bei Gleichstand bleiben eher
 * Himmel und Röhren erhalten.
 *
 * @param array<string,array> $bySlot slot => Look-Artikel
 * @return array<string,array> lesbare Teile (slot => Look-Artikel)
 */
function game_flappy_readable_parts(array $bySlot): array
{
    $slots = ['bird', 'pipes', 'sky'];
    $best = [];
    $bestCount = -1;
    for ($mask = 7; $mask >= 0; $mask--) {
        $parts = [];
        $palette = game_cosmetic_default_palette('flappy');
        foreach ($slots as $index => $slot) {
            if (($mask & (1 << $index)) === 0 || !isset($bySlot[$slot])) continue;
            $parts[$slot] = $bySlot[$slot];
            $palette = array_merge($palette, (array)($bySlot[$slot]['palette'] ?? []));
        }
        if (count($parts) <= $bestCount) continue;
        if (game_flappy_visibility($palette)['ok']) {
            $best = $parts;
            $bestCount = count($parts);
        }
    }
    return $best;
}

/**
 * Hält gespeicherte Flattervogel-Looks lesbar. Nach einer Palettenänderung
 * können früher gültige Mischungen unter 3:1 liegen. Dann bleiben die größten
 * lesbaren Teile ausgerüstet und der Rest wird abgelegt.
 *
 * @param array<string,string> $equipped slot => item_key
 * @return bool true, wenn mindestens ein Teil abgelegt wurde
 */
function game_flappy_repair_equipped(int $userId, array $equipped): bool
{
    $items = game_cosmetic_items_for_game('flappy', true);
    $owned = null;
    $bySlot = [];
    foreach (['bird', 'pipes', 'sky'] as $slot) {
        $key = (string)($equipped['flappy.' . $slot] ?? '');
        $item = $key !== '' ? ($items[$key] ?? null) : null;
        if ($item === null) continue;
        if ($owned === null) $owned = array_fill_keys(array_keys(store_owned($userId, 'cosmetic')), true);
        if (!isset($owned[$key])) continue;
        $bySlot[$slot] = $item;
    }
    if (!$bySlot) return false;
    $kept = game_flappy_readable_parts($bySlot);
    if (count($kept) === count($bySlot)) return false;
    foreach ($bySlot as $slot => $item) {
        if (isset($kept[$slot])) continue;
        dbq(
            'DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ? AND item_key = ?',
            [$userId, 'flappy.' . $slot, (string)$item['key']]
        );
    }
    store_clear_cache();
    return true;
}

/** Effektive Looks eines Nutzers: nur ausgerüstete und besessene Artikel. */
function game_cosmetic_state(string $gameKey, ?int $userId = null): array
{
    $state = ['palette' => [], 'css' => [], 'flags' => [], 'tone' => '', 'effect' => ''];
    if ($userId === null) {
        $user = current_user();
        $userId = $user ? (int)$user['id'] : 0;
    }
    if ($userId <= 0) return $state;

    $equipped = store_equipped((int)$userId);
    if (!$equipped) return $state;
    $ownedKeys = array_fill_keys(array_keys(store_owned((int)$userId, 'cosmetic')), true);
    if ($gameKey === 'flappy' && game_flappy_repair_equipped((int)$userId, $equipped)) {
        $equipped = store_equipped((int)$userId);
    }

    foreach (game_cosmetic_items_for_game($gameKey, true) as $key => $item) {
        $slotKey = game_cosmetic_slot_key($item);
        if ($slotKey === '' || (($equipped[$slotKey] ?? '') !== $key)) continue;
        if (!isset($ownedKeys[(string)$key])) continue;
        foreach ((array)($item['palette'] ?? []) as $name => $value) {
            if (preg_match('/^[a-z0-9_]+$/', (string)$name) === 1) {
                $state['palette'][(string)$name] = $value;
            }
        }
        foreach ((array)($item['css'] ?? []) as $name => $value) {
            if (preg_match('/^[a-z0-9-]+$/', (string)$name) === 1) {
                $state['css'][(string)$name] = $value;
            }
        }
        foreach ((array)($item['flags'] ?? []) as $name => $value) {
            if (preg_match('/^[a-z0-9_]+$/', (string)$name) === 1) {
                $state['flags'][(string)$name] = $value;
            }
        }
        $tone = (string)($item['tone'] ?? '');
        if (in_array($tone, ['light', 'dark'], true)) $state['tone'] = $tone;
        $effect = game_cosmetic_effect_id($item);
        if ($effect !== '') $state['effect'] = $effect;
    }
    return $state;
}

/** CSS-Variablen aus den Look-Farben; nur harmlose Werte. */
function game_cosmetic_style(array $css): string
{
    $out = '';
    foreach ($css as $name => $value) {
        if (preg_match('/^[a-z0-9-]+$/', (string)$name) !== 1) continue;
        if (!is_scalar($value)) continue;
        $text = (string)$value;
        if (preg_match('/^[#a-zA-Z0-9(),.%\s-]+$/', $text) !== 1) continue;
        $out .= '--look-' . $name . ':' . $text . ';';
    }
    return $out;
}

/** Attribute für das Wurzelelement einer Spielseite. */
function game_cosmetic_attrs(string $gameKey, ?int $userId = null): string
{
    $state = game_cosmetic_state($gameKey, $userId);
    $attrs = ' data-look-game="' . e($gameKey) . '"';
    if ($state['tone'] !== '') $attrs .= ' data-look-tone="' . e($state['tone']) . '"';
    if ($state['effect'] !== '') $attrs .= ' data-look-effect="' . e($state['effect']) . '"';
    $json = $state['palette'];
    foreach ($state['flags'] as $name => $value) $json[$name] = $value;
    if ($json) {
        $encoded = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $attrs .= ' data-looks="' . e((string)$encoded) . '"';
    }
    $style = game_cosmetic_style($state['css']);
    if ($style !== '') $attrs .= ' style="' . e($style) . '"';
    return $attrs;
}

/**
 * Kleiner Link zur Looks-Seite auf jeder Spielseite.
 * $extra steht links neben dem Link, z. B. für Spiel-Einstellungen.
 */
function game_cosmetic_link(string $gameKey, string $extra = ''): string
{
    if (!isset(game_cosmetic_games()[$gameKey])) return '';
    if (!game_cosmetic_items_for_game($gameKey)) return '';
    $href = url('shop.php?tab=looks&game=' . rawurlencode($gameKey));
    return '<div class="game-looks-bar">' . $extra
        . '<a class="btn btn-ghost btn-sm" href="' . e($href) . '">'
        . icon('spark', 12) . ' Looks</a></div>';
}

/** Kurzer Vorschau-Typ für die Shop-Karte. */
function game_cosmetic_preview_type(array $item): string
{
    $slot = (string)($item['slot'] ?? '');
    // Pong-Felder haben die Reihenfolge Fläche, Linie, Rand statt Fläche,
    // Fläche, Linie wie das Sudoku-Gitter.
    if (($item['game_key'] ?? '') === 'pong' && $slot === 'board') return 'pong-board';
    return match ($slot) {
        'bird' => 'bird', 'pipes' => 'pipes', 'sky' => 'sky',
        'skin' => 'snake', 'food' => 'food',
        'blocks' => 'blocks', 'tiles' => 'tiles', 'grid' => 'grid',
        'numbers' => 'numbers', 'walls' => 'walls', 'path' => 'path',
        'crowns' => 'crowns', 'tracks' => 'tracks', 'pieces' => 'pieces',
        'tokens' => 'tokens', 'discs' => 'discs', 'cards' => 'cards',
        'marks' => 'marks', 'keyboard' => 'keyboard', 'flags' => 'flags',
        'paddles' => 'paddles', 'ball' => 'ball', 'effect' => 'effect',
        default => 'board',
    };
}

/**
 * Kleine Vorschau aus den Look-Farben. Keine Bilder, keine Nutzereingabe.
 * Die Formen liegen in assets/css/style.css (.look-preview-*).
 */
function game_cosmetic_preview(array $item): string
{
    $colors = [];
    // Filter-Looks (z. B. Hue-Rotate) haben keine eigenen Farbwerte. Dafür
    // liefert der Katalog optionale Vorschaufarben.
    foreach (['preview', 'css', 'palette'] as $field) {
        foreach ((array)($item[$field] ?? []) as $value) {
            if (is_string($value) && str_starts_with($value, '#') && !in_array($value, $colors, true)) {
                $colors[] = $value;
            }
        }
    }
    $style = '';
    foreach ($colors as $index => $color) {
        if ($index >= 3) break;
        $style .= '--p' . ($index + 1) . ':' . $color . ';';
    }
    $type = game_cosmetic_preview_type($item);
    return '<span class="look-preview look-preview-' . e($type) . '" style="' . e($style) . '" aria-hidden="true">'
        . '<span class="look-preview-art"></span></span>';
}

/** Look-Belohnungen eines Erfolgs (neue Spiel-Looks und alte globale Items). */
function game_cosmetic_reward_keys(string $achKey): array
{
    $keys = [];
    foreach (game_cosmetic_items() as $key => $item) {
        if (($item['unlock_achievement'] ?? '') === $achKey && !empty($item['earned_only'])) {
            $keys[] = (string)$key;
        }
    }
    return $keys;
}
