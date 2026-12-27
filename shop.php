<?php
/** Punkte-Shop: Kosmetik, Tipp-Pakete, Premium-Spiele und Boss-Modi. */
require_once __DIR__ . '/includes/init.php';
require_login();

$user = current_user();
$userId = (int)$user['id'];
$notice = '';
$error = '';

// ---------------------------------------------------------------- POST-Aktionen
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $_SESSION['store_flash'] = [
            'type' => 'error',
            'message' => 'Deine Sitzung ist abgelaufen. Bitte lade den Shop neu und versuche es erneut.',
        ];
        redirect('shop.php');
    }
    $action = (string)($_POST['action'] ?? '');
    $itemKey = trim((string)($_POST['item'] ?? ''));
    $item = store_item($itemKey);
    // Nach dem Kauf muss der Tab geöffnet werden, in dem die Karte tatsächlich
    // liegt; sonst zeigt der #item-Anker auf die falsche Seite.
    $itemTab = [
        'cosmetic'   => 'style',
        'consumable' => 'hints',
        'game'       => 'games',
        'boss'       => 'boss',
    ][(string)($item['kind'] ?? '')] ?? 'style';
    if ($item !== null && store_is_game_cosmetic($item)) $itemTab = 'looks';

    if ($action === 'buy_set' || $action === 'equip_set' || $action === 'unequip_set') {
        $result = $action === 'buy_set'
            ? store_buy_set($user, $itemKey)
            : ($action === 'equip_set' ? store_equip_set($user, $itemKey) : store_unequip_set($user, $itemKey));
        $_SESSION['store_flash'] = [
            'type'    => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Aktion fehlgeschlagen.'),
        ];
        $setItem = store_set_item($itemKey);
        $setGame = (string)($setItem['game_key'] ?? '');
        redirect('shop.php?tab=' . ($setGame !== '' ? 'looks' : 'style')
            . ($setGame !== '' ? '&game=' . rawurlencode($setGame) : '')
            . '&focus=set#set-' . rawurlencode($itemKey));
    }

    if ($action === 'buy' && $item !== null) {
        $result = (($item['kind'] ?? '') === 'consumable')
            ? store_buy_consumable($user, $itemKey)
            : store_buy_entitlement($user, $itemKey);

        $_SESSION['store_flash'] = [
            'type'    => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Aktion fehlgeschlagen.'),
        ];

        // Set-exklusive Teile haben keine eigene Karte; der Anker zeigt auf ihr Set.
        if (!empty($item['set_only'])) {
            foreach (store_set_catalog() as $setKey => $setDef) {
                if (in_array($itemKey, (array)($setDef['items'] ?? []), true)) {
                    redirect('shop.php?tab=style#set-' . rawurlencode((string)$setKey));
                }
            }
        }

        $next = (string)($_POST['next'] ?? '');
        if (!empty($result['ok']) && !empty($item['game_key'])) {
            if ($next === 'daily' && daily_config((string)$item['game_key']) !== null) {
                redirect('daily.php?game=' . rawurlencode((string)$item['game_key']) . '&unlocked=1');
            }
            if ($next === 'game') {
                // redirect() setzt BASE_URL davor; game_url() wäre hier bereits absolut.
                redirect(game_path((string)$item['game_key']));
            }
        }
        $gameQuery = !empty($item['game_key']) ? '&game=' . rawurlencode((string)$item['game_key']) : '';
        redirect('shop.php?tab=' . $itemTab . $gameQuery . '#item-' . rawurlencode($itemKey));
    }

    if ($action === 'equip' && $item !== null) {
        $result = store_equip_cosmetic($user, $itemKey);
        $_SESSION['store_flash'] = [
            'type' => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Ausrüsten fehlgeschlagen.'),
        ];
        $gameQuery = !empty($item['game_key']) ? '&game=' . rawurlencode((string)$item['game_key']) : '';
        redirect('shop.php?tab=' . $itemTab . $gameQuery . '#' . ((string)($item['slot'] ?? '') === 'avatar_color' ? 'style' : 'item-' . rawurlencode($itemKey)));
    }

    if ($action === 'unequip') {
        $slot = (string)($_POST['slot'] ?? '');
        $result = store_unequip_cosmetic($user, $slot);
        $_SESSION['store_flash'] = [
            'type' => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Entfernen fehlgeschlagen.'),
        ];
        $slotIsGame = str_contains($slot, '.');
        $slotGame = $slotIsGame ? explode('.', $slot, 2)[0] : '';
        redirect('shop.php?tab=' . ($slotIsGame ? 'looks' : 'style')
            . ($slotGame !== '' ? '&game=' . rawurlencode($slotGame) : '')
            . ($slotIsGame ? '#look-' . rawurlencode($slotGame) : '#style'));
    }

    $_SESSION['store_flash'] = ['type' => 'error', 'message' => 'Unbekannte Shop-Aktion.'];
    redirect('shop.php');
}

if (!empty($_SESSION['store_flash'])) {
    $flash = $_SESSION['store_flash'];
    unset($_SESSION['store_flash']);
    if (($flash['type'] ?? '') === 'success') $notice = (string)($flash['message'] ?? '');
    else $error = (string)($flash['message'] ?? '');
}

// Saison-Looks: verdiente Sets nachtragen, bevor der Besitz gelesen wird.
$requestedTab = (string)($_GET['tab'] ?? 'style');
$seasonUnlockItems = in_array($requestedTab, ['style', 'looks'], true)
    ? game_season_sync($userId)
    : [];
if ($seasonUnlockItems && $notice === '' && $error === '') {
    $notice = game_season_unlock_message($seasonUnlockItems);
}

$owned = store_owned($userId);
// Alle nicht käuflichen Belohnungen: Profil-Extras und verdiente Spiel-Looks.
$earnedCosmetics = store_all_earned_cosmetics();
$catalog = store_all_catalog();
// Admin-deaktivierte Artikel verschwinden aus dem Verkauf, bleiben aber für
// Besitzer sichtbar und nutzbar.
$catalog = array_filter($catalog, static function (array $item) use ($owned): bool {
    if (($item['is_active'] ?? true)) return true;
    return isset($owned[(string)($item['key'] ?? '')]);
});
// Verdiente Boss-Kosmetik erscheint im eigenen Belohnungsbereich, nicht im
// normalen Verkaufsraster und nicht in den Set-Karten.
$catalog = array_filter($catalog, static fn(array $item): bool => empty($item['earned_only']));
// Set-exklusive Teile (set_only) zeigen nur ihre Set-Karte, nie eine Einzelkarte.
$catalog = array_filter($catalog, static fn(array $item): bool => empty($item['set_only']));
$equipped = store_equipped($userId);
if ($userId > 0 && game_flappy_repair_equipped($userId, $equipped)) {
    $equipped = store_equipped($userId);
}
$balance = user_points_balance($userId);
$lifetime = (int)$user['total_points'];
$level = store_user_level_by_id($userId);
$hintCount = store_consumable_quantity($userId, 'hint');

$tab = (string)($_GET['tab'] ?? 'style');
if (!in_array($tab, ['style', 'looks', 'hints', 'games', 'boss'], true)) $tab = 'style';
// Nach einer Set-Aktion setzt ein Skript den Fokus auf die Karte.
$focusSet = ($_GET['focus'] ?? '') === 'set';

// Aus der Tages-Challenge heraus zum passenden Spiel zurückleiten.
$returnDaily = '';
if ($tab === 'games' && ($_GET['daily'] ?? '') === '1') {
    $candidate = trim((string)($_GET['game'] ?? ''));
    if ($candidate !== '' && daily_config($candidate) !== null) $returnDaily = $candidate;
}

$sets = store_active_sets();

// Spiel-Looks: nur aktive Spiele, getrennt nach Set, Einzelteilen und
// verdienten Belohnungen. Der globale Style-Tab bleibt unverändert.
$activeGameKeys = store_active_game_keys();
// Looks inaktiver Spiele bleiben aus der Belohnungsliste heraus.
$earnedCosmetics = array_filter($earnedCosmetics, static function (array $item) use ($activeGameKeys): bool {
    $gameKey = (string)($item['game_key'] ?? '');
    return $gameKey === '' || in_array($gameKey, $activeGameKeys, true);
});
$allEarnedCosmetics = $earnedCosmetics;

// Verdiente Belohnungen nach Spiel und Art filtern. Die Auswahl kommt aus dem
// Katalog; unbekannte Parameter fallen auf "Alle" zurück.
$rewardTypeLabels = shop_reward_type_labels();
$rewardGames = [];
$presentRewardTypes = [];
$hasProfileRewards = false;
foreach ($allEarnedCosmetics as $rewardItem) {
    $rewardGameKey = (string)($rewardItem['game_key'] ?? '');
    if ($rewardGameKey === '') {
        $hasProfileRewards = true;
    } else {
        $rewardGames[$rewardGameKey] = (string)(game_cosmetic_games()[$rewardGameKey]['name'] ?? $rewardGameKey);
    }
    $presentRewardTypes[shop_reward_type($rewardItem)] = true;
}
asort($rewardGames, SORT_NATURAL | SORT_FLAG_CASE);
if ($hasProfileRewards) $rewardGames['profile'] = 'Profil & Extras';
$rewardTypes = array_intersect_key($rewardTypeLabels, $presentRewardTypes);

$rewardGame = is_string($_GET['reward_game'] ?? null) ? trim((string)$_GET['reward_game']) : '';
if ($rewardGame !== '' && !isset($rewardGames[$rewardGame])) $rewardGame = '';
$rewardType = is_string($_GET['reward_type'] ?? null) ? trim((string)$_GET['reward_type']) : '';
if ($rewardType !== '' && !isset($rewardTypes[$rewardType])) $rewardType = '';
$rewardFiltered = $rewardGame !== '' || $rewardType !== '';
if ($rewardFiltered) {
    $earnedCosmetics = array_filter($earnedCosmetics, static function (array $item) use ($rewardGame, $rewardType): bool {
        $gameKey = (string)($item['game_key'] ?? '');
        if ($rewardGame === 'profile') {
            if ($gameKey !== '') return false;
        } elseif ($rewardGame !== '' && $gameKey !== $rewardGame) {
            return false;
        }
        return $rewardType === '' || shop_reward_type($item) === $rewardType;
    });
}
$lookGames = [];
foreach (game_cosmetic_games() as $gameKey => $gameInfo) {
    if (!in_array($gameKey, $activeGameKeys, true)) continue;
    $lookItems = array_filter(
        game_cosmetic_items_for_game($gameKey, false),
        static function (array $item) use ($owned): bool {
            if (($item['is_active'] ?? true)) return true;
            return isset($owned[(string)($item['key'] ?? '')]);
        }
    );
    $lookEarned = game_cosmetic_earned_items($gameKey);
    $lookSets = store_active_game_sets($gameKey);
    if (!$lookItems && !$lookEarned && !$lookSets) continue;
    $gameInfo['items'] = $lookItems;
    $gameInfo['earned'] = $lookEarned;
    $gameInfo['sets'] = $lookSets;
    $gameInfo['access_error'] = store_game_look_access_error($userId, ['kind' => 'cosmetic', 'game_key' => $gameKey]);
    $lookGames[$gameKey] = $gameInfo;
}
// Ein Spiel öffnen statt alle 16 Listen untereinander zu zeigen.
$lookGameParam = is_string($_GET['game'] ?? null) ? trim($_GET['game']) : '';
$lookGame = isset($lookGames[$lookGameParam]) ? $lookGameParam : '';

// Saison-Sets: die laufende Saison mit Fortschritt, kommende mit Startdatum.
// Bereits verdiente Sets bleiben dauerhaft freigeschaltet. Die Karten werden
// nur für den Looks-Überblick gebaut, damit andere Tabs keine Fortschritts-
// abfragen auslösen.
$seasonCards = [];
if ($tab === 'looks' && $lookGame === '') {
    $seasonToday = daily_today();
    $seasonCurrent = game_season_current($seasonToday);
    foreach (game_season_definitions() as $seasonKey => $seasonDef) {
        $seasonWindow = game_season_next_window((string)$seasonKey, $seasonToday);
        if ($seasonWindow === null) continue;
        $seasonIsCurrent = $seasonCurrent !== null
            && (string)$seasonCurrent['season']['key'] === (string)$seasonKey
            && (string)$seasonCurrent['window']['start'] === (string)$seasonWindow['start'];
        $seasonOwnedCount = 0;
        foreach ((array)$seasonDef['items'] as $seasonLookKey) {
            if (isset($owned[(string)$seasonLookKey])) $seasonOwnedCount++;
        }
        $seasonAllOwned = $seasonOwnedCount >= count((array)$seasonDef['items']);
        $seasonCards[(string)$seasonKey] = [
            'season'       => $seasonDef,
            'window'       => $seasonWindow,
            'current'      => $seasonIsCurrent,
            'owned'        => $seasonAllOwned,
            'owned_count'  => $seasonOwnedCount,
            'progress'     => $seasonIsCurrent && !$seasonAllOwned
                ? game_season_progress_for_window($userId, $seasonWindow, $seasonToday)
                : null,
            'status'       => $seasonAllOwned ? 'owned' : ($seasonIsCurrent ? 'active' : 'upcoming'),
        ];
    }
}

$groups = [
    'style' => array_filter($catalog, fn($i) => ($i['kind'] ?? '') === 'cosmetic'),
    'hints' => array_filter($catalog, fn($i) => ($i['kind'] ?? '') === 'consumable'),
    'games' => array_filter($catalog, fn($i) => ($i['kind'] ?? '') === 'game'),
    'boss'  => array_filter($catalog, fn($i) => ($i['kind'] ?? '') === 'boss'),
];

// Kosmetik nach Slot gruppieren, damit Farben, Rahmen, Themes usw. nicht
// durcheinander in einem Raster stehen. Innerhalb einer Gruppe nach Preis.
$sections = ['' => $groups[$tab]];
if ($tab === 'style') {
    $slotLabels = array_map(
        static fn(array $slot): string => (string)$slot['shop_label'],
        store_profile_slots()
    );
    $bySlot = [];
    $other = [];
    foreach ($groups['style'] as $item) {
        $slot = (string)($item['slot'] ?? '');
        if (isset($slotLabels[$slot])) $bySlot[$slot][] = $item;
        else $other[] = $item;
    }
    $sections = [];
    foreach ($slotLabels as $slot => $label) {
        if (empty($bySlot[$slot])) continue;
        $slotItems = $bySlot[$slot];
        usort($slotItems, static fn(array $a, array $b): int =>
            [(int)$a['price'], (string)$a['name']] <=> [(int)$b['price'], (string)$b['name']]);
        $sections[$label] = $slotItems;
    }
    if ($other) $sections['Weitere'] = $other;
}

function shop_is_equipped(array $item, array $equipped): bool
{
    $slot = game_cosmetic_slot_key($item);
    return $slot !== '' && (($equipped[$slot] ?? '') === ($item['key'] ?? ''));
}

/** Art einer verdienten Belohnung: Titel, Rahmen, ... oder Spiel-Look. */
function shop_reward_type(array $item): string
{
    if ((string)($item['game_key'] ?? '') !== '') return 'game';
    $slot = (string)($item['slot'] ?? '');
    foreach (store_profile_slots() as $slotKey => $slotDef) {
        if ($slotKey === $slot && ($slotDef['reward_type'] ?? '') !== '') {
            return (string)$slotDef['reward_type'];
        }
    }
    return 'other';
}

/** Anzeigenamen der Belohnungsarten in der Reihenfolge der Slot-Registry. */
function shop_reward_type_labels(): array
{
    $labels = [];
    foreach (store_profile_slots() as $slotDef) {
        $type = (string)($slotDef['reward_type'] ?? '');
        if ($type !== '' && !isset($labels[$type])) $labels[$type] = (string)$slotDef['reward_label'];
    }
    $labels['game'] = 'Spiel-Look';
    $labels['other'] = 'Sonstiges';
    return $labels;
}

/** Sind alle Teile des Sets gerade angelegt? */
function shop_set_is_equipped(array $set, array $equipped): bool
{
    $items = (array)($set['items'] ?? []);
    if (!$items) return false;
    foreach ($items as $item) {
        if (!shop_is_equipped((array)$item, $equipped)) return false;
    }
    return true;
}

/** URL der Stack-Anprobe mit Block- und Himmel-Schlüssel (leer = Standard). */
function shop_look_try_url(string $blocksKey, string $skyKey): string
{
    return url('shop.php') . '?tab=looks&game=stack&try_blocks=' . rawurlencode($blocksKey)
        . '&try_sky=' . rawurlencode($skyKey) . '#anprobe';
}

/** „Anprobe“-Link einer Stack-Look-Karte; der andere Slot bleibt ausgewählt. */
function shop_look_try_link(array $item, array $current): string
{
    $slot = (string)($item['slot'] ?? '');
    if ($slot !== 'blocks' && $slot !== 'sky') return '';
    $key = (string)($item['key'] ?? '');
    $blocksKey = $slot === 'blocks' ? $key : (string)($current['blocks'] ?? '');
    $skyKey = $slot === 'sky' ? $key : (string)($current['sky'] ?? '');
    return '<a class="btn btn-ghost btn-sm looks-try-link" href="' . e(shop_look_try_url($blocksKey, $skyKey)) . '"'
        . ' data-try-slot="' . e($slot) . '" data-try-item="' . e($key) . '"'
        . ' aria-label="Anprobe: ' . e((string)($item['name'] ?? '')) . '">Anprobe</a>';
}

/**
 * Eine Set-Karte.
 *
 * Die Teileliste startet zugeklappt. Dadurch bleibt jede Karte kurz, und die
 * Seite wächst nicht mit jedem neuen Set. Der Kauf- und Ausrüstweg bleibt
 * unverändert: ein Formular mit dem Set-Schlüssel.
 */
function shop_set_card(array $set, int $userId, array $equipped, int $level, int $balance, bool $focusSet, bool $gameLocked, bool $hasFlash): string
{
    $setKey = (string)($set['key'] ?? '');
    if ($setKey === '') return '';

    $setState = store_set_purchase_state($userId, $set);
    $setEquipped = shop_set_is_equipped($set, $equipped);
    $ownedParts = $setState['owned'];
    $ownedCount = count($ownedParts);
    $partCount = count((array)$set['items']);
    $allOwned = $setState['all_owned'];
    $effectivePrice = (int)$setState['price'];
    // Exklusive Sets haben keine Einzelpreise; dort wird kein Rabatt behauptet.
    $savedNow = !empty($set['exclusive']) ? 0 : (int)$setState['saved'];
    $setLocked = $level < (int)$set['min_level'];
    $setTooPoor = !$allOwned && $balance < $effectivePrice;
    $visualKey = str_starts_with($setKey, 'set_') ? substr($setKey, 4) : $setKey;
    $tryLink = '';
    if ((string)($set['game_key'] ?? '') === 'stack') {
        $tryBlocks = '';
        $trySky = '';
        foreach ((array)($set['items'] ?? []) as $setPart) {
            $partSlot = (string)($setPart['slot'] ?? '');
            if ($partSlot === 'blocks') $tryBlocks = (string)($setPart['key'] ?? '');
            elseif ($partSlot === 'sky') $trySky = (string)($setPart['key'] ?? '');
        }
        if ($tryBlocks !== '' || $trySky !== '') {
            $tryLink = '<a class="btn btn-ghost btn-sm shop-set-try" href="' . e(shop_look_try_url($tryBlocks, $trySky)) . '"'
                . ' data-try-slot="set" data-try-blocks="' . e($tryBlocks) . '" data-try-sky="' . e($trySky) . '"'
                . ' aria-label="Anprobe: ' . e((string)$set['name']) . '">Anprobe</a>';
        }
    }
    ob_start();
    ?>
        <article class="card shop-set-card shop-set-<?= e($visualKey) ?>" id="set-<?= e($setKey) ?>"
                 tabindex="-1" aria-labelledby="set-title-<?= e($setKey) ?>"<?= $focusSet && $hasFlash ? ' aria-describedby="shop-flash"' : '' ?>>
          <div class="shop-set-visual" aria-hidden="true">
            <span class="shop-set-emblem"><?= e((string)$set['icon']) ?></span>
            <span class="shop-set-pieces">
              <?php foreach ($set['items'] as $setItem): ?>
              <span class="shop-set-piece<?= isset($ownedParts[(string)$setItem['key']]) ? ' is-owned' : '' ?>" title="<?= e((string)$setItem['name']) ?>"><?= e((string)($setItem['icon'] ?? '•')) ?></span>
              <?php endforeach; ?>
            </span>
            <span class="shop-set-count"><?= $ownedCount ?>/<?= $partCount ?> Teile</span>
          </div>
          <div class="shop-set-body">
            <div class="shop-set-head">
              <h3 id="set-title-<?= e($setKey) ?>"><?= e((string)$set['name']) ?></h3>
              <span class="shop-set-tags">
                <span class="badge badge-cat">Set</span>
                <span class="badge badge-level">ab Level <?= (int)$set['min_level'] ?></span>
              </span>
            </div>
            <p class="text-muted shop-set-desc"><?= e((string)$set['description']) ?></p>
            <?php if (!empty($set['exclusive'])): ?>
            <p class="shop-set-exclusive"><?= icon('lock', 11) ?> Diese Teile gibt es nur im Set, nicht einzeln.</p>
            <?php endif; ?>
            <details class="shop-set-parts">
              <summary>Teile ansehen <span><?= $ownedCount ?>/<?= $partCount ?></span></summary>
              <ul class="shop-set-items">
                <?php foreach ($set['items'] as $setItem):
                    $partOwned = isset($ownedParts[(string)$setItem['key']]);
                ?>
                <li class="<?= $partOwned ? 'is-owned' : '' ?>">
                  <span><?= e((string)($setItem['icon'] ?? '•')) ?> <?= e((string)$setItem['name']) ?></span>
                  <span><?= $partOwned ? icon('check', 11) . ' Dabei' : (!empty($setItem['set_only']) ? 'Nur im Set' : nf((int)$setItem['price']) . ' P.') ?></span>
                </li>
                <?php endforeach; ?>
              </ul>
            </details>
            <div class="shop-set-price">
              <span class="shop-set-value<?= !empty($set['exclusive']) ? ' is-exclusive' : '' ?>"><?= !empty($set['exclusive']) ? 'Nur komplett erhältlich' : 'Einzeln: ' . nf((int)$set['value']) . ' P.' ?></span>
              <strong><?= $allOwned ? 'Komplett' : nf($effectivePrice) . ' P.' ?></strong>
              <?php if (!$allOwned && $savedNow > 0): ?>
              <span class="shop-set-saving">Du sparst <?= nf($savedNow) ?> P.</span>
              <?php endif; ?>
            </div>
            <?php if ($ownedCount > 0 && !$allOwned): ?>
            <p class="shop-set-note"><?= $ownedCount ?> von <?= $partCount ?> Teilen hast du schon. Für den Rest zahlst du <strong><?= nf($effectivePrice) ?> Punkte</strong>.</p>
            <?php elseif ($allOwned): ?>
            <p class="shop-set-note is-complete"><?= icon('check', 12) ?> <?= $setEquipped ? 'Alle ' . $partCount . ' Teile sind angelegt.' : 'Alle ' . $partCount . ' Teile freigeschaltet.' ?></p>
            <?php endif; ?>
            <div class="shop-set-actions">
              <?php if ($allOwned): ?>
              <?php if ($setEquipped): ?>
              <span class="shop-set-state"><?= icon('check', 12) ?> Angelegt</span>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="unequip_set">
                <input type="hidden" name="item" value="<?= e($setKey) ?>">
                <button class="btn btn-ghost btn-sm" type="submit">Set entfernen</button>
              </form>
              <?php else: ?>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="equip_set">
                <input type="hidden" name="item" value="<?= e($setKey) ?>">
                <button class="btn btn-primary btn-sm" type="submit">Set anlegen</button>
              </form>
              <?php endif; ?>
              <?php else: ?>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="buy_set">
                <input type="hidden" name="item" value="<?= e($setKey) ?>">
                <button class="btn btn-primary btn-sm" type="submit" <?= $gameLocked || $setLocked || $setTooPoor ? 'disabled' : '' ?>>
                  <?= $gameLocked ? 'Spiel freischalten' : ($setLocked ? 'Ab Level ' . (int)$set['min_level'] : ($setTooPoor ? 'Zu wenig Punkte' : 'Set kaufen – ' . nf($effectivePrice) . ' P.')) ?>
                </button>
              </form>
              <?php if ($savedNow > 0): ?>
              <span class="shop-set-sub">Noch <?= nf($savedNow) ?> P. günstiger</span>
              <?php endif; ?>
              <?php endif; ?>
              <?= $tryLink ?>
            </div>
          </div>
        </article>
    <?php
    return trim((string)ob_get_clean());
}

/**
 * Set-Übersicht: bei wenigen Sets ein Raster, ab drei Sets eine Leiste mit
 * einer Zeile. Die Leiste hält die Seitenhöhe konstant; die Pfeile sind nur
 * eine Zugabe für Maus und Tastatur, Scrollen funktioniert auch ohne Skript.
 */
function shop_set_shelf(array $sets, int $userId, array $equipped, int $level, int $balance, bool $focusSet, bool $gameLocked, bool $hasFlash): string
{
    if (!$sets) return '';
    $cards = '';
    foreach ($sets as $set) {
        $cards .= shop_set_card($set, $userId, $equipped, $level, $balance, $focusSet, $gameLocked, $hasFlash);
    }
    if (count($sets) <= 2) {
        return '<div class="shop-set-grid">' . $cards . '</div>';
    }
    return '<div class="set-shelf" data-set-shelf>'
        . '<div class="set-shelf-nav" data-set-nav hidden>'
        . '<button class="btn btn-ghost btn-sm" type="button" data-set-step="-1" aria-label="Vorherige Sets">' . icon('arrow-left', 13) . ' Zurück</button>'
        . '<button class="btn btn-ghost btn-sm" type="button" data-set-step="1" aria-label="Nächste Sets">Weiter ' . icon('arrow-right', 13) . '</button>'
        . '</div>'
        . '<div class="set-shelf-track">' . $cards . '</div>'
        . '</div>';
}

// Anprobe für Stack Tower: Block- und Himmel-Look zusammen im Spielbild,
// inklusive Warnmatrix für alle Kombinationen (Standard zählt mit).
$stackAnprobe = null;
if ($tab === 'looks' && $lookGame === 'stack' && isset($lookGames['stack'])) {
    $stackGameInfo = $lookGames['stack'];
    $stackChoices = [
        'blocks' => ['' => ['name' => 'Standard-Blöcke', 'label' => 'Standard', 'palette' => [], 'group' => '']],
        'sky' => ['' => ['name' => 'Standard-Himmel', 'label' => 'Standard', 'palette' => [], 'group' => '']],
    ];
    // Reihenfolge wie im Shop: kaufbare Looks, danach verdiente.
    foreach (['items' => 'Kaufbar', 'earned' => 'Verdient'] as $bucket => $groupLabel) {
        foreach ((array)$stackGameInfo[$bucket] as $stackKey => $stackItem) {
            $slot = (string)($stackItem['slot'] ?? '');
            if (!isset($stackChoices[$slot]) || isset($stackChoices[$slot][(string)$stackKey])) continue;
            $stackChoices[$slot][(string)$stackKey] = [
                'name' => (string)($stackItem['name'] ?? (string)$stackKey),
                'palette' => (array)($stackItem['palette'] ?? []),
                'group' => $groupLabel,
            ];
        }
    }
    $stackDefaults = game_cosmetic_default_palette('stack');
    $stackMergePalette = static function (array $blocksChoice, array $skyChoice) use ($stackDefaults): array {
        return array_merge($stackDefaults, (array)($blocksChoice['palette'] ?? []), (array)($skyChoice['palette'] ?? []));
    };
    $stackCurrent = ['blocks' => '', 'sky' => ''];
    foreach (['blocks', 'sky'] as $slot) {
        $equippedKey = (string)($equipped['stack.' . $slot] ?? '');
        if ($equippedKey !== '' && isset($stackChoices[$slot][$equippedKey])) $stackCurrent[$slot] = $equippedKey;
        // Explizit leer bedeutet Standard; fehlend oder ungültig bleibt beim Angelegten.
        $param = 'try_' . $slot;
        if (array_key_exists($param, $_GET)) {
            $raw = is_string($_GET[$param]) ? trim((string)$_GET[$param]) : null;
            if ($raw === '') $stackCurrent[$slot] = '';
            elseif ($raw !== null && isset($stackChoices[$slot][$raw])) $stackCurrent[$slot] = $raw;
        }
    }
    $stackTexts = game_stack_visibility_texts();
    $stackConfig = ['game' => 'stack', 'blocks' => [], 'sky' => [], 'warnings' => [], 'texts' => $stackTexts];
    $stackBlockPalettes = [];
    $stackSkyPalettes = [];
    foreach ($stackChoices['blocks'] as $key => $choice) {
        $stackConfig['blocks'][(string)$key] = ['name' => $choice['name'], 'palette' => $choice['palette']];
        $stackBlockPalettes[(string)$key] = (array)$choice['palette'];
    }
    foreach ($stackChoices['sky'] as $key => $choice) {
        $stackConfig['sky'][(string)$key] = ['name' => $choice['name'], 'palette' => $choice['palette']];
        $stackSkyPalettes[(string)$key] = (array)$choice['palette'];
    }
    // Warnmatrix inklusive Standard; nach Katalogstand zwischengespeichert.
    $stackConfig['warnings'] = game_stack_warning_matrix($stackBlockPalettes, $stackSkyPalettes);
    $stackAnprobe = [
        'choices' => $stackChoices,
        'current' => $stackCurrent,
        'config' => $stackConfig,
        'visibility' => game_stack_visibility($stackMergePalette(
            $stackChoices['blocks'][$stackCurrent['blocks']],
            $stackChoices['sky'][$stackCurrent['sky']]
        )),
        'texts' => $stackTexts,
    ];
}

page_header([
    'title' => 'Punkte-Shop – ' . APP_NAME,
    'css'   => ['assets/css/cosmetics.css'],
    'js'    => ($tab === 'looks' && $lookGame === 'stack') ? ['assets/js/look-preview.js'] : [],
    'nav'   => 'shop',
]);
?>

<main>
  <div class="container section">
    <?php if ($notice): ?><div class="alert alert-success" id="shop-flash" role="status"><?= icon('check', 15) ?> <?= e($notice) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error" id="shop-flash" role="alert"><?= icon('alert', 15) ?> <?= e($error) ?></div><?php endif; ?>

    <div class="shop-hero">
      <div>
        <span class="shop-kicker">Punkte-Shop</span>
        <h1>Deine Punkte. Mehr Style. Mehr Spiel.</h1>
        <p class="sub">Dauerhafte Customizations, Tipp-Pakete und Premium-Spiele. Rang und Level bleiben unberührt.</p>
      </div>
      <div class="shop-wallet">
        <span class="shop-wallet-label">Verfügbar</span>
        <strong><?= nf($balance) ?></strong>
        <small>Punkte · <?= nf($lifetime) ?> gesammelt</small>
        <small><?= nf($hintCount) ?> Tipp-Marken</small>
      </div>
    </div>

    <?php if ($level < 5): ?>
    <div class="shop-level-note"><?= icon('target', 15) ?> Noch <strong><?= 5 - $level ?> Level</strong> bis zur ersten Premium-Avatarfarbe. Punkte sammelst du in jeder gewerteten Runde.</div>
    <?php endif; ?>

    <nav class="shop-tabs" aria-label="Shop-Kategorien">
      <?php foreach ([
          'style' => ['Style', 'spark'],
          'looks' => ['Spiel-Looks', 'gamepad'],
          'hints' => ['Tipps', 'bolt'],
          'games' => ['Spiele', 'gamepad'],
          'boss'  => ['Boss', 'target'],
      ] as $key => [$label, $shopIcon]): ?>
      <a class="shop-tab <?= $tab === $key ? 'active' : '' ?>"<?= $key === 'style' ? ' id="style"' : '' ?> href="<?= url('shop.php?tab=' . $key) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>>
        <?= icon($shopIcon, 14) ?> <?= $label ?>
      </a>
      <?php endforeach; ?>
    </nav>

    <?php if ($tab === 'looks'): ?>
    <section class="shop-note">
      <strong>Spiel-Looks:</strong> Farben für Vogel, Röhren, Himmel und andere Spielelemente. Jedes Teil gibt es einzeln oder im Set. Verdiente Looks schaltest du nur über Boss-Siege, Erfolge oder Saison-Aktionen frei; Saison-Looks gibt es nur in ihrem Zeitfenster (Winter, Halloween, Sommer) und sie bleiben danach dauerhaft. Looks ändern nur Farben – nie die Spielregeln. Bei Stack Tower kannst du Block- und Himmel-Look vor dem Kauf in der Anprobe kombinieren und eine Kontrastwarnung sehen.
    </section>
    <?php elseif ($tab === 'hints'): ?>
    <section class="shop-note">
      <strong>So funktionieren Tipps:</strong> Jedes Sudoku und jedes Minesweeper-Feld hat 3 kostenlose Hinweise. Danach verbrauchst du eine gemeinsame Tipp-Marke; sie wird erst beim Abruf eines Tipps serverseitig abgezogen und gilt für beide Spiele. Bezahlte Tipps verbessern keine Bestzeit und erscheinen nicht in der unassisted Rangliste.
    </section>
    <?php elseif ($tab === 'games'): ?>
    <section class="shop-note">
      <strong>Premium-Spiele:</strong> Einmal freischalten, dauerhaft spielen. Der Mindestlevel gilt beim Kauf – danach bleibt der Zugang bestehen.
    </section>
    <?php endif; ?>

    <?php if ($tab === 'style' && $sets): ?>
    <section class="shop-sets" aria-labelledby="shop-sets-title">
      <div class="shop-set-heading">
        <div>
          <h2 id="shop-sets-title">Sets <span><?= count($sets) ?></span></h2>
          <p class="text-muted">Mehrere passende Teile zusammen – meist günstiger als einzeln. Bereits gekaufte Teile werden angerechnet; exklusive Sets gibt es nur komplett.</p>
        </div>
      </div>
    <?= shop_set_shelf($sets, $userId, $equipped, $level, $balance, $focusSet, false, $notice !== '' || $error !== '') ?>
    </section>
    <?php endif; ?>

    <?php if ($tab === 'style' && $earnedCosmetics): ?>
    <a class="shop-reward-teaser" href="#shop-rewards-title">
      <span class="shop-reward-teaser-icon"><?= icon('trophy', 18) ?></span>
      <span class="shop-reward-teaser-text"><strong>Verdiente Belohnungen</strong><small><?= count($allEarnedCosmetics) ?> Looks und Extras, die du nur durch Erfolge oder Saison-Aktionen bekommst.</small></span>
      <span class="shop-reward-teaser-link">Ansehen <?= icon('arrow-right', 13) ?></span>
    </a>
    <?php endif; ?>

    <?php if ($tab === 'looks'): ?>
    <nav class="looks-game-nav" aria-label="Spiele mit Looks">
      <a class="looks-game-chip<?= $lookGame === '' ? ' is-active' : '' ?>" href="<?= e(url('shop.php?tab=looks')) ?>"<?= $lookGame === '' ? ' aria-current="page"' : '' ?>>Alle Spiele</a>
      <?php foreach ($lookGames as $gameKey => $gameInfo): ?>
      <a class="looks-game-chip<?= $lookGame === $gameKey ? ' is-active' : '' ?>" href="<?= e(url('shop.php?tab=looks&game=' . rawurlencode((string)$gameKey))) ?>"<?= $lookGame === $gameKey ? ' aria-current="page"' : '' ?>><?= e((string)$gameInfo['icon']) ?> <?= e((string)$gameInfo['name']) ?></a>
      <?php endforeach; ?>
    </nav>

    <?php if ($lookGame === ''): ?>
    <?php if ($seasonCards): ?>
    <section class="season-sets" id="shop-seasons" aria-labelledby="shop-seasons-title">
      <div class="season-sets-head">
        <h2 class="season-sets-title" id="shop-seasons-title">Saison-Sets <span><?= count($seasonCards) ?></span></h2>
        <p class="text-muted season-sets-hint">Zeitlich begrenzte Looks: Erreiche in der Saison eine Tages-Serie von <?= (int)GAME_SEASON_STREAK_DAYS ?> Tagen oder erfülle alle Saison-Aktionen. Das Set bleibt danach dauerhaft.</p>
      </div>
      <div class="season-grid">
        <?php foreach ($seasonCards as $seasonKey => $seasonCard):
            $seasonDef = $seasonCard['season'];
            $seasonStatus = (string)$seasonCard['status'];
            $seasonWindow = $seasonCard['window'];
            $seasonProgress = $seasonCard['progress'];
        ?>
        <article class="season-card is-<?= e($seasonStatus) ?>" id="season-<?= e((string)$seasonKey) ?>">
          <div class="season-card-head">
            <span class="season-card-icon" aria-hidden="true"><?= e((string)$seasonDef['icon']) ?></span>
            <div class="season-card-title">
              <h3><?= e((string)$seasonDef['name']) ?></h3>
              <span class="season-card-period"><?= icon('calendar', 12) ?> <?= e((string)$seasonDef['period']) ?></span>
            </div>
            <?php if ($seasonStatus === 'owned'): ?>
            <span class="badge badge-ach"><?= icon('check', 10) ?> Freigeschaltet</span>
            <?php elseif ($seasonStatus === 'active'): ?>
            <span class="badge badge-level"><?= icon('bolt', 10) ?> Läuft gerade</span>
            <?php else: ?>
            <span class="badge badge-cat"><?= icon('clock', 10) ?> Startet am <?= e(game_season_date_label((string)$seasonWindow['start'])) ?></span>
            <?php endif; ?>
          </div>
          <p class="season-card-desc"><?= e((string)$seasonDef['description']) ?></p>
          <ul class="season-card-items">
            <?php foreach ((array)$seasonDef['items'] as $seasonLookKey):
                $seasonItem = game_cosmetic_item((string)$seasonLookKey);
                if ($seasonItem === null) continue;
                $seasonItemOwned = isset($owned[(string)$seasonLookKey]);
                $seasonItemGame = (string)(game_cosmetic_games()[(string)($seasonItem['game_key'] ?? '')]['name'] ?? '');
            ?>
            <li class="season-item<?= $seasonItemOwned ? ' is-owned' : '' ?>">
              <span class="season-item-preview"><?= game_cosmetic_preview($seasonItem) ?></span>
              <span class="season-item-text">
                <strong><?= e((string)$seasonItem['name']) ?></strong>
                <small><?= e($seasonItemGame) ?> · <?= $seasonItemOwned ? 'Freigeschaltet' : ($seasonStatus === 'active' ? 'Noch offen' : 'Wird in der Saison verdient') ?></small>
              </span>
              <span class="season-item-state" aria-hidden="true"><?= $seasonItemOwned ? icon('check', 13) : icon('lock', 12) ?></span>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php if ($seasonProgress !== null): $sp = $seasonProgress; ?>
          <div class="season-card-progress">
            <div class="season-progress-row">
              <span class="season-progress-label">Tages-Serie</span>
              <span class="season-progress-value<?= $sp['streak']['done'] ? ' is-done' : '' ?>"><?= nf((int)$sp['streak']['value']) ?> / <?= nf((int)$sp['streak']['target']) ?> Tage</span>
            </div>
            <div class="season-bar" role="img" aria-label="Tages-Serie: <?= (int)$sp['streak']['value'] ?> von <?= (int)$sp['streak']['target'] ?> Tagen">
              <span style="width: <?= (int)round(100 * (int)$sp['streak']['value'] / max(1, (int)$sp['streak']['target'])) ?>%;"></span>
            </div>
            <ul class="season-actions">
              <?php foreach ($sp['actions'] as $seasonAction): ?>
              <li class="<?= $seasonAction['done'] ? 'is-done' : '' ?>">
                <span class="season-action-label"><?= e((string)$seasonAction['label']) ?></span>
                <span class="season-action-value"><?= nf((int)$seasonAction['value']) ?> / <?= nf((int)$seasonAction['target']) ?><?= $seasonAction['done'] ? ' ' . icon('check', 11) : '' ?></span>
              </li>
              <?php endforeach; ?>
            </ul>
            <p class="season-card-foot">Eine Bedingung reicht: <?= (int)$sp['streak']['target'] ?> Tage Tages-Serie oder alle drei Aktionen in der Saison.</p>
          </div>
          <?php elseif ($seasonStatus === 'upcoming'): ?>
          <div class="season-card-progress season-card-goals">
            <div class="season-progress-row">
              <span class="season-progress-label">Tages-Serie</span>
              <span class="season-progress-value"><?= (int)$seasonDef['streak_days'] ?> Tage</span>
            </div>
            <ul class="season-actions">
              <?php foreach ((array)$seasonDef['actions'] as $seasonGoal): ?>
              <li>
                <span class="season-action-label"><?= e((string)$seasonGoal['label']) ?></span>
                <span class="season-action-value"><?= nf((int)$seasonGoal['target']) ?></span>
              </li>
              <?php endforeach; ?>
            </ul>
            <p class="season-card-foot">Eine Bedingung reicht: <?= (int)$seasonDef['streak_days'] ?> Tage Tages-Serie oder alle drei Aktionen in der Saison.</p>
          </div>
          <?php endif; ?>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <section class="looks-overview" aria-labelledby="looks-overview-title">
      <h2 class="looks-overview-title" id="looks-overview-title">Spiel wählen</h2>
      <p class="text-muted looks-overview-hint">Jedes Spiel hat eigene Sets und Looks. Öffne ein Spiel, statt alle Listen zu durchsuchen.</p>
      <div class="looks-overview-grid">
        <?php foreach ($lookGames as $gameKey => $gameInfo):
            $lookCount = count($gameInfo['items']) + count($gameInfo['earned']);
            $setCount = count($gameInfo['sets']);
            $setLabel = $setCount === 1 ? '1 Set' : $setCount . ' Sets';
        ?>
        <a class="looks-overview-card" href="<?= e(url('shop.php?tab=looks&game=' . rawurlencode((string)$gameKey))) ?>">
          <span class="looks-game-art" aria-hidden="true"><?= game_art((string)$gameInfo['cover_key']) ?></span>
          <span class="looks-overview-body">
            <span class="looks-overview-name"><?= e((string)$gameInfo['name']) ?></span>
            <span class="looks-overview-counts"><?= $setLabel ?> · <?= $lookCount ?> Looks</span>
            <?php if ($gameInfo['access_error'] !== null): ?>
            <span class="looks-overview-lock"><?= icon('lock', 11) ?> Spiel noch gesperrt</span>
            <?php endif; ?>
          </span>
        </a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php else: ?>
    <?php foreach ([$lookGame => $lookGames[$lookGame]] as $gameKey => $gameInfo):
        $gameItems = $gameInfo['items'];
        $gameEarned = $gameInfo['earned'];
        $gameSets = $gameInfo['sets'];
        $gameLocked = $gameInfo['access_error'] !== null;
        // Für die Warnung an einzelnen Teilen: Set, zu dem das Teil gehört.
        $setByItem = [];
        foreach ($gameSets as $setKey => $setInfo) {
            foreach ((array)($setInfo['items'] ?? []) as $setPart) {
                if (isset($setPart['key'])) {
                    $setByItem[(string)$setPart['key']] = [
                        'key' => (string)$setKey,
                        'name' => (string)($setInfo['name'] ?? ''),
                    ];
                }
            }
        }
    ?>
    <section class="looks-game" id="look-<?= e($gameKey) ?>">
      <div class="looks-game-head">
        <span class="looks-game-art" aria-hidden="true"><?= game_art((string)$gameInfo['cover_key']) ?></span>
        <div>
          <h2><?= e((string)$gameInfo['name']) ?></h2>
          <p class="text-muted"><?= e((string)$gameInfo['description']) ?></p>
        </div>
      </div>

      <?php if ($gameLocked): ?>
      <p class="looks-lock-note"><?= icon('lock', 12) ?> <span>Schalte zuerst <a href="<?= url(game_path($gameKey)) ?>"><?= e((string)$gameInfo['name']) ?></a> frei. Erst danach kannst du seine Looks kaufen und anlegen.</span></p>
      <?php endif; ?>

      <?php if ($gameKey === 'stack' && $stackAnprobe !== null):
          $try = $stackAnprobe;
          $tryWarn = empty($try['visibility']['ok']);
          $tryBlocksName = (string)($try['choices']['blocks'][$try['current']['blocks']]['name'] ?? 'Standard-Blöcke');
          $trySkyName = (string)($try['choices']['sky'][$try['current']['sky']]['name'] ?? 'Standard-Himmel');
          $tryConfigJson = json_encode($try['config'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      ?>
      <section class="look-try" id="anprobe" data-look-preview="<?= e((string)$tryConfigJson) ?>" aria-labelledby="look-try-title">
        <div class="look-try-head">
          <h3 class="looks-subtitle" id="look-try-title" tabindex="-1">Anprobe <span>kostenlos</span></h3>
          <p>Block- und Himmel-Look zusammen im echten Spielbild ansehen. Die Anprobe ändert nichts an deinem Konto.</p>
        </div>
        <div class="look-try-body">
          <div class="look-try-stage">
            <canvas class="look-try-canvas" id="look-try-canvas" width="360" height="640" role="img"
                    aria-label="Anprobe: <?= e($tryBlocksName) ?> mit <?= e($trySkyName) ?>"
                    data-warn="<?= $tryWarn ? '1' : '0' ?>">Dein Browser kann die Anprobe nicht als Bild anzeigen.</canvas>
          </div>
          <div class="look-try-panel">
            <form class="look-try-form" method="get" action="<?= e(url('shop.php')) ?>#anprobe">
              <input type="hidden" name="tab" value="looks">
              <input type="hidden" name="game" value="stack">
              <label class="look-try-field" for="look-try-blocks">
                <span>Blöcke</span>
                <select class="input" id="look-try-blocks" name="try_blocks" data-try-blocks>
                  <option value=""<?= $try['current']['blocks'] === '' ? ' selected' : '' ?>>Standard</option>
                  <?php foreach (['Kaufbar', 'Verdient'] as $groupLabel): ?>
                  <optgroup label="<?= e($groupLabel) ?>">
                    <?php foreach ($try['choices']['blocks'] as $choiceKey => $choice): if (($choice['group'] ?? '') !== $groupLabel) continue; ?>
                    <option value="<?= e((string)$choiceKey) ?>"<?= $try['current']['blocks'] === (string)$choiceKey ? ' selected' : '' ?>><?= e((string)($choice['label'] ?? $choice['name'])) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                  <?php endforeach; ?>
                </select>
              </label>
              <label class="look-try-field" for="look-try-sky">
                <span>Himmel</span>
                <select class="input" id="look-try-sky" name="try_sky" data-try-sky>
                  <option value=""<?= $try['current']['sky'] === '' ? ' selected' : '' ?>>Standard</option>
                  <?php foreach (['Kaufbar', 'Verdient'] as $groupLabel): ?>
                  <optgroup label="<?= e($groupLabel) ?>">
                    <?php foreach ($try['choices']['sky'] as $choiceKey => $choice): if (($choice['group'] ?? '') !== $groupLabel) continue; ?>
                    <option value="<?= e((string)$choiceKey) ?>"<?= $try['current']['sky'] === (string)$choiceKey ? ' selected' : '' ?>><?= e((string)($choice['label'] ?? $choice['name'])) ?></option>
                    <?php endforeach; ?>
                  </optgroup>
                  <?php endforeach; ?>
                </select>
              </label>
              <noscript><button class="btn btn-secondary btn-sm" type="submit">Anprobe laden</button></noscript>
            </form>
            <div class="look-try-status <?= $tryWarn ? 'is-warn' : 'is-ok' ?>" data-try-status data-warn="<?= $tryWarn ? '1' : '0' ?>" role="status" aria-live="polite">
              <span class="look-try-badge" data-try-badge><?= e($tryWarn ? $try['texts']['warn_badge'] : $try['texts']['ok_badge']) ?></span>
              <span class="look-try-text" data-try-text><?= e($tryWarn ? $try['texts']['warn_text'] : $try['texts']['ok_text']) ?></span>
            </div>
            <p class="look-try-hint">„Anprobe“ auf einer Karte zeigt den Look direkt hier. Die Kontrastwarnung prüft alle 46 Blockfarben des Turms, nicht nur das gezeigte Bild. Verdiente Looks lassen sich ebenfalls ansehen.</p>
          </div>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($gameSets): ?>
      <h3 class="looks-subtitle">Sets <span><?= count($gameSets) ?></span></h3>
      <?= shop_set_shelf($gameSets, $userId, $equipped, $level, $balance, $focusSet, $gameLocked, $notice !== '' || $error !== '') ?>
      <?php endif; ?>

      <?php if ($gameItems): ?>
      <h3 class="looks-subtitle">Einzelne Looks <span><?= count($gameItems) ?></span></h3>
      <div class="looks-grid">
        <?php foreach ($gameItems as $key => $item):
            $isOwned = isset($owned[(string)$key]);
            $isEquipped = shop_is_equipped($item, $equipped);
            $visibilityError = ($isOwned && !$isEquipped && !$gameLocked)
                ? store_flappy_visibility_error($userId, $item)
                : null;
            $itemSet = $setByItem[(string)$key] ?? null;
            $locked = $level < (int)($item['min_level'] ?? 1);
            $tooPoor = !$isOwned && $balance < (int)($item['price'] ?? 0);
            $slotLabel = (string)($gameInfo['slots'][(string)($item['slot'] ?? '')] ?? '');
            $tryLink = ($gameKey === 'stack' && $stackAnprobe !== null)
                ? shop_look_try_link($item, $stackAnprobe['current'])
                : '';
        ?>
        <article class="card looks-card<?= $isOwned ? ' is-owned' : '' ?><?= $isEquipped ? ' is-equipped' : '' ?>" id="item-<?= e((string)$key) ?>">
          <div class="looks-preview"><?= store_cosmetic_preview($item) ?></div>
          <div class="looks-body">
            <span class="looks-slot"><?= e($slotLabel) ?></span>
            <h4><?= e((string)$item['name']) ?></h4>
            <p class="text-muted"><?= e((string)$item['description']) ?></p>
            <div class="looks-meta">
              <span class="badge badge-cat">ab Level <?= (int)$item['min_level'] ?></span>
              <?php if (!($item['is_active'] ?? true)): ?><span class="badge badge-cat">Nicht im Verkauf</span><?php endif; ?>
              <?php if ($isEquipped): ?><span class="badge badge-ach"><?= icon('check', 10) ?> Angelegt</span><?php endif; ?>
              <?php if ($visibilityError !== null): ?><span class="badge badge-boss">Zu wenig Kontrast</span><?php endif; ?>
            </div>
            <?php if ($visibilityError !== null): ?>
            <p class="looks-warning"><?= e($visibilityError) ?><?php if ($itemSet !== null): ?> <a href="#set-<?= e($itemSet['key']) ?>">Zum <?= e($itemSet['name']) ?></a><?php endif; ?></p>
            <?php endif; ?>
            <div class="looks-actions">
              <?php if ($isOwned): ?>
                <?php if ($isEquipped): ?>
                <form method="post" action="<?= url('shop.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="unequip">
                  <input type="hidden" name="slot" value="<?= e(game_cosmetic_slot_key($item)) ?>">
                  <button class="btn btn-ghost btn-sm" type="submit">Entfernen</button>
                </form>
                <?php else: ?>
                <form method="post" action="<?= url('shop.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="equip">
                  <input type="hidden" name="item" value="<?= e((string)$key) ?>">
                  <button class="btn btn-secondary btn-sm" type="submit"<?= $visibilityError !== null ? ' disabled' : '' ?>>Anlegen</button>
                </form>
                <?php endif; ?>
              <?php else: ?>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="buy">
                <input type="hidden" name="item" value="<?= e((string)$key) ?>">
                <button class="btn btn-primary btn-sm" type="submit" <?= $gameLocked || $locked || $tooPoor ? 'disabled' : '' ?>>
                  <?= $gameLocked ? 'Spiel freischalten' : ($locked ? 'Gesperrt' : ($tooPoor ? 'Zu wenig Punkte' : nf((int)$item['price']) . ' P.')) ?>
                </button>
              </form>
              <?php endif; ?>
              <?= $tryLink ?>
            </div>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if ($gameEarned): ?>
      <h3 class="looks-subtitle">Verdient <span><?= count($gameEarned) ?></span></h3>
      <div class="looks-grid looks-earned-grid">
        <?php foreach ($gameEarned as $key => $item):
            $isOwned = isset($owned[(string)$key]);
            $isEquipped = shop_is_equipped($item, $equipped);
            $visibilityError = ($isOwned && !$isEquipped && !$gameLocked)
                ? store_flappy_visibility_error($userId, $item)
                : null;
            $slotLabel = (string)($gameInfo['slots'][(string)($item['slot'] ?? '')] ?? '');
            $tryLink = ($gameKey === 'stack' && $stackAnprobe !== null)
                ? shop_look_try_link($item, $stackAnprobe['current'])
                : '';
        ?>
        <article class="card looks-card looks-earned-card<?= $isOwned ? ' is-owned' : '' ?><?= $isEquipped ? ' is-equipped' : '' ?>" id="item-<?= e((string)$key) ?>">
          <div class="looks-preview"><?= store_cosmetic_preview($item) ?></div>
          <div class="looks-body">
            <span class="looks-slot"><?= e($slotLabel) ?> · Verdient</span>
            <h4><?= e((string)$item['name']) ?></h4>
            <p class="text-muted"><?= e((string)($item['reward_hint'] ?? 'Über einen Erfolg freischalten')) ?></p>
            <div class="looks-meta">
              <?php if ($isOwned): ?>
              <span class="badge badge-ach"><?= icon('check', 10) ?> Freigeschaltet</span>
              <?php else: ?>
              <span class="badge badge-boss"><?= icon('lock', 10) ?> Gesperrt</span>
              <?php endif; ?>
              <?php if ($visibilityError !== null): ?><span class="badge badge-boss">Zu wenig Kontrast</span><?php endif; ?>
            </div>
            <?php if ($visibilityError !== null): ?>
            <p class="looks-warning"><?= e($visibilityError) ?> Wähle eine andere Kombination.</p>
            <?php endif; ?>
            <?php if ($isOwned): ?>
            <div class="looks-actions">
              <?php if ($isEquipped): ?>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="unequip">
                <input type="hidden" name="slot" value="<?= e(game_cosmetic_slot_key($item)) ?>">
                <button class="btn btn-ghost btn-sm" type="submit">Entfernen</button>
              </form>
              <?php else: ?>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="equip">
                <input type="hidden" name="item" value="<?= e((string)$key) ?>">
                <button class="btn btn-secondary btn-sm" type="submit"<?= $visibilityError !== null ? ' disabled' : '' ?>>Anlegen</button>
              </form>
              <?php endif; ?>
              <?= $tryLink ?>
            </div>
            <?php elseif ($tryLink !== ''): ?>
            <div class="looks-actions"><?= $tryLink ?></div>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>
    <?php endforeach; ?>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($tab !== 'looks'): ?>
    <?php $items = $groups[$tab]; ?>
    <?php if (!$items): ?>
      <div class="card center shop-empty">
        <span class="shop-item-icon"><?= icon($tab === 'games' ? 'gamepad' : ($tab === 'boss' ? 'target' : 'spark'), 24) ?></span>
        <h2>Noch keine Inhalte in dieser Kategorie</h2>
        <p class="text-muted"><?= $tab === 'games' ? 'Neue Premium-Spiele erscheinen hier, sobald sie fertig sind.' : ($tab === 'boss' ? 'Boss-Modi werden nach und nach für ausgewählte Spiele freigeschaltet.' : 'Schau bald wieder vorbei.') ?></p>
      </div>
    <?php else: ?>
    <?php foreach ($sections as $sectionTitle => $sectionItems): ?>
    <?php if ($sectionTitle !== ''): ?>
      <h2 class="shop-section-title"><?= e($sectionTitle) ?> <span><?= count($sectionItems) ?></span></h2>
    <?php endif; ?>
    <div class="shop-grid">
      <?php foreach ($sectionItems as $item):
          $key = (string)$item['key'];
          $isOwned = ($item['kind'] ?? '') !== 'consumable' && isset($owned[$key]);
          $isEquipped = shop_is_equipped($item, $equipped);
          $locked = $level < (int)($item['min_level'] ?? 1);
          $tooPoor = !$isOwned && $balance < (int)($item['price'] ?? 0);
          $requiresKey = trim((string)($item['requires'] ?? ''));
          $missingRequirement = !$isOwned && $requiresKey !== '' && !isset($owned[$requiresKey]);
          $requiredName = '';
          if ($missingRequirement) {
              $requiredItem = store_item($requiresKey);
              $requiredName = $requiredItem !== null ? (string)($requiredItem['name'] ?? $requiresKey) : $requiresKey;
          }
      ?>
      <article class="card shop-card<?= $isOwned ? ' is-owned' : '' ?><?= $isEquipped ? ' is-equipped' : '' ?>" id="item-<?= e($key) ?>">
        <div class="shop-card-preview">
          <?php if ($isEquipped): ?>
          <span class="shop-card-state is-equipped"><?= icon('check', 11) ?> Angelegt</span>
          <?php elseif ($isOwned): ?>
          <span class="shop-card-state is-owned"><?= icon('check', 11) ?> Gekauft</span>
          <?php endif; ?>
          <?= store_cosmetic_preview($item) ?>
        </div>
        <div class="shop-card-body">
          <div class="shop-card-head">
            <h3><?= e((string)$item['name']) ?></h3>
            <?php if (!($item['is_active'] ?? true)): ?>
              <span class="badge badge-cat">Nicht im Verkauf</span>
            <?php endif; ?>
          </div>
          <p class="text-muted shop-card-desc"><?= e((string)$item['description']) ?></p>
          <div class="shop-card-meta">
            <span class="badge badge-<?= $locked ? 'hard' : 'cat' ?>"><?= $locked ? icon('lock', 10) . ' ' : '' ?>ab Level <?= (int)$item['min_level'] ?></span>
            <?php if (($item['kind'] ?? '') === 'consumable'): ?>
              <span class="text-muted">Bestand: <?= nf($hintCount) ?></span>
            <?php endif; ?>
          </div>
          <div class="shop-card-foot">
            <?php if (($item['kind'] ?? '') === 'consumable'): ?>
              <strong><?= nf((int)$item['price']) ?> Punkte</strong>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="buy">
                <input type="hidden" name="item" value="<?= e($key) ?>">
                <button class="btn btn-primary btn-sm" type="submit" <?= $locked || $tooPoor || $missingRequirement ? 'disabled' : '' ?>>
                  <?= $locked ? 'Gesperrt' : ($missingRequirement ? 'Braucht ' . e($requiredName) : ($tooPoor ? 'Zu wenig Punkte' : 'Kaufen')) ?>
                </button>
              </form>
            <?php elseif (($item['kind'] ?? '') === 'game'): ?>
              <strong><?= nf((int)$item['price']) ?> Punkte</strong>
              <?php if ($isOwned): ?>
                <a class="btn btn-primary btn-sm" href="<?= e(game_url((string)$item['game_key'])) ?>">Spielen</a>
              <?php else: ?>
                <form method="post" action="<?= url('shop.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="buy">
                  <input type="hidden" name="item" value="<?= e($key) ?>">
                  <input type="hidden" name="next" value="<?= $returnDaily !== '' && (string)$item['game_key'] === $returnDaily ? 'daily' : 'game' ?>">
                  <button class="btn btn-primary btn-sm" type="submit" <?= $locked || $tooPoor ? 'disabled' : '' ?>>
                    <?= $locked ? 'Gesperrt' : ($tooPoor ? 'Zu wenig Punkte' : 'Freischalten') ?>
                  </button>
                </form>
              <?php endif; ?>
            <?php elseif (($item['kind'] ?? '') === 'boss'): ?>
              <strong><?= nf((int)$item['price']) ?> Punkte</strong>
              <?php if ($isOwned): ?>
                <a class="btn btn-primary btn-sm" href="<?= e(game_url((string)$item['game_key'])) ?>?boss=1">Boss spielen</a>
              <?php else: ?>
                <form method="post" action="<?= url('shop.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="buy">
                  <input type="hidden" name="item" value="<?= e($key) ?>">
                  <button class="btn btn-primary btn-sm" type="submit" <?= $locked || $tooPoor ? 'disabled' : '' ?>>
                    <?= $locked ? 'Gesperrt' : ($tooPoor ? 'Zu wenig Punkte' : 'Freischalten') ?>
                  </button>
                </form>
              <?php endif; ?>
            <?php elseif (!empty($item['no_equip'])): ?>
              <strong><?= nf((int)$item['price']) ?> Punkte</strong>
              <?php if ($isOwned): ?>
                <span class="shop-set-state"><?= icon('check', 12) ?> Freigeschaltet</span>
              <?php else: ?>
                <form method="post" action="<?= url('shop.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="buy">
                  <input type="hidden" name="item" value="<?= e($key) ?>">
                  <button class="btn btn-primary btn-sm" type="submit" <?= $locked || $tooPoor || $missingRequirement ? 'disabled' : '' ?>>
                    <?= $locked ? 'Gesperrt' : ($missingRequirement ? 'Braucht ' . e($requiredName) : ($tooPoor ? 'Zu wenig Punkte' : 'Kaufen')) ?>
                  </button>
                </form>
              <?php endif; ?>
            <?php else: ?>
              <strong><?= nf((int)$item['price']) ?> Punkte</strong>
              <?php if ($isOwned): ?>
                <?php if ($isEquipped): ?>
                  <form method="post" action="<?= url('shop.php') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="unequip">
                    <input type="hidden" name="slot" value="<?= e((string)$item['slot']) ?>">
                    <button class="btn btn-ghost btn-sm" type="submit">Entfernen</button>
                  </form>
                <?php else: ?>
                  <form method="post" action="<?= url('shop.php') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="equip">
                    <input type="hidden" name="item" value="<?= e($key) ?>">
                    <button class="btn btn-secondary btn-sm" type="submit"<?= $visibilityError !== null ? ' disabled' : '' ?>>Anlegen</button>
                  </form>
                <?php endif; ?>
              <?php else: ?>
                <form method="post" action="<?= url('shop.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="buy">
                  <input type="hidden" name="item" value="<?= e($key) ?>">
                  <button class="btn btn-primary btn-sm" type="submit" <?= $locked || $tooPoor || $missingRequirement ? 'disabled' : '' ?>>
                    <?= $locked ? 'Gesperrt' : ($missingRequirement ? 'Braucht ' . e($requiredName) : ($tooPoor ? 'Zu wenig Punkte' : 'Kaufen')) ?>
                  </button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>

    <?php if ($tab === 'style' && $allEarnedCosmetics): ?>
    <section class="shop-rewards" id="shop-rewards" aria-labelledby="shop-rewards-title">
      <div class="shop-reward-heading">
        <div>
          <h2 id="shop-rewards-title">Verdiente Belohnungen <span>Nicht im Verkauf</span></h2>
          <p class="text-muted">Diese Looks und Extras gibt es nur über Erfolge und Boss-Siege. Sie lassen sich nicht kaufen.</p>
          <?php if ($rewardFiltered): ?>
          <p class="shop-reward-count"><?= count($earnedCosmetics) ?> von <?= count($allEarnedCosmetics) ?> Belohnungen</p>
          <?php endif; ?>
        </div>
        <form class="shop-reward-filters" method="get" action="<?= e(url('shop.php') . '#shop-rewards') ?>">
          <input type="hidden" name="tab" value="style">
          <label class="shop-reward-filter">
            <span>Spiel</span>
            <select class="input" name="reward_game">
              <option value="">Alle Spiele</option>
              <?php foreach ($rewardGames as $gameFilterKey => $gameFilterLabel): ?>
              <option value="<?= e((string)$gameFilterKey) ?>"<?= $rewardGame === (string)$gameFilterKey ? ' selected' : '' ?>><?= e((string)$gameFilterLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="shop-reward-filter">
            <span>Art</span>
            <select class="input" name="reward_type">
              <option value="">Alle Arten</option>
              <?php foreach ($rewardTypes as $typeFilterKey => $typeFilterLabel): ?>
              <option value="<?= e((string)$typeFilterKey) ?>"<?= $rewardType === (string)$typeFilterKey ? ' selected' : '' ?>><?= e((string)$typeFilterLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button class="btn btn-ghost btn-sm" type="submit">Anzeigen</button>
          <?php if ($rewardFiltered): ?>
          <a class="btn btn-ghost btn-sm" href="<?= e(url('shop.php?tab=style') . '#shop-rewards') ?>">Zurücksetzen</a>
          <?php endif; ?>
        </form>
      </div>
      <?php if (!$earnedCosmetics): ?>
      <p class="shop-reward-empty">Keine Belohnungen für diese Auswahl. <a href="<?= e(url('shop.php?tab=style') . '#shop-rewards') ?>">Alle Belohnungen anzeigen</a></p>
      <?php else: ?>
      <div class="shop-reward-grid">
        <?php foreach ($earnedCosmetics as $rewardKey => $reward):
            $rewardKey = (string)$rewardKey;
            $rewardOwned = isset($owned[$rewardKey]);
            $rewardGameKey = (string)($reward['game_key'] ?? '');
            $rewardGame = $rewardGameKey !== '' ? (game_cosmetic_games()[$rewardGameKey] ?? null) : null;
            $rewardHref = $rewardGame !== null
                ? (store_earned_cosmetic_href($reward) ?? url('shop.php?tab=looks'))
                : url('profile.php?edit=1');
        ?>
        <article class="card shop-reward-card<?= $rewardOwned ? ' is-owned' : '' ?>" id="item-<?= e($rewardKey) ?>">
          <div class="shop-reward-preview"><?= store_cosmetic_preview($reward) ?></div>
          <div class="shop-reward-body">
            <div class="shop-reward-head">
              <h3><?= e((string)$reward['name']) ?></h3>
              <span class="badge <?= $rewardOwned ? 'badge-ach' : 'badge-boss' ?>">
                <?= $rewardOwned ? icon('check', 11) . ' Freigeschaltet' : icon('lock', 11) . ' Gesperrt' ?>
              </span>
            </div>
            <?php if ($rewardGame !== null): ?>
            <span class="shop-reward-game"><?= e((string)$rewardGame['name']) ?></span>
            <?php endif; ?>
            <p class="text-muted"><?= e((string)($reward['reward_hint'] ?? 'Über einen Erfolg freischalten')) ?></p>
            <?php if ($rewardOwned): ?>
              <?php if ($rewardGame !== null): ?>
              <a class="btn btn-ghost btn-sm" href="<?= e($rewardHref) ?>" aria-label="Zum Spiel-Look: <?= e((string)$reward['name']) ?>">Zum Spiel-Look</a>
              <?php else: ?>
              <a class="btn btn-ghost btn-sm" href="<?= e($rewardHref) ?>" aria-label="Im Profil anlegen: <?= e((string)$reward['name']) ?>">Im Profil anlegen</a>
              <?php endif; ?>
            <?php else: ?>
            <span class="shop-reward-locked"><?= (string)($reward['season'] ?? '') !== '' ? 'Wird über Tages-Serie oder Saison-Aktionen automatisch freigeschaltet.' : 'Wird beim Erfolg automatisch freigeschaltet.' ?></span>
            <?php if ($rewardGame !== null): ?>
            <a class="btn btn-ghost btn-sm" href="<?= e($rewardHref) ?>" aria-label="Looks ansehen: <?= e((string)$reward['name']) ?>">Looks ansehen</a>
            <?php endif; ?>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <div class="shop-footnote text-muted">
      Käufe sind dauerhaft und kontobezogen. Ausgegebene Punkte senken nur dein Shop-Guthaben, nicht deine Lebenszeit-Punktzahl oder dein Level.
    </div>
  </div>
</main>

<script id="set-shelf-script">
(function () {
  // Set-Leiste: Pfeile nur zeigen, wenn es wirklich mehr als eine Seite gibt.
  // Ohne Skript bleibt die Leiste normal scrollbar.
  var shelves = document.querySelectorAll('[data-set-shelf]');
  if (!shelves.length) return;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  Array.prototype.forEach.call(shelves, function (shelf) {
    var track = shelf.querySelector('.set-shelf-track');
    var nav = shelf.querySelector('[data-set-nav]');
    if (!track || !nav) return;
    function maxScroll() { return track.scrollWidth - track.clientWidth; }
    function sync() {
      nav.hidden = maxScroll() <= 4;
      Array.prototype.forEach.call(nav.querySelectorAll('[data-set-step]'), function (button) {
        var dir = Number(button.getAttribute('data-set-step'));
        button.disabled = dir < 0 ? track.scrollLeft <= 4 : track.scrollLeft >= maxScroll() - 4;
      });
    }
    nav.addEventListener('click', function (event) {
      var button = event.target.closest ? event.target.closest('[data-set-step]') : null;
      if (!button) return;
      var dir = Number(button.getAttribute('data-set-step'));
      var amount = Math.max(280, Math.round(track.clientWidth * 0.85));
      track.scrollBy({ left: dir * amount, behavior: reduce ? 'auto' : 'smooth' });
    });
    track.addEventListener('scroll', sync, { passive: true });
    window.addEventListener('resize', sync);
    sync();
  });
})();
</script>

<script id="shop-target-script">
(function () {
  // Sprung aus einem Erfolg oder aus der Belohnungsliste: Die Zielkarte
  // bekommt kurz einen Ring, damit man den Look in langen Rastern sofort
  // findet. Ohne Skript springt der Browser weiterhin nur zum Anker.
  var HIGHLIGHT_MS = 2400;
  var marked = null;
  var timer = 0;

  function unmark() {
    if (!marked) return;
    marked.classList.remove('is-target');
    marked = null;
  }

  function targetId(hash) {
    var raw = String(hash || '');
    if (raw.indexOf('#item-') !== 0) return '';
    try { return decodeURIComponent(raw.slice(1)); } catch (e) { return ''; }
  }

  function mark(hash) {
    var id = targetId(hash);
    if (id === '') return;
    var card = document.getElementById(id);
    if (!card) return;
    if (!card.classList.contains('looks-card')
      && !card.classList.contains('shop-card')
      && !card.classList.contains('shop-reward-card')) return;
    unmark();
    marked = card;
    // Gleiche Karte erneut anspringen: Animation neu starten.
    void card.offsetWidth;
    card.classList.add('is-target');
    window.clearTimeout(timer);
    timer = window.setTimeout(unmark, HIGHLIGHT_MS + 400);
    // Sofort springen statt weich scrollen: Der Ring soll sichtbar sein,
    // sobald die Karte im Bild ist. scroll-margin-top hält den Kopf frei.
    if (typeof card.scrollIntoView === 'function') {
      var root = document.documentElement;
      var previous = root.style.scrollBehavior;
      root.style.scrollBehavior = 'auto';
      card.scrollIntoView({ block: 'center', inline: 'nearest' });
      root.style.scrollBehavior = previous;
    }
  }

  mark(window.location.hash);
  window.addEventListener('hashchange', function () { mark(window.location.hash); });
})();
</script>

<?php if ($focusSet): ?>
<script id="set-focus">
(function () {
  // Nach Anlegen/Entfernen: Fokus auf die Set-Karte, damit Tastatur und
  // Screenreader die Rückmeldung direkt mitbekommen.
  var hash = window.location.hash;
  if (!/^#set-[A-Za-z0-9_-]+$/.test(hash)) return;
  var card = document.getElementById(hash.slice(1));
  if (!card || !card.classList.contains('shop-set-card') || typeof card.focus !== 'function') return;
  // In der Set-Leiste muss die Karte auch seitlich sichtbar werden.
  card.focus({ preventScroll: true });
  card.scrollIntoView({ block: 'nearest', inline: 'center' });
  // Marker entfernen: Ein Neuladen soll den Fokus nicht erneut setzen.
  try {
    var url = new URL(window.location.href);
    url.searchParams.delete('focus');
    history.replaceState(null, '', url.pathname + url.search + url.hash);
  } catch (e) {}
})();
</script>
<?php endif; ?>

<?php page_footer(); ?>
