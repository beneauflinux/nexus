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

    if ($action === 'buy_set' || $action === 'equip_set') {
        $result = $action === 'buy_set'
            ? store_buy_set($user, $itemKey)
            : store_equip_set($user, $itemKey);
        $_SESSION['store_flash'] = [
            'type'    => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Aktion fehlgeschlagen.'),
        ];
        redirect('shop.php?tab=style#set-' . rawurlencode($itemKey));
    }

    if ($action === 'buy' && $item !== null) {
        $result = (($item['kind'] ?? '') === 'consumable')
            ? store_buy_consumable($user, $itemKey)
            : store_buy_entitlement($user, $itemKey);

        $_SESSION['store_flash'] = [
            'type'    => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Aktion fehlgeschlagen.'),
        ];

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
        redirect('shop.php?tab=' . $itemTab . '#item-' . rawurlencode($itemKey));
    }

    if ($action === 'equip' && $item !== null) {
        $result = store_equip_cosmetic($user, $itemKey);
        $_SESSION['store_flash'] = [
            'type' => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Ausrüsten fehlgeschlagen.'),
        ];
        redirect('shop.php?tab=style#' . ((string)($item['slot'] ?? '') === 'avatar_color' ? 'style' : 'item-' . rawurlencode($itemKey)));
    }

    if ($action === 'unequip') {
        $slot = (string)($_POST['slot'] ?? '');
        $result = store_unequip_cosmetic($user, $slot);
        $_SESSION['store_flash'] = [
            'type' => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Entfernen fehlgeschlagen.'),
        ];
        redirect('shop.php?tab=style#style');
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

$owned = store_owned($userId);
$earnedCosmetics = store_earned_cosmetics();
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
$equipped = store_equipped($userId);
$balance = user_points_balance($userId);
$lifetime = (int)$user['total_points'];
$level = store_user_level_by_id($userId);
$hintCount = store_consumable_quantity($userId, 'hint');

$tab = (string)($_GET['tab'] ?? 'style');
if (!in_array($tab, ['style', 'hints', 'games', 'boss'], true)) $tab = 'style';

// Aus der Tages-Challenge heraus zum passenden Spiel zurückleiten.
$returnDaily = '';
if ($tab === 'games' && ($_GET['daily'] ?? '') === '1') {
    $candidate = trim((string)($_GET['game'] ?? ''));
    if ($candidate !== '' && daily_config($candidate) !== null) $returnDaily = $candidate;
}

$sets = store_active_sets();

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
    $slotLabels = [
        'avatar_color'  => 'Avatarfarben',
        'avatar_frame'  => 'Avatar-Rahmen',
        'profile_theme' => 'Profil-Themes',
        'title'         => 'Titel',
        'name_effect'   => 'Namenseffekte',
        'showcase'      => 'Schaufenster',
    ];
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
    $slot = (string)($item['slot'] ?? '');
    return $slot !== '' && (($equipped[$slot] ?? '') === ($item['key'] ?? ''));
}

page_header(['title' => 'Punkte-Shop – ' . APP_NAME, 'nav' => 'shop']);
?>

<main>
  <div class="container section">
    <?php if ($notice): ?><div class="alert alert-success"><?= icon('check', 15) ?> <?= e($notice) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= icon('alert', 15) ?> <?= e($error) ?></div><?php endif; ?>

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
          'hints' => ['Tipps', 'bolt'],
          'games' => ['Spiele', 'gamepad'],
          'boss'  => ['Boss', 'target'],
      ] as $key => [$label, $shopIcon]): ?>
      <a class="shop-tab <?= $tab === $key ? 'active' : '' ?>"<?= $key === 'style' ? ' id="style"' : '' ?> href="<?= url('shop.php?tab=' . $key) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>>
        <?= icon($shopIcon, 14) ?> <?= $label ?>
      </a>
      <?php endforeach; ?>
    </nav>

    <?php if ($tab === 'hints'): ?>
    <section class="shop-note">
      <strong>So funktionieren Tipps:</strong> Jedes Sudoku hat 3 kostenlose Hinweise. Danach verbrauchst du eine Tipp-Marke; sie wird erst beim Abruf eines Tipps serverseitig abgezogen.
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
          <p class="text-muted">Mehrere passende Teile zusammen – günstiger als einzeln. Bereits gekaufte Teile werden angerechnet.</p>
        </div>
      </div>
      <div class="shop-set-grid">
        <?php foreach ($sets as $setKey => $set):
            $setState = store_set_purchase_state($userId, $set);
            $ownedParts = $setState['owned'];
            $ownedCount = count($ownedParts);
            $partCount = count($set['items']);
            $allOwned = $setState['all_owned'];
            $effectivePrice = $setState['price'];
            $savedNow = $setState['saved'];
            $setLocked = $level < (int)$set['min_level'];
            $setTooPoor = !$allOwned && $balance < $effectivePrice;
            $visualKey = str_starts_with((string)$setKey, 'set_') ? substr((string)$setKey, 4) : (string)$setKey;
        ?>
        <article class="card shop-set-card shop-set-<?= e($visualKey) ?>" id="set-<?= e((string)$setKey) ?>">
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
              <h3><?= e((string)$set['name']) ?></h3>
              <span class="badge badge-cat">Set</span>
            </div>
            <p class="text-muted shop-set-desc"><?= e((string)$set['description']) ?></p>
            <ul class="shop-set-items">
              <?php foreach ($set['items'] as $setItem):
                  $partOwned = isset($ownedParts[(string)$setItem['key']]);
              ?>
              <li class="<?= $partOwned ? 'is-owned' : '' ?>">
                <span><?= e((string)($setItem['icon'] ?? '•')) ?> <?= e((string)$setItem['name']) ?></span>
                <span><?= $partOwned ? icon('check', 11) . ' Dabei' : nf((int)$setItem['price']) . ' P.' ?></span>
              </li>
              <?php endforeach; ?>
            </ul>
            <div class="shop-set-price">
              <span class="shop-set-value">Einzeln: <?= nf((int)$set['value']) ?> P.</span>
              <strong><?= nf((int)$set['price']) ?> P.</strong>
              <span class="shop-set-saving">Du sparst <?= nf((int)$set['savings']) ?> P.</span>
            </div>
            <?php if ($ownedCount > 0 && !$allOwned): ?>
            <p class="shop-set-note"><?= $ownedCount ?> von <?= $partCount ?> Teilen hast du schon. Für den Rest zahlst du <strong><?= nf($effectivePrice) ?> Punkte</strong>.</p>
            <?php elseif ($allOwned): ?>
            <p class="shop-set-note is-complete"><?= icon('check', 12) ?> Alle <?= $partCount ?> Teile freigeschaltet.</p>
            <?php endif; ?>
            <div class="shop-set-actions">
              <?php if ($allOwned): ?>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="equip_set">
                <input type="hidden" name="item" value="<?= e((string)$setKey) ?>">
                <button class="btn btn-primary btn-sm" type="submit">Set anlegen</button>
              </form>
              <?php else: ?>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="buy_set">
                <input type="hidden" name="item" value="<?= e((string)$setKey) ?>">
                <button class="btn btn-primary btn-sm" type="submit" <?= $setLocked || $setTooPoor ? 'disabled' : '' ?>>
                  <?= $setLocked ? 'Ab Level ' . (int)$set['min_level'] : ($setTooPoor ? 'Zu wenig Punkte' : 'Set kaufen – ' . nf($effectivePrice) . ' P.') ?>
                </button>
              </form>
              <?php if ($savedNow > 0): ?>
              <span class="shop-set-sub">Noch <?= nf($savedNow) ?> P. günstiger</span>
              <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($tab === 'style' && $earnedCosmetics): ?>
    <a class="shop-reward-teaser" href="#shop-rewards-title">
      <span class="shop-reward-teaser-icon"><?= icon('trophy', 18) ?></span>
      <span class="shop-reward-teaser-text"><strong>Boss-Belohnungen</strong><small><?= count($earnedCosmetics) ?> Extras, die du nur durch Boss-Siege bekommst.</small></span>
      <span class="shop-reward-teaser-link">Ansehen <?= icon('arrow-right', 13) ?></span>
    </a>
    <?php endif; ?>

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
                <button class="btn btn-primary btn-sm" type="submit" <?= $locked || $tooPoor ? 'disabled' : '' ?>>
                  <?= $locked ? 'Gesperrt' : ($tooPoor ? 'Zu wenig Punkte' : 'Kaufen') ?>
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
                    <button class="btn btn-secondary btn-sm" type="submit">Anlegen</button>
                  </form>
                <?php endif; ?>
              <?php else: ?>
                <form method="post" action="<?= url('shop.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="buy">
                  <input type="hidden" name="item" value="<?= e($key) ?>">
                  <button class="btn btn-primary btn-sm" type="submit" <?= $locked || $tooPoor ? 'disabled' : '' ?>>
                    <?= $locked ? 'Gesperrt' : ($tooPoor ? 'Zu wenig Punkte' : 'Kaufen') ?>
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

    <?php if ($tab === 'style' && $earnedCosmetics): ?>
    <section class="shop-rewards" aria-labelledby="shop-rewards-title">
      <div class="shop-reward-heading">
        <div>
          <h2 id="shop-rewards-title">Boss-Belohnungen <span>Nicht im Verkauf</span></h2>
          <p class="text-muted">Diese Extras gibt es nur für Boss-Siege. Sie lassen sich nicht kaufen.</p>
        </div>
      </div>
      <div class="shop-reward-grid">
        <?php foreach ($earnedCosmetics as $rewardKey => $reward):
            $rewardOwned = isset($owned[(string)$rewardKey]);
        ?>
        <article class="card shop-reward-card<?= $rewardOwned ? ' is-owned' : '' ?>">
          <div class="shop-reward-preview"><?= store_cosmetic_preview($reward) ?></div>
          <div class="shop-reward-body">
            <div class="shop-reward-head">
              <h3><?= e((string)$reward['name']) ?></h3>
              <span class="badge <?= $rewardOwned ? 'badge-ach' : 'badge-boss' ?>">
                <?= $rewardOwned ? icon('check', 11) . ' Freigeschaltet' : icon('lock', 11) . ' Gesperrt' ?>
              </span>
            </div>
            <p class="text-muted"><?= e((string)($reward['reward_hint'] ?? 'Einen Boss besiegen')) ?></p>
            <?php if ($rewardOwned): ?>
            <a class="btn btn-ghost btn-sm" href="<?= url('profile.php?edit=1') ?>">Im Profil anlegen</a>
            <?php else: ?>
            <span class="shop-reward-locked">Wird beim Boss-Sieg automatisch freigeschaltet.</span>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <div class="shop-footnote text-muted">
      Käufe sind dauerhaft und kontobezogen. Ausgegebene Punkte senken nur dein Shop-Guthaben, nicht deine Lebenszeit-Punktzahl oder dein Level.
    </div>
  </div>
</main>

<?php page_footer(); ?>
