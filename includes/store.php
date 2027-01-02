<?php
/**
 * Punkte-Shop und Punkte-Währung.
 * ============================================================================
 * total_points bleibt die Lebenszeit-Punktzahl. Ausgegeben wird ausschließlich
 * über points_spent; damit bleiben Rangliste, Level und Erfolge unverändert.
 *
 * Alle Preise, Mindestlevel und Slot-Zuordnungen kommen aus diesem Server-
 * Katalog. Formulare liefern nur einen Item-Schlüssel, niemals einen Preis.
 * Konto-Services (z. B. Benutzername ändern) liegen getrennt davon, weil sie
 * nicht im Shop gekauft, sondern direkt im Profil abgerechnet werden.
 */

declare(strict_types=1);

require_once __DIR__ . '/game_cosmetics.php';

const STORE_USERNAME_CHANGE_DEFAULT_PRICE = 500;

// ---------------------------------------------------------------- Katalog

/** Kostenlose Avatar-Farben (Bestand). */
function store_free_avatar_presets(): array
{
    return array_values(array_filter(
        avatar_presets(),
        static fn(string $preset): bool => str_starts_with($preset, 'a')
    ));
}

/**
 * Zentrale Liste der globalen Profil-Slots.
 *
 * Quelle für Shop-Gruppen, Profil-Editor, Inventar, Kontextlabels und die
 * Liste der ausrüstbaren Slots in store_unequip_cosmetic(). Ein neuer Slot
 * braucht dadurch nur hier und in der Darstellung ergänzt zu werden.
 *
 * @return array<string,array{label:string,shop_label:string,icon:string,empty:string,editor:bool,reward_type:string,reward_label:string}>
 */
/** Drei feste, eigene Look-Plätze im Profil-Editor. */
function store_profile_look_slots(): array
{
    return [
        'alltag' => ['label' => 'Alltag', 'icon' => 'calendar'],
        'abend'  => ['label' => 'Abend', 'icon' => 'clock'],
        'event'  => ['label' => 'Event', 'icon' => 'spark'],
    ];
}

/** Kosmetik-Slots, die ein gespeicherter Profil-Look enthält. */
function store_profile_look_cosmetic_slots(): array
{
    return ['avatar_frame', 'profile_theme', 'profile_banner', 'profile_decor', 'title', 'name_effect'];
}

function store_profile_slots(): array
{
    return [
        'avatar_color'  => ['label' => 'Avatarfarbe', 'shop_label' => 'Avatar-Farben', 'icon' => 'user', 'empty' => 'Standard', 'editor' => false, 'reward_type' => 'color', 'reward_label' => 'Avatarfarbe'],
        'avatar_frame'  => ['label' => 'Avatar-Rahmen', 'shop_label' => 'Avatar-Rahmen', 'icon' => 'user', 'empty' => 'Kein Rahmen', 'editor' => true, 'reward_type' => 'frame', 'reward_label' => 'Rahmen'],
        'profile_theme' => ['label' => 'Profil-Theme', 'shop_label' => 'Profil-Themes', 'icon' => 'grid', 'empty' => 'Standard', 'editor' => true, 'reward_type' => 'theme', 'reward_label' => 'Profil-Theme'],
        'profile_banner' => ['label' => 'Profil-Banner', 'shop_label' => 'Profil-Banner', 'icon' => 'flag', 'empty' => 'Kein Banner', 'editor' => true, 'reward_type' => 'banner', 'reward_label' => 'Profil-Banner'],
        'profile_decor' => ['label' => 'Profil-Deko', 'shop_label' => 'Profil-Deko', 'icon' => 'spark', 'empty' => 'Keine Deko', 'editor' => true, 'reward_type' => 'decor', 'reward_label' => 'Profil-Deko'],
        'title'         => ['label' => 'Titel', 'shop_label' => 'Titel', 'icon' => 'spark', 'empty' => 'Kein Titel', 'editor' => true, 'reward_type' => 'title', 'reward_label' => 'Titel'],
        'name_effect'   => ['label' => 'Nameneffekt', 'shop_label' => 'Nameneffekte', 'icon' => 'bolt', 'empty' => 'Kein Effekt', 'editor' => true, 'reward_type' => 'effect', 'reward_label' => 'Namenseffekt'],
        'showcase'      => ['label' => 'Lieblingsspiel-Pin', 'shop_label' => 'Schaufenster', 'icon' => 'target', 'empty' => 'Kein Pin', 'editor' => false, 'reward_type' => 'showcase', 'reward_label' => 'Schaufenster'],
        'trophy_showcase' => ['label' => 'Trophäen-Vitrine', 'shop_label' => 'Trophäen-Vitrine', 'icon' => 'trophy', 'empty' => 'Keine Vitrine', 'editor' => false, 'reward_type' => 'trophy', 'reward_label' => 'Trophäen-Vitrine'],
        'trophy_style'  => ['label' => 'Vitrinen-Stil', 'shop_label' => 'Vitrinen-Stile', 'icon' => 'trophy', 'empty' => 'Standard', 'editor' => true, 'reward_type' => 'vitrine', 'reward_label' => 'Vitrinen-Stil'],
    ];
}

/**
 * Kosmetische Katalogartikel.
 *
 * avatar_value ist der Wert, der aus Kompatibilitätsgründen in users.avatar
 * gespeichert wird. Die Item-Schlüssel sind länger und stabil.
 *
 * Spiel-Cosmetics tragen zusätzlich `game_key` (z. B. snake oder flappy).
 * Dadurch bleiben sie dem jeweiligen Spiel zugeordnet, ohne die bestehenden
 * Slots oder Profilseiten umzubauen. Die Katalogdaten stehen in
 * includes/game_cosmetics.php; game_cosmetic_items_for_game() ist die Abfrage
 * für ein einzelnes Spiel.
 */
function store_global_cosmetic_catalog(): array
{
    return [
        // ---------------------------------------------------- Avatar-Farben
        'avatar_polar' => [
            'key' => 'avatar_polar', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Polarlicht', 'description' => 'Kühles Grün mit Türkisnote.',
            'price' => 200, 'min_level' => 5, 'avatar_value' => 'c1',
            'css_class' => 'c1', 'icon' => '🎨',
        ],
        'avatar_copper' => [
            'key' => 'avatar_copper', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Kupfer-Avatar', 'description' => 'Warmer Kupferton mit metallischem Schimmer.',
            'price' => 300, 'min_level' => 6, 'avatar_value' => 'c7',
            'css_class' => 'c7', 'icon' => '🟠',
        ],
        'avatar_ember' => [
            'key' => 'avatar_ember', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Glut', 'description' => 'Warmer Ton aus Rot und Orange.',
            'price' => 350, 'min_level' => 8, 'avatar_value' => 'c2',
            'css_class' => 'c2', 'icon' => '🔥',
        ],
        'avatar_ocean' => [
            'key' => 'avatar_ocean', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Tiefsee', 'description' => 'Dunkler Ozean aus Blau und Cyan.',
            'price' => 550, 'min_level' => 12, 'avatar_value' => 'c3',
            'css_class' => 'c3', 'icon' => '🌊',
        ],
        'avatar_candy' => [
            'key' => 'avatar_candy', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Bonbon', 'description' => 'Sanftes Rosé mit warmer Note.',
            'price' => 800, 'min_level' => 16, 'avatar_value' => 'c4',
            'css_class' => 'c4', 'icon' => '🍬',
        ],
        // Nur im Rosé-Set: Das Teil steht nicht als Einzelkarte im Shop.
        'avatar_rose' => [
            'key' => 'avatar_rose', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Rosé-Avatar', 'description' => 'Leuchtendes Pink mit tiefem Beerenton. Nur im Rosé-Set.',
            'price' => 900, 'min_level' => 15, 'avatar_value' => 'c8',
            'css_class' => 'c8', 'icon' => '💗', 'set_only' => true,
        ],
        // Nur im Rosen-Set (Blume): dunkles Rosenrot mit Blattgrün-Note.
        'avatar_roses' => [
            'key' => 'avatar_roses', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Rosen-Glanz', 'description' => 'Tiefes Rosenrot mit dunkler Blattnote. Nur im Rosen-Set.',
            'price' => 1200, 'min_level' => 30, 'avatar_value' => 'c11',
            'css_class' => 'c11', 'icon' => '🌹', 'set_only' => true,
        ],
        'avatar_neon' => [
            'key' => 'avatar_neon', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Neon', 'description' => 'Frisches Olivgrün mit Gelbnote.',
            'price' => 1100, 'min_level' => 20, 'avatar_value' => 'c5',
            'css_class' => 'c5', 'icon' => '⚡',
        ],
        'avatar_void' => [
            'key' => 'avatar_void', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Obsidian', 'description' => 'Dunkles Graphit mit kühler Note.',
            'price' => 1500, 'min_level' => 25, 'avatar_value' => 'c6',
            'css_class' => 'c6', 'icon' => '🌑',
        ],

        'avatar_ice' => [
            'key' => 'avatar_ice', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Eisblau', 'description' => 'Klares Blau mit hellem Licht.',
            'price' => 700, 'min_level' => 14, 'avatar_value' => 'c9',
            'css_class' => 'c9', 'icon' => '🧊',
        ],
        'avatar_mint' => [
            'key' => 'avatar_mint', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Minze', 'description' => 'Frisches Grün mit türkiser Note.',
            'price' => 450, 'min_level' => 9, 'avatar_value' => 'c10',
            'css_class' => 'c10', 'icon' => '🌿',
        ],
        // Hochstufige Set-Avatarfarben (nur komplett im jeweiligen Set).
        'avatar_deepsea' => [
            'key' => 'avatar_deepsea', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Abgrundblau', 'description' => 'Tiefes Ozeanblau mit hellem Schaumrand. Nur im Tiefsee-Set.',
            'price' => 1200, 'min_level' => 35, 'avatar_value' => 'c12',
            'css_class' => 'c12', 'icon' => '🌊', 'set_only' => true,
        ],
        'avatar_clockwork' => [
            'key' => 'avatar_clockwork', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Messingglut', 'description' => 'Warmer Messington mit dunkler Patina. Nur im Uhrwerk-Set.',
            'price' => 1500, 'min_level' => 40, 'avatar_value' => 'c13',
            'css_class' => 'c13', 'icon' => '⚙️', 'set_only' => true,
        ],
        'avatar_fable' => [
            'key' => 'avatar_fable', 'kind' => 'cosmetic', 'slot' => 'avatar_color',
            'name' => 'Waldnebel', 'description' => 'Tiefes Moosgrün mit nebliger Lichtkante. Nur im Märchenwald-Set.',
            'price' => 1800, 'min_level' => 50, 'avatar_value' => 'c14',
            'css_class' => 'c14', 'icon' => '🍄', 'set_only' => true,
        ],

        // ---------------------------------------------------- Avatar-Rahmen
        'frame_bronze' => [
            'key' => 'frame_bronze', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Bronze-Rahmen', 'description' => 'Ein dezenter Rahmen für den Anfang.',
            'price' => 150, 'min_level' => 3, 'css_class' => 'frame-bronze', 'icon' => '🥉',
        ],
        'frame_copper' => [
            'key' => 'frame_copper', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Kupfer-Rahmen', 'description' => 'Polierter Kupferring mit warmer Patina und hellen Lichtkanten.',
            'price' => 250, 'min_level' => 5, 'css_class' => 'frame-copper', 'icon' => '🟤',
        ],
        'frame_silver' => [
            'key' => 'frame_silver', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Silber-Rahmen', 'description' => 'Klarer Glanz um dein Profilbild.',
            'price' => 350, 'min_level' => 7, 'css_class' => 'frame-silver', 'icon' => '🥈',
        ],
        'frame_gold' => [
            'key' => 'frame_gold', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Gold-Rahmen', 'description' => 'Ein warmer Goldring für erfahrene Spieler.',
            'price' => 700, 'min_level' => 12, 'css_class' => 'frame-gold', 'icon' => '🥇',
        ],
        'frame_neon' => [
            'key' => 'frame_neon', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Neon-Rahmen', 'description' => 'Grüner Rahmen mit klarer Kontur.',
            'price' => 1200, 'min_level' => 18, 'css_class' => 'frame-neon', 'icon' => '💠',
        ],
        'frame_aurora' => [
            'key' => 'frame_aurora', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Aurora-Rahmen', 'description' => 'Grüner Ring mit blauer Kontur.',
            'price' => 2000, 'min_level' => 26, 'css_class' => 'frame-aurora', 'icon' => '🌌',
        ],
        'frame_rose' => [
            'key' => 'frame_rose', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Rosé-Rahmen', 'description' => 'Pinker Ring mit zartem Schimmer. Nur im Rosé-Set.',
            'price' => 950, 'min_level' => 15, 'css_class' => 'frame-rose', 'icon' => '💗', 'set_only' => true,
        ],
        // Rosen-Set: Ring plus echte Rosenblüte und Blatt am Avatar.
        'frame_roses' => [
            'key' => 'frame_roses', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Rosen-Rahmen', 'description' => 'Rosenring mit Blüte und Blatt am Bildrand. Nur im Rosen-Set.',
            'price' => 1600, 'min_level' => 30, 'css_class' => 'frame-roses', 'icon' => '🌹', 'set_only' => true,
        ],

        'frame_ice' => [
            'key' => 'frame_ice', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Eis-Rahmen', 'description' => 'Kalte Blau-Ringe um dein Profilbild.',
            'price' => 850, 'min_level' => 15, 'css_class' => 'frame-ice', 'icon' => '🧊',
        ],
        'frame_ember' => [
            'key' => 'frame_ember', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Glut-Rahmen', 'description' => 'Warme Ringe aus Rot und Orange.',
            'price' => 950, 'min_level' => 16, 'css_class' => 'frame-ember', 'icon' => '🔥',
        ],
        // 3D-Rahmen für hohe Level (einzeln und als Set-Teil).
        'frame_compass' => [
            'key' => 'frame_compass', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Kompass-Rahmen', 'description' => 'Messingring mit erhabener Rose und schwebender Nadel.',
            'price' => 2600, 'min_level' => 32, 'css_class' => 'frame-compass', 'icon' => '🧭',
        ],
        'frame_coral' => [
            'key' => 'frame_coral', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Korallen-Rahmen', 'description' => 'Perlengeriebter Ring mit Korallenästen und Glanzpunkten.',
            'price' => 3200, 'min_level' => 38, 'css_class' => 'frame-coral', 'icon' => '🪸',
        ],
        'frame_crystal' => [
            'key' => 'frame_crystal', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Kristall-Rahmen', 'description' => 'Facettierter Ring mit prismatischen Lichtkanten.',
            'price' => 3800, 'min_level' => 44, 'css_class' => 'frame-crystal', 'icon' => '💎',
        ],
        'frame_deepsea' => [
            'key' => 'frame_deepsea', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Perlen-Rahmen', 'description' => 'Perlmuttring mit schwebenden Blasen. Nur im Tiefsee-Set.',
            'price' => 1800, 'min_level' => 35, 'css_class' => 'frame-deepsea', 'icon' => '🐚', 'set_only' => true,
        ],
        'frame_clockwork' => [
            'key' => 'frame_clockwork', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Zahnrad-Rahmen', 'description' => 'Messingkranz mit tiefem Zahnrad und Glanzkante. Nur im Uhrwerk-Set.',
            'price' => 2400, 'min_level' => 40, 'css_class' => 'frame-clockwork', 'icon' => '⚙️', 'set_only' => true,
        ],
        'frame_fable' => [
            'key' => 'frame_fable', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Ranken-Rahmen', 'description' => 'Gewundener Blattkranz mit leuchtenden Punkten. Nur im Märchenwald-Set.',
            'price' => 3000, 'min_level' => 50, 'css_class' => 'frame-fable', 'icon' => '🍄', 'set_only' => true,
        ],

        // ---------------------------------------------------- Profil-Themes
        'theme_midnight' => [
            'key' => 'theme_midnight', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Mitternacht', 'description' => 'Tiefes Blau mit silbernen Akzenten.',
            'price' => 250, 'min_level' => 4, 'css_class' => 'theme-midnight', 'icon' => '🌙',
        ],
        'theme_sunset' => [
            'key' => 'theme_sunset', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Sunset', 'description' => 'Warmer Abendhimmel für dein Profil.',
            'price' => 450, 'min_level' => 8, 'css_class' => 'theme-sunset', 'icon' => '🌅',
        ],
        'theme_copper' => [
            'key' => 'theme_copper', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Kupfer-Theme', 'description' => 'Warme Kupfertöne für dein Profil.',
            'price' => 600, 'min_level' => 10, 'css_class' => 'theme-copper', 'icon' => '🟤',
        ],
        'theme_matrix' => [
            'key' => 'theme_matrix', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Matrix', 'description' => 'Grüne Schaltkreise und dunkle Tiefe.',
            'price' => 800, 'min_level' => 13, 'css_class' => 'theme-matrix', 'icon' => '🟩',
        ],
        'theme_sakura' => [
            'key' => 'theme_sakura', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Sakura', 'description' => 'Sanfte Blüten in Rosé und warmem Grau.',
            'price' => 1200, 'min_level' => 18, 'css_class' => 'theme-sakura', 'icon' => '🌸',
        ],
        'theme_cosmos' => [
            'key' => 'theme_cosmos', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Kosmos', 'description' => 'Sterne, Nebel und ein Hauch Unendlichkeit.',
            'price' => 2000, 'min_level' => 26, 'css_class' => 'theme-cosmos', 'icon' => '🪐',
        ],
        'theme_rose' => [
            'key' => 'theme_rose', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Rosé-Theme', 'description' => 'Warme Pinktöne für dein Profil. Nur im Rosé-Set.',
            'price' => 1100, 'min_level' => 15, 'css_class' => 'theme-rose', 'icon' => '🌸', 'set_only' => true,
        ],
        // Rosen-Set: Rotwein-Verlauf mit Rosenmuster und Blüten im Kopf.
        'theme_roses' => [
            'key' => 'theme_roses', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Rosengarten', 'description' => 'Profil in Rotwein mit Rosenmuster und Blüten. Nur im Rosen-Set.',
            'price' => 1800, 'min_level' => 30, 'css_class' => 'theme-roses', 'icon' => '🌹', 'set_only' => true,
        ],

        'theme_ice' => [
            'key' => 'theme_ice', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Eiszeit', 'description' => 'Kühles Blau und stille Tiefe.',
            'price' => 700, 'min_level' => 12, 'css_class' => 'theme-ice', 'icon' => '❄️',
        ],
        'theme_ember' => [
            'key' => 'theme_ember', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Glut', 'description' => 'Warme Rottöne wie glühende Kohle.',
            'price' => 750, 'min_level' => 13, 'css_class' => 'theme-ember', 'icon' => '🔥',
        ],
        // Gemalte Hochlevel-Themes (Bildflächen mit 3D-Ebenen im Profilkopf).
        'theme_deepsea' => [
            'key' => 'theme_deepsea', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Tiefsee', 'description' => 'Gemalte Unterwasserwelt mit Lichtstrahlen und Korallen. Nur im Tiefsee-Set.',
            'price' => 1700, 'min_level' => 35, 'css_class' => 'theme-deepsea', 'icon' => '🌊', 'set_only' => true,
        ],
        'theme_clockwork' => [
            'key' => 'theme_clockwork', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Uhrwerk', 'description' => 'Gemalte Werkstatt mit Messing, Blaupause und warmem Lampenlicht. Nur im Uhrwerk-Set.',
            'price' => 2100, 'min_level' => 40, 'css_class' => 'theme-clockwork', 'icon' => '⚙️', 'set_only' => true,
        ],
        'theme_fable' => [
            'key' => 'theme_fable', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Märchenwald', 'description' => 'Gemalter Abendwald mit leuchtenden Pilzen und Glühpunkten. Nur im Märchenwald-Set.',
            'price' => 2800, 'min_level' => 50, 'css_class' => 'theme-fable', 'icon' => '🍄', 'set_only' => true,
        ],
        'theme_aurora' => [
            'key' => 'theme_aurora', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Nordlicht', 'description' => 'Gemalter Nachthimmel mit tanzenden Polarlichtern über verschneiten Tannen.',
            'price' => 2800, 'min_level' => 34, 'css_class' => 'theme-aurora', 'icon' => '🌌',
        ],
        'theme_lagoon' => [
            'key' => 'theme_lagoon', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Lagune', 'description' => 'Gemalte Bucht mit türkisem Wasser, Palmen und warmem Abendlicht.',
            'price' => 3200, 'min_level' => 40, 'css_class' => 'theme-lagoon', 'icon' => '🏝️',
        ],
        'theme_autumn' => [
            'key' => 'theme_autumn', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Herbstwald', 'description' => 'Gemalter Wald in Gold, Orange und Rot mit weichen Lichtstrahlen.',
            'price' => 3800, 'min_level' => 46, 'css_class' => 'theme-autumn', 'icon' => '🍂',
        ],
        'theme_vulcan' => [
            'key' => 'theme_vulcan', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Vulkan', 'description' => 'Gemalter Vulkan mit glühender Lava, Aschewolken und Funkenflug.',
            'price' => 4200, 'min_level' => 48, 'css_class' => 'theme-vulcan', 'icon' => '🌋',
        ],
        'theme_station' => [
            'key' => 'theme_station', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Raumstation', 'description' => 'Gemalte Orbitalstation mit Solarsegeln, Sternenfeld und blauem Planeten.',
            'price' => 4600, 'min_level' => 50, 'css_class' => 'theme-station', 'icon' => '🛰️',
        ],
        'theme_arcade' => [
            'key' => 'theme_arcade', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Retro-Arcade', 'description' => 'Gemalte Spielhalle mit Neonlicht, Automaten und Pixel-Grid.',
            'price' => 5000, 'min_level' => 52, 'css_class' => 'theme-arcade', 'icon' => '🕹️',
        ],
        'theme_winter' => [
            'key' => 'theme_winter', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Winterhütte', 'description' => 'Gemalte Schneelandschaft mit warmer Hütte, Tannen und Mondlicht.',
            'price' => 5400, 'min_level' => 54, 'css_class' => 'theme-winter', 'icon' => '🏔️',
        ],
        'theme_canyon' => [
            'key' => 'theme_canyon', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Wüstenschlucht', 'description' => 'Gemalte Schlucht aus rotem Sandstein mit Bogen und Abendsonne.',
            'price' => 5800, 'min_level' => 56, 'css_class' => 'theme-canyon', 'icon' => '🏜️',
        ],
        'theme_library' => [
            'key' => 'theme_library', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Bibliothek', 'description' => 'Gemalte Bibliothek mit hohen Regalen, Messinglampe und warmem Licht.',
            'price' => 6200, 'min_level' => 58, 'css_class' => 'theme-library', 'icon' => '📚',
        ],
        // Begleit-Themes zu den einzeln kaufbaren Profil-Dekos Teleskop,
        // Bonsai und Grammophon; die passenden Sets bündeln beide Teile.
        'theme_observatory' => [
            'key' => 'theme_observatory', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Sternwarte', 'description' => 'Gemalte Sternwarte auf dem Berg unter funkelndem Nachthimmel.',
            'price' => 3400, 'min_level' => 42, 'css_class' => 'theme-observatory', 'icon' => '🔭',
        ],
        'theme_greenhouse' => [
            'key' => 'theme_greenhouse', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Gewächshaus', 'description' => 'Gemaltes Glasgewächshaus mit Farnen, Lichtern und warmem Abendlicht.',
            'price' => 2800, 'min_level' => 36, 'css_class' => 'theme-greenhouse', 'icon' => '🌿',
        ],
        'theme_recordshop' => [
            'key' => 'theme_recordshop', 'kind' => 'cosmetic', 'slot' => 'profile_theme',
            'name' => 'Plattenladen', 'description' => 'Gemalter Plattenladen mit Regalen voller Schallplatten und Neonlicht.',
            'price' => 4200, 'min_level' => 48, 'css_class' => 'theme-recordshop', 'icon' => '💿',
        ],

        // ---------------------------------------------------- Profil-Banner
        // Breite Bildstreifen über der Profilkarte, getrennt vom Theme.
        // Alle Banner sind verdiente Boss-Motive (earned_only) und werden
        // über den jeweiligen Boss-Erfolg freigeschaltet; sie liegen nie im
        // Verkauf, auch nicht über einen alten Admin-Override.
        'banner_sudoku_boss' => [
            'key' => 'banner_sudoku_boss', 'kind' => 'cosmetic', 'slot' => 'profile_banner',
            'name' => 'Zahlenwächter', 'description' => 'Breites Boss-Banner mit steinernem Zahlenwächter, goldenem Raster und schwebenden Ziffern.',
            'price' => 1800, 'min_level' => 1, 'css_class' => 'banner-sudoku-boss', 'icon' => '🧩',
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_sudoku', 'reward_hint' => 'Boss: Sudoku besiegen',
        ],
        'banner_flappy_boss' => [
            'key' => 'banner_flappy_boss', 'kind' => 'cosmetic', 'slot' => 'profile_banner',
            'name' => 'Röhrenwächter', 'description' => 'Breites Boss-Banner mit kolossalen Röhren, glühenden Augen und einem kleinen Vogel im Spalt.',
            'price' => 1800, 'min_level' => 1, 'css_class' => 'banner-flappy-boss', 'icon' => '🟢',
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_flappy', 'reward_hint' => 'Boss: Flattervogel besiegen',
        ],
        'banner_stack_boss' => [
            'key' => 'banner_stack_boss', 'kind' => 'cosmetic', 'slot' => 'profile_banner',
            'name' => 'Turmkoloss', 'description' => 'Breites Boss-Banner mit einem Turm aus Blöcken, glühenden Augen und Sturmhimmel.',
            'price' => 1800, 'min_level' => 1, 'css_class' => 'banner-stack-boss', 'icon' => '🧱',
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_stack', 'reward_hint' => 'Boss: Stack Tower besiegen',
        ],
        'banner_snake_boss' => [
            'key' => 'banner_snake_boss', 'kind' => 'cosmetic', 'slot' => 'profile_banner',
            'name' => 'Schlangenthron', 'description' => 'Breites Boss-Banner mit einer geringelten Riesenschlange um einen goldenen Apfel.',
            'price' => 1800, 'min_level' => 1, 'css_class' => 'banner-snake-boss', 'icon' => '🐍',
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_snake', 'reward_hint' => 'Boss: Schlange besiegen',
        ],
        'banner_minesweeper_boss' => [
            'key' => 'banner_minesweeper_boss', 'kind' => 'cosmetic', 'slot' => 'profile_banner',
            'name' => 'Minenwächter', 'description' => 'Breites Boss-Banner mit stacheliger Riesemine, Warnflaggen und rotem Glühen.',
            'price' => 1800, 'min_level' => 1, 'css_class' => 'banner-minesweeper-boss', 'icon' => '💣',
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_minesweeper', 'reward_hint' => 'Boss: Minesweeper besiegen',
        ],
        'banner_pong_boss' => [
            'key' => 'banner_pong_boss', 'kind' => 'cosmetic', 'slot' => 'profile_banner',
            'name' => 'Arena-Herrscher', 'description' => 'Breites Boss-Banner mit Neon-Arena, riesigem Schläger und leuchtendem Ball.',
            'price' => 1800, 'min_level' => 1, 'css_class' => 'banner-pong-boss', 'icon' => '🏓',
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_pong', 'reward_hint' => 'Boss: Pong besiegen',
        ],
        'banner_boss' => [
            'key' => 'banner_boss', 'kind' => 'cosmetic', 'slot' => 'profile_banner',
            'name' => 'Thron des Bezwingers', 'description' => 'Breites Banner für alle vier klassischen Boss-Ziele: goldener Pokal im Thronsaal voller Trophäen.',
            'price' => 2500, 'min_level' => 1, 'css_class' => 'banner-boss', 'icon' => '👹',
            'is_active' => false, 'earned_only' => true,
            'unlock_achievement' => 'boss_all', 'reward_hint' => 'Alle vier Boss-Ziele schaffen',
        ],

        // ---------------------------------------------------- Profil-Deko (3D-Ebene)
        'decor_deepsea' => [
            'key' => 'decor_deepsea', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Aquarium-Kuppel', 'description' => 'Schwebende Glaskuppel mit Korallen, Fischen und Blasen vor dem Profilkopf. Nur im Tiefsee-Set.',
            'price' => 1600, 'min_level' => 35, 'css_class' => 'decor-deepsea', 'icon' => '🫧', 'set_only' => true,
        ],
        'decor_clockwork' => [
            'key' => 'decor_clockwork', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Uhrwerk', 'description' => 'Langsam drehende Messingzahnräder mit warmem Glanz vor dem Profilkopf. Nur im Uhrwerk-Set.',
            'price' => 2100, 'min_level' => 40, 'css_class' => 'decor-clockwork', 'icon' => '⚙️', 'set_only' => true,
        ],
        'decor_fable' => [
            'key' => 'decor_fable', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Leuchtpilze', 'description' => 'Leuchtende Pilze mit Glühpunkten und Ranken vor dem Profilkopf. Nur im Märchenwald-Set.',
            'price' => 2800, 'min_level' => 50, 'css_class' => 'decor-fable', 'icon' => '🍄', 'set_only' => true,
        ],
        'decor_bonsai' => [
            'key' => 'decor_bonsai', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Bonsai', 'description' => 'Gemalter Bonsai im Keramiktopf mit fallenden Blättern.',
            'price' => 2600, 'min_level' => 36, 'css_class' => 'decor-bonsai', 'icon' => '🌳',
        ],
        'decor_telescope' => [
            'key' => 'decor_telescope', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Teleskop', 'description' => 'Messingteleskop auf Stativ mit Sternenstaub und Lichtkegel.',
            'price' => 3200, 'min_level' => 42, 'css_class' => 'decor-telescope', 'icon' => '🔭',
        ],
        'decor_gramophone' => [
            'key' => 'decor_gramophone', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Schallplattenspieler', 'description' => 'Antikes Grammophon mit Messingtrichter und schwebenden Noten.',
            'price' => 4000, 'min_level' => 48, 'css_class' => 'decor-gramophone', 'icon' => '🎶',
        ],
        'decor_vulcan' => [
            'key' => 'decor_vulcan', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Vulkan', 'description' => 'Glühender Mini-Vulkan mit Lavastrom, Rauch und Funken.',
            'price' => 4400, 'min_level' => 49, 'css_class' => 'decor-vulcan', 'icon' => '🌋',
        ],
        'decor_station' => [
            'key' => 'decor_station', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Raumstation', 'description' => 'Schwebende Orbitalstation mit Solarsegeln und Leuchtfenstern.',
            'price' => 4800, 'min_level' => 51, 'css_class' => 'decor-station', 'icon' => '🛰️',
        ],
        'decor_arcade' => [
            'key' => 'decor_arcade', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Retro-Arcade', 'description' => 'Leuchtender Spielautomat mit Pixelbildschirm, Joystick und Neonrahmen.',
            'price' => 5200, 'min_level' => 53, 'css_class' => 'decor-arcade', 'icon' => '🕹️',
        ],
        'decor_winter' => [
            'key' => 'decor_winter', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Winterhütte', 'description' => 'Verschneite Holzhütte mit warm leuchtenden Fenstern und Rauch.',
            'price' => 5600, 'min_level' => 55, 'css_class' => 'decor-winter', 'icon' => '🏡',
        ],
        'decor_canyon' => [
            'key' => 'decor_canyon', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Wüstenschlucht', 'description' => 'Sandsteinbogen mit geschichteten Felsen und warmem Sonnenlicht.',
            'price' => 6000, 'min_level' => 57, 'css_class' => 'decor-canyon', 'icon' => '🏜️',
        ],
        'decor_library' => [
            'key' => 'decor_library', 'kind' => 'cosmetic', 'slot' => 'profile_decor',
            'name' => 'Bibliothek', 'description' => 'Hohes Bücherregal mit Rollleiter, Leselampe und schwebenden Seiten.',
            'price' => 6400, 'min_level' => 59, 'css_class' => 'decor-library', 'icon' => '📚',
        ],

        // ---------------------------------------------------- Titel
        'title_tinkerer' => [
            'key' => 'title_tinkerer', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Tüftler', 'description' => 'Der Titel für neugierige Köpfe.',
            'price' => 100, 'min_level' => 3, 'title_text' => 'Tüftler', 'icon' => '🔧',
        ],
        'title_maze' => [
            'key' => 'title_maze', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Labyrinth-Legende', 'description' => 'Für alle, die jeden Irrweg meistern.',
            'price' => 300, 'min_level' => 9, 'title_text' => 'Labyrinth-Legende', 'icon' => '🌀',
        ],
        'title_collector' => [
            'key' => 'title_collector', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Punktesammler', 'description' => 'Zeig, dass du das Arcade-Universum kennst.',
            'price' => 600, 'min_level' => 14, 'title_text' => 'Punktesammler', 'icon' => '💎',
        ],
        'title_veteran' => [
            'key' => 'title_veteran', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Arcade-Veteran', 'description' => 'Ein Titel für alte Hasen.',
            'price' => 1000, 'min_level' => 20, 'title_text' => 'Arcade-Veteran', 'icon' => '🎖️',
        ],
        'title_legend' => [
            'key' => 'title_legend', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Nexus-Legende', 'description' => 'Der höchste Style-Titel der Arcade.',
            'price' => 1800, 'min_level' => 30, 'title_text' => 'Nexus-Legende', 'icon' => '👑',
        ],
        // Verdiente Boss-Belohnungen. `earned_only` verhindert den Verkauf
        // auch dann, wenn ein alter Admin-Override "aktiv" gespeichert hat.
        'title_boss' => [
            'key' => 'title_boss', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Boss-Bezwinger',
            'description' => 'Für alle, die Sudoku sowie 100 Röhren Flattervogel, 100 Blöcke Stack Tower und 100 Futter Snake im Boss-Modus geschafft haben.',
            'price' => 2500, 'min_level' => 30, 'title_text' => 'Boss-Bezwinger', 'icon' => '👹',
            'is_active' => false, 'earned_only' => true,
            'reward_hint' => 'Alle vier Boss-Ziele schaffen',
        ],
        'title_sudoku_boss' => [
            'key' => 'title_sudoku_boss', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Sudoku-Meister', 'description' => 'Belohnung für den Sieg im Sudoku-Boss.',
            'price' => 1200, 'min_level' => 1, 'title_text' => 'Sudoku-Meister', 'icon' => '🧩',
            'is_active' => false, 'earned_only' => true,
            'reward_hint' => 'Sudoku-Boss besiegen',
        ],
        'title_minesweeper_boss' => [
            'key' => 'title_minesweeper_boss', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Minen-Boss', 'description' => 'Belohnung für das Boss-Feld in unter 10 Minuten.',
            'price' => 1500, 'min_level' => 1, 'title_text' => 'Minen-Boss', 'icon' => '💣',
            'is_active' => false, 'earned_only' => true,
            'reward_hint' => 'Boss-Meister: Minesweeper',
        ],
        'title_pong_boss' => [
            'key' => 'title_pong_boss', 'kind' => 'cosmetic', 'slot' => 'title',
            'name' => 'Pong-Boss', 'description' => 'Belohnung für den Boss-Sieg in Pong ohne Gegentor.',
            'price' => 1500, 'min_level' => 1, 'title_text' => 'Pong-Boss', 'icon' => '🏓',
            'is_active' => false, 'earned_only' => true,
            'reward_hint' => 'Boss-Meister: Pong ohne Gegentor gewinnen',
        ],
        'frame_flappy_boss' => [
            'key' => 'frame_flappy_boss', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Röhren-Pilot', 'description' => 'Belohnung für den Sieg im Flattervogel-Boss.',
            'price' => 1500, 'min_level' => 1, 'css_class' => 'frame-flappy-boss', 'icon' => '🟢',
            'is_active' => false, 'earned_only' => true,
            'reward_hint' => 'Flattervogel-Boss besiegen',
        ],
        'frame_stack_boss' => [
            'key' => 'frame_stack_boss', 'kind' => 'cosmetic', 'slot' => 'avatar_frame',
            'name' => 'Turm-Bezwinger', 'description' => 'Belohnung für den Sieg im Stack-Tower-Boss.',
            'price' => 1800, 'min_level' => 1, 'css_class' => 'frame-stack-boss', 'icon' => '🧱',
            'is_active' => false, 'earned_only' => true,
            'reward_hint' => 'Stack-Tower-Boss besiegen',
        ],
        'effect_snake_boss' => [
            'key' => 'effect_snake_boss', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Schlangen-Aura', 'description' => 'Belohnung für den Sieg im Snake-Boss.',
            'price' => 2000, 'min_level' => 1, 'css_class' => 'name-effect-snake-boss', 'icon' => '🐍',
            'is_active' => false, 'earned_only' => true,
            'reward_hint' => 'Snake-Boss besiegen',
        ],

        // ---------------------------------------------------- Namenseffekte
        'effect_glow' => [
            'key' => 'effect_glow', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Glow', 'description' => 'Ein sanfter Schein um deinen Namen.',
            'price' => 500, 'min_level' => 10, 'css_class' => 'name-effect-glow', 'icon' => '✨',
        ],
        'effect_gradient' => [
            'key' => 'effect_gradient', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Gradient', 'description' => 'Dein Name fließt durch einen Farbverlauf.',
            'price' => 800, 'min_level' => 15, 'css_class' => 'name-effect-gradient', 'icon' => '🌈',
        ],
        'effect_copper' => [
            'key' => 'effect_copper', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Kupferglanz', 'description' => 'Warmer Metallschimmer um deinen Namen.',
            'price' => 900, 'min_level' => 14, 'css_class' => 'name-effect-copper', 'icon' => '✨',
        ],
        'effect_pulse' => [
            'key' => 'effect_pulse', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Puls', 'description' => 'Ein ruhiger Puls, der Blicke auf sich zieht.',
            'price' => 1400, 'min_level' => 22, 'css_class' => 'name-effect-pulse', 'icon' => '💓',
        ],
        'effect_prism' => [
            'key' => 'effect_prism', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Prisma', 'description' => 'Ein prismatischer Effekt für deinen Namen.',
            'price' => 2500, 'min_level' => 30, 'css_class' => 'name-effect-prism', 'icon' => '🔮',
        ],
        'effect_rose' => [
            'key' => 'effect_rose', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Rosé-Schimmer', 'description' => 'Ein pinker Farbverlauf um deinen Namen. Nur im Rosé-Set.',
            'price' => 1000, 'min_level' => 15, 'css_class' => 'name-effect-rose', 'icon' => '✨', 'set_only' => true,
        ],
        // Rosen-Set: tiefer Blütenverlauf, bewusst ohne zusätzliche Zeichen.
        'effect_roses' => [
            'key' => 'effect_roses', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Rosenrot', 'description' => 'Tiefer Rosenverlauf um deinen Namen. Nur im Rosen-Set.',
            'price' => 1600, 'min_level' => 30, 'css_class' => 'name-effect-roses', 'icon' => '🌹', 'set_only' => true,
        ],

        'effect_ice' => [
            'key' => 'effect_ice', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Eisglanz', 'description' => 'Dein Name flimmert in kühlem Blau.',
            'price' => 1100, 'min_level' => 19, 'css_class' => 'name-effect-ice', 'icon' => '❄️',
        ],
        'effect_ember' => [
            'key' => 'effect_ember', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Glutschrift', 'description' => 'Orange und Rot glühen um deinen Namen.',
            'price' => 1200, 'min_level' => 20, 'css_class' => 'name-effect-ember', 'icon' => '🔥',
        ],
        // Hochstufige Namenseffekte (einzeln und als Set-Teil).
        'effect_deepsea' => [
            'key' => 'effect_deepsea', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Meeresleuchten', 'description' => 'Türkiser Verlauf mit weichem Leuchten. Nur im Tiefsee-Set.',
            'price' => 1200, 'min_level' => 35, 'css_class' => 'name-effect-deepsea', 'icon' => '🌊', 'set_only' => true,
        ],
        'effect_clockwork' => [
            'key' => 'effect_clockwork', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Messingglanz', 'description' => 'Warmer Goldverlauf mit Messingschatten. Nur im Uhrwerk-Set.',
            'price' => 1400, 'min_level' => 40, 'css_class' => 'name-effect-clockwork', 'icon' => '⚙️', 'set_only' => true,
        ],
        'effect_fable' => [
            'key' => 'effect_fable', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Feenlicht', 'description' => 'Heller Grün-Gold-Verlauf mit weichem Glühen. Nur im Märchenwald-Set.',
            'price' => 1800, 'min_level' => 50, 'css_class' => 'name-effect-fable', 'icon' => '✨', 'set_only' => true,
        ],
        'effect_golddust' => [
            'key' => 'effect_golddust', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Goldstaub', 'description' => 'Funkelnder Goldverlauf mit feinen Lichtpunkten.',
            'price' => 2500, 'min_level' => 33, 'css_class' => 'name-effect-golddust', 'icon' => '✨',
        ],
        'effect_oil' => [
            'key' => 'effect_oil', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Ölglanz', 'description' => 'Perlmuttartiger Verlauf aus Mint, Blau, Violett und Rose.',
            'price' => 2900, 'min_level' => 39, 'css_class' => 'name-effect-oil', 'icon' => '🌈',
        ],
        'effect_embers' => [
            'key' => 'effect_embers', 'kind' => 'cosmetic', 'slot' => 'name_effect',
            'name' => 'Glutfunken', 'description' => 'Glühender Orange-Rot-Verlauf mit warmem Schein.',
            'price' => 3600, 'min_level' => 47, 'css_class' => 'name-effect-embers', 'icon' => '🔥',
        ],

        // ---------------------------------------------------- Schaufenster
        'showcase_pin' => [
            'key' => 'showcase_pin', 'kind' => 'cosmetic', 'slot' => 'showcase',
            'name' => 'Lieblingsspiel-Pin', 'description' => 'Zeigt dein gewähltes Lieblingsspiel im Profil und oben in der Spiele-Bibliothek.',
            'price' => 250, 'min_level' => 6, 'icon' => '📌',
        ],

        // ---------------------------------------------------- Trophäen-Vitrine
        // Einmalige Freischaltungen ohne Ausrüsten: Platz 1 steckt in der
        // Vitrine selbst, Platz 2 und 3 kosten extra und brauchen mehr Level.
        'trophy_showcase' => [
            'key' => 'trophy_showcase', 'kind' => 'cosmetic', 'slot' => 'trophy_showcase',
            'name' => 'Trophäen-Vitrine', 'description' => 'Zeigt einen gewählten Erfolg groß in deinem Profil. Platz 1 ist dabei.',
            'price' => 250, 'min_level' => 6, 'icon' => '🏆', 'no_equip' => true,
        ],
        'trophy_slot_2' => [
            'key' => 'trophy_slot_2', 'kind' => 'cosmetic', 'slot' => 'trophy_showcase',
            'name' => 'Vitrine: Platz 2', 'description' => 'Zweiter Platz in deiner Trophäen-Vitrine. Setzt die Trophäen-Vitrine voraus.',
            'price' => 600, 'min_level' => 12, 'icon' => '🥈', 'no_equip' => true, 'requires' => 'trophy_showcase',
        ],
        'trophy_slot_3' => [
            'key' => 'trophy_slot_3', 'kind' => 'cosmetic', 'slot' => 'trophy_showcase',
            'name' => 'Vitrine: Platz 3', 'description' => 'Dritter Platz in deiner Trophäen-Vitrine. Setzt Platz 2 voraus.',
            'price' => 1100, 'min_level' => 20, 'icon' => '🥉', 'no_equip' => true, 'requires' => 'trophy_slot_2',
        ],

        // ---------------------------------------------------- Vitrinen-Stile
        // Rahmen und Hintergrund der Trophäen-Vitrine. Acht Stile sind einzeln
        // kaufbar und setzen die Vitrine voraus; drei weitere gibt es exklusiv
        // in den hochstufigen Sets (set_only).
        'vitrine_glass' => [
            'key' => 'vitrine_glass', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Glas-Vitrine', 'description' => 'Klare Glasrahmen mit kühlem Licht und feinen Glanzkanten.',
            'price' => 450, 'min_level' => 8, 'css_class' => 'vitrine-glass', 'icon' => '🪟',
            'requires' => 'trophy_showcase',
        ],
        'vitrine_gold' => [
            'key' => 'vitrine_gold', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Gold-Vitrine', 'description' => 'Warmer Goldrahmen mit leuchtenden Kacheln und edlem Schimmer.',
            'price' => 1400, 'min_level' => 22, 'css_class' => 'vitrine-gold', 'icon' => '🥇',
            'requires' => 'trophy_showcase',
        ],
        'vitrine_crystal' => [
            'key' => 'vitrine_crystal', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Kristall-Vitrine', 'description' => 'Eisige Facetten und schimmernde Kanten in Blau, Silber und Violett.',
            'price' => 1900, 'min_level' => 27, 'css_class' => 'vitrine-crystal', 'icon' => '💠',
            'requires' => 'trophy_showcase',
        ],
        'vitrine_sakura' => [
            'key' => 'vitrine_sakura', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Blüten-Vitrine', 'description' => 'Zarte Kirschblüten in Rosa mit warmem Licht und weichen Blütenkanten.',
            'price' => 2000, 'min_level' => 29, 'css_class' => 'vitrine-sakura', 'icon' => '🌸',
            'requires' => 'trophy_showcase',
        ],
        'vitrine_neon' => [
            'key' => 'vitrine_neon', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Neon-Vitrine', 'description' => 'Türkis-violetter Neonrahmen mit leuchtenden Kanten.',
            'price' => 2400, 'min_level' => 32, 'css_class' => 'vitrine-neon', 'icon' => '🌆',
            'requires' => 'trophy_showcase',
        ],
        'vitrine_aurora' => [
            'key' => 'vitrine_aurora', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Nordlicht-Vitrine', 'description' => 'Nordlicht aus Grün, Türkis und Violett mit leuchtendem Schein.',
            'price' => 2800, 'min_level' => 34, 'css_class' => 'vitrine-aurora', 'icon' => '🌌',
            'requires' => 'trophy_showcase',
        ],
        'vitrine_royal' => [
            'key' => 'vitrine_royal', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Königs-Vitrine', 'description' => 'Tiefes Purpur mit goldener Kante und funkelndem Hof.',
            'price' => 3000, 'min_level' => 36, 'css_class' => 'vitrine-royal', 'icon' => '👑',
            'requires' => 'trophy_showcase',
        ],
        'vitrine_triumph' => [
            'key' => 'vitrine_triumph', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Triumph-Vitrine', 'description' => 'Karmesinroter Rahmen mit warmem Goldschimmer für die höchste Stufe.',
            'price' => 4200, 'min_level' => 46, 'css_class' => 'vitrine-triumph', 'icon' => '🏆',
            'requires' => 'trophy_showcase',
        ],
        'vitrine_deepsea' => [
            'key' => 'vitrine_deepsea', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Tiefsee-Vitrine', 'description' => 'Tiefblaues Wasser mit Perlenlicht, Kaustik und schimmernden Blasen. Nur im Tiefsee-Set.',
            'price' => 2200, 'min_level' => 35, 'css_class' => 'vitrine-deepsea', 'icon' => '🌊',
            'set_only' => true,
        ],
        'vitrine_clockwork' => [
            'key' => 'vitrine_clockwork', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Uhrwerk-Vitrine', 'description' => 'Messing, Zahnräder und warmes Werkstattlicht. Nur im Uhrwerk-Set.',
            'price' => 2800, 'min_level' => 40, 'css_class' => 'vitrine-clockwork', 'icon' => '⚙️',
            'set_only' => true,
        ],
        'vitrine_fable' => [
            'key' => 'vitrine_fable', 'kind' => 'cosmetic', 'slot' => 'trophy_style',
            'name' => 'Märchenwald-Vitrine', 'description' => 'Abendwald mit Leuchtpilzen, Ranken und Feenlicht. Nur im Märchenwald-Set.',
            'price' => 3400, 'min_level' => 50, 'css_class' => 'vitrine-fable', 'icon' => '🍄',
            'set_only' => true,
        ],
    ];
}

/**
 * Alle Kosmetik-Artikel: globaler Bestand plus Spiel-Looks.
 * Spiel-Looks bleiben über store_is_game_cosmetic() aus dem Profil-Editor
 * und aus store_global_catalog() heraus.
 */
function store_cosmetic_catalog(): array
{
    return store_global_cosmetic_catalog() + game_cosmetic_items();
}

/**
 * Themen-Sets aus dem statischen Kosmetik-Katalog.
 *
 * `discount` ist der feste Rabatt. Der Setpreis wird aus dem aktuellen Wert
 * der Einzelteile abzüglich dieses Rabatts berechnet; es gibt bewusst keinen
 * zweiten, festen Preis, der nach Admin-Änderungen veralten könnte.
 *
 * Ein Set ist kein eigenes Entitlement: Es schaltet die enthaltenen
 * Kosmetik-Artikel frei. Bereits besessene Teile werden mit ihrem Einzelpreis
 * angerechnet. So kostet das Vervollständigen nie mehr als der Setpreis.
 */
function store_global_set_catalog(): array
{
    return [
        'set_copper' => [
            'key' => 'set_copper', 'kind' => 'set',
            'name' => 'Kupfer-Set',
            'description' => 'Alle vier Kupfer-Akzente: Avatarfarbe, Rahmen, Profil-Theme und Namenseffekt.',
            'discount' => 350,
            'items' => ['avatar_copper', 'frame_copper', 'theme_copper', 'effect_copper'],
            'icon' => '🟤',
        ],
        'set_cosmos' => [
            'key' => 'set_cosmos', 'kind' => 'set',
            'name' => 'Kosmos-Set',
            'description' => 'Dunkler Kosmos für Avatar, Rahmen, Profil und Namen.',
            'discount' => 1200,
            'items' => ['avatar_void', 'frame_aurora', 'theme_cosmos', 'effect_prism'],
            'icon' => '🌌',
        ],
        // Die vier Teile tragen set_only und sind nicht einzeln käuflich.
        'set_rose' => [
            'key' => 'set_rose', 'kind' => 'set',
            'name' => 'Rosé-Set',
            'description' => 'Vier pinke Teile: Avatar, Rahmen, Profil-Theme und Namenseffekt. Die Teile gibt es nur im Set.',
            'discount' => 400,
            'items' => ['avatar_rose', 'frame_rose', 'theme_rose', 'effect_rose'],
            'icon' => '🌸',
        ],
        // Rosen (Blume) statt Rosé (Farbe): ab Level 30, nur komplett, mit
        // echten Blüten und Blättern an Rahmen und Profil.
        'set_roses' => [
            'key' => 'set_roses', 'kind' => 'set',
            'name' => 'Rosen-Set',
            'description' => 'Vier Rosen-Teile mit Blüten und Blättern: Rosen-Avatar, Rahmen, Rosengarten und Namensfarbe. Die Teile gibt es nur im Set.',
            'discount' => 700,
            'items' => ['avatar_roses', 'frame_roses', 'theme_roses', 'effect_roses'],
            'icon' => '🌹',
        ],
        'set_glacier' => [
            'key' => 'set_glacier', 'kind' => 'set',
            'name' => 'Gletscher-Set',
            'description' => 'Eisblauer Avatar, Rahmen, Profil-Theme und Namenseffekt.',
            'discount' => 510,
            'items' => ['avatar_ice', 'frame_ice', 'theme_ice', 'effect_ice'],
            'icon' => '🧊',
        ],
        'set_ember' => [
            'key' => 'set_ember', 'kind' => 'set',
            'name' => 'Glut-Set',
            'description' => 'Warme Glut für Avatar, Rahmen, Profil und Namen.',
            'discount' => 490,
            'items' => ['avatar_ember', 'frame_ember', 'theme_ember', 'effect_ember'],
            'icon' => '🔥',
        ],
        // Hochstufige Sets mit sechs Teilen inklusive Profil-Deko und eigenem
        // Vitrinen-Stil. Alle Teile sind set_only und damit nur komplett
        // erhältlich.
        'set_deepsea' => [
            'key' => 'set_deepsea', 'kind' => 'set',
            'name' => 'Tiefsee-Set',
            'description' => 'Sechs Teile für tiefes Wasser: Avatar, Perlen-Rahmen, gemaltes Tiefsee-Theme, Aquarium-Kuppel, Meeresleuchten und Tiefsee-Vitrine. Die Teile gibt es nur im Set.',
            'discount' => 1000,
            'items' => ['avatar_deepsea', 'frame_deepsea', 'theme_deepsea', 'decor_deepsea', 'effect_deepsea', 'vitrine_deepsea'],
            'icon' => '🌊',
        ],
        'set_clockwork' => [
            'key' => 'set_clockwork', 'kind' => 'set',
            'name' => 'Uhrwerk-Set',
            'description' => 'Sechs Teile aus Messing: Avatar, Zahnrad-Rahmen, gemaltes Uhrwerk-Theme, drehende Zahnräder, Messingglanz und Uhrwerk-Vitrine. Die Teile gibt es nur im Set.',
            'discount' => 1000,
            'items' => ['avatar_clockwork', 'frame_clockwork', 'theme_clockwork', 'decor_clockwork', 'effect_clockwork', 'vitrine_clockwork'],
            'icon' => '⚙️',
        ],
        'set_fable' => [
            'key' => 'set_fable', 'kind' => 'set',
            'name' => 'Märchenwald-Set',
            'description' => 'Sechs Teile aus dem Abendwald: Avatar, Ranken-Rahmen, gemaltes Märchenwald-Theme, Leuchtpilze, Feenlicht und Märchenwald-Vitrine. Die Teile gibt es nur im Set.',
            'discount' => 1200,
            'items' => ['avatar_fable', 'frame_fable', 'theme_fable', 'decor_fable', 'effect_fable', 'vitrine_fable'],
            'icon' => '🍄',
        ],
        // Begleit-Sets zu den einzeln kaufbaren Profil-Dekos: neues gemaltes
        // Theme plus vorhandene Deko, beide weiterhin auch einzeln kaufbar.
        'set_observatory' => [
            'key' => 'set_observatory', 'kind' => 'set',
            'name' => 'Sternwarte-Set',
            'description' => 'Zwei Teile für Sternengucker: gemaltes Sternwarte-Theme und das Teleskop. Das Teleskop gibt es auch einzeln.',
            'discount' => 700,
            'items' => ['theme_observatory', 'decor_telescope'],
            'icon' => '🔭',
        ],
        'set_greenhouse' => [
            'key' => 'set_greenhouse', 'kind' => 'set',
            'name' => 'Gewächshaus-Set',
            'description' => 'Zwei Teile für Pflanzenfreunde: gemaltes Gewächshaus-Theme und der Bonsai. Den Bonsai gibt es auch einzeln.',
            'discount' => 600,
            'items' => ['theme_greenhouse', 'decor_bonsai'],
            'icon' => '🌿',
        ],
        'set_recordshop' => [
            'key' => 'set_recordshop', 'kind' => 'set',
            'name' => 'Plattenladen-Set',
            'description' => 'Zwei Teile für Musikfans: gemaltes Plattenladen-Theme und das Grammophon. Das Grammophon gibt es auch einzeln.',
            'discount' => 900,
            'items' => ['theme_recordshop', 'decor_gramophone'],
            'icon' => '💿',
        ],
    ];
}

/** Alle Sets: globale Profil-Sets plus Spiel-Sets und Pakete. */
function store_set_catalog(): array
{
    return store_global_set_catalog() + game_cosmetic_sets();
}

/** Verbrauchsgüter (Tipp-Pakete). */
function store_consumable_catalog(): array
{
    return [
        'hint_1' => [
            'key' => 'hint_1', 'kind' => 'consumable', 'item' => 'hint',
            'name' => '1 Tipp', 'description' => 'Eine Tipp-Marke für Sudoku und Minesweeper.',
            'price' => 50, 'min_level' => 2, 'quantity' => 1, 'icon' => '💡',
        ],
        'hint_3' => [
            'key' => 'hint_3', 'kind' => 'consumable', 'item' => 'hint',
            'name' => '3 Tipps', 'description' => 'Drei Tipp-Marken – günstiger als einzeln.',
            'price' => 120, 'min_level' => 4, 'quantity' => 3, 'icon' => '💡',
        ],
        'hint_10' => [
            'key' => 'hint_10', 'kind' => 'consumable', 'item' => 'hint',
            'name' => '10 Tipps', 'description' => 'Zehn Tipp-Marken für ausgedehnte Rätselrunden.',
            'price' => 350, 'min_level' => 8, 'quantity' => 10, 'icon' => '💡',
        ],
    ];
}

/**
 * Konto-Services, die nicht im Shop verkauft werden.
 *
 * Der Preis für eine Benutzername-Änderung wird im Admin-Shop gepflegt, ist
 * aber kein Shop-Artikel: Bezahlt wird direkt bei der Änderung im Profil.
 */
function store_service_catalog(): array
{
    return [
        'username_change' => [
            'key' => 'username_change', 'kind' => 'service',
            'name' => 'Benutzername ändern',
            'description' => 'Ändert den eigenen Benutzernamen. Die erste Änderung ist kostenlos, jede weitere kostet diesen Preis.',
            'price' => STORE_USERNAME_CHANGE_DEFAULT_PRICE, 'min_level' => 1, 'icon' => '✏️',
        ],
    ];
}

/** Service-Item mit Admin-Override (Preis aus dem Shop-Menü). */
function store_service_item(string $key): ?array
{
    $item = store_service_catalog()[$key] ?? null;
    if ($item === null) return null;

    $override = store_catalog_overrides()[$key] ?? null;
    $item['is_active'] = $override === null ? true : (bool)$override['is_active'];
    if ($override !== null) {
        if ($override['price'] !== null) $item['price'] = (int)$override['price'];
        if ($override['min_level'] !== null) $item['min_level'] = (int)$override['min_level'];
    }
    return $item;
}

/** Preis für eine kostenpflichtige Benutzername-Änderung. */
function store_username_change_price(): int
{
    $item = store_service_item('username_change');
    return max(1, (int)($item['price'] ?? STORE_USERNAME_CHANGE_DEFAULT_PRICE));
}

/** Requestweiter Cache für die Admin-Overrides des statischen Katalogs. */
function &store_catalog_override_cache(): ?array
{
    static $cache = null;
    return $cache;
}

/** Requestweiter Cache für den effektiven statischen Katalog. */
function &store_static_catalog_cache(): ?array
{
    static $catalog = null;
    return $catalog;
}

/**
 * Admin-Overrides des statischen Katalogs (item_key => Werte).
 *
 * Preise/Level sind null, wenn der Code-Standard gilt. Die Tabelle darf vor
 * der Migration fehlen; dann bleibt der Katalog unverändert nutzbar.
 */
function store_catalog_overrides(): array
{
    $cache = &store_catalog_override_cache();
    if ($cache !== null) return $cache;

    if (!db_table_exists('store_catalog_overrides')) return $cache = [];

    $rows = [];
    foreach (dbq('SELECT item_key, price, min_level, is_active FROM store_catalog_overrides')->fetchAll() as $row) {
        $rows[(string)$row['item_key']] = [
            'price'     => $row['price'] !== null ? (int)$row['price'] : null,
            'min_level' => $row['min_level'] !== null ? (int)$row['min_level'] : null,
            'is_active' => (int)$row['is_active'] === 1,
        ];
    }
    return $cache = $rows;
}

/** Overrides auf den statischen Katalog anwenden. */
function store_apply_catalog_overrides(array $catalog): array
{
    $overrides = store_catalog_overrides();
    foreach ($catalog as $key => $item) {
        // Verdiente Belohnungen sind grundsätzlich nicht käuflich. Ein alter
        // Override darf sie deshalb auch nicht versehentlich aktivieren.
        if (!empty($item['earned_only'])) {
            $item['is_active'] = false;
            $catalog[$key] = $item;
            continue;
        }
        $override = $overrides[$key] ?? null;
        if ($override !== null) {
            if ($override['price'] !== null) $item['price'] = (int)$override['price'];
            if ($override['min_level'] !== null) $item['min_level'] = (int)$override['min_level'];
        }
        // Nur im Set: Das Teil bleibt für sein Set verfügbar. Ein Override
        // darf Preis und Level ändern, aber keinen Einzelverkauf aktivieren.
        if (!empty($item['set_only'])) {
            $item['is_active'] = true;
            $catalog[$key] = $item;
            continue;
        }
        $item['is_active'] = $override === null
            ? (bool)($item['is_active'] ?? true)
            : (bool)$override['is_active'];
        $catalog[$key] = $item;
    }
    return $catalog;
}

/** Statischer Katalog (ohne Spiele/Bosse, die aus der games-Tabelle kommen). */
function store_static_catalog(): array
{
    $cache = &store_static_catalog_cache();
    if ($cache !== null) return $cache;

    $catalog = store_apply_catalog_overrides(store_cosmetic_catalog() + store_consumable_catalog());
    $cache = $catalog;
    return $catalog;
}

/** Ein Item aus dem statischen Katalog. */
function store_static_item(string $key): ?array
{
    $catalog = store_static_catalog();
    return $catalog[$key] ?? null;
}

/** Gehört ein Katalogartikel zu einem bestimmten Spiel? */
function store_is_game_cosmetic(array $item): bool
{
    return ($item['kind'] ?? '') === 'cosmetic' && (string)($item['game_key'] ?? '') !== '';
}

/**
 * Gemeinsames Zugriffsgate für Spiel-Looks, Spiel-Sets und Pakete.
 * Gibt null zurück, wenn der Artikel zu keinem Spiel gehört oder alle
 * beteiligten Spiele freigeschaltet sind; sonst die Fehlermeldung.
 */
function store_game_look_access_error(int $userId, array $item): ?string
{
    foreach (store_game_look_locked_games($userId, $item) as $lockedGame) {
        return !empty($lockedGame['active'])
            ? 'Schalte zuerst das Spiel frei.'
            : 'Dieses Spiel ist nicht mehr verfügbar.';
    }
    return null;
}

/** Spiel-Schlüssel eines Artikels, Sets oder Pakets (leer für globale Artikel). */
function store_game_look_game_keys(array $item): array
{
    $gameKeys = [];
    foreach (['game_keys', 'games'] as $field) {
        foreach ((array)($item[$field] ?? []) as $gameKey) {
            $gameKey = trim((string)$gameKey);
            if ($gameKey !== '') $gameKeys[] = $gameKey;
        }
    }
    $gameKey = trim((string)($item['game_key'] ?? ''));
    if ($gameKey !== '') $gameKeys[] = $gameKey;
    return array_values(array_unique($gameKeys));
}

/**
 * Spiele eines Sets oder Pakets, die der Nutzer nicht nutzen kann.
 *
 * Liefert je Spiel Schlüssel, Namen und ob das Spiel noch aktiv ist. Für
 * globale Sets und Artikel ohne Spiel ist die Liste leer.
 *
 * @return list<array{key:string,name:string,active:bool}>
 */
function store_game_look_locked_games(int $userId, array $item): array
{
    if (!in_array((string)($item['kind'] ?? ''), ['cosmetic', 'set'], true)) return [];
    $out = [];
    foreach (store_game_look_game_keys($item) as $key) {
        $game = db_row('SELECT * FROM games WHERE game_key = ?', [$key]);
        if (!$game || empty($game['is_active']) || !store_game_unlocked($userId, $game)) {
            $out[] = [
                'key' => $key,
                'name' => (string)($game['name'] ?? $key),
                'active' => $game !== null && !empty($game['is_active']),
            ];
        }
    }
    return $out;
}

/**
 * Global sichtbare Artikel: Spiel-Cosmetics bleiben draußen.
 *
 * Dadurch können künftige Snake-/Flattervogel-Items nicht versehentlich im
 * allgemeinen Shop oder im Profil-Editor auftauchen. Die Spielseite lädt sie
 * gezielt über game_cosmetic_items_for_game().
 */
function store_global_catalog(): array
{
    $out = [];
    foreach (store_static_catalog() as $key => $item) {
        if (store_is_game_cosmetic($item)) continue;
        $out[$key] = $item;
    }
    return $out;
}

/** Alle verdienten, grundsätzlich nicht käuflichen Kosmetik-Artikel. */
function store_earned_cosmetics(): array
{
    $out = [];
    foreach (store_global_catalog() as $key => $item) {
        if (($item['kind'] ?? '') === 'cosmetic' && !empty($item['earned_only'])) {
            $out[$key] = $item;
        }
    }
    return $out;
}

/** Alle verdienten Spiel-Looks, in der Reihenfolge der Spiele. */
function store_earned_game_cosmetics(): array
{
    $out = [];
    foreach (array_keys(game_cosmetic_games()) as $gameKey) {
        foreach (game_cosmetic_earned_items((string)$gameKey) as $key => $item) {
            $out[(string)$key] = $item;
        }
    }
    return $out;
}

/**
 * Alle Kosmetik-Belohnungen: Profil-Extras und verdiente Spiel-Looks.
 * Diese Artikel sind nie käuflich; der Shop zeigt sie nur als Belohnung.
 */
function store_all_earned_cosmetics(): array
{
    return store_earned_cosmetics() + store_earned_game_cosmetics();
}

/** Aktive Spiel-Keys, einmal pro Request aus der Datenbank gelesen. */
function store_active_game_keys(): array
{
    static $keys = null;
    if ($keys === null) {
        $keys = array_map('strval', dbq('SELECT game_key FROM games WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN));
    }
    return $keys;
}

/** Ist ein Spiel aktiv? Looks inaktiver Spiele haben keine Shop-Seite mehr. */
function store_game_is_active(string $gameKey): bool
{
    return $gameKey !== '' && in_array($gameKey, store_active_game_keys(), true);
}

/**
 * Ziel eines verdienten Artikels: Spiel-Looks führen auf ihre Looks-Seite,
 * globale Extras in den Style-Tab. Inaktive Spiele haben kein Ziel.
 */
function store_earned_cosmetic_href(array $item): ?string
{
    $key = (string)($item['key'] ?? '');
    if ($key === '') return null;
    $gameKey = trim((string)($item['game_key'] ?? ''));
    if ($gameKey !== '') {
        if (!store_game_is_active($gameKey)) return null;
        return url('shop.php?tab=looks&game=' . rawurlencode($gameKey)) . '#item-' . rawurlencode($key);
    }
    return url('shop.php?tab=style') . '#item-' . rawurlencode($key);
}

/**
 * Ein Set oder Paket mit aufgelösten Einzelartikeln und berechneten Werten.
 * Gibt null zurück, wenn ein Teil fehlt, kein Cosmetic ist, verdient wird oder
 * nicht zur erlaubten Spiel-Menge gehört. Ein Spiel-Set nennt sein Spiel in
 * `game_key`; ein Paket listet mehrere Spiele in `games`. Inaktive Teile
 * bleiben enthalten, setzen aber is_active auf false.
 */
function store_set_item(string $setKey): ?array
{
    $set = store_set_catalog()[$setKey] ?? null;
    if ($set === null) return null;

    $setGame = trim((string)($set['game_key'] ?? ''));
    $packageGames = [];
    foreach ((array)($set['games'] ?? []) as $packageGame) {
        $packageGame = trim((string)$packageGame);
        if ($packageGame !== '') $packageGames[] = $packageGame;
    }
    $isPackage = $setGame === '' && $packageGames !== [];
    if ($packageGames !== [] && $setGame !== '') return null;
    if ($isPackage && (count($packageGames) < 2 || count(array_unique($packageGames)) !== count($packageGames))) {
        return null;
    }

    $items = [];
    $value = 0;
    $minLevel = 1;
    $active = true;
    $itemGames = [];
    foreach ((array)($set['items'] ?? []) as $itemKey) {
        $item = store_static_item((string)$itemKey);
        if ($item === null
            || ($item['kind'] ?? '') !== 'cosmetic'
            || !empty($item['earned_only'])) {
            return null;
        }
        $itemGame = (string)($item['game_key'] ?? '');
        if ($isPackage) {
            if (!store_is_game_cosmetic($item) || !in_array($itemGame, $packageGames, true)) {
                return null;
            }
            if (!in_array($itemGame, $itemGames, true)) $itemGames[] = $itemGame;
        } elseif ($setGame === '') {
            if (store_is_game_cosmetic($item)) return null;
        } elseif ($itemGame !== $setGame) {
            return null;
        }
        $items[] = $item;
        $value += max(0, (int)($item['price'] ?? 0));
        $minLevel = max($minLevel, (int)($item['min_level'] ?? 1));
        if (empty($item['is_active'])) $active = false;
    }
    if (!$items) return null;
    if ($isPackage && array_diff($packageGames, $itemGames) !== []) return null;

    // Der Rabatt ist die einzige Preisquelle; der Setpreis folgt den aktuellen
    // Einzelpreisen. So kann eine Admin-Preisänderung das Set niemals teurer
    // machen als seine Teile.
    $discount = max(0, (int)($set['discount'] ?? 0));
    $price = max(1, $value - $discount);
    $savings = max(0, $value - $price);

    $set['game_key'] = $setGame;
    $set['game_keys'] = $isPackage ? $packageGames : ($setGame !== '' ? [$setGame] : []);
    $set['is_package'] = $isPackage;
    $set['items'] = $items;
    $set['value'] = $value;
    $set['price'] = $price;
    $set['savings'] = $savings;
    $set['min_level'] = $minLevel;
    $set['is_active'] = $active && $savings > 0;
    // Ein Set aus lauter set_only-Teilen gibt es nur komplett.
    $set['exclusive'] = !array_filter($items, static fn(array $item): bool => empty($item['set_only']));
    return $set;
}

/** Alle Sets, deren Einzelteile aktuell im Verkauf sind. */
function store_active_sets(): array
{
    $out = [];
    foreach (array_keys(store_global_set_catalog()) as $setKey) {
        $set = store_set_item((string)$setKey);
        if ($set !== null && $set['is_active']) {
            $out[(string)$setKey] = $set;
        }
    }
    return $out;
}

/** Sets eines Spiels oder alle Spiel-Sets (ohne globale Profil-Sets und Pakete). */
function store_active_game_sets(?string $gameKey = null): array
{
    $out = [];
    foreach (array_keys(game_cosmetic_sets()) as $setKey) {
        $set = store_set_item((string)$setKey);
        if ($set === null || empty($set['is_active']) || !empty($set['is_package'])) continue;
        if ($gameKey !== null && (string)($set['game_key'] ?? '') !== $gameKey) continue;
        $out[(string)$setKey] = $set;
    }
    return $out;
}

/** Alle aktiven Pakete: Sets mit Teilen aus mehreren Spielen. */
function store_active_game_packages(): array
{
    $out = [];
    foreach (array_keys(game_cosmetic_sets()) as $setKey) {
        $set = store_set_item((string)$setKey);
        if ($set !== null && !empty($set['is_active']) && !empty($set['is_package'])) {
            $out[(string)$setKey] = $set;
        }
    }
    return $out;
}

/**
 * Besitz- und Kaufzustand eines Sets in einem Durchlauf.
 *
 * Der Setpreis gilt für alle Teile. Bereits gekaufte Teile werden mit ihrem
 * Einzelpreis angerechnet; `saved` ist der Rabatt auf die noch fehlenden Teile.
 *
 * @return array{owned:array<string,array>,missing:array<string,array>,price:int,saved:int,all_owned:bool}
 */
function store_set_purchase_state(int $userId, array $set): array
{
    $ownedKeys = array_fill_keys(array_keys(store_owned($userId, 'cosmetic')), true);
    $owned = [];
    $missing = [];
    $ownedValue = 0;
    $missingValue = 0;
    foreach ((array)($set['items'] ?? []) as $item) {
        $key = (string)($item['key'] ?? '');
        if ($key === '') continue;
        if (isset($ownedKeys[$key])) {
            $owned[$key] = $item;
            $ownedValue += max(0, (int)($item['price'] ?? 0));
        } else {
            $missing[$key] = $item;
            $missingValue += max(0, (int)($item['price'] ?? 0));
        }
    }

    $price = max(0, (int)($set['price'] ?? 0) - $ownedValue);
    return [
        'owned' => $owned,
        'missing' => $missing,
        'price' => $price,
        'saved' => max(0, $missingValue - $price),
        'all_owned' => !$missing,
    ];
}

/**
 * Vorschau eines Kosmetik-Artikels für Shop und Profil-Editor.
 *
 * Alle Werte stammen aus dem Serverkatalog, nie aus einer Nutzereingabe.
 */
function store_cosmetic_preview(array $item): string
{
    if (store_is_game_cosmetic($item)) return game_cosmetic_preview($item);
    $slot = (string)($item['slot'] ?? '');
    if ($slot === 'avatar_color') {
        return '<span class="avatar ' . e((string)($item['css_class'] ?? 'a1')) . ' shop-avatar-preview">N</span>';
    }
    if ($slot === 'avatar_frame') {
        return '<span class="avatar a1 ' . e((string)($item['css_class'] ?? '')) . ' shop-avatar-preview">N</span>';
    }
    if ($slot === 'profile_theme') {
        return '<span class="theme-preview ' . e((string)($item['css_class'] ?? '')) . '"><span class="theme-preview-label">Aa</span></span>';
    }
    if ($slot === 'profile_banner') {
        return '<span class="banner-preview '
            . e((string)($item['css_class'] ?? ''))
            . '" aria-hidden="true"><span class="banner-preview-art"></span></span>';
    }
    if ($slot === 'profile_decor') {
        return '<span class="decor-preview '
            . e((string)($item['css_class'] ?? ''))
            . '" aria-hidden="true"><span class="decor-preview-art"></span></span>';
    }
    if ($slot === 'name_effect') {
        return '<span class="shop-name-preview ' . e((string)($item['css_class'] ?? '')) . '">Nexus</span>';
    }
    if ($slot === 'title') {
        return '<span class="profile-title">' . e((string)($item['title_text'] ?? $item['name'])) . '</span>';
    }
    if ($slot === 'trophy_showcase') {
        return '<span class="shop-item-icon" aria-hidden="true">' . icon('trophy', 26) . '</span>';
    }
    if ($slot === 'trophy_style') {
        $styleClass = (string)($item['css_class'] ?? '');
        $tile = '<span class="vitrine-preview-tile">' . icon('trophy', 11) . '</span>';
        return '<span class="vitrine-preview' . ($styleClass !== '' ? ' ' . e($styleClass) : '') . '" aria-hidden="true">'
            . str_repeat($tile, 3) . '</span>';
    }
    $fallback = match ((string)($item['kind'] ?? '')) {
        'game' => 'gamepad',
        'boss' => 'target',
        'consumable' => 'bolt',
        default => 'spark',
    };
    return '<span class="shop-item-icon" aria-hidden="true">' . icon($fallback, 26) . '</span>';
}

/** Item-Schlüssel für ein Spiel bzw. dessen Boss-Modus. */
function store_game_item_key(array $game, bool $boss = false): string
{
    return ($boss ? 'boss:' : 'game:') . (int)$game['id'];
}

/**
 * Spiele mit einem tatsächlich spielbaren Boss-Modus.
 *
 * `boss_enabled` allein reicht nicht: Ohne UI und spielspezifische Wertung wäre
 * der Kauf ein Produkt ohne Startweg. Neue Bosse werden hier bewusst ergänzt.
 */
function store_game_supports_boss(array $game): bool
{
    return in_array((string)($game['game_key'] ?? ''), ['sudoku', 'flappy', 'stack', 'snake', 'minesweeper', 'pong'], true);
}

/** Shop-Item aus einem games-Datensatz bauen. */
function store_game_item(array $game, bool $boss = false): ?array
{
    if ($boss) {
        if (!store_game_supports_boss($game)) return null;
        $price = (int)($game['boss_price'] ?? 0);
        return [
            'key'        => store_game_item_key($game, true),
            'kind'       => 'boss',
            'game_id'    => (int)$game['id'],
            'game_key'   => (string)$game['game_key'],
            'name'       => (string)$game['name'] . ' – Boss',
            'description'=> 'Einmalige Freischaltung des Boss-Modus für ' . $game['name'] . '.',
            'price'      => $price,
            // boss_min_level=0 ist der interne Sentinel für "deaktiviert";
            // nach außen bleibt die Anzeige bei mindestens Level 1.
            'min_level'  => max(1, (int)$game['boss_min_level']),
            'icon'       => '👹',
            // Aus dem Verkauf genommene oder preislose Bosse bleiben für Besitzer sichtbar.
            'is_active'  => !empty($game['boss_enabled']) && $price > 0,
        ];
    }

    if (empty($game['is_premium']) || (int)($game['unlock_price'] ?? 0) <= 0) return null;
    return [
        'key'        => store_game_item_key($game, false),
        'kind'       => 'game',
        'game_id'    => (int)$game['id'],
        'game_key'   => (string)$game['game_key'],
        'name'       => (string)$game['name'],
        'description'=> (string)($game['description'] ?? 'Premium-Spiel'),
        'price'      => (int)$game['unlock_price'],
        'min_level'  => (int)$game['unlock_min_level'],
        'icon'       => game_icon((string)($game['cover_key'] ?? 'default')),
    ];
}

/** Alle Spiele-Items aus der Datenbank (optional gefiltert). */
function store_game_items(bool $boss = false): array
{
    $where = $boss ? '1 = 1' : 'is_premium = 1 AND unlock_price > 0';
    $games = dbq('SELECT * FROM games WHERE is_active = 1 AND ' . $where . ' ORDER BY sort_order, name')->fetchAll();
    $out = [];
    foreach ($games as $game) {
        $item = store_game_item($game, $boss);
        if ($item !== null) $out[$item['key']] = $item;
    }
    return $out;
}

/** Item anhand seines Schlüssels auflösen. */
function store_item(string $key): ?array
{
    $static = store_static_item($key);
    if ($static !== null) return $static;

    if (preg_match('/^(game|boss):(\d+)$/', $key, $m) === 1) {
        $game = db_row('SELECT * FROM games WHERE id = ? AND is_active = 1', [(int)$m[2]]);
        if (!$game) return null;
        return store_game_item($game, $m[1] === 'boss');
    }
    return null;
}

/** Alle Shop-Items; deaktivierte sind enthalten und werden erst in shop.php gefiltert. */
function store_all_catalog(): array
{
    return store_global_catalog() + store_game_items(false) + store_game_items(true);
}

// ---------------------------------------------------------------- Guthaben

/** Level direkt aus der Datenbank (nicht aus einer evtl. veralteten Session). */
function store_user_level_by_id(int $userId): int
{
    $xp = db_val('SELECT total_xp FROM user_stats WHERE user_id = ?', [$userId]);
    [$level] = level_from_xp((int)$xp);
    return (int)$level;
}

/** Verfügbares Guthaben: Lebenszeit-Punkte minus ausgegebene Punkte. */
function user_points_balance(int $userId): int
{
    $hasSpent = db_table_has_column('user_stats', 'points_spent');
    $row = db_row(
        'SELECT total_points' . ($hasSpent ? ', points_spent' : '') . ' FROM user_stats WHERE user_id = ?',
        [$userId]
    );
    if (!$row) return 0;
    return max(0, (int)$row['total_points'] - (int)($row['points_spent'] ?? 0));
}

/** Anzahl eines Verbrauchsguts (z. B. Tipp-Marken). */
function store_consumable_quantity(int $userId, string $itemKey): int
{
    if (!db_table_exists('user_consumables')) return 0;
    return (int)db_val(
        'SELECT quantity FROM user_consumables WHERE user_id = ? AND item_key = ?',
        [$userId, $itemKey]
    );
}

/**
 * Spiele mit Tipp-Marken: Bezahlte Hinweise kennzeichnen eine Runde als
 * assisted und schließen sie aus Bestzeit, Rangliste und Übersichten aus.
 *
 * @return string[]
 */
function store_hint_assisted_game_keys(): array
{
    return ['sudoku', 'minesweeper'];
}

/**
 * Zieht eine Tipp-Marke ('hint') atomar in der laufenden Transaktion ab.
 * Sudoku und Minesweeper teilen sich diesen einen Vorrat.
 *
 * @return array{ok:bool,quantity:int}
 */
function store_take_hint_mark(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT quantity FROM user_consumables
          WHERE user_id = ? AND item_key = "hint" FOR UPDATE'
    );
    $stmt->execute([$userId]);
    $quantity = (int)($stmt->fetchColumn() ?: 0);
    if ($quantity < 1) {
        return ['ok' => false, 'quantity' => 0];
    }

    $pdo->prepare(
        'UPDATE user_consumables SET quantity = quantity - 1
          WHERE user_id = ? AND item_key = "hint" AND quantity > 0'
    )->execute([$userId]);

    return ['ok' => true, 'quantity' => $quantity - 1];
}

/**
 * Punkte atomar abbuchen. Der Aufrufer muss eine Transaktion gestartet haben.
 *
 * Dünne Hülle um debit_points(): Der Shop setzt nur noch die Begründung
 * ("Shop: …") und game_id = NULL; Guthabenprüfung und Historie laufen über
 * den gemeinsamen Ledger-Helper in scoring.php.
 *
 * @return array{ok:bool,balance?:int,error?:string}
 */
function spend_points(PDO $pdo, int $userId, int $amount, string $reason): array
{
    return debit_points($pdo, $userId, null, $amount, 'Shop: ' . $reason);
}

// ---------------------------------------------------------------- Besitz / Ausrüstung

/** Besitz-Entitlements eines Nutzers (optional nach Art gefiltert). */
function store_owned(int $userId, string $kind = ''): array
{
    if (!db_table_exists('user_entitlements')) return [];
    $sql = 'SELECT item_key, kind, price_paid, acquired_at FROM user_entitlements WHERE user_id = ?';
    $params = [$userId];
    if ($kind !== '') {
        $sql .= ' AND kind = ?';
        $params[] = $kind;
    }
    $out = [];
    foreach (dbq($sql, $params)->fetchAll() as $row) {
        $out[(string)$row['item_key']] = $row;
    }
    return $out;
}

function user_owns(int $userId, string $itemKey): bool
{
    if ($userId <= 0 || $itemKey === '') return false;
    if (!db_table_exists('user_entitlements')) return false;
    return db_val('SELECT 1 FROM user_entitlements WHERE user_id = ? AND item_key = ?', [$userId, $itemKey]) !== null;
}

/** Requestweiter Cache für store_equipped(); explizit über store_clear_cache() löschbar. */
function &store_equipped_cache(): array
{
    static $cache = [];
    return $cache;
}

/** Ausgerüstete Kosmetik als slot => item_key. */
function store_equipped(int $userId): array
{
    $cache = &store_equipped_cache();
    if (array_key_exists($userId, $cache)) return $cache[$userId];
    if (!db_table_exists('user_cosmetic_equipment')) {
        return $cache[$userId] = [];
    }

    $out = [];
    foreach (dbq('SELECT slot, item_key FROM user_cosmetic_equipment WHERE user_id = ?', [$userId])->fetchAll() as $row) {
        $out[(string)$row['slot']] = (string)$row['item_key'];
    }
    return $cache[$userId] = $out;
}

/**
 * Ausgerüstete Titel und Namenseffekte mehrerer Spieler gebündelt.
 *
 * Liefert je Spieler mit gültiger Ausrüstung `title` (Anzeigetext) und
 * `name_effect` (CSS-Klasse). Es zählen nur Artikel aus dem Katalog, die zum
 * jeweiligen Slot gehören; unbekannte Schlüssel oder fremde Slots fehlen.
 * Spieler ohne Titel und Effekt stehen nicht in der Liste.
 *
 * @return array<int,array{title:string,name_effect:string}>
 */
function store_name_cosmetics_for_users(array $userIds): array
{
    $ids = [];
    foreach ($userIds as $id) {
        $id = (int)$id;
        if ($id > 0) $ids[$id] = $id;
    }
    if (!$ids || !db_table_exists('user_cosmetic_equipment')) return [];

    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = dbq(
        "SELECT user_id, slot, item_key
           FROM user_cosmetic_equipment
          WHERE user_id IN ($in) AND slot IN ('title', 'name_effect')",
        array_values($ids)
    )->fetchAll();
    $out = [];
    foreach ($rows as $row) {
        $uid = (int)$row['user_id'];
        if (!isset($ids[$uid])) continue;
        $slot = (string)$row['slot'];
        $item = store_static_item((string)$row['item_key']);
        if (!is_array($item) || ($item['kind'] ?? '') !== 'cosmetic' || (string)($item['slot'] ?? '') !== $slot) {
            continue;
        }
        if ($slot === 'title') {
            $text = trim((string)($item['title_text'] ?? ''));
            if ($text !== '') $out[$uid]['title'] = $text;
        } elseif ($slot === 'name_effect') {
            $class = trim((string)($item['css_class'] ?? ''));
            if (preg_match('/^name-effect-[a-z0-9-]+$/', $class) === 1) {
                $out[$uid]['name_effect'] = $class;
            }
        }
    }
    foreach ($out as &$entry) {
        $entry['title'] = (string)($entry['title'] ?? '');
        $entry['name_effect'] = (string)($entry['name_effect'] ?? '');
    }
    unset($entry);
    return $out;
}

// ---------------------------------------------------------------- Inventar

/** Ist die Spalte für die Inventar-Sichtbarkeit migriert? */
function store_inventory_visibility_ready(): bool
{
    return db_table_has_column('users', 'inventory_visibility');
}

/** Sichtbarkeit des Inventars: all (Standard) oder friends. */
function store_inventory_visibility(array $user): string
{
    $value = (string)($user['inventory_visibility'] ?? 'all');
    return in_array($value, ['all', 'friends'], true) ? $value : 'all';
}

/** Lesbarer Bereich eines Kosmetik-Artikels für Profil und Admin-Formular. */
function store_cosmetic_context_label(array $item): string
{
    $slot = (string)($item['slot'] ?? '');
    $gameKey = trim((string)($item['game_key'] ?? ''));
    if ($gameKey !== '') {
        $game = game_cosmetic_games()[$gameKey] ?? null;
        $gameName = (string)($game['name'] ?? $gameKey);
        $slotName = (string)($game['slots'][$slot] ?? $slot);
        return $gameName . ' · ' . $slotName;
    }

    $slots = store_profile_slots();
    if (isset($slots[$slot])) return $slots[$slot]['label'];
    return $slot !== '' ? $slot : 'Kosmetik';
}

/**
 * Kandidaten für das Admin-Auswahlfeld im Inventar, gruppiert wie im Profil.
 *
 * Verdiente, nur im Set enthaltene und nicht mehr verkaufte Artikel tragen
 * einen Zusatz, damit Admins die Folge der Auswahl erkennen.
 *
 * @param array<string,bool> $ownedKeys Bereits besessene Artikel-Schlüssel.
 * @return array<string,array{title:string,items:array<string,string>}>
 */
function store_inventory_admin_add_groups(array $ownedKeys): array
{
    $addGroups = [];
    foreach (store_cosmetic_catalog() as $catalogKey => $catalogItem) {
        $catalogKey = (string)$catalogKey;
        if (isset($ownedKeys[$catalogKey])) continue;
        $effectiveItem = store_static_item($catalogKey) ?? $catalogItem;
        $optionLabel = (string)($catalogItem['name'] ?? $catalogKey)
            . ' – ' . store_cosmetic_context_label($catalogItem);
        if (!empty($catalogItem['earned_only'])) {
            $optionLabel .= ' (verdient)';
        } elseif (!empty($catalogItem['set_only'])) {
            $optionLabel .= ' (nur im Set)';
        } elseif (empty($effectiveItem['is_active'])) {
            $optionLabel .= ' (nicht im Verkauf)';
        }
        $gameKey = trim((string)($catalogItem['game_key'] ?? ''));
        $groupKey = $gameKey !== '' ? 'game:' . $gameKey : 'profile';
        if (!isset($addGroups[$groupKey])) {
            $addGroups[$groupKey] = [
                'title' => $gameKey !== '' ? (string)(game_cosmetic_games()[$gameKey]['name'] ?? $gameKey) : 'Profil & Extras',
                'items' => [],
            ];
        }
        $addGroups[$groupKey]['items'][$catalogKey] = $optionLabel;
    }
    $ordered = [];
    if (isset($addGroups['profile'])) $ordered['profile'] = $addGroups['profile'];
    foreach (array_keys(game_cosmetic_games()) as $gameKey) {
        $groupKey = 'game:' . $gameKey;
        if (isset($addGroups[$groupKey])) $ordered[$groupKey] = $addGroups[$groupKey];
    }
    foreach ($addGroups as $groupKey => $group) {
        if (!isset($ordered[$groupKey])) $ordered[$groupKey] = $group;
    }
    return $ordered;
}

/**
 * Inventar eines Nutzers: besessene Kosmetik, gruppiert für das Profil.
 *
 * Unbekannte alte Schlüssel bleiben enthalten, damit Admins sie entfernen
 * können. Ausgerüstete Artikel werden über den Slot erkannt.
 *
 * @return array{count:int,groups:list<array<string,mixed>>,equipped_items:list<array<string,mixed>>}
 */
function store_inventory_snapshot(int $userId): array
{
    $owned = store_owned($userId, 'cosmetic');
    $equipped = store_equipped($userId);
    $catalog = store_cosmetic_catalog();
    $gameDefs = game_cosmetic_games();
    $profileSlots = array_map(
        static fn(array $slot): string => (string)$slot['label'],
        store_profile_slots()
    );
    $profileOrder = array_flip(array_keys($profileSlots));
    $profileItems = [];
    $gameItems = [];
    $unknownItems = [];

    foreach ($owned as $key => $row) {
        $key = (string)$key;
        $item = $catalog[$key] ?? null;
        $slot = $item !== null ? game_cosmetic_slot_key($item) : '';
        $gameKey = $item !== null ? trim((string)($item['game_key'] ?? '')) : '';
        $entry = [
            'key'         => $key,
            'item'        => $item,
            'name'        => $item !== null ? (string)($item['name'] ?? $key) : $key,
            'context'     => $item !== null ? store_cosmetic_context_label($item) : 'Unbekannter Artikel',
            'slot'        => $slot,
            'game_key'    => $gameKey,
            'equipped'    => $slot !== '' && (($equipped[$slot] ?? '') === $key),
            'earned'      => $item !== null && !empty($item['earned_only']),
            'price_paid'  => (int)($row['price_paid'] ?? 0),
            'acquired_at' => (string)($row['acquired_at'] ?? ''),
        ];

        if ($item === null) {
            $unknownItems[] = $entry;
        } elseif ($gameKey !== '') {
            $gameItems[$gameKey][] = $entry;
        } else {
            $profileItems[] = $entry;
        }
    }

    $sortItems = static function (array &$items, array $slotOrder): void {
        usort($items, static function (array $a, array $b) use ($slotOrder): int {
            $sa = $slotOrder[(string)($a['item']['slot'] ?? '')] ?? 999;
            $sb = $slotOrder[(string)($b['item']['slot'] ?? '')] ?? 999;
            if ($sa !== $sb) return $sa <=> $sb;
            return strnatcasecmp((string)$a['name'], (string)$b['name']);
        });
    };
    $sortItems($profileItems, $profileOrder);

    $groups = [];
    if ($profileItems) {
        $groups[] = [
            'key'       => 'profile',
            'title'     => 'Profil & Extras',
            'icon'      => 'spark',
            'cover_key' => '',
            'game_key'  => '',
            'items'     => $profileItems,
        ];
    }

    foreach ($gameDefs as $gameKey => $def) {
        if (empty($gameItems[$gameKey])) continue;
        $items = $gameItems[$gameKey];
        $sortItems($items, array_flip(array_keys((array)($def['slots'] ?? []))));
        $groups[] = [
            'key'       => 'game:' . $gameKey,
            'title'     => (string)($def['name'] ?? $gameKey),
            'icon'      => (string)($def['icon'] ?? 'gamepad'),
            'cover_key' => (string)($def['cover_key'] ?? $gameKey),
            'game_key'  => (string)$gameKey,
            'items'     => $items,
        ];
        unset($gameItems[$gameKey]);
    }

    // Looks aus Spielen, die nicht mehr im Katalog stehen, bleiben sichtbar.
    foreach ($gameItems as $gameKey => $items) {
        $sortItems($items, []);
        $groups[] = [
            'key'       => 'game:' . $gameKey,
            'title'     => (string)$gameKey,
            'icon'      => 'gamepad',
            'cover_key' => (string)$gameKey,
            'game_key'  => (string)$gameKey,
            'items'     => $items,
        ];
    }

    if ($unknownItems) {
        usort($unknownItems, static fn(array $a, array $b): int => strnatcasecmp((string)$a['name'], (string)$b['name']));
        $groups[] = [
            'key'       => 'unknown',
            'title'     => 'Weitere Artikel',
            'icon'      => 'spark',
            'cover_key' => '',
            'game_key'  => '',
            'items'     => $unknownItems,
        ];
    }

    $equippedItems = [];
    foreach ($groups as $group) {
        foreach ($group['items'] as $entry) {
            if (!empty($entry['equipped'])) $equippedItems[] = $entry;
        }
    }

    return [
        'count'          => count($owned),
        'groups'         => $groups,
        'equipped_items' => $equippedItems,
    ];
}

/** Zielprüfung für Admin-Inventar: Konto muss existieren und aktiv sein. */
function store_inventory_admin_target(int $targetId): void
{
    $target = db_row('SELECT id, is_active FROM users WHERE id = ?', [$targetId]);
    if (!$target) {
        throw new DomainException('Nutzer nicht gefunden.');
    }
    if ((int)$target['is_active'] !== 1) {
        throw new DomainException('Dieses Konto ist gesperrt. Bitte zuerst entsperren.');
    }
}

/**
 * Admin: Kosmetik ins Inventar legen. Der Artikel wird nicht ausgerüstet.
 *
 * @throws DomainException bei ungültigen Eingaben
 */
function store_inventory_admin_add(array $actor, array $target, string $itemKey): string
{
    if (($actor['role'] ?? 'user') !== 'admin') {
        throw new DomainException('Kein Zugriff.');
    }
    $targetId = (int)($target['id'] ?? 0);
    if ($targetId <= 0) throw new DomainException('Nutzer nicht gefunden.');
    if ((int)($actor['id'] ?? 0) === $targetId) {
        throw new DomainException('Dein eigenes Inventar kannst du hier nicht ändern.');
    }
    store_inventory_admin_target($targetId);
    if (!db_table_exists('user_entitlements')) {
        throw new DomainException('Das Inventar ist noch nicht eingerichtet. Bitte die Datenbank-Migration ausführen.');
    }
    if (!admin_log_ready()) {
        throw new DomainException('Das Admin-Protokoll fehlt. Bitte die Datenbank-Migration ausführen.');
    }

    $itemKey = trim($itemKey);
    $item = store_static_item($itemKey);
    if ($item === null || ($item['kind'] ?? '') !== 'cosmetic') {
        throw new DomainException('Dieser Artikel ist keine Kosmetik.');
    }

    $label = (string)($item['name'] ?? $itemKey);
    $context = store_cosmetic_context_label($item);
    $details = mb_substr('Kosmetik hinzugefügt: ' . $label . ($context !== '' ? ' (' . $context . ')' : ''), 0, 500);

    admin_audit_action($actor, 'inventory_add', $target, $details, static function () use ($targetId, $itemKey): void {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = ? FOR UPDATE');
        $stmt->execute([$targetId, $itemKey]);
        if ($stmt->fetch()) {
            throw new DomainException('Dieser Artikel ist bereits im Inventar.');
        }
        $pdo->prepare(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
             VALUES (?, ?, "cosmetic", 0, NOW())'
        )->execute([$targetId, $itemKey]);
    });

    store_clear_cache();
    return $label . ' wurde dem Inventar hinzugefügt.';
}

/**
 * Alte Werte für ein Inventar-Undo kodieren. Der Marker steht am Ende der
 * Protokolldetails und wird in der Anzeige über admin_log_details_text()
 * ausgeblendet.
 *
 * @param array<string,mixed> $data
 */
function store_inventory_restore_encode(array $data): string
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return '[inv:' . base64_encode((string)$json) . ']';
}

/**
 * Alte Werte aus den Protokolldetails lesen.
 *
 * @return array<string,mixed>|null
 */
function store_inventory_restore_decode(string $details): ?array
{
    if (!preg_match('/\[inv:([A-Za-z0-9+\/=]+)\]\s*$/', $details, $m)) return null;
    $raw = base64_decode($m[1], true);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/**
 * Admin: Kosmetik aus dem Inventar nehmen. Entfernt auch die Ausrüstung.
 * Preis und Kaufdatum stehen danach im Protokoll; $undoLogId nennt den
 * Eintrag für store_inventory_admin_restore().
 *
 * @throws DomainException bei ungültigen Eingaben
 */
function store_inventory_admin_remove(array $actor, array $target, string $itemKey, ?int &$undoLogId = null): string
{
    if (($actor['role'] ?? 'user') !== 'admin') {
        throw new DomainException('Kein Zugriff.');
    }
    $targetId = (int)($target['id'] ?? 0);
    if ($targetId <= 0) throw new DomainException('Nutzer nicht gefunden.');
    if ((int)($actor['id'] ?? 0) === $targetId) {
        throw new DomainException('Dein eigenes Inventar kannst du hier nicht ändern.');
    }
    store_inventory_admin_target($targetId);
    if (!db_table_exists('user_entitlements') || !db_table_exists('user_cosmetic_equipment')) {
        throw new DomainException('Das Inventar ist noch nicht eingerichtet. Bitte die Datenbank-Migration ausführen.');
    }
    if (!admin_log_ready()) {
        throw new DomainException('Das Admin-Protokoll fehlt. Bitte die Datenbank-Migration ausführen.');
    }

    $itemKey = trim($itemKey);
    if ($itemKey === '' || strlen($itemKey) > 64) {
        throw new DomainException('Unbekannter Artikel.');
    }
    $item = store_static_item($itemKey);
    $label = $item !== null ? (string)($item['name'] ?? $itemKey) : $itemKey;
    $context = $item !== null ? store_cosmetic_context_label($item) : 'Unbekannter Artikel';
    $wasEquipped = false;
    $oldValues = [];

    $details = static function () use (&$wasEquipped, &$oldValues, $label, $context, $itemKey): string {
        $text = 'Kosmetik entfernt: ' . $label . ($context !== '' ? ' (' . $context . ')' : '');
        if ($wasEquipped) $text .= ' · war ausgerüstet';
        $pricePaid = max(0, (int)($oldValues['price_paid'] ?? 0));
        $acquiredRaw = (string)($oldValues['acquired_at'] ?? '');
        $acquiredTs = $acquiredRaw !== '' ? strtotime($acquiredRaw) : false;
        $acquiredLabel = $acquiredTs !== false ? date('d.m.Y H:i', $acquiredTs) : 'unbekannt';
        $text .= ' · Preis: ' . nf($pricePaid) . ' Punkte · Kaufdatum: ' . $acquiredLabel;

        $marker = ' ' . store_inventory_restore_encode([
            'k'  => $itemKey,
            'p'  => $pricePaid,
            'a'  => $acquiredRaw,
            's'  => array_values((array)($oldValues['slots'] ?? [])),
            'av' => (string)($oldValues['avatar'] ?? ''),
        ]);
        $maxText = 500 - strlen($marker);
        return mb_substr($text, 0, max(1, $maxText)) . $marker;
    };

    $undoLogId = admin_audit_action($actor, 'inventory_remove', $target, $details, static function () use ($targetId, $itemKey, &$wasEquipped, &$oldValues): void {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT kind, price_paid, acquired_at FROM user_entitlements WHERE user_id = ? AND item_key = ? FOR UPDATE');
        $stmt->execute([$targetId, $itemKey]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new DomainException('Dieser Artikel ist nicht im Inventar.');
        }
        if ((string)($row['kind'] ?? '') !== 'cosmetic') {
            throw new DomainException('Nur Kosmetik kann aus dem Inventar entfernt werden.');
        }
        $oldValues = [
            'price_paid'  => (int)($row['price_paid'] ?? 0),
            'acquired_at' => (string)($row['acquired_at'] ?? ''),
            'slots'       => [],
            'avatar'      => '',
        ];

        // Ausrüstung direkt über den Artikel ermitteln: Das funktioniert auch
        // für alte, nicht mehr im Katalog stehende Schlüssel.
        $eq = $pdo->prepare('SELECT slot FROM user_cosmetic_equipment WHERE user_id = ? AND item_key = ?');
        $eq->execute([$targetId, $itemKey]);
        $equippedSlots = $eq->fetchAll(PDO::FETCH_COLUMN);
        $wasEquipped = $equippedSlots !== [];
        $oldValues['slots'] = $equippedSlots;

        $pdo->prepare('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND item_key = ?')
            ->execute([$targetId, $itemKey]);
        $pdo->prepare('DELETE FROM user_entitlements WHERE user_id = ? AND item_key = ?')
            ->execute([$targetId, $itemKey]);

        if ($wasEquipped && in_array('avatar_color', $equippedSlots, true)) {
            $avatarStmt = $pdo->prepare('SELECT avatar FROM users WHERE id = ? FOR UPDATE');
            $avatarStmt->execute([$targetId]);
            $oldValues['avatar'] = (string)($avatarStmt->fetchColumn() ?: '');
            $pdo->prepare('UPDATE users SET avatar = "" WHERE id = ?')->execute([$targetId]);
        }
    });

    store_clear_cache();
    return $label . ' wurde aus dem Inventar entfernt' . ($wasEquipped ? ' und abgelegt' : '') . '.';
}

/**
 * Admin: Entfernen rückgängig machen. Stellt Artikel, Preis, Kaufdatum und
 * die alte Ausrüstung aus dem Protokolleintrag wieder her.
 *
 * @throws DomainException bei ungültigen Eingaben
 */
function store_inventory_admin_restore(array $actor, array $target, int $logId): string
{
    if (($actor['role'] ?? 'user') !== 'admin') {
        throw new DomainException('Kein Zugriff.');
    }
    $targetId = (int)($target['id'] ?? 0);
    if ($targetId <= 0) throw new DomainException('Nutzer nicht gefunden.');
    if ((int)($actor['id'] ?? 0) === $targetId) {
        throw new DomainException('Dein eigenes Inventar kannst du hier nicht ändern.');
    }
    store_inventory_admin_target($targetId);
    if (!db_table_exists('user_entitlements') || !db_table_exists('user_cosmetic_equipment')) {
        throw new DomainException('Das Inventar ist noch nicht eingerichtet. Bitte die Datenbank-Migration ausführen.');
    }
    if (!admin_log_ready()) {
        throw new DomainException('Das Admin-Protokoll fehlt. Bitte die Datenbank-Migration ausführen.');
    }
    if ($logId <= 0) {
        throw new DomainException('Diese Entfernung lässt sich nicht wiederherstellen.');
    }

    $log = db_row(
        'SELECT id, action, target_id, details FROM admin_actions WHERE id = ?',
        [$logId]
    );
    if (!$log || (string)$log['action'] !== 'inventory_remove' || (int)$log['target_id'] !== $targetId) {
        throw new DomainException('Diese Entfernung lässt sich nicht wiederherstellen.');
    }
    $payload = store_inventory_restore_decode((string)($log['details'] ?? ''));
    if ($payload === null) {
        throw new DomainException('Für diese Entfernung fehlen die alten Werte.');
    }

    $itemKey = trim((string)($payload['k'] ?? ''));
    if ($itemKey === '' || strlen($itemKey) > 64) {
        throw new DomainException('Unbekannter Artikel.');
    }
    $pricePaid = max(0, (int)($payload['p'] ?? 0));
    $acquiredRaw = (string)($payload['a'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $acquiredRaw)) {
        $acquiredRaw = date('Y-m-d H:i:s');
    }
    $slots = [];
    foreach ((array)($payload['s'] ?? []) as $slot) {
        $slot = trim((string)$slot);
        if ($slot !== '' && strlen($slot) <= 48 && !in_array($slot, $slots, true)) {
            $slots[] = $slot;
        }
    }
    $oldAvatar = trim((string)($payload['av'] ?? ''));
    if (strlen($oldAvatar) > 4) $oldAvatar = '';

    $item = store_static_item($itemKey);
    $label = $item !== null ? (string)($item['name'] ?? $itemKey) : $itemKey;
    $context = $item !== null ? store_cosmetic_context_label($item) : 'Unbekannter Artikel';
    $acquiredTs = strtotime($acquiredRaw);
    $acquiredLabel = $acquiredTs !== false ? date('d.m.Y H:i', $acquiredTs) : 'unbekannt';
    $restoredSlots = [];
    $details = static function () use (&$restoredSlots, $label, $context, $pricePaid, $acquiredLabel): string {
        $text = 'Kosmetik wiederhergestellt: ' . $label . ($context !== '' ? ' (' . $context . ')' : '')
            . ' · Preis: ' . nf($pricePaid) . ' Punkte · Kaufdatum: ' . $acquiredLabel;
        if ($restoredSlots !== []) $text .= ' · wieder ausgerüstet';
        return mb_substr($text, 0, 500);
    };

    admin_audit_action($actor, 'inventory_restore', $target, $details, static function () use ($targetId, $itemKey, $pricePaid, $acquiredRaw, $slots, $oldAvatar, &$restoredSlots): void {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = ? FOR UPDATE');
        $stmt->execute([$targetId, $itemKey]);
        if ($stmt->fetch()) {
            throw new DomainException('Dieser Artikel ist bereits im Inventar.');
        }
        $pdo->prepare(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
             VALUES (?, ?, "cosmetic", ?, ?)'
        )->execute([$targetId, $itemKey, $pricePaid, $acquiredRaw]);

        $avatarRestored = false;
        $equip = $pdo->prepare(
            'INSERT IGNORE INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, ?, ?)'
        );
        foreach ($slots as $slot) {
            $equip->execute([$targetId, $slot, $itemKey]);
            if ($equip->rowCount() > 0) {
                $restoredSlots[] = $slot;
                if ($slot === 'avatar_color') {
                    $avatarRestored = true;
                }
            }
        }
        if ($avatarRestored && $oldAvatar !== '') {
            // Die wiederhergestellte Avatarfarbe gilt mit dem ausgerüsteten
            // Artikel zusammen, auch wenn inzwischen eine freie Farbe gewählt war.
            $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')
                ->execute([$oldAvatar, $targetId]);
        }
    });

    store_clear_cache();
    return $label . ' wurde mit den alten Werten wiederhergestellt.';
}

// ---------------------------------------------------------------- Lieblingsspiel-Pin

/** Vom Nutzer ausdrücklich gewähltes Lieblingsspiel (0 = automatisch). */
function store_showcase_game_id(int $userId): int
{
    if ($userId <= 0 || !db_table_exists('user_showcase')) return 0;
    return (int)(db_val(
        'SELECT us.game_id FROM user_showcase us JOIN games g ON g.id = us.game_id
          WHERE us.user_id = ? AND g.is_active = 1',
        [$userId]
    ) ?? 0);
}

/** Meistgespieltes aktives Spiel eines Nutzers (automatischer Lieblingsspiel-Pin). */
function store_showcase_auto_game(int $userId): ?array
{
    if ($userId <= 0) return null;
    return db_row(
        'SELECT g.* FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ? AND g.is_active = 1
          GROUP BY g.id
          ORDER BY COUNT(*) DESC, MAX(gs.created_at) DESC
          LIMIT 1',
        [$userId]
    );
}

/**
 * Spiel für den Lieblingsspiel-Pin: zuerst die eigene Auswahl, sonst wie
 * bisher das meistgespielte aktive Spiel.
 */
function store_showcase_game(int $userId): ?array
{
    if ($userId <= 0) return null;

    $selectedId = store_showcase_game_id($userId);
    if ($selectedId > 0) {
        $game = db_row('SELECT * FROM games WHERE id = ? AND is_active = 1', [$selectedId]);
        if ($game) return $game;
    }

    return store_showcase_auto_game($userId);
}

/**
 * Lieblingsspiel speichern; 0 setzt die Auswahl auf „automatisch“ zurück.
 *
 * @return array{ok:bool,message?:string,error?:string}
 */
function store_set_showcase_game(int $userId, int $gameId): array
{
    if (!user_owns($userId, 'showcase_pin')) {
        return ['ok' => false, 'error' => 'Dafür brauchst du den Lieblingsspiel-Pin aus dem Shop.'];
    }
    if (!db_table_exists('user_showcase')) {
        return ['ok' => false, 'error' => 'Die Auswahl ist noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }

    if ($gameId <= 0) {
        dbq('DELETE FROM user_showcase WHERE user_id = ?', [$userId]);
        return ['ok' => true, 'message' => 'Lieblingsspiel wird wieder automatisch gewählt.'];
    }

    $game = db_row('SELECT id, name FROM games WHERE id = ? AND is_active = 1', [$gameId]);
    if (!$game) {
        return ['ok' => false, 'error' => 'Dieses Spiel ist nicht verfügbar.'];
    }

    dbq(
        'INSERT INTO user_showcase (user_id, game_id, updated_at)
         VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE game_id = VALUES(game_id), updated_at = NOW()',
        [$userId, $gameId]
    );

    return ['ok' => true, 'message' => 'Lieblingsspiel gespeichert: ' . (string)$game['name'] . '.'];
}

/** Cache nach Käufen, Ausrüsten oder Admin-Änderungen leeren. */
function store_clear_cache(): void
{
    $equipped = &store_equipped_cache();
    $equipped = [];
    $catalog = &store_static_catalog_cache();
    $catalog = null;
    $overrides = &store_catalog_override_cache();
    $overrides = null;
}

/** Ist eine Avatar-Farbe frei oder gekauft? */
function store_avatar_allowed(int $userId, string $preset): bool
{
    if (in_array($preset, store_free_avatar_presets(), true)) return true;
    foreach (store_global_catalog() as $item) {
        if (($item['slot'] ?? '') === 'avatar_color' && ($item['avatar_value'] ?? '') === $preset) {
            return user_owns($userId, (string)$item['key']);
        }
    }
    return false;
}

/** Katalog-Item zu einem gespeicherten Avatar-Wert (a1–a6, c1–c6). */
function store_avatar_item_for_value(string $preset): ?array
{
    foreach (store_global_catalog() as $item) {
        if (($item['slot'] ?? '') === 'avatar_color' && ($item['avatar_value'] ?? '') === $preset) {
            return $item;
        }
    }
    return null;
}

/** Alle für den Nutzer wählbaren Avatar-Farben (frei + gekauft). */
function store_available_avatars(int $userId): array
{
    $out = store_free_avatar_presets();
    foreach (store_global_catalog() as $item) {
        if (($item['slot'] ?? '') !== 'avatar_color') continue;
        if (user_owns($userId, (string)$item['key'])) $out[] = (string)$item['avatar_value'];
    }
    return array_values(array_unique($out));
}

// ---------------------------------------------------------------- Kaufen / Ausrüsten

/** Ausrüsten innerhalb einer laufenden Transaktion. */
function store_equip_internal(PDO $pdo, int $userId, array $item): void
{
    $slot = game_cosmetic_slot_key($item);
    if ($slot === '' || ($item['kind'] ?? '') !== 'cosmetic') return;

    if ($slot === 'avatar_color' && !empty($item['avatar_value'])) {
        $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')
            ->execute([(string)$item['avatar_value'], $userId]);
    }

    $pdo->prepare(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key, updated_at)
         VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key), updated_at = NOW()'
    )->execute([$userId, $slot, (string)$item['key']]);
}

/**
 * Kosmetik, Spiel oder Boss permanent freischalten.
 *
 * @return array{ok:bool,message?:string,error?:string}
 */
function store_buy_entitlement(array $user, string $itemKey): array
{
    $item = store_item($itemKey);
    if (!$item || !in_array($item['kind'] ?? '', ['cosmetic', 'game', 'boss'], true)) {
        return ['ok' => false, 'error' => 'Dieser Artikel ist nicht verfügbar.'];
    }
    if (!empty($item['earned_only'])) {
        // Saison-Looks haben ein eigenes Zeitfenster und werden weder gekauft
        // noch über einen Boss-Sieg vergeben.
        if ((string)($item['season'] ?? '') !== '') {
            return ['ok' => false, 'error' => 'Diesen Saison-Look erhältst du nur über die Tages-Serie oder die Saison-Aktionen.'];
        }
        return ['ok' => false, 'error' => 'Diese Belohnung erhältst du nur über einen Boss-Sieg oder Erfolg.'];
    }
    if (!empty($item['set_only'])) {
        return ['ok' => false, 'error' => 'Dieses Teil gibt es nur im Set.'];
    }
    if (array_key_exists('is_active', $item) && !$item['is_active']) {
        return ['ok' => false, 'error' => 'Dieser Artikel ist derzeit nicht im Verkauf.'];
    }

    $level = store_user_level_by_id((int)$user['id']);
    if ($level < (int)($item['min_level'] ?? 1)) {
        return ['ok' => false, 'error' => 'Dafür brauchst du Level ' . (int)$item['min_level'] . '.'];
    }

    $userId = (int)$user['id'];
    $requiresKey = trim((string)($item['requires'] ?? ''));
    if ($requiresKey !== '' && !user_owns($userId, $requiresKey)) {
        $requiredItem = store_item($requiresKey);
        $requiredName = $requiredItem !== null ? (string)($requiredItem['name'] ?? $requiresKey) : $requiresKey;
        return ['ok' => false, 'error' => 'Dafür brauchst du zuerst: ' . $requiredName . '.'];
    }
    $accessError = store_game_look_access_error($userId, $item);
    if ($accessError !== null) return ['ok' => false, 'error' => $accessError];
    if (($item['kind'] ?? '') === 'boss' && !empty($item['game_id'])) {
        $bossGame = db_row('SELECT * FROM games WHERE id = ? AND is_active = 1', [(int)$item['game_id']]);
        if (!$bossGame) {
            return ['ok' => false, 'error' => 'Dieses Spiel ist nicht mehr verfügbar.'];
        }
        if (!store_game_unlocked($userId, $bossGame)) {
            return ['ok' => false, 'error' => 'Schalte zuerst das Premium-Spiel frei.'];
        }
    }
    if (user_owns($userId, $itemKey)) {
        return ['ok' => false, 'error' => 'Diesen Artikel besitzt du bereits.'];
    }
    // Einzelne Looks werden beim Kauf direkt angelegt. Ist die Kombination
    // unlesbar, bleibt der Look abgelegt und kann später mit einem passenden
    // Himmel angelegt werden. Dauerhafte Freischaltungen (Vitrine) werden nie
    // ausgerüstet.
    $visibilityError = ($item['kind'] ?? '') === 'cosmetic' && empty($item['no_equip'])
        ? store_flappy_visibility_error($userId, $item)
        : null;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $owned = $pdo->prepare('SELECT item_key FROM user_entitlements WHERE user_id = ? AND item_key = ? FOR UPDATE');
        $owned->execute([$userId, $itemKey]);
        if ($owned->fetch()) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Diesen Artikel besitzt du bereits.'];
        }

        $spent = spend_points($pdo, $userId, (int)$item['price'], (string)$item['name']);
        if (!$spent['ok']) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => (string)($spent['error'] ?? 'Kauf fehlgeschlagen.')];
        }

        $pdo->prepare(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
             VALUES (?, ?, ?, ?, NOW())'
        )->execute([$userId, $itemKey, (string)$item['kind'], (int)$item['price']]);

        if (($item['kind'] ?? '') === 'cosmetic' && empty($item['no_equip']) && $visibilityError === null) {
            store_equip_internal($pdo, $userId, $item);
        }

        $pdo->commit();
        store_clear_cache();
        $message = $item['name'] . ' freigeschaltet.';
        if ($visibilityError !== null) {
            $message .= ' Der Look bleibt abgelegt, weil er mit dem aktuellen Himmel zu schlecht sichtbar wäre.';
        }
        return ['ok' => true, 'message' => $message];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ((string)$e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'Diesen Artikel besitzt du bereits.'];
        }
        error_log('[GamingPlatform] store buy entitlement: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Kauf konnte nicht abgeschlossen werden.'];
    }
}

/**
 * Ein Set kaufen. Bereits besessene Teile werden angerechnet; alle übrigen
 * Teile werden in einer Transaktion freigeschaltet und direkt ausgerüstet.
 *
 * @return array{ok:bool,message?:string,error?:string,price?:int,saved?:int}
 */
function store_buy_set(array $user, string $setKey): array
{
    $set = store_set_item($setKey);
    if ($set === null || empty($set['is_active'])) {
        return ['ok' => false, 'error' => 'Dieses Set ist derzeit nicht verfügbar.'];
    }

    $userId = (int)$user['id'];
    if (store_user_level_by_id($userId) < (int)$set['min_level']) {
        return ['ok' => false, 'error' => 'Dafür brauchst du Level ' . (int)$set['min_level'] . '.'];
    }
    $accessError = store_game_look_access_error($userId, $set);
    if ($accessError !== null) return ['ok' => false, 'error' => $accessError];
    // Das Set wird beim Kauf direkt angelegt. Eine unlesbare Kombination darf
    // deshalb auch nicht über den Kauf in den Slot kommen.
    $visibilityError = store_set_visibility_error($userId, $set);
    if ($visibilityError !== null) return ['ok' => false, 'error' => $visibilityError];

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Gleiche Sperre wie beim Einzelkauf: Set und Einzelteile dürfen nicht
        // parallel doppelt abgerechnet werden.
        $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);

        $state = store_set_purchase_state($userId, $set);
        if ($state['all_owned']) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Du besitzt bereits alle Teile dieses Sets.'];
        }

        $missing = $state['missing'];
        $price = $state['price'];
        if ($price > 0) {
            $spent = spend_points($pdo, $userId, $price, 'Set: ' . (string)$set['name']);
            if (!$spent['ok']) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => (string)($spent['error'] ?? 'Kauf fehlgeschlagen.')];
            }
        }

        $insert = $pdo->prepare(
            'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
             VALUES (?, ?, "cosmetic", ?, NOW())'
        );
        foreach ($missing as $item) {
            // Der gezahlte Setpreis steht als eine Buchung im Ledger. Eine
            // künstliche Aufteilung auf die Einzelteile wird nirgends gelesen.
            $insert->execute([$userId, (string)$item['key'], 0]);
        }

        foreach ($set['items'] as $item) {
            store_equip_internal($pdo, $userId, $item);
        }

        $pdo->commit();
        store_clear_cache();

        // Bei exklusiven Sets gibt es keine Einzelpreise, gegen die sich sparen
        // ließe. Der Rabatt steckt schon im Setpreis und wird nicht behauptet.
        $saved = !empty($set['exclusive']) ? 0 : $state['saved'];
        $message = (string)$set['name'] . ' freigeschaltet.';
        if ($saved > 0) {
            $message = (string)$set['name'] . ' freigeschaltet – ' . nf($saved) . ' Punkte gespart.';
        }
        return ['ok' => true, 'message' => $message, 'price' => $price, 'saved' => $saved];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ((string)$e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'Ein Teil dieses Sets besitzt du bereits.'];
        }
        error_log('[GamingPlatform] store buy set: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Set konnte nicht freigeschaltet werden.'];
    }
}

/** Alle Teile eines bereits vollständigen Sets ausrüsten. */
function store_equip_set(array $user, string $setKey): array
{
    $set = store_set_item($setKey);
    if ($set === null) {
        return ['ok' => false, 'error' => 'Dieses Set ist nicht verfügbar.'];
    }

    $userId = (int)$user['id'];
    $accessError = store_game_look_access_error($userId, $set);
    if ($accessError !== null) return ['ok' => false, 'error' => $accessError];
    $state = store_set_purchase_state($userId, $set);
    if (!$state['all_owned']) {
        return ['ok' => false, 'error' => 'Dafür fehlen dir noch ' . count($state['missing']) . ' Teile des Sets.'];
    }
    $visibilityError = store_set_visibility_error($userId, $set);
    if ($visibilityError !== null) return ['ok' => false, 'error' => $visibilityError];

    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($set['items'] as $item) {
            store_equip_internal($pdo, $userId, $item);
        }
        $pdo->commit();
        store_clear_cache();
        return ['ok' => true, 'message' => (string)$set['name'] . ' angelegt.'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] store equip set: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Set konnte nicht angelegt werden.'];
    }
}

/** Alle Teile eines angelegten Sets in einem Schritt ablegen. */
function store_unequip_set(array $user, string $setKey): array
{
    $set = store_set_item($setKey);
    if ($set === null) {
        return ['ok' => false, 'error' => 'Dieses Set ist nicht verfügbar.'];
    }

    $userId = (int)$user['id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $removed = 0;
        $avatarRemoved = false;
        foreach ($set['items'] as $item) {
            $slot = game_cosmetic_slot_key($item);
            if ($slot === '') continue;
            // Nur die Teile dieses Sets ablegen; ein anderes Teil im Slot bleibt.
            $stmt = $pdo->prepare('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ? AND item_key = ?');
            $stmt->execute([$userId, $slot, (string)$item['key']]);
            if ($stmt->rowCount() > 0) {
                $removed++;
                if ($slot === 'avatar_color') $avatarRemoved = true;
            }
        }
        if ($removed === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Dieses Set ist gerade nicht angelegt.'];
        }
        // Wie beim Einzelnen: Ohne angelegte Avatarfarbe greift wieder der Standard.
        if ($avatarRemoved) {
            $pdo->prepare('UPDATE users SET avatar = "" WHERE id = ?')->execute([$userId]);
        }
        $pdo->commit();
        store_clear_cache();
        return ['ok' => true, 'message' => (string)$set['name'] . ' abgelegt.'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] store unequip set: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Set konnte nicht abgelegt werden.'];
    }
}

/** Tipp-Paket kaufen. */
function store_buy_consumable(array $user, string $itemKey): array
{
    $item = store_static_item($itemKey);
    if (!$item || ($item['kind'] ?? '') !== 'consumable') {
        return ['ok' => false, 'error' => 'Dieses Paket ist nicht verfügbar.'];
    }
    if (array_key_exists('is_active', $item) && !$item['is_active']) {
        return ['ok' => false, 'error' => 'Dieses Paket ist derzeit nicht im Verkauf.'];
    }
    if (store_user_level_by_id((int)$user['id']) < (int)($item['min_level'] ?? 1)) {
        return ['ok' => false, 'error' => 'Dafür brauchst du Level ' . (int)$item['min_level'] . '.'];
    }

    $userId = (int)$user['id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $spent = spend_points($pdo, $userId, (int)$item['price'], (string)$item['name']);
        if (!$spent['ok']) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => (string)($spent['error'] ?? 'Kauf fehlgeschlagen.')];
        }

        $pdo->prepare(
            'INSERT INTO user_consumables (user_id, item_key, quantity)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)'
        )->execute([$userId, (string)$item['item'], (int)$item['quantity']]);

        $pdo->commit();
        store_clear_cache();
        return ['ok' => true, 'message' => $item['name'] . ' gekauft.'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] store buy consumable: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Kauf konnte nicht abgeschlossen werden.'];
    }
}

/**
 * Flappy-Palette aus dem aktuellen Look und den Kandidaten-Teilen.
 * Kandidaten überschreiben ihren Slot; fehlende Slots bleiben Standard.
 */
function store_flappy_candidate_palette(int $userId, array $candidates): array
{
    $palette = game_cosmetic_default_palette('flappy');
    $equipped = store_equipped($userId);
    foreach (['bird', 'pipes', 'sky'] as $part) {
        $current = game_cosmetic_item((string)($equipped['flappy.' . $part] ?? ''));
        if ($current !== null) $palette = array_merge($palette, (array)($current['palette'] ?? []));
    }
    foreach ($candidates as $candidate) {
        if (is_array($candidate)) $palette = array_merge($palette, (array)($candidate['palette'] ?? []));
    }
    return $palette;
}

/**
 * Warnt vor einer Flappy-Kombination unter 3:1. null bedeutet: lesbar.
 * Geprüft wird der Look, der nach dem Ausrüsten sichtbar wäre.
 */
function store_flappy_visibility_error(int $userId, array $item): ?string
{
    if ((string)($item['game_key'] ?? '') !== 'flappy') return null;
    $slot = (string)($item['slot'] ?? '');
    if (!in_array($slot, ['bird', 'pipes', 'sky'], true)) return null;
    $visibility = game_flappy_visibility(store_flappy_candidate_palette($userId, [$item]));
    if ($visibility['ok']) return null;
    return match ($slot) {
        'bird' => 'Der Vogel wäre mit diesem Himmel zu schlecht sichtbar (unter 3:1).',
        'pipes' => 'Die Röhren wären mit diesem Himmel zu schlecht sichtbar (unter 3:1).',
        default => 'Vogel oder Röhren wären mit diesem Himmel zu schlecht sichtbar (unter 3:1).',
    };
}

/** Warnt, wenn Flappy-Teile eines Sets oder Pakets zu schlecht sichtbar wären; null = lesbar. */
function store_set_visibility_error(int $userId, array $set): ?string
{
    $flappyParts = [];
    foreach ((array)($set['items'] ?? []) as $item) {
        if ((string)($item['game_key'] ?? '') !== 'flappy') continue;
        if (!in_array((string)($item['slot'] ?? ''), ['bird', 'pipes', 'sky'], true)) continue;
        $flappyParts[] = $item;
    }
    if (!$flappyParts) return null;
    $visibility = game_flappy_visibility(store_flappy_candidate_palette($userId, $flappyParts));
    return $visibility['ok'] ? null : 'Dieses Set wäre auf dem Flattervogel-Himmel zu schlecht sichtbar (unter 3:1).';
}

/** Kosmetik ausrüsten. */
function store_equip_cosmetic(array $user, string $itemKey): array
{
    $item = store_static_item($itemKey);
    if (!$item || ($item['kind'] ?? '') !== 'cosmetic' || !empty($item['no_equip'])) {
        return ['ok' => false, 'error' => 'Dieser Artikel ist nicht ausrüstbar.'];
    }
    $userId = (int)$user['id'];
    if (!user_owns($userId, $itemKey)) {
        return ['ok' => false, 'error' => 'Diesen Artikel besitzt du nicht.'];
    }
    $accessError = store_game_look_access_error($userId, $item);
    if ($accessError !== null) return ['ok' => false, 'error' => $accessError];
    $visibilityError = store_flappy_visibility_error($userId, $item);
    if ($visibilityError !== null) return ['ok' => false, 'error' => $visibilityError];

    $pdo = db();
    $pdo->beginTransaction();
    try {
        store_equip_internal($pdo, $userId, $item);
        $pdo->commit();
        store_clear_cache();
        return ['ok' => true, 'message' => $item['name'] . ' ausgerüstet.'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] store equip: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Ausrüsten fehlgeschlagen.'];
    }
}

/** Einen Kosmetik-Slot leeren. */
function store_unequip_cosmetic(array $user, string $slot): array
{
    $valid = array_keys(store_profile_slots());
    $isGameSlot = preg_match('/^([a-z0-9-]+)\.([a-z0-9_]+)$/', $slot, $slotMatch) === 1;
    if ($isGameSlot) {
        $slotItem = null;
        foreach (game_cosmetic_items() as $candidate) {
            if ((string)($candidate['game_key'] ?? '') === $slotMatch[1]
                && (string)($candidate['slot'] ?? '') === $slotMatch[2]) {
                $slotItem = $candidate;
                break;
            }
        }
        if ($slotItem === null) return ['ok' => false, 'error' => 'Unbekannter Slot.'];
    } elseif (!in_array($slot, $valid, true)) {
        return ['ok' => false, 'error' => 'Unbekannter Slot.'];
    } else {
        // Rein freischaltende Slots (z. B. die Trophäen-Vitrine) werden nie ausgerüstet.
        $equippable = false;
        foreach (store_global_catalog() as $candidate) {
            if ((string)($candidate['kind'] ?? '') === 'cosmetic'
                && (string)($candidate['slot'] ?? '') === $slot
                && empty($candidate['no_equip'])) {
                $equippable = true;
                break;
            }
        }
        if (!$equippable) return ['ok' => false, 'error' => 'Unbekannter Slot.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ?')
            ->execute([(int)$user['id'], $slot]);
        if ($slot === 'avatar_color') {
            $pdo->prepare('UPDATE users SET avatar = "" WHERE id = ?')->execute([(int)$user['id']]);
        }
        $pdo->commit();
        store_clear_cache();
        return ['ok' => true, 'message' => 'Ausgerüstet entfernt.'];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'error' => 'Entfernen fehlgeschlagen.'];
    }
}

// ---------------------------------------------------------------- Gespeicherte Profil-Looks

/** Ist die Tabelle für die gespeicherten Looks eingerichtet? */
function store_profile_looks_ready(): bool
{
    return db_table_exists('user_profile_looks');
}

/** Ist die Tabelle für den vorherigen Look eingerichtet? */
function store_profile_look_previous_ready(): bool
{
    return db_table_exists('user_profile_look_previous');
}

/** Leerer Look mit allen Feldern eines gespeicherten Profil-Looks. */
function store_profile_look_empty(): array
{
    return [
        'avatar'           => '',
        'avatar_frame'     => '',
        'profile_theme'    => '',
        'profile_banner'   => '',
        'profile_decor'    => '',
        'title'            => '',
        'name_effect'      => '',
        'showcase'         => false,
        'showcase_game_id' => 0,
    ];
}

/** Look-Stand für Vergleiche normalisieren (Spiel nur bei sichtbarem Pin). */
function store_profile_look_normalize(array $look): array
{
    $out = store_profile_look_empty();
    $out['avatar'] = (string)($look['avatar'] ?? '');
    foreach (store_profile_look_cosmetic_slots() as $slot) {
        $out[$slot] = (string)($look[$slot] ?? '');
    }
    $out['showcase'] = !empty($look['showcase']);
    $out['showcase_game_id'] = $out['showcase'] ? max(0, (int)($look['showcase_game_id'] ?? 0)) : 0;
    return $out;
}

/** Zwei Look-Stände sichtbar gleich? */
function store_profile_look_same(array $a, array $b): bool
{
    return store_profile_look_normalize($a) === store_profile_look_normalize($b);
}

/** Datenbankzeile in die feste Look-Struktur umwandeln. */
function store_profile_look_row_data(array $row): array
{
    $out = store_profile_look_empty();
    $out['avatar'] = (string)($row['avatar'] ?? '');
    foreach (store_profile_look_cosmetic_slots() as $slot) {
        $out[$slot] = (string)($row[$slot] ?? '');
    }
    $out['showcase'] = (int)($row['showcase'] ?? 0) === 1;
    $out['showcase_game_id'] = max(0, (int)($row['showcase_game_id'] ?? 0));
    return $out;
}

/**
 * Ein einzelnes Look-Teil, wenn es im passenden Slot liegt und dem Nutzer gehört.
 *
 * @return array<string,mixed>|null
 */
function store_profile_look_item(int $userId, string $slot, string $itemKey): ?array
{
    if ($userId <= 0 || $itemKey === '') return null;
    if (!in_array($slot, store_profile_look_cosmetic_slots(), true) && $slot !== 'showcase') return null;
    $item = store_static_item($itemKey);
    if (!is_array($item) || ($item['kind'] ?? '') !== 'cosmetic') return null;
    if (store_is_game_cosmetic($item) || !empty($item['no_equip'])) return null;
    if ((string)($item['slot'] ?? '') !== $slot) return null;
    return user_owns($userId, $itemKey) ? $item : null;
}

/**
 * Look gegen aktuellen Besitz und Katalog prüfen.
 *
 * Nicht mehr besessene oder ungültige Teile werden verworfen, damit ein
 * angewendeter Look nie fremde oder nicht verfügbare Teile ausrüstet.
 */
function store_profile_look_resolve(int $userId, array $look): array
{
    $out = store_profile_look_empty();
    $avatar = (string)($look['avatar'] ?? '');
    if ($avatar !== '' && store_avatar_allowed($userId, $avatar)) {
        $out['avatar'] = $avatar;
    }
    foreach (store_profile_look_cosmetic_slots() as $slot) {
        $itemKey = (string)($look[$slot] ?? '');
        if ($itemKey !== '' && store_profile_look_item($userId, $slot, $itemKey) !== null) {
            $out[$slot] = $itemKey;
        }
    }
    $out['showcase'] = !empty($look['showcase'])
        && store_profile_look_item($userId, 'showcase', 'showcase_pin') !== null;
    if ($out['showcase']) {
        $gameId = max(0, (int)($look['showcase_game_id'] ?? 0));
        if ($gameId > 0 && db_val('SELECT 1 FROM games WHERE id = ? AND is_active = 1', [$gameId]) !== null) {
            $out['showcase_game_id'] = $gameId;
        }
    }
    return $out;
}

/** Aktuellen Look eines Nutzers als Snapshot lesen. */
function store_profile_look_snapshot(int $userId): array
{
    $snapshot = store_profile_look_empty();
    if ($userId <= 0) return $snapshot;
    $user = db_row('SELECT username, avatar FROM users WHERE id = ?', [$userId]);
    if ($user) {
        $avatar = avatar_resolved_preset($user);
        if ($avatar !== '' && store_avatar_allowed($userId, $avatar)) {
            $snapshot['avatar'] = $avatar;
        }
    }
    $equipped = store_equipped($userId);
    foreach (store_profile_look_cosmetic_slots() as $slot) {
        $itemKey = (string)($equipped[$slot] ?? '');
        if ($itemKey !== '' && store_profile_look_item($userId, $slot, $itemKey) !== null) {
            $snapshot[$slot] = $itemKey;
        }
    }
    $pin = store_profile_look_item($userId, 'showcase', 'showcase_pin');
    $snapshot['showcase'] = $pin !== null && (string)($equipped['showcase'] ?? '') === 'showcase_pin';
    // Die gewählte Lieblingsspiel-Auswahl auch bei abgelegtem Pin merken,
    // damit ein Zufalls-Look sie beim Anzeigen des Pins nicht zurücksetzt.
    $snapshot['showcase_game_id'] = store_showcase_game_id($userId);
    return $snapshot;
}

/** Alle gespeicherten Looks eines Nutzers, in fester Platz-Reihenfolge. */
function store_profile_looks(int $userId): array
{
    if ($userId <= 0 || !store_profile_looks_ready()) return [];
    $rows = [];
    foreach (dbq('SELECT * FROM user_profile_looks WHERE user_id = ?', [$userId])->fetchAll() as $row) {
        $rows[(string)$row['look_key']] = store_profile_look_row_data($row);
    }
    $out = [];
    foreach (array_keys(store_profile_look_slots()) as $lookKey) {
        if (isset($rows[$lookKey])) $out[$lookKey] = $rows[$lookKey];
    }
    return $out;
}

/** Einen gespeicherten Look lesen; null, wenn der Platz leer ist. */
function store_profile_look_get(int $userId, string $lookKey): ?array
{
    if ($userId <= 0 || !store_profile_looks_ready()) return null;
    if (!isset(store_profile_look_slots()[$lookKey])) return null;
    $row = db_row(
        'SELECT * FROM user_profile_looks WHERE user_id = ? AND look_key = ?',
        [$userId, $lookKey]
    );
    return $row ? store_profile_look_row_data($row) : null;
}

/** Vorherigen Look lesen; null, wenn kein Stand gemerkt ist. */
function store_profile_look_previous_get(int $userId): ?array
{
    if ($userId <= 0 || !store_profile_look_previous_ready()) return null;
    $row = db_row('SELECT * FROM user_profile_look_previous WHERE user_id = ?', [$userId]);
    return $row ? store_profile_look_row_data($row) : null;
}

/** Einen Look als vorherigen Stand merken; false ohne Tabelle oder bei Fehler. */
function store_profile_look_previous_set(int $userId, array $look): bool
{
    if ($userId <= 0 || !store_profile_look_previous_ready()) return false;
    $resolved = store_profile_look_resolve($userId, $look);
    // Auch bei abgelegtem Pin die gewählte Lieblingsspiel-Auswahl merken,
    // damit „Vorheriger Look“ den Stand vollständig wiederherstellt.
    $choice = max(0, (int)($look['showcase_game_id'] ?? 0));
    if ($choice > 0 && db_val('SELECT 1 FROM games WHERE id = ? AND is_active = 1', [$choice]) === null) {
        $choice = 0;
    }
    $gameId = $choice > 0 ? $choice : null;
    try {
        dbq(
            'INSERT INTO user_profile_look_previous
                (user_id, avatar, avatar_frame, profile_theme, profile_banner, profile_decor, `title`, name_effect, showcase, showcase_game_id, saved_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                avatar = VALUES(avatar), avatar_frame = VALUES(avatar_frame),
                profile_theme = VALUES(profile_theme), profile_banner = VALUES(profile_banner),
                profile_decor = VALUES(profile_decor),
                `title` = VALUES(`title`), name_effect = VALUES(name_effect),
                showcase = VALUES(showcase), showcase_game_id = VALUES(showcase_game_id),
                saved_at = NOW()',
            [
                $userId, $resolved['avatar'], $resolved['avatar_frame'], $resolved['profile_theme'],
                $resolved['profile_banner'], $resolved['profile_decor'], $resolved['title'],
                $resolved['name_effect'], $resolved['showcase'] ? 1 : 0, $gameId,
            ]
        );
        return true;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Vorherigen Profil-Look speichern: ' . $e->getMessage());
        return false;
    }
}

/** Aktuellen Look in einem der drei Plätze speichern (überschreibt ihn). */
function store_profile_look_save(int $userId, string $lookKey): array
{
    $lookKey = strtolower(trim($lookKey));
    $slots = store_profile_look_slots();
    if (!isset($slots[$lookKey])) {
        return ['ok' => false, 'error' => 'Diesen Look-Platz gibt es nicht.'];
    }
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Look konnte nicht gespeichert werden.'];
    }
    if (!store_profile_looks_ready()) {
        return ['ok' => false, 'error' => 'Die Look-Plätze sind noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }

    $look = store_profile_look_resolve($userId, store_profile_look_snapshot($userId));
    $gameId = $look['showcase_game_id'] > 0 ? $look['showcase_game_id'] : null;
    try {
        dbq(
            'INSERT INTO user_profile_looks
                (user_id, look_key, avatar, avatar_frame, profile_theme, profile_banner, profile_decor, `title`, name_effect, showcase, showcase_game_id, saved_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                avatar = VALUES(avatar), avatar_frame = VALUES(avatar_frame),
                profile_theme = VALUES(profile_theme), profile_banner = VALUES(profile_banner),
                profile_decor = VALUES(profile_decor),
                `title` = VALUES(`title`), name_effect = VALUES(name_effect),
                showcase = VALUES(showcase), showcase_game_id = VALUES(showcase_game_id),
                saved_at = NOW()',
            [
                $userId, $lookKey, $look['avatar'], $look['avatar_frame'], $look['profile_theme'],
                $look['profile_banner'], $look['profile_decor'], $look['title'],
                $look['name_effect'], $look['showcase'] ? 1 : 0, $gameId,
            ]
        );
        return [
            'ok' => true,
            'message' => 'Look „' . $slots[$lookKey]['label'] . '“ gespeichert.',
            'look' => $look,
        ];
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Profil-Look speichern: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Look konnte nicht gespeichert werden.'];
    }
}

/** Lieblingsspiel-Auswahl setzen; 0 stellt die automatische Auswahl wieder her. */
function store_profile_look_set_showcase_game(PDO $pdo, int $userId, int $gameId): void
{
    if ($gameId > 0) {
        $pdo->prepare(
            'INSERT INTO user_showcase (user_id, game_id, updated_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE game_id = VALUES(game_id), updated_at = NOW()'
        )->execute([$userId, $gameId]);
        return;
    }
    $pdo->prepare('DELETE FROM user_showcase WHERE user_id = ?')->execute([$userId]);
}

/**
 * Bereits geprüfte Look-Daten ausrüsten. Alle Teile werden in einer
 * Transaktion gesetzt; leere Slots werden dabei bewusst geleert.
 * Ein $gameChoiceOverride setzt die Lieblingsspiel-Auswahl auch bei
 * abgelegtem Pin (für „Vorheriger Look“).
 */
function store_profile_look_apply_data(int $userId, array $look, ?int $gameChoiceOverride = null): array
{
    $resolved = store_profile_look_resolve($userId, $look);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $deleteSlot = $pdo->prepare('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = ?');

        // Avatarfarbe: freie Presets stehen in users.avatar, gekaufte zusätzlich
        // als Avatar-Color-Entitlement in der Ausrüstung.
        $avatar = $resolved['avatar'];
        if ($avatar === '') {
            $pdo->prepare('UPDATE users SET avatar = "" WHERE id = ?')->execute([$userId]);
            $deleteSlot->execute([$userId, 'avatar_color']);
        } else {
            $avatarItem = store_avatar_item_for_value($avatar);
            if ($avatarItem !== null) {
                store_equip_internal($pdo, $userId, $avatarItem);
            } else {
                $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$avatar, $userId]);
                $deleteSlot->execute([$userId, 'avatar_color']);
            }
        }

        foreach (store_profile_look_cosmetic_slots() as $slot) {
            $itemKey = $resolved[$slot];
            $item = $itemKey !== '' ? store_profile_look_item($userId, $slot, $itemKey) : null;
            if ($item !== null) {
                store_equip_internal($pdo, $userId, $item);
            } else {
                $deleteSlot->execute([$userId, $slot]);
            }
        }

        if ($resolved['showcase']) {
            $pin = store_profile_look_item($userId, 'showcase', 'showcase_pin');
            if ($pin !== null) store_equip_internal($pdo, $userId, $pin);
            $gameChoice = $gameChoiceOverride !== null
                ? max(0, (int)$gameChoiceOverride)
                : (int)$resolved['showcase_game_id'];
            $validChoice = $gameChoice > 0
                && db_val('SELECT 1 FROM games WHERE id = ? AND is_active = 1', [$gameChoice]) !== null;
            store_profile_look_set_showcase_game($pdo, $userId, $validChoice ? $gameChoice : 0);
        } else {
            $deleteSlot->execute([$userId, 'showcase']);
            if ($gameChoiceOverride !== null) {
                $choice = max(0, (int)$gameChoiceOverride);
                $validChoice = $choice > 0
                    && db_val('SELECT 1 FROM games WHERE id = ? AND is_active = 1', [$choice]) !== null;
                store_profile_look_set_showcase_game($pdo, $userId, $validChoice ? $choice : 0);
            }
        }

        $pdo->commit();
        store_clear_cache();
        return ['ok' => true, 'look' => $resolved];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] Profil-Look anwenden: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Look konnte nicht angewendet werden.'];
    }
}

/**
 * Look anwenden und den bisherigen Stand als „vorherigen Look“ merken.
 * $alwaysRemember merkt den Stand auch ohne sichtbare Änderung, damit
 * „Vorheriger Look“ zwischen zwei Ständen tauschen kann.
 */
function store_profile_look_apply_with_history(int $userId, array $look, ?int $gameChoiceOverride = null, bool $alwaysRemember = false): array
{
    $current = store_profile_look_snapshot($userId);
    $result = store_profile_look_apply_data($userId, $look, $gameChoiceOverride);
    if (empty($result['ok'])) return $result;
    $applied = (array)($result['look'] ?? $look);
    if ($alwaysRemember || !store_profile_look_same($current, $applied)) {
        store_profile_look_previous_set($userId, $current);
    }
    return ['ok' => true, 'look' => $applied];
}

/** Einen gespeicherten Look erneut prüfen und ausrüsten. */
function store_profile_look_apply(int $userId, string $lookKey): array
{
    $lookKey = strtolower(trim($lookKey));
    $slots = store_profile_look_slots();
    if (!isset($slots[$lookKey])) {
        return ['ok' => false, 'error' => 'Diesen Look-Platz gibt es nicht.'];
    }
    if (!store_profile_looks_ready()) {
        return ['ok' => false, 'error' => 'Die Look-Plätze sind noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }
    $saved = store_profile_look_get($userId, $lookKey);
    if ($saved === null) {
        return ['ok' => false, 'error' => 'Für „' . $slots[$lookKey]['label'] . '“ ist noch kein Look gespeichert.'];
    }
    $result = store_profile_look_apply_with_history($userId, $saved);
    if (empty($result['ok'])) return $result;
    return [
        'ok' => true,
        'message' => 'Look „' . $slots[$lookKey]['label'] . '“ angewendet.',
        'look' => $result['look'],
    ];
}

/**
 * Den zuletzt gemerkten Look wiederherstellen und den bisherigen Stand
 * als neuen „vorherigen Look“ merken (ein Klick nimmt den Wechsel zurück).
 */
function store_profile_look_restore_previous(int $userId): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Vorheriger Look konnte nicht wiederhergestellt werden.'];
    }
    if (!store_profile_looks_ready() || !store_profile_look_previous_ready()) {
        return ['ok' => false, 'error' => 'Die Look-Plätze sind noch nicht eingerichtet. Bitte den Administrator informieren.'];
    }
    $previous = store_profile_look_previous_get($userId);
    if ($previous === null) {
        return ['ok' => false, 'error' => 'Es gibt noch keinen vorherigen Look.'];
    }
    // Auch die bei abgelegtem Pin gemerkte Spielauswahl wiederherstellen und
    // den verlassenen Stand immer als neuen vorherigen Look merken.
    $previousChoice = max(0, (int)($previous['showcase_game_id'] ?? 0));
    $result = store_profile_look_apply_with_history($userId, $previous, $previousChoice, true);
    if (empty($result['ok'])) return $result;
    return [
        'ok' => true,
        'message' => 'Vorheriger Look wiederhergestellt.',
        'look' => $result['look'],
    ];
}

/**
 * Zufälliges Teil aus den Optionen wählen; die aktuelle Auswahl wird
 * ausgelassen, wenn es eine Alternative gibt.
 *
 * @param list<string> $options
 */
function store_profile_look_choose(array $options, string $current, callable $pick): string
{
    $options = array_values(array_unique(array_map('strval', $options)));
    if ($options === []) return '';
    if (count($options) > 1 && $current !== '' && in_array($current, $options, true)) {
        $withoutCurrent = array_values(array_filter(
            $options,
            static fn(string $option): bool => $option !== $current
        ));
        if ($withoutCurrent !== []) $options = $withoutCurrent;
    }
    $choice = (string)$pick($options);
    return in_array($choice, $options, true) ? $choice : $options[0];
}

/**
 * Zufalls-Look aus freien und eigenen Profil-Teilen mischen und ausrüsten.
 *
 * Der optionale Wähler bekommt die Kandidatenliste und liefert einen Wert
 * daraus; ohne ihn entscheidet random_int(). Gespeicherte Looks bleiben
 * unverändert.
 */
function store_profile_look_random(int $userId, ?callable $pick = null): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Zufalls-Look konnte nicht angewendet werden.'];
    }
    $picker = $pick ?? static fn(array $options): string => (string)$options[random_int(0, count($options) - 1)];
    $current = store_profile_look_snapshot($userId);
    $look = store_profile_look_empty();

    $avatarOptions = store_available_avatars($userId);
    if ($avatarOptions === []) $avatarOptions = [''];
    $look['avatar'] = store_profile_look_choose($avatarOptions, $current['avatar'], $picker);

    $availableBySlot = [];
    foreach (array_keys(store_owned($userId, 'cosmetic')) as $ownedKey) {
        $item = store_static_item((string)$ownedKey);
        if (!is_array($item) || ($item['kind'] ?? '') !== 'cosmetic') continue;
        if (store_is_game_cosmetic($item) || !empty($item['no_equip'])) continue;
        $slot = (string)($item['slot'] ?? '');
        if (!in_array($slot, store_profile_look_cosmetic_slots(), true)) continue;
        $availableBySlot[$slot][] = (string)$ownedKey;
    }
    foreach (store_profile_look_cosmetic_slots() as $slot) {
        $look[$slot] = store_profile_look_choose(
            $availableBySlot[$slot] ?? [],
            (string)$current[$slot],
            $picker
        );
    }

    if (store_profile_look_item($userId, 'showcase', 'showcase_pin') !== null) {
        $currentPin = $current['showcase'] ? '1' : '0';
        $look['showcase'] = store_profile_look_choose(['0', '1'], $currentPin, $picker) === '1';
        $look['showcase_game_id'] = $look['showcase'] ? (int)$current['showcase_game_id'] : 0;
    }

    $result = store_profile_look_apply_with_history($userId, $look);
    if (empty($result['ok'])) return $result;
    return [
        'ok' => true,
        'message' => 'Zufalls-Look angewendet.',
        'look' => $result['look'],
    ];
}

// ---------------------------------------------------------------- Zugriffsgates

function store_game_unlocked(int $userId, array $game): bool
{
    if (empty($game['is_premium'])) return true;
    if ($userId <= 0) return false;
    return user_owns($userId, store_game_item_key($game, false));
}

function store_boss_unlocked(int $userId, array $game): bool
{
    if (!store_game_supports_boss($game) || $userId <= 0) return false;
    // Der Kauf bleibt gültig, auch wenn der Boss später aus dem Verkauf geht.
    return user_owns($userId, store_game_item_key($game, true));
}

/**
 * Zugriff auf Spielseite oder Spielsession.
 *
 * Für Boss-Runden zählt nur die Boss-Berechtigung. Für normale Runden gilt die
 * Spielfreischaltung; die Spielseite darf zusätzlich ein Boss-Besitzer öffnen,
 * damit sein Kauf nach einer Premium-Umstellung nutzbar bleibt.
 */
function store_game_access_allowed(int $userId, array $game, ?string $difficulty = null): bool
{
    if ($difficulty === 'boss') return store_boss_unlocked($userId, $game);
    if (store_game_unlocked($userId, $game)) return true;
    return $difficulty === null && store_boss_unlocked($userId, $game);
}

/**
 * Vor dem Laden einer Spielseite aufrufen. Bei fehlender Freischaltung wird
 * eine Paywall mit Kaufbutton gerendert und das Skript beendet.
 */
function store_require_game_access(array $game): void
{
    if (empty($game['is_premium'])) return;

    $user = current_user();
    if ($user && store_game_access_allowed((int)$user['id'], $game)) return;

    $item = store_game_item($game, false);
    $level = $user ? store_user_level_by_id((int)$user['id']) : 0;
    $requiredLevel = (int)($item['min_level'] ?? 1);
    $levelMissing = $item !== null && $level < $requiredLevel;
    $balance = $user ? user_points_balance((int)$user['id']) : 0;
    $missingPoints = $item !== null ? max(0, (int)$item['price'] - $balance) : 0;
    $blocked = $levelMissing || $missingPoints > 0;
    // Aus der Tages-Challenge heraus soll der Kauf dorthin zurückführen.
    $dailyTarget = ($_GET['daily'] ?? '') === '1' && daily_config((string)$game['game_key']) !== null;

    page_header(['title' => (string)$game['name'] . ' – Premium | ' . APP_NAME, 'nav' => 'games']);
    ?>
    <main>
      <div class="container section">
        <div class="card game-paywall">
          <div class="game-paywall-icon" aria-hidden="true"><?= game_art((string)$game['cover_key']) ?></div>
          <span class="badge badge-ach"><?= icon('lock', 11) ?> Premium-Spiel</span>
          <h1><?= e((string)$game['name']) ?></h1>
          <p class="text-muted"><?= e((string)$game['description']) ?></p>
          <?php if ($item): ?>
            <div class="paywall-price">
              <strong><?= nf((int)$item['price']) ?> Punkte</strong>
              <span>ab Level <?= $requiredLevel ?></span>
            </div>
          <?php endif; ?>
          <?php if ($user): ?>
            <p class="text-muted" style="font-size:.9rem;">
              Dein Guthaben: <strong><?= nf($balance) ?> Punkte</strong>
              · Dein Level: <strong><?= $level ?></strong>
            </p>
            <?php if (!$item): ?>
              <p class="text-muted">Dieses Premium-Spiel ist derzeit nicht im Shop verfügbar. Bitte versuche es später erneut.</p>
            <?php elseif ($levelMissing): ?>
              <p class="alert alert-warning game-paywall-note">
                <?= icon('lock', 13) ?> Du brauchst <strong>Level <?= $requiredLevel ?></strong>.
                Dir <?= ($requiredLevel - $level) === 1 ? 'fehlt' : 'fehlen' ?> noch <strong><?= $requiredLevel - $level ?> Level</strong> –
                XP sammelst du in jeder gewerteten Runde, zum Beispiel in den
                <a href="<?= url('games.php') ?>">freien Spielen</a>.
              </p>
            <?php elseif ($missingPoints > 0): ?>
              <p class="alert alert-info game-paywall-note">
                Dir <?= $missingPoints === 1 ? 'fehlt' : 'fehlen' ?> noch <strong><?= nf($missingPoints) ?> <?= $missingPoints === 1 ? 'Punkt' : 'Punkte' ?></strong> für die Freischaltung.
              </p>
            <?php endif; ?>
            <?php if ($item): ?>
            <form method="post" action="<?= url('shop.php') ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="buy">
              <input type="hidden" name="item" value="<?= e((string)$item['key']) ?>">
              <input type="hidden" name="next" value="<?= $dailyTarget ? 'daily' : 'game' ?>">
              <button class="btn btn-primary" type="submit" <?= $blocked ? 'disabled' : '' ?>>
                <?= $levelMissing
                    ? 'Ab Level ' . $requiredLevel . ' freischalten'
                    : ($missingPoints > 0 ? 'Zu wenig Punkte' : 'Für ' . nf((int)$item['price']) . ' Punkte freischalten') ?>
              </button>
            </form>
            <?php endif; ?>
          <?php else: ?>
            <a class="btn btn-primary" href="<?= url_with_redirect('login.php', game_path((string)$game['game_key'])) ?>">Anmelden &amp; freischalten</a>
            <a class="btn btn-ghost" href="<?= url_with_redirect('register.php', game_path((string)$game['game_key'])) ?>">Registrieren &amp; freischalten</a>
          <?php endif; ?>
          <?php
          $shopGamesUrl = 'shop.php?tab=games';
          if ($dailyTarget) $shopGamesUrl .= '&daily=1&game=' . rawurlencode((string)$game['game_key']);
          ?>
          <a class="btn btn-ghost" href="<?= url($shopGamesUrl) ?>">Zum Punkte-Shop</a>
        </div>
      </div>
    </main>
    <?php
    page_footer();
    exit;
}

/** CSS-Klasse eines ausgerüsteten Kosmetik-Items (nur Katalog, nie Nutzereingabe). */
function store_cosmetic_class(string $itemKey, string $field = 'css_class'): string
{
    $item = store_static_item($itemKey);
    return is_array($item) ? (string)($item[$field] ?? '') : '';
}

/** Anzeigetext eines ausgerüsteten Titels. */
function store_title_text(string $itemKey): string
{
    $item = store_static_item($itemKey);
    return is_array($item) ? (string)($item['title_text'] ?? '') : '';
}

/** CSS-Klasse des Nameneffekts aus einer Spielerzeile (nur Katalogwerte). */
function store_name_effect_class(?array $user): string
{
    $class = trim((string)($user['name_effect'] ?? ''));
    return preg_match('/^name-effect-[a-z0-9-]+$/', $class) === 1 ? $class : '';
}

/** Spielername mit ausgerüstetem Namenseffekt, sicher escaped. */
function store_user_name_html(?array $user): string
{
    $name = (string)($user['username'] ?? '?');
    $class = store_name_effect_class($user);
    return $class !== ''
        ? '<span class="' . e($class) . '">' . e($name) . '</span>'
        : e($name);
}

/** Titel-Chip eines Spielers; leer ohne Titel. */
function store_user_title_html(?array $user): string
{
    $title = trim((string)($user['title'] ?? ''));
    return $title !== '' ? '<span class="user-title">' . e($title) . '</span>' : '';
}

/**
 * Ergänzt Spielerzeilen (z. B. Ranglisten) um `title` und `name_effect`.
 * Die ID-Spalte ist standardmäßig `id`; die Tagesrangliste nutzt `user_id`.
 *
 * @param array<int,array<string,mixed>> $rows
 */
function store_attach_name_cosmetics(array &$rows, string $idKey = 'id'): void
{
    if (!$rows) return;
    $ids = [];
    foreach ($rows as $row) {
        if (isset($row[$idKey])) $ids[] = (int)$row[$idKey];
    }
    $cosmetics = store_name_cosmetics_for_users($ids);
    foreach ($rows as &$row) {
        $hit = $cosmetics[(int)($row[$idKey] ?? 0)] ?? ['title' => '', 'name_effect' => ''];
        $row['title'] = (string)($hit['title'] ?? '');
        $row['name_effect'] = (string)($hit['name_effect'] ?? '');
    }
    unset($row);
}
