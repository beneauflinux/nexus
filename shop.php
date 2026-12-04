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
        redirect('shop.php#item-' . rawurlencode($itemKey));
    }

    if ($action === 'equip' && $item !== null) {
        $result = store_equip_cosmetic($user, $itemKey);
        $_SESSION['store_flash'] = [
            'type' => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Ausrüsten fehlgeschlagen.'),
        ];
        redirect('shop.php#' . ((string)($item['slot'] ?? '') === 'avatar_color' ? 'style' : 'item-' . rawurlencode($itemKey)));
    }

    if ($action === 'unequip') {
        $slot = (string)($_POST['slot'] ?? '');
        $result = store_unequip_cosmetic($user, $slot);
        $_SESSION['store_flash'] = [
            'type' => !empty($result['ok']) ? 'success' : 'error',
            'message' => (string)($result['message'] ?? $result['error'] ?? 'Entfernen fehlgeschlagen.'),
        ];
        redirect('shop.php#style');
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
$catalog = store_all_catalog();
// Admin-deaktivierte Artikel verschwinden aus dem Verkauf, bleiben aber für
// Besitzer sichtbar und nutzbar.
$catalog = array_filter($catalog, static function (array $item) use ($owned): bool {
    if (($item['is_active'] ?? true)) return true;
    return isset($owned[(string)($item['key'] ?? '')]);
});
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

$groups = [
    'style' => array_filter($catalog, fn($i) => ($i['kind'] ?? '') === 'cosmetic'),
    'hints' => array_filter($catalog, fn($i) => ($i['kind'] ?? '') === 'consumable'),
    'games' => array_filter($catalog, fn($i) => ($i['kind'] ?? '') === 'game'),
    'boss'  => array_filter($catalog, fn($i) => ($i['kind'] ?? '') === 'boss'),
];

/** Vorschau eines Shop-Items (nur aus dem Serverkatalog). */
function shop_preview(array $item): string
{
    $slot = (string)($item['slot'] ?? '');
    if ($slot === 'avatar_color') {
        return '<span class="avatar ' . e((string)($item['css_class'] ?? 'a1')) . ' shop-avatar-preview">N</span>';
    }
    if ($slot === 'avatar_frame') {
        return '<span class="avatar a1 ' . e((string)($item['css_class'] ?? '')) . ' shop-avatar-preview">N</span>';
    }
    if ($slot === 'profile_theme') {
        return '<span class="theme-preview ' . e((string)($item['css_class'] ?? '')) . '">Aa</span>';
    }
    if ($slot === 'name_effect') {
        return '<span class="shop-name-preview ' . e((string)($item['css_class'] ?? '')) . '">Nexus</span>';
    }
    if ($slot === 'title') {
        return '<span class="profile-title">' . e((string)($item['title_text'] ?? $item['name'])) . '</span>';
    }
    return '<span class="shop-item-icon" aria-hidden="true">' . e((string)($item['icon'] ?? '✨')) . '</span>';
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
    <?php if ($notice): ?><div class="alert alert-success">✔ <?= e($notice) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error">⚠ <?= e($error) ?></div><?php endif; ?>

    <div class="shop-hero">
      <div>
        <span class="badge badge-ach">🛍️ Punkte-Shop</span>
        <h1>Deine Punkte. Mehr Style. Mehr Spiel.</h1>
        <p class="sub">Kaufe dauerhafte Customizations, Tipp-Pakete und Premium-Spiele. Rang und Level bleiben unberührt.</p>
      </div>
      <div class="shop-wallet">
        <span class="shop-wallet-label">Verfügbar</span>
        <strong>💠 <?= nf($balance) ?></strong>
        <small>von <?= nf($lifetime) ?> gesammelten Punkten</small>
        <small>💡 <?= nf($hintCount) ?> Tipp-Marken</small>
      </div>
    </div>

    <?php if ($level < 5): ?>
    <div class="shop-level-note">🎯 Noch <strong><?= 5 - $level ?> Level</strong> bis zur ersten Premium-Avatarfarbe. Punkte sammelst du in jeder gewerteten Runde.</div>
    <?php endif; ?>

    <nav class="shop-tabs" aria-label="Shop-Kategorien">
      <?php foreach ([
          'style' => '🎨 Style',
          'hints' => '💡 Tipps',
          'games' => '🎮 Spiele',
          'boss'  => '👹 Boss',
      ] as $key => $label): ?>
      <a class="shop-tab <?= $tab === $key ? 'active' : '' ?>" href="<?= url('shop.php?tab=' . $key) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>>
        <?= $label ?>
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

    <?php $items = $groups[$tab]; ?>
    <?php if (!$items): ?>
      <div class="card center shop-empty">
        <span class="shop-item-icon"><?= $tab === 'games' ? '🎮' : ($tab === 'boss' ? '👹' : '✨') ?></span>
        <h2>Noch keine Inhalte in dieser Kategorie</h2>
        <p class="text-muted"><?= $tab === 'games' ? 'Neue Premium-Spiele erscheinen hier, sobald sie fertig sind.' : ($tab === 'boss' ? 'Boss-Modi werden nach und nach für ausgewählte Spiele freigeschaltet.' : 'Schau bald wieder vorbei.') ?></p>
      </div>
    <?php else: ?>
    <div class="shop-grid">
      <?php foreach ($items as $item):
          $key = (string)$item['key'];
          $isOwned = ($item['kind'] ?? '') !== 'consumable' && isset($owned[$key]);
          $isEquipped = shop_is_equipped($item, $equipped);
          $locked = $level < (int)($item['min_level'] ?? 1);
          $tooPoor = !$isOwned && $balance < (int)($item['price'] ?? 0);
      ?>
      <article class="card shop-card <?= $isOwned ? 'is-owned' : '' ?>" id="item-<?= e($key) ?>">
        <div class="shop-card-preview"><?= shop_preview($item) ?></div>
        <div class="shop-card-body">
          <div class="shop-card-head">
            <h3><?= e((string)$item['name']) ?></h3>
            <?php if ($isEquipped): ?>
              <span class="badge badge-level">Aktiv</span>
            <?php elseif ($isOwned): ?>
              <span class="badge badge-cat">Gekauft</span>
            <?php endif; ?>
            <?php if (!($item['is_active'] ?? true)): ?>
              <span class="badge badge-cat">Nicht im Verkauf</span>
            <?php endif; ?>
          </div>
          <p class="text-muted shop-card-desc"><?= e((string)$item['description']) ?></p>
          <div class="shop-card-meta">
            <span class="badge badge-<?= $locked ? 'hard' : 'cat' ?>"><?= $locked ? '🔒 ab Level ' . (int)$item['min_level'] : 'ab Level ' . (int)$item['min_level'] ?></span>
            <?php if (($item['kind'] ?? '') === 'consumable'): ?>
              <span class="text-muted">Bestand: <?= nf($hintCount) ?></span>
            <?php endif; ?>
          </div>
          <div class="shop-card-foot">
            <?php if (($item['kind'] ?? '') === 'consumable'): ?>
              <strong><?= nf((int)$item['price']) ?> 💠</strong>
              <form method="post" action="<?= url('shop.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="buy">
                <input type="hidden" name="item" value="<?= e($key) ?>">
                <button class="btn btn-primary btn-sm" type="submit" <?= $locked || $tooPoor ? 'disabled' : '' ?>>
                  <?= $locked ? 'Gesperrt' : ($tooPoor ? 'Zu wenig Punkte' : 'Kaufen') ?>
                </button>
              </form>
            <?php elseif (($item['kind'] ?? '') === 'game'): ?>
              <strong><?= nf((int)$item['price']) ?> 💠</strong>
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
              <strong><?= nf((int)$item['price']) ?> 💠</strong>
              <?php if ($isOwned): ?>
                <a class="btn btn-primary btn-sm" href="<?= e(game_url((string)$item['game_key'])) ?>?boss=1">👹 Boss spielen</a>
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
              <strong><?= nf((int)$item['price']) ?> 💠</strong>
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
    <?php endif; ?>

    <div class="shop-footnote text-muted">
      Käufe sind dauerhaft und kontobezogen. Ausgegebene Punkte senken nur dein Shop-Guthaben, nicht deine Lebenszeit-Punktzahl oder dein Level.
    </div>
  </div>
</main>

<?php page_footer(); ?>
