<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Shop: Fokus auf der Set-Karte im Browser
 * ============================================================================
 * Prüft mit einem echten Chrome (headless, CDP) und einem angemeldeten
 * Testkonto zwei Karten mit eigenen Vorlagen:
 *   - „Nachtflug-Set“ im Looks-Tab (Spiel-Karte),
 *   - „Kupfer-Set“ im Stil-Tab (globale Karte).
 *
 * Nach „Set anlegen“ und „Set entfernen“ gilt jeweils:
 *   - Der Tastaturfokus liegt auf der Set-Karte (per Enter-Taste ausgelöst).
 *   - Chromes Accessibility-Baum führt die Karte als fokussiert und liefert
 *     die Meldung als Beschreibung, z. B. „Kupfer-Set angelegt.“.
 *   - Der Fokusring ist sichtbar.
 *   - Der Fokus-Marker focus=set ist danach aus der URL entfernt.
 *   - Ein Neuladen fokussiert die Karte nicht erneut und zeigt weiterhin
 *     denselben Shop-Zustand.
 *   - Ein normaler Seitenaufruf ohne Marker fokussiert nichts.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/store-focus-browser-test.php http://127.0.0.1:8080
 *
 * Ohne Chrome wird der Test übersprungen (Exit 0). In der CI verlangt
 * SMOKE_REQUIRE_BROWSER=1 einen echten Lauf.
 */

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
require_once __DIR__ . '/lib/chrome-test.php';

test_guard('scripts/store-focus-browser-test.php');

$checks = 0;
$failures = 0;

function sf_check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? ' – ' . $detail : '') . "\n";
}

function sf_skip(string $label, string $reason): void
{
    echo "  ⊘ {$label} – ÜBERSPRUNGEN: {$reason}\n";
}

/** Liest Fokus, Beschreibung und Zustand der Set-Karte. */
function sf_card_state(ChromeCdp $cdp, string $setKey, string $container): array
{
    $id = json_encode('set-' . $setKey);
    $script = '(function () {'
        . ' var card = document.getElementById(' . $id . ');'
        . ' if (!card) return { missing: true };'
        . ' var active = document.activeElement;'
        . ' var flash = document.getElementById("shop-flash");'
        . ' var described = (card.getAttribute("aria-describedby") || "").split(/\s+/).filter(Boolean);'
        . ' var description = described.map(function (id) {'
        . '   var el = document.getElementById(id);'
        . '   return el ? el.textContent.replace(/\s+/g, " ").trim() : "";'
        . ' }).join(" ");'
        . ' var label = document.getElementById(card.getAttribute("aria-labelledby") || "");'
        . ' return {'
        . '   activeIsCard: active === card,'
        . '   activeTag: active ? active.tagName : null,'
        . '   tabindex: card.getAttribute("tabindex"),'
        . '   describedby: card.getAttribute("aria-describedby"),'
        . '   description: description,'
        . '   flash: flash ? flash.textContent.replace(/\s+/g, " ").trim() : null,'
        . '   name: label ? label.textContent.replace(/\s+/g, " ").trim() : null,'
        . '   state: (function (el) { return el ? el.textContent.replace(/\s+/g, " ").trim() : null; })(card.querySelector(".shop-set-state")),'
        . '   button: (function (el) { return el ? el.textContent.replace(/\s+/g, " ").trim() : null; })(card.querySelector(".shop-set-actions button")),'
        . '   focusRing: (function () { var s = getComputedStyle(card);'
        . '     return s.outlineStyle !== "none" && parseFloat(s.outlineWidth) > 0; })(),'
        . '   hasFocusScript: !!document.getElementById("set-focus"),'
        . '   inTemplate: !!card.closest(' . json_encode($container) . '),'
        . '   uniqueId: document.querySelectorAll("[id=\\"" + card.id + "\\"]").length === 1,'
        . '   markerGone: location.search.indexOf("focus=set") === -1'
        . ' };'
        . '})()';
    $state = $cdp->evaluate($script);
    return is_array($state) ? $state : [];
}

/** Fokussiert den Aktionsknopf und aktiviert ihn per Enter-Taste. */
function sf_press_action(ChromeCdp $cdp, string $setKey): string
{
    $id = json_encode('set-' . $setKey);
    $focused = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById(' . $id . ');'
        . ' var button = card ? card.querySelector(".shop-set-actions button[type=submit]") : null;'
        . ' if (!button) return "kein Knopf";'
        . ' button.focus();'
        . ' return document.activeElement === button ? "ok" : "nicht fokussiert";'
        . '})()'
    );
    if ($focused !== 'ok') return is_string($focused) ? $focused : 'kein Ergebnis';
    // text setzen: Erst damit löst Chrome die Standardaktion des Knopfs aus.
    $key = [
        'key' => 'Enter', 'code' => 'Enter',
        'windowsVirtualKeyCode' => 13, 'nativeVirtualKeyCode' => 13,
        'text' => "\r", 'unmodifiedText' => "\r",
    ];
    $cdp->call('Input.dispatchKeyEvent', ['type' => 'keyDown'] + $key);
    $cdp->call('Input.dispatchKeyEvent', ['type' => 'keyUp'] + $key);
    return 'ok';
}

/**
 * Liest die Set-Karte aus dem Accessibility-Baum von Chrome.
 * Das ist die Sicht, die ein Screenreader bekommt: Rolle, Name, Beschreibung
 * und Fokuszustand.
 */
function sf_ax_card(ChromeCdp $cdp, string $setName): array
{
    $tree = $cdp->call('Accessibility.getFullAXTree');
    $nodes = is_array($tree['nodes'] ?? null) ? $tree['nodes'] : [];
    foreach ($nodes as $node) {
        if (($node['role']['value'] ?? '') !== 'article') continue;
        if (($node['name']['value'] ?? '') !== $setName) continue;
        $properties = [];
        foreach (($node['properties'] ?? []) as $property) {
            if (isset($property['name'])) {
                $properties[(string)$property['name']] = $property['value']['value'] ?? null;
            }
        }
        return [
            'found' => true,
            'name' => (string)($node['name']['value'] ?? ''),
            'description' => (string)($node['description']['value'] ?? ''),
            'focused' => !empty($properties['focused']),
            'ignored' => !empty($node['ignored']),
        ];
    }
    return ['found' => false];
}

/** Wartet auf Fokus, Beschreibung und Meldung nach einer Set-Aktion. */
function sf_wait_change(ChromeCdp $cdp, string $setKey, string $setName, string $action): bool
{
    $expected = $setName . ' ' . $action;
    return chrome_test_wait(
        $cdp,
        '(function () {'
        . ' var card = document.getElementById(' . json_encode('set-' . $setKey) . ');'
        . ' var flash = document.getElementById("shop-flash");'
        . ' if (!card || !flash || document.activeElement !== card) return false;'
        . ' var described = (card.getAttribute("aria-describedby") || "").split(/\s+/);'
        . ' if (described.indexOf("shop-flash") === -1) return false;'
        . ' return flash.textContent.replace(/\s+/g, " ").trim() === ' . json_encode($expected) . ';'
        . '})()',
        15,
        'Fokus und Meldung: ' . $expected
    );
}

/** Volle Slots eines Sets, z. B. flappy.bird oder avatar_color. */
function sf_set_slots(array $set): array
{
    $slots = [];
    foreach ($set['items'] as $item) {
        $game = (string)($item['game_key'] ?? $set['game_key'] ?? '');
        $slots[] = ($game !== '' ? $game . '.' : '') . (string)$item['slot'];
    }
    return $slots;
}

/** Zählt, wie viele Teile des Sets noch ausgerüstet sind. */
function sf_equipped_parts(int $userId, array $slots): int
{
    if ($slots === []) return 0;
    $placeholders = implode(',', array_fill(0, count($slots), '?'));
    return (int)db_val(
        'SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot IN (' . $placeholders . ')',
        array_merge([$userId], $slots)
    );
}

/**
 * Lädt die aktuelle Seite neu und prüft, dass die Karte danach nicht
 * fokussiert ist. Der Marker focus=set fehlt in der URL, deshalb darf das
 * Fokus-Skript weder laufen noch die Karte anspringen.
 */
function sf_reload_without_focus(ChromeCdp $cdp, string $setKey, bool $expectEquipped): bool
{
    $id = json_encode('set-' . $setKey);
    $expectedButton = $expectEquipped ? 'Set entfernen' : 'Set anlegen';
    $expectedState = $expectEquipped ? 'Angelegt' : null;
    try {
        // Neue Seite erkennen: Der Merker lebt nur im alten Dokument.
        $cdp->evaluate('window.__sfReload = true;');
        $cdp->call('Page.reload', ['ignoreCache' => true]);
    } catch (Throwable $e) {
        return false;
    }
    $loaded = chrome_test_wait(
        $cdp,
        '(document.readyState === "complete" && window.__sfReload !== true)',
        15,
        'Neuladen'
    );
    if (!$loaded) return false;
    $state = $cdp->evaluate(
        '(function () {'
        . ' var card = document.getElementById(' . $id . ');'
        . ' var stateEl = card ? card.querySelector(".shop-set-state") : null;'
        . ' var button = card ? card.querySelector(".shop-set-actions button") : null;'
        . ' return {'
        . '   path: location.pathname,'
        . '   card: card !== null,'
        . '   activeIsCard: card !== null && document.activeElement === card,'
        . '   hasFocusScript: !!document.getElementById("set-focus"),'
        . '   marker: location.search.indexOf("focus=set") !== -1,'
        . '   state: stateEl ? stateEl.textContent.replace(/\s+/g, " ").trim() : null,'
        . '   button: button ? button.textContent.replace(/\s+/g, " ").trim() : null'
        . ' };'
        . '})()'
    );
    return is_array($state)
        && ($state['path'] ?? '') === '/shop.php'
        && ($state['card'] ?? false) === true
        && ($state['activeIsCard'] ?? true) === false
        && ($state['hasFocusScript'] ?? true) === false
        && ($state['marker'] ?? true) === false
        && ($state['state'] ?? null) === $expectedState
        && ($state['button'] ?? '') === $expectedButton;
}

/** Eine Set-Karte prüfen: normal laden, per Enter anlegen und entfernen. */
function sf_check_set(ChromeCdp $cdp, string $baseUrl, string $setKey, string $setName, string $path, string $container): void
{
    // Ohne Fragment laden: Sonst springt Chrome schon beim Laden zum Ziel.
    $cdp->navigate($baseUrl . $path, '/shop.php');

    echo "\n{$setName}: normaler Seitenaufruf\n";
    $plain = sf_card_state($cdp, $setKey, $container);
    sf_check($setName . ': Karte ist ohne Aktion nicht fokussiert',
        empty($plain['missing']) && ($plain['activeIsCard'] ?? true) === false,
        json_encode($plain));
    sf_check($setName . ': Ohne Marker wird kein Fokus-Skript ausgegeben',
        ($plain['hasFocusScript'] ?? true) === false,
        json_encode($plain));
    sf_check($setName . ': Karte sitzt im erwarteten Bereich ' . $container,
        ($plain['inTemplate'] ?? false) === true,
        json_encode($plain));
    sf_check($setName . ': Karten-ID ist auf der Seite eindeutig',
        ($plain['uniqueId'] ?? false) === true,
        json_encode($plain));

    echo "\n{$setName}: anlegen\n";
    sf_check($setName . ': Anlegen-Knopf reagiert auf die Enter-Taste',
        sf_press_action($cdp, $setKey) === 'ok');
    sf_check($setName . ': Nach dem Anlegen hat die Set-Karte den Fokus',
        sf_wait_change($cdp, $setKey, $setName, 'angelegt.'));
    $state = sf_card_state($cdp, $setKey, $container);
    sf_check($setName . ': Fokussiert ist die richtige Karte',
        ($state['activeIsCard'] ?? false) === true && ($state['activeTag'] ?? '') === 'ARTICLE'
        && ($state['name'] ?? '') === $setName && ($state['tabindex'] ?? '') === '-1',
        json_encode($state));
    $ax = sf_ax_card($cdp, $setName);
    sf_check($setName . ': Screenreader-Baum führt die Karte als fokussiert',
        ($ax['found'] ?? false) === true && ($ax['focused'] ?? false) === true && ($ax['ignored'] ?? true) === false,
        json_encode($ax));
    sf_check($setName . ': Screenreader-Baum liefert die Anlegen-Meldung als Beschreibung',
        ($ax['description'] ?? '') === $setName . ' angelegt.' && ($ax['name'] ?? '') === $setName,
        json_encode($ax));
    sf_check($setName . ': Fokusring ist nach dem Anlegen sichtbar', ($state['focusRing'] ?? false) === true,
        json_encode($state));
    sf_check($setName . ': Anlegen-Meldung kommt als Beschreibung an',
        ($state['describedby'] ?? '') === 'shop-flash'
        && ($state['description'] ?? '') === $setName . ' angelegt.',
        json_encode($state));
    sf_check($setName . ': Meldung und Kartenzustand zeigen „Angelegt“',
        ($state['flash'] ?? '') === $setName . ' angelegt.'
        && ($state['state'] ?? '') === 'Angelegt'
        && ($state['button'] ?? '') === 'Set entfernen',
        json_encode($state));
    sf_check($setName . ': Fokus-Marker ist nach dem Anlegen entfernt', ($state['markerGone'] ?? false) === true,
        json_encode($state));
    sf_check($setName . ': Neuladen nach dem Anlegen fokussiert die Karte nicht',
        sf_reload_without_focus($cdp, $setKey, true));

    echo "\n{$setName}: entfernen\n";
    sf_check($setName . ': Entfernen-Knopf reagiert auf die Enter-Taste',
        sf_press_action($cdp, $setKey) === 'ok');
    sf_check($setName . ': Nach dem Entfernen hat die Set-Karte den Fokus',
        sf_wait_change($cdp, $setKey, $setName, 'abgelegt.'));
    $state = sf_card_state($cdp, $setKey, $container);
    sf_check($setName . ': Entfernen-Meldung kommt als Beschreibung an',
        ($state['activeIsCard'] ?? false) === true
        && ($state['describedby'] ?? '') === 'shop-flash'
        && ($state['description'] ?? '') === $setName . ' abgelegt.',
        json_encode($state));
    $ax = sf_ax_card($cdp, $setName);
    sf_check($setName . ': Screenreader-Baum führt die Karte nach dem Entfernen als fokussiert',
        ($ax['found'] ?? false) === true && ($ax['focused'] ?? false) === true && ($ax['ignored'] ?? true) === false,
        json_encode($ax));
    sf_check($setName . ': Screenreader-Baum liefert die Entfernen-Meldung als Beschreibung',
        ($ax['description'] ?? '') === $setName . ' abgelegt.' && ($ax['name'] ?? '') === $setName,
        json_encode($ax));
    sf_check($setName . ': Fokusring ist nach dem Entfernen sichtbar', ($state['focusRing'] ?? false) === true,
        json_encode($state));
    sf_check($setName . ': Karte bietet danach wieder „Set anlegen“',
        ($state['state'] ?? null) === null
        && ($state['button'] ?? '') === 'Set anlegen',
        json_encode($state));
    sf_check($setName . ': Fokus-Marker ist nach dem Entfernen entfernt', ($state['markerGone'] ?? false) === true,
        json_encode($state));
    sf_check($setName . ': Neuladen nach dem Entfernen fokussiert die Karte nicht',
        sf_reload_without_focus($cdp, $setKey, false));
}

$userId = 0;
$profile = '';
$log = '';
$proc = null;
$cdp = null;

try {
    $baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
    // Zwei Karten, zwei Vorlagen: Spiel-Set im Looks-Tab, globales Set im Stil-Tab.
    $scenarios = [
        'set_flappy_night' => ['path' => '/shop.php?tab=looks&game=flappy', 'container' => '.looks-game'],
        'set_copper' => ['path' => '/shop.php?tab=style', 'container' => '.shop-sets'],
    ];
    $sets = [];
    foreach (array_keys($scenarios) as $setKey) {
        $set = store_set_item($setKey);
        sf_check($setKey . ' ist im Katalog', $set !== null && !empty($set['items']));
        if ($set === null) throw new RuntimeException('Set fehlt im Katalog: ' . $setKey);
        $sets[$setKey] = $set;
    }

    $chrome = chrome_test_find();
    if ($chrome === null) {
        if (getenv('SMOKE_REQUIRE_BROWSER') === '1') {
            sf_check('Chrome ist für den Browser-Test vorhanden', false, 'SMOKE_CHROME oder Standardpfad fehlt');
        } else {
            sf_skip('Shop-Fokus-Browser-Test', 'kein Chrome/Chromium gefunden');
        }
        echo "\n" . ($failures === 0 ? "Optionaler Browser-Test übersprungen.\n" : "Browser-Test fehlgeschlagen.\n");
        exit($failures === 0 ? 0 : 1);
    }

    $suffix = bin2hex(random_bytes(4));
    $username = 'shop_focus_' . $suffix;
    $password = 'ShopFocus123!';
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$userId, 10000, xp_for_level(30), 30]);

    $flappy = db_row('SELECT * FROM games WHERE game_key = "flappy"');
    $user = db_row('SELECT * FROM users WHERE id = ?', [$userId]);
    if (!$flappy || !$user) throw new RuntimeException('Testdaten fehlen.');
    $bought = store_buy_entitlement($user, 'game:' . (int)$flappy['id']);
    sf_check('Testkonto schaltet Flattervogel frei', !empty($bought['ok']), (string)($bought['error'] ?? ''));

    foreach ($sets as $setKey => $set) {
        $bought = store_buy_set(db_row('SELECT * FROM users WHERE id = ?', [$userId]), $setKey);
        sf_check('Testkonto kauft das ' . $set['name'], !empty($bought['ok']), (string)($bought['error'] ?? ''));
    }

    // Ausgangslage für den Test: alle Teile besitzen, aber nicht anlegen.
    foreach ($sets as $set) {
        $unequipErrors = [];
        foreach (sf_set_slots($set) as $slot) {
            $result = store_unequip_cosmetic(db_row('SELECT * FROM users WHERE id = ?', [$userId]), $slot);
            if (empty($result['ok'])) $unequipErrors[] = $slot . ': ' . (string)($result['error'] ?? 'unbekannt');
        }
        sf_check($set['name'] . '-Teile sind vor dem Test abgelegt',
            $unequipErrors === [] && sf_equipped_parts($userId, sf_set_slots($set)) === 0,
            implode(', ', $unequipErrors));
    }

    $port = chrome_test_free_port();
    $profile = sys_get_temp_dir() . '/nx_shop_focus_' . bin2hex(random_bytes(4));
    $log = sys_get_temp_dir() . '/nx_shop_focus.log';
    @unlink($log);
    $proc = chrome_test_start($chrome, $port, $profile, $log);
    $cdp = new ChromeCdp(chrome_test_target($port, $log));
    // Ohne Vordergrund-Tab bleibt document.hasFocus() falsch; dann greift
    // :focus nicht und der Fokusring wäre im Test nie sichtbar.
    $cdp->call('Page.bringToFront');

    $cdp->navigate($baseUrl . '/login.php', '/login.php');
    $login = $cdp->evaluate(
        '(function () {'
        . ' var i = document.getElementById("identity");'
        . ' var p = document.getElementById("password");'
        . ' if (!i || !p || !i.form) return "Felder fehlen";'
        . ' i.value = ' . json_encode($username) . ';'
        . ' p.value = ' . json_encode($password) . ';'
        . ' i.form.submit(); return "ok";'
        . '})()'
    );
    sf_check('Login-Formular ist bedienbar', $login === 'ok', (string)$login);
    sf_check('Browser ist als Testkonto angemeldet', chrome_test_wait(
        $cdp,
        '(function(){ return String(location.pathname) !== "/login.php" && !!(window.Platform && Platform.user); })()',
        15,
        'Login'
    ));

    foreach ($sets as $setKey => $set) {
        sf_check_set(
            $cdp, $baseUrl, $setKey, (string)$set['name'],
            $scenarios[$setKey]['path'], $scenarios[$setKey]['container']
        );
        $stored = sf_equipped_parts($userId, sf_set_slots($set));
        sf_check($set['name'] . ': Server hat alle Teile abgelegt', $stored === 0, 'Slots=' . $stored);
    }
} catch (Throwable $e) {
    sf_check('Shop-Fokus-Browser-Test ohne Ausnahme', false, $e->getMessage());
} finally {
    if ($cdp instanceof ChromeCdp) $cdp->close();
    if ($profile !== '') chrome_test_stop($proc, $profile, $log);

    if ($userId > 0) {
        try {
            dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM user_stats WHERE user_id = ?', [$userId]);
            dbq('DELETE FROM users WHERE id = ?', [$userId]);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n");
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Shop-Fokus-Browser-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Shop-Fokus-Browser-Prüfungen fehlgeschlagen.\n");

exit($failures === 0 ? 0 : 1);
