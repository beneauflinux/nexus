<?php
/**
 * Admin-Bereich: Shop-Einstellungen.
 * ============================================================================
 * Spiele/Bosse liegen in der games-Tabelle. Preise, Mindestlevel und
 * Verkaufsstatus der Kosmetik und Tipp-Pakete kommen aus dem Code-Katalog und
 * können hier per Override-Tabelle angepasst werden.
 *
 * Bestehende Käufe werden nicht widerrufen: Ein deaktivierter Artikel
 * verschwindet nur aus dem Verkauf, bleibt aber für Besitzer nutzbar.
 */
require_once __DIR__ . '/../includes/init.php';
require_login();
require_admin();

const STORE_ADMIN_MAX_PRICE = 1000000;
const STORE_ADMIN_MAX_LEVEL = 999;

$me = current_user();
$hasOverrides = db_table_exists('store_catalog_overrides');

/** Skalaren POST-Text lesen (Arrays und fehlende Werte werden zu ''). */
function admin_store_text(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
}

/** Checkbox strikt als 0/1 lesen. */
function admin_store_bool(string $key): int
{
    return admin_store_text($key) === '1' ? 1 : 0;
}

/** Ganzzahl im erlaubten Bereich oder null. */
function admin_store_int(string $key, int $min, int $max): ?int
{
    $raw = admin_store_text($key);
    if (preg_match('/^\d+$/', $raw) !== 1) return null;
    $value = (int)$raw;
    return $value >= $min && $value <= $max ? $value : null;
}

/** Zurück zur Admin-Seite mit lesbarer Meldung. */
function admin_store_redirect(string $type, string $message): void
{
    $param = $type === 'ok' ? 'ok' : 'err';
    redirect('admin/store.php?' . $param . '=' . urlencode($message));
}

// ------------------------------------------------------------------ Aktionen
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        admin_store_redirect('err', 'Ungültiges Sicherheitstoken – bitte erneut versuchen.');
    }

    $action = admin_store_text('action');

    // ---------------------------------------------------------- Spiel speichern
    if ($action === 'save_game') {
        $gameId = admin_store_int('game_id', 1, PHP_INT_MAX);
        $game = $gameId !== null
            ? db_row('SELECT * FROM games WHERE id = ? AND is_active = 1', [$gameId])
            : null;
        if (!$game) {
            admin_store_redirect('err', 'Spiel nicht gefunden.');
        }

        $premium = admin_store_bool('is_premium');
        $price = admin_store_int('unlock_price', 0, STORE_ADMIN_MAX_PRICE);
        $level = admin_store_int('unlock_min_level', 1, STORE_ADMIN_MAX_LEVEL);
        if ($price === null || $level === null) {
            admin_store_redirect('err', 'Preis (0–1.000.000) und Mindestlevel (1–999) prüfen.');
        }
        if ($premium === 1 && $price < 1) {
            admin_store_redirect('err', 'Ein gesperrtes Spiel braucht einen Preis ab 1 Punkt.');
        }

        // Nicht unterstützte Spiele behalten ihre Boss-Felder unverändert.
        $bossEnabled = (int)!empty($game['boss_enabled']);
        $bossPrice = (int)($game['boss_price'] ?? 0);
        $bossLevel = (int)($game['boss_min_level'] ?? 1);
        if (store_game_supports_boss($game)) {
            $bossEnabled = admin_store_bool('boss_enabled');
            $bossPrice = admin_store_int('boss_price', 0, STORE_ADMIN_MAX_PRICE) ?? -1;
            $bossLevel = admin_store_int('boss_min_level', 1, STORE_ADMIN_MAX_LEVEL) ?? -1;
            if ($bossPrice < 0 || $bossLevel < 0) {
                admin_store_redirect('err', 'Boss-Preis (0–1.000.000) und Boss-Level (1–999) prüfen.');
            }
            if ($bossEnabled === 1 && $bossPrice < 1) {
                admin_store_redirect('err', 'Ein aktiver Boss braucht einen Preis ab 1 Punkt.');
            }
            // Sentinel fuer die Einmal-Migration: Ein deaktivierter Boss darf
            // nicht als "noch unkonfiguriert" (Mindestlevel 1) gelten.
            if ($bossEnabled === 0) $bossLevel = 0;
        }

        dbq(
            'UPDATE games
                SET is_premium = ?, unlock_price = ?, unlock_min_level = ?,
                    boss_enabled = ?, boss_price = ?, boss_min_level = ?
              WHERE id = ?',
            [$premium, $price, $level, $bossEnabled, $bossPrice, $bossLevel, $gameId]
        );
        admin_store_redirect('ok', $game['name'] . ': Einstellungen gespeichert.');
    }

    // ---------------------------------------------------------- Katalogartikel
    if ($action === 'save_item' || $action === 'reset_item') {
        if (!$hasOverrides) {
            admin_store_redirect(
                'err',
                'Die Tabelle für Shop-Einstellungen fehlt. Bitte database/migrate-store_4-catalog-settings.sql einspielen.'
            );
        }

        $key = admin_store_text('item_key');
        $catalog = store_static_catalog();
        $item = $catalog[$key] ?? null;
        if ($item === null) {
            admin_store_redirect('err', 'Shop-Artikel nicht gefunden.');
        }
        if (!empty($item['earned_only'])) {
            admin_store_redirect('err', $item['name'] . ': Diese Belohnung wird nur über einen Boss-Sieg vergeben.');
        }

        if ($action === 'reset_item') {
            dbq('DELETE FROM store_catalog_overrides WHERE item_key = ?', [$key]);
            store_clear_cache();
            admin_store_redirect('ok', $item['name'] . ': Standardwerte wiederhergestellt.');
        }

        $price = admin_store_int('price', 1, STORE_ADMIN_MAX_PRICE);
        $level = admin_store_int('min_level', 1, STORE_ADMIN_MAX_LEVEL);
        if ($price === null || $level === null) {
            admin_store_redirect('err', 'Preis (1–1.000.000) und Mindestlevel (1–999) prüfen.');
        }
        // Set-exklusive Teile bleiben immer für ihr Set aktiv. Der Haken
        // fehlt in der Zeile, also nie einen Verkaufsstatus speichern.
        $active = !empty($item['set_only']) ? 1 : admin_store_bool('is_active');

        dbq(
            'INSERT INTO store_catalog_overrides
                (item_key, price, min_level, is_active, updated_by, updated_at)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                price = VALUES(price), min_level = VALUES(min_level),
                is_active = VALUES(is_active), updated_by = VALUES(updated_by),
                updated_at = NOW()',
            [$key, $price, $level, $active, (int)$me['id']]
        );
        store_clear_cache();
        admin_store_redirect('ok', $item['name'] . ': Einstellungen gespeichert.');
    }

    // ---------------------------------------------------------- Konto-Services
    if ($action === 'save_service' || $action === 'reset_service') {
        if (!$hasOverrides) {
            admin_store_redirect(
                'err',
                'Die Tabelle für Shop-Einstellungen fehlt. Bitte database/migrate-store_4-catalog-settings.sql einspielen.'
            );
        }

        $key = admin_store_text('service_key');
        $service = store_service_catalog()[$key] ?? null;
        if ($service === null) {
            admin_store_redirect('err', 'Service nicht gefunden.');
        }

        if ($action === 'reset_service') {
            dbq('DELETE FROM store_catalog_overrides WHERE item_key = ?', [$key]);
            store_clear_cache();
            admin_store_redirect('ok', $service['name'] . ': Standardpreis wiederhergestellt.');
        }

        $price = admin_store_int('price', 1, STORE_ADMIN_MAX_PRICE);
        if ($price === null) {
            admin_store_redirect('err', 'Preis (1–1.000.000) prüfen.');
        }

        dbq(
            'INSERT INTO store_catalog_overrides
                (item_key, price, min_level, is_active, updated_by, updated_at)
             VALUES (?, ?, 1, 1, ?, NOW())
             ON DUPLICATE KEY UPDATE
                price = VALUES(price), min_level = 1, is_active = 1,
                updated_by = VALUES(updated_by), updated_at = NOW()',
            [$key, $price, (int)$me['id']]
        );
        store_clear_cache();
        admin_store_redirect('ok', $service['name'] . ': Preis gespeichert.');
    }

    admin_store_redirect('err', 'Unbekannte Aktion.');
}

// ------------------------------------------------------------------ Anzeige
$games = dbq('SELECT * FROM games WHERE is_active = 1 ORDER BY sort_order, name')->fetchAll();
$catalog = store_static_catalog();
$defaults = store_cosmetic_catalog() + store_consumable_catalog();
$overrides = store_catalog_overrides();
$setCatalog = [];
foreach (array_keys(store_set_catalog()) as $setKey) {
    $set = store_set_item((string)$setKey);
    if ($set !== null) $setCatalog[$setKey] = $set;
}
$serviceDefaults = store_service_catalog();
$services = [];
foreach (array_keys($serviceDefaults) as $serviceKey) {
    $service = store_service_item($serviceKey);
    if ($service !== null) $services[$serviceKey] = $service;
}

$slotLabels = array_map(
    static fn(array $slot): string => (string)$slot['shop_label'],
    store_profile_slots()
);
$cosmeticGroups = [];
$gameCosmeticGroups = [];
$consumables = [];
foreach ($catalog as $key => $item) {
    if (($item['kind'] ?? '') === 'cosmetic') {
        if (store_is_game_cosmetic($item)) {
            $gameCosmeticGroups[(string)$item['game_key']][(string)($item['slot'] ?? '')][$key] = $item;
        } else {
            $cosmeticGroups[(string)($item['slot'] ?? '')][$key] = $item;
        }
    } elseif (($item['kind'] ?? '') === 'consumable') {
        $consumables[$key] = $item;
    }
}

$ok = is_string($_GET['ok'] ?? null) ? (string)$_GET['ok'] : '';
$err = is_string($_GET['err'] ?? null) ? (string)$_GET['err'] : '';

/** Eine Spielzeile mit eigenem Formular (Inputs referenzieren es per form=). */
function admin_store_render_game_row(array $game): void
{
    $id = (int)$game['id'];
    $formId = 'game-form-' . $id;
    $premium = !empty($game['is_premium']);
    $bossSupported = store_game_supports_boss($game);
    ?>
    <tr>
        <td data-label="Spiel">
            <strong><?= e((string)$game['name']) ?></strong>
            <span class="admin-store-key"><?= e((string)$game['game_key']) ?></span>
        </td>
        <td data-label="Gesperrt">
            <label class="checkbox-row admin-store-check">
                <input form="<?= e($formId) ?>" type="checkbox" name="is_premium" value="1" <?= $premium ? 'checked' : '' ?>>
                <span>Gesperrt</span>
            </label>
        </td>
        <td data-label="Preis">
            <input form="<?= e($formId) ?>" class="input admin-store-number" type="number"
                   name="unlock_price" min="0" max="1000000" step="1"
                   value="<?= (int)$game['unlock_price'] ?>" required
                   aria-label="Preis für <?= e((string)$game['name']) ?>">
        </td>
        <td data-label="Level">
            <input form="<?= e($formId) ?>" class="input admin-store-number" type="number"
                   name="unlock_min_level" min="1" max="999" step="1"
                   value="<?= (int)$game['unlock_min_level'] ?>" required
                   aria-label="Mindestlevel für <?= e((string)$game['name']) ?>">
        </td>
        <td data-label="Boss">
            <?php if ($bossSupported): ?>
                <label class="checkbox-row admin-store-check">
                    <input form="<?= e($formId) ?>" type="checkbox" name="boss_enabled" value="1" <?= !empty($game['boss_enabled']) ? 'checked' : '' ?>>
                    <span>Boss</span>
                </label>
                <div class="admin-store-boss-fields">
                    <label>Preis
                        <input form="<?= e($formId) ?>" class="input admin-store-number-sm" type="number"
                               name="boss_price" min="0" max="1000000" step="1"
                               value="<?= (int)$game['boss_price'] ?>" required
                               aria-label="Boss-Preis für <?= e((string)$game['name']) ?>">
                    </label>
                    <label>Level
                        <input form="<?= e($formId) ?>" class="input admin-store-number-sm" type="number"
                               name="boss_min_level" min="1" max="999" step="1"
                               value="<?= max(1, (int)$game['boss_min_level']) ?>" required
                               aria-label="Boss-Mindestlevel für <?= e((string)$game['name']) ?>">
                    </label>
                </div>
            <?php else: ?>
                <span class="text-muted">Kein Boss-Modus</span>
            <?php endif; ?>
        </td>
        <td>
            <form id="<?= e($formId) ?>" method="post" action="<?= url('admin/store.php') ?>" class="admin-store-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_game">
                <input type="hidden" name="game_id" value="<?= $id ?>">
                <button class="btn btn-primary btn-sm" type="submit">Speichern</button>
            </form>
            <span class="admin-store-hint"><?= $premium ? 'kostenpflichtig' : 'frei spielbar' ?></span>
        </td>
    </tr>
    <?php
}

/** Eine Katalogzeile für Kosmetik oder Tipp-Pakete. */
function admin_store_render_item_row(string $key, array $item, array $default, bool $custom, bool $enabled): void
{
    $formId = 'item-form-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $key);
    $price = (int)($item['price'] ?? 0);
    $level = (int)($item['min_level'] ?? 1);
    $active = !empty($item['is_active']);
    $disabled = $enabled ? '' : ' disabled';
    if (!empty($item['set_only'])) {
        ?>
        <tr>
            <td data-label="Artikel">
                <strong><?= e((string)($item['name'] ?? $key)) ?></strong>
                <span class="admin-store-key"><?= e($key) ?></span>
                <span class="badge badge-cat"><?= icon('spark', 10) ?> Nur im Set</span>
                <?php if ($custom): ?><span class="badge badge-ach">angepasst</span><?php endif; ?>
            </td>
            <td data-label="Preis">
                <input form="<?= e($formId) ?>" class="input admin-store-number" type="number"
                       name="price" min="1" max="1000000" step="1" value="<?= $price ?>" required<?= $disabled ?>
                       aria-label="Preis für <?= e((string)($item['name'] ?? $key)) ?>">
            </td>
            <td data-label="Level">
                <input form="<?= e($formId) ?>" class="input admin-store-number" type="number"
                       name="min_level" min="1" max="999" step="1" value="<?= $level ?>" required<?= $disabled ?>
                       aria-label="Mindestlevel für <?= e((string)($item['name'] ?? $key)) ?>">
            </td>
            <td data-label="Verkauf">Nein<br><span class="admin-store-hint">Nur über das Set</span></td>
            <td>
                <form id="<?= e($formId) ?>" method="post" action="<?= url('admin/store.php') ?>" class="admin-store-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_item">
                    <input type="hidden" name="item_key" value="<?= e($key) ?>">
                    <button class="btn btn-primary btn-sm" type="submit"<?= $disabled ?>>Speichern</button>
                </form>
                <?php if ($custom): ?>
                <form method="post" action="<?= url('admin/store.php') ?>" class="admin-store-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reset_item">
                    <input type="hidden" name="item_key" value="<?= e($key) ?>">
                    <button class="btn btn-ghost btn-sm" type="submit"<?= $disabled ?>>Standard</button>
                </form>
                <?php endif; ?>
                <span class="admin-store-hint">
                    Standard: <?= nf((int)($default['price'] ?? 0)) ?> Punkte · Level <?= (int)($default['min_level'] ?? 1) ?>
                </span>
            </td>
        </tr>
        <?php
        return;
    }
    if (!empty($item['earned_only'])) {
        ?>
        <tr>
            <td data-label="Artikel">
                <strong><?= e((string)($item['name'] ?? $key)) ?></strong>
                <span class="admin-store-key"><?= e($key) ?></span>
                <span class="badge badge-boss"><?= icon('trophy', 10) ?> Nur verdienbar</span>
            </td>
            <td data-label="Preis">–</td>
            <td data-label="Level">–</td>
            <td data-label="Verkauf">Nein</td>
            <td><span class="admin-store-hint">Wird über Boss-Sieg oder Erfolg freigeschaltet.</span></td>
        </tr>
        <?php
        return;
    }
    ?>
    <tr>
        <td data-label="Artikel">
            <strong><?= e((string)($item['name'] ?? $key)) ?></strong>
            <span class="admin-store-key"><?= e($key) ?></span>
            <?php if ($custom): ?><span class="badge badge-ach">angepasst</span><?php endif; ?>
            <?php if (!$active): ?><span class="badge badge-cat">nicht im Verkauf</span><?php endif; ?>
        </td>
        <td data-label="Preis">
            <input form="<?= e($formId) ?>" class="input admin-store-number" type="number"
                   name="price" min="1" max="1000000" step="1" value="<?= $price ?>" required<?= $disabled ?>
                   aria-label="Preis für <?= e((string)($item['name'] ?? $key)) ?>">
        </td>
        <td data-label="Level">
            <input form="<?= e($formId) ?>" class="input admin-store-number" type="number"
                   name="min_level" min="1" max="999" step="1" value="<?= $level ?>" required<?= $disabled ?>
                   aria-label="Mindestlevel für <?= e((string)($item['name'] ?? $key)) ?>">
        </td>
        <td data-label="Verkauf">
            <label class="checkbox-row admin-store-check">
                <input form="<?= e($formId) ?>" type="checkbox" name="is_active" value="1" <?= $active ? 'checked' : '' ?><?= $disabled ?>>
                <span>Im Verkauf</span>
            </label>
        </td>
        <td>
            <form id="<?= e($formId) ?>" method="post" action="<?= url('admin/store.php') ?>" class="admin-store-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_item">
                <input type="hidden" name="item_key" value="<?= e($key) ?>">
                <button class="btn btn-primary btn-sm" type="submit"<?= $disabled ?>>Speichern</button>
            </form>
            <?php if ($custom): ?>
            <form method="post" action="<?= url('admin/store.php') ?>" class="admin-store-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reset_item">
                <input type="hidden" name="item_key" value="<?= e($key) ?>">
                <button class="btn btn-ghost btn-sm" type="submit"<?= $disabled ?>>Standard</button>
            </form>
            <?php endif; ?>
            <span class="admin-store-hint">
                Standard: <?= nf((int)($default['price'] ?? 0)) ?> Punkte · Level <?= (int)($default['min_level'] ?? 1) ?>
            </span>
        </td>
    </tr>
    <?php
}

/** Eine Konto-Service-Zeile: nur der Preis ist einstellbar. */
function admin_store_render_service_row(string $key, array $item, array $default, bool $custom, bool $enabled): void
{
    $formId = 'service-form-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $key);
    $price = (int)($item['price'] ?? 0);
    $disabled = $enabled ? '' : ' disabled';
    ?>
    <tr>
        <td data-label="Service">
            <strong><?= e((string)($item['name'] ?? $key)) ?></strong>
            <span class="admin-store-key"><?= e($key) ?></span>
            <?php if ($custom): ?><span class="badge badge-ach">angepasst</span><?php endif; ?>
            <br><span class="text-muted" style="font-size:.82rem;"><?= e((string)($item['description'] ?? '')) ?></span>
        </td>
        <td data-label="Preis">
            <input form="<?= e($formId) ?>" class="input admin-store-number" type="number"
                   name="price" min="1" max="1000000" step="1" value="<?= $price ?>" required<?= $disabled ?>
                   aria-label="Preis für <?= e((string)($item['name'] ?? $key)) ?>">
        </td>
        <td>
            <form id="<?= e($formId) ?>" method="post" action="<?= url('admin/store.php') ?>" class="admin-store-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_service">
                <input type="hidden" name="service_key" value="<?= e($key) ?>">
                <button class="btn btn-primary btn-sm" type="submit"<?= $disabled ?>>Speichern</button>
            </form>
            <?php if ($custom): ?>
            <form method="post" action="<?= url('admin/store.php') ?>" class="admin-store-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reset_service">
                <input type="hidden" name="service_key" value="<?= e($key) ?>">
                <button class="btn btn-ghost btn-sm" type="submit"<?= $disabled ?>>Standard</button>
            </form>
            <?php endif; ?>
            <span class="admin-store-hint">Standard: <?= nf((int)($default['price'] ?? 0)) ?> Punkte</span>
        </td>
    </tr>
    <?php
}

page_header(['title' => 'Shop-Einstellungen – Admin – ' . APP_NAME, 'nav' => 'admin']);
?>

<main>
<div class="container section">
    <div class="section-head">
        <h1>Shop-Einstellungen</h1>
        <p class="sub">Preise, Mindestlevel und Verkaufsstatus für Spiele, Bosse, Kosmetik und Tipp-Pakete sowie den Preis für Benutzername-Änderungen.</p>
    </div>

    <?= admin_subnav('store') ?>

    <?php if (!$hasOverrides): ?>
    <div class="alert alert-error">
        <?= icon('alert', 14) ?> Die Tabelle <code>store_catalog_overrides</code> fehlt. Spiele lassen sich weiterhin bearbeiten;
        für Kosmetik, Tipp-Pakete und Konto-Services bitte <code>database/migrate-store_4-catalog-settings.sql</code> einspielen.
    </div>
    <?php endif; ?>

    <?php if ($ok !== ''): ?>
    <div class="alert alert-success"><?= icon('check', 14) ?> <?= e($ok) ?></div>
    <?php elseif ($err !== ''): ?>
    <div class="alert alert-error"><?= icon('alert', 14) ?> <?= e($err) ?></div>
    <?php endif; ?>

    <div class="alert alert-info">
        Änderungen gelten für neue Käufe. Bestehende Freischaltungen und ausgerüstete Kosmetik bleiben erhalten;
        deaktivierte Artikel verschwinden nur für Nicht-Besitzer aus dem Verkauf. Preissenkungen erstatten keine Punkte.
        Boss-Belohnungen sind grundsätzlich nicht käuflich und lassen sich hier nicht aktivieren.
        Der Preis für Benutzername-Änderungen gilt ab der zweiten Änderung; die erste bleibt kostenlos.
    </div>

    <div class="card admin-store-card" id="games">
        <div class="admin-card-head">
            <h2><?= icon('gamepad', 16) ?> Spiele &amp; Bosse</h2>
            <span class="text-muted admin-store-caption">Gesperrt = kostenpflichtig · Preis/Level gelten beim Kauf</span>
        </div>
        <div class="table-scroll">
            <table class="lb-table admin-table admin-store-table">
                <thead>
                    <tr>
                        <th>Spiel</th>
                        <th>Gesperrt</th>
                        <th>Preis</th>
                        <th>Level</th>
                        <th>Boss</th>
                        <th>Aktion</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($games as $game): ?>
                        <?php admin_store_render_game_row($game); ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($setCatalog): ?>
    <div class="card admin-store-card" id="sets">
        <div class="admin-card-head">
            <h2><?= icon('spark', 16) ?> Sets</h2>
            <span class="text-muted admin-store-caption">Setpreis folgt den aktuellen Einzelpreisen</span>
        </div>
        <div class="table-scroll">
            <table class="lb-table admin-table admin-store-table">
                <thead>
                    <tr>
                        <th>Set</th>
                        <th>Teile</th>
                        <th>Einzelwert</th>
                        <th>Setpreis</th>
                        <th>Rabatt</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($setCatalog as $setKey => $set): ?>
                    <tr>
                        <td data-label="Set">
                            <strong><?= e((string)$set['name']) ?></strong>
                            <span class="admin-store-key"><?= e((string)$setKey) ?></span>
                            <?php if (!empty($set['is_package'])): ?>
                            <span class="badge badge-cat">Paket · <?= count((array)($set['game_keys'] ?? [])) ?> Spiele</span>
                            <?php elseif ((string)($set['game_key'] ?? '') !== ''): ?>
                            <span class="badge badge-cat">Spiel-Set · <?= e((string)$set['game_key']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Teile"><?= count($set['items']) ?></td>
                        <td data-label="Einzelwert"><?= !empty($set['exclusive']) ? 'Nur im Set' : nf((int)$set['value']) . ' P.' ?></td>
                        <td data-label="Setpreis"><?= nf((int)$set['price']) ?> P.</td>
                        <td data-label="Rabatt"><?= !empty($set['exclusive']) ? '–' : nf((int)$set['savings']) . ' P.' ?></td>
                        <td data-label="Status">
                            <span class="badge <?= !empty($set['is_active']) ? 'badge-ach' : 'badge-cat' ?>">
                                <?= !empty($set['is_active']) ? 'Im Verkauf' : 'Nicht verfügbar' ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="admin-store-hint admin-store-set-note">Sets werden im Code zusammengestellt. Änderungen an den Einzelpreisen passen den Setpreis automatisch an; der Rabatt bleibt fest.</p>
    </div>
    <?php endif; ?>

    <div class="card admin-store-card" id="kosmetik">
        <div class="admin-card-head">
            <h2><?= icon('spark', 16) ?> Kosmetik</h2>
            <span class="text-muted admin-store-caption">Jedes Item einzeln · Namen und Optik bleiben im Code</span>
        </div>
        <?php foreach ($slotLabels as $slot => $label): ?>
            <?php if (empty($cosmeticGroups[$slot])) continue; ?>
            <h3 class="admin-store-group"><?= e($label) ?></h3>
            <div class="table-scroll">
                <table class="lb-table admin-table admin-store-table">
                    <thead>
                        <tr>
                            <th>Artikel</th>
                            <th>Preis</th>
                            <th>Level</th>
                            <th>Verkauf</th>
                            <th>Aktion</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cosmeticGroups[$slot] as $key => $item): ?>
                            <?php admin_store_render_item_row(
                                (string)$key,
                                $item,
                                $defaults[$key] ?? $item,
                                isset($overrides[$key]),
                                $hasOverrides
                            ); ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($gameCosmeticGroups): ?>
    <div class="card admin-store-card" id="spiel-looks">
        <div class="admin-card-head">
            <h2><?= icon('spark', 16) ?> Spiel-Looks</h2>
            <span class="text-muted admin-store-caption">Farben und Effekte pro Spiel · verdiente Looks bleiben schreibgeschützt</span>
        </div>
        <?php foreach ($gameCosmeticGroups as $gameKey => $gameSlots):
            $gameInfo = game_cosmetic_games()[$gameKey] ?? null;
            if ($gameInfo === null) continue;
        ?>
        <h3 class="admin-store-group"><?= e((string)$gameInfo['icon']) ?> <?= e((string)$gameInfo['name']) ?></h3>
        <div class="table-scroll">
            <table class="lb-table admin-table admin-store-table">
                <thead>
                    <tr>
                        <th>Artikel</th>
                        <th>Preis</th>
                        <th>Level</th>
                        <th>Verkauf</th>
                        <th>Aktion</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($gameSlots as $slot => $slotItems): ?>
                        <?php foreach ($slotItems as $key => $item): ?>
                            <?php admin_store_render_item_row(
                                (string)$key,
                                $item,
                                $defaults[$key] ?? $item,
                                isset($overrides[$key]),
                                $hasOverrides
                            ); ?>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="card admin-store-card" id="tipps">
        <div class="admin-card-head">
            <h2><?= icon('bolt', 16) ?> Tipp-Pakete</h2>
            <span class="text-muted admin-store-caption">Verbrauchsgüter · bestehende Tipp-Marken bleiben erhalten</span>
        </div>
        <div class="table-scroll">
            <table class="lb-table admin-table admin-store-table">
                <thead>
                    <tr>
                        <th>Artikel</th>
                        <th>Preis</th>
                        <th>Level</th>
                        <th>Verkauf</th>
                        <th>Aktion</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($consumables as $key => $item): ?>
                        <?php admin_store_render_item_row(
                            (string)$key,
                            $item,
                            $defaults[$key] ?? $item,
                            isset($overrides[$key]),
                            $hasOverrides
                        ); ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card admin-store-card" id="services">
        <div class="admin-card-head">
            <h2><?= icon('user', 16) ?> Benutzername &amp; Konto</h2>
            <span class="text-muted admin-store-caption">Preis ab der zweiten Änderung · kein Shop-Artikel</span>
        </div>
        <div class="table-scroll">
            <table class="lb-table admin-table admin-store-table">
                <thead>
                    <tr>
                        <th>Service</th>
                        <th>Preis</th>
                        <th>Aktion</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($services as $key => $item): ?>
                        <?php admin_store_render_service_row(
                            (string)$key,
                            $item,
                            $serviceDefaults[$key] ?? $item,
                            isset($overrides[$key]),
                            $hasOverrides
                        ); ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</main>

<?php page_footer(); ?>
