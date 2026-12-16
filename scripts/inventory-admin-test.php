<?php
/**
 * Inventar-Sichtbarkeit und Admin-Inventar
 * ============================================================================
 * Prüft:
 *   - all: Gäste sehen das Inventar.
 *   - friends: Gäste, Nicht-Freunde und offene Freundschaftsanfragen in beide
 *     Richtungen sehen nur den Hinweis, Freunde das Inventar; Admins sehen es
 *     immer.
 *   - Einstellung in settings.php speichern (Alle und Nur Freunde) inkl.
 *     CSRF-Schutz ohne und mit falschem Token.
 *   - Admin hinzufügen/entfernen (auch verdienter Artikel), Rückfrage vor dem
 *     Entfernen, Avatar-Reset und Admin-Protokoll mit Preis und Kaufdatum.
 *   - Admin-Auswahl kennzeichnet verdiente und nicht im Verkauf befindliche
 *     Artikel und bietet ein Suchfeld; Entfernen-Knöpfe haben eindeutige
 *     Screenreader-Beschriftungen je Bereich.
 *   - Eigenes Profil zeigt die ausklappbare, standardmäßig eingeklappte
 *     schreibgeschützte Karte „Mein Inventar“ mit Sichtbarkeit (Alle/Nur Freunde),
 *     Einstellungs-Link und gruppierter Liste.
 *   - Undo nach dem Entfernen stellt Artikel, Preis, Kaufdatum und Ausrüstung
 *     wieder her; ein zweites Undo und fremde Protokolleinträge werden abgelehnt.
 *   - Duplikat, nicht besessener Artikel und Nicht-Admin werden abgelehnt.
 *   - Nicht-Kosmetik bleibt unangetastet; alte unbekannte Artikel lassen sich
 *     entfernen, auch wenn ihre Avatarfarbe ausgerüstet ist.
 *
 * Aufruf (Server mit fester Basis-URL starten, sonst leiten POSTs auf APP_URL um):
 *   NEXUS_BASE_URL=http://127.0.0.1:8080 php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/inventory-admin-test.php http://127.0.0.1:8080
 *
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

declare(strict_types=1);

$base = rtrim((string)($argv[1] ?? 'http://127.0.0.1:8080'), '/');
putenv('NEXUS_BASE_URL=' . $base);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

if (PHP_SAPI !== 'cli') exit("Nur CLI.\n");
test_guard('scripts/inventory-admin-test.php');

if (!function_exists('curl_init')) {
    fwrite(STDERR, "PHP-Erweiterung curl fehlt.\n");
    exit(2);
}
if (!store_inventory_visibility_ready()) {
    fwrite(STDERR, "Spalte users.inventory_visibility fehlt. Bitte database/migrate-profile-inventory-visibility.sql einspielen.\n");
    exit(2);
}
if (!admin_log_ready() || !db_table_exists('user_entitlements') || !db_table_exists('user_cosmetic_equipment') || !db_table_exists('store_catalog_overrides')) {
    fwrite(STDERR, "admin_actions, user_entitlements, user_cosmetic_equipment oder store_catalog_overrides fehlt.\n");
    exit(2);
}

$probe = @file_get_contents($base . '/login.php', false, stream_context_create([
    'http' => ['timeout' => 5, 'ignore_errors' => true],
]));
if ($probe === false) {
    fwrite(STDERR, "Server nicht erreichbar: {$base}\nStarte ihn zuerst, z. B.:\n  php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .\n");
    exit(2);
}

$failures = 0;
function inv_ok(bool $cond, string $label, string $detail = ''): void
{
    global $failures;
    if ($cond) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

final class InvClient
{
    private string $base;
    private string $jar;
    public string $csrf = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'inv_client_');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /** @return array{code:int,url:string,body:string} */
    public function request(string $method, string $path, ?array $post = null, bool $follow = true): array
    {
        $ch = curl_init($this->base . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => ['X-Requested-With: fetch'],
        ];
        if ($post !== null) {
            if ($method === 'POST') {
                $opts[CURLOPT_POST] = true;
            } else {
                $opts[CURLOPT_CUSTOMREQUEST] = $method;
            }
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        } elseif ($method !== 'GET') {
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
        }
        curl_setopt_array($ch, $opts);
        $body = (string)curl_exec($ch);
        $res = [
            'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'url'  => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
            'body' => $body,
        ];
        curl_close($ch);
        return $res;
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function login(string $user, string $pass): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;

        $res = $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $user,
            'password'   => $pass,
            'redirect'   => '',
        ]);
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $res['body'], $mm)) {
            $this->csrf = $mm[1];
        }
        return !str_contains($res['url'], '/login.php');
    }

    public function csrfFrom(string $html): string
    {
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $m)) return $m[1];
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m)) return $m[1];
        return '';
    }
}

const INV_PASSWORD = 'InventoryTest123!';

function inv_make_user(string $name, string $role = 'user'): int
{
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, ?, NOW())',
        [$name, $name . '@example.invalid', password_hash(INV_PASSWORD, PASSWORD_DEFAULT), $role]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    return $id;
}

/** @param list<int> $ids @param list<string> $names */
function inv_cleanup(array $ids, array $names): void
{
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        dbq("DELETE FROM admin_actions WHERE actor_id IN ({$in}) OR target_id IN ({$in})", array_merge($ids, $ids));
        dbq("DELETE FROM users WHERE id IN ({$in})", $ids);
    }
    if ($names) {
        $in = implode(',', array_fill(0, count($names), '?'));
        dbq("DELETE FROM login_attempts WHERE username IN ({$in})", $names);
    }
}

$suffix = bin2hex(random_bytes(4));
$adminName = 'inva_' . $suffix;
$targetName = 'invt_' . $suffix;
$friendName = 'invf_' . $suffix;
$strangerName = 'invs_' . $suffix;
$incomingName = 'invi_' . $suffix;
$outgoingName = 'invo_' . $suffix;
$createdIds = [];
$createdNames = [$adminName, $targetName, $friendName, $strangerName, $incomingName, $outgoingName];

register_shutdown_function(static function () use (&$createdIds, &$createdNames): void {
    try {
        inv_cleanup($createdIds, $createdNames);
    } catch (Throwable $e) {
        // Datenbank evtl. schon geschlossen; der nächste Lauf räumt nicht auf.
    }
});

try {
    $adminId = inv_make_user($adminName, 'admin');
    $createdIds[] = $adminId;
    $targetId = inv_make_user($targetName);
    $createdIds[] = $targetId;
    $friendId = inv_make_user($friendName);
    $createdIds[] = $friendId;
    $strangerId = inv_make_user($strangerName);
    $createdIds[] = $strangerId;
    $incomingId = inv_make_user($incomingName);
    $createdIds[] = $incomingId;
    $outgoingId = inv_make_user($outgoingName);
    $createdIds[] = $outgoingId;

    $adminUser = db_row('SELECT * FROM users WHERE id = ?', [$adminId]);
    $targetUser = db_row('SELECT * FROM users WHERE id = ?', [$targetId]);
    $strangerUser = db_row('SELECT * FROM users WHERE id = ?', [$strangerId]);
    if (!$adminUser || !$targetUser || !$strangerUser) {
        throw new RuntimeException('Testkonten konnten nicht geladen werden.');
    }

    // Zwei Artikel, beide ausgerüstet. Die Avatarfarbe setzt users.avatar und
    // hat einen Kaufpreis mit festem Kaufdatum, damit das Undo prüfbar ist.
    dbq('INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "avatar_copper", "cosmetic", 120, "2025-02-03 10:15:00")', [$targetId]);
    dbq('INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "frame_copper", "cosmetic", 0, NOW())', [$targetId]);
    dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "avatar_color", "avatar_copper")', [$targetId]);
    dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "avatar_frame", "frame_copper")', [$targetId]);
    dbq('UPDATE users SET avatar = "c7" WHERE id = ?', [$targetId]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, created_at, responded_at) VALUES (?, ?, "accepted", NOW(), NOW())', [$targetId, $friendId]);
    // Offene Anfragen in beide Richtungen: Sender und Empfänger sind keine Freunde.
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, created_at) VALUES (?, ?, "pending", NOW())', [$incomingId, $targetId]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, created_at) VALUES (?, ?, "pending", NOW())', [$targetId, $outgoingId]);

    store_clear_cache();
    $snapshot = store_inventory_snapshot($targetId);
    inv_ok(store_inventory_visibility_ready(), 'Spalte für Inventar-Sichtbarkeit ist vorhanden');
    inv_ok(store_inventory_visibility($targetUser) === 'all', 'Standard-Sichtbarkeit ist all');
    inv_ok($snapshot['count'] === 2, 'Inventar zählt beide Artikel', 'count=' . $snapshot['count']);
    inv_ok(count($snapshot['equipped_items']) === 2, 'Beide Artikel sind als ausgerüstet markiert');
    inv_ok(($snapshot['groups'][0]['title'] ?? '') === 'Profil & Extras', 'Profil-Gruppe wird zuerst geliefert');

    // ---------------------------------------------------------------- Admin
    $admin = new InvClient($base);
    inv_ok($admin->login($adminName, INV_PASSWORD), 'Admin kann sich anmelden');

    // Einen regulären Artikel vorübergehend aus dem Verkauf nehmen, damit die
    // Kennzeichnung im Auswahlfeld ohne dauerhafte Katalogänderung geprüft wird.
    $goldOverrideBackup = db_row('SELECT * FROM store_catalog_overrides WHERE item_key = "frame_gold"');
    dbq('INSERT INTO store_catalog_overrides (item_key, price, min_level, is_active, updated_by, updated_at) VALUES ("frame_gold", NULL, NULL, 0, ?, NOW()) ON DUPLICATE KEY UPDATE is_active = 0', [$adminId]);
    try {
        $adminProfile = $admin->get('/profile.php?u=' . urlencode($targetName));
    } finally {
        if ($goldOverrideBackup !== null) {
            dbq('UPDATE store_catalog_overrides SET price = ?, min_level = ?, is_active = ?, updated_by = ?, updated_at = ? WHERE item_key = "frame_gold"',
                [$goldOverrideBackup['price'], $goldOverrideBackup['min_level'], $goldOverrideBackup['is_active'], $goldOverrideBackup['updated_by'], $goldOverrideBackup['updated_at']]);
        } else {
            dbq('DELETE FROM store_catalog_overrides WHERE item_key = "frame_gold"');
        }
    }
    inv_ok(str_contains($adminProfile['body'], 'Kosmetik &amp; Inventar'), 'Admin sieht die Inventar-Karte');
    inv_ok(str_contains($adminProfile['body'], 'Admin: Inventar verwalten'), 'Admin sieht den Verwaltungsbereich');
    inv_ok(preg_match('~<details class="inventory-admin">~', $adminProfile['body']) === 1,
        'Admin-Bereich startet ohne Meldung eingeklappt');
    inv_ok(str_contains($adminProfile['body'], 'inventory-date'), 'Kacheln zeigen das Inventar-Datum');
    inv_ok(str_contains($adminProfile['body'], 'aria-label="Kupfer-Avatar entfernen (Aktuell ausgerüstet)"'),
        'Entfernen-Knopf oben nennt den Bereich für Screenreader');
    inv_ok(str_contains($adminProfile['body'], 'aria-label="Kupfer-Avatar entfernen (Inventarliste)"'),
        'Entfernen-Knopf in der Liste hat eine eigene Beschriftung');
    inv_ok(!str_contains($adminProfile['body'], 'aria-label="Kupfer-Avatar entfernen"'),
        'Keine doppelte Beschriftung für die beiden Entfernen-Knöpfe');
    inv_ok(preg_match('~<option value="title_sudoku_boss"[^>]*>[^<]*\(verdient\)</option>~u', $adminProfile['body']) === 1,
        'Auswahlfeld kennzeichnet verdiente Artikel');
    inv_ok(preg_match('~<option value="frame_gold"[^>]*>[^<]*\(nicht im Verkauf\)</option>~u', $adminProfile['body']) === 1,
        'Auswahlfeld kennzeichnet nicht im Verkauf befindliche Artikel');
    inv_ok(preg_match('~<option value="avatar_rose"[^>]*>[^<]*\(nur im Set\)</option>~u', $adminProfile['body']) === 1,
        'Auswahlfeld kennzeichnet nur im Set enthaltene Artikel');
    inv_ok(preg_match('~<option value="decor_bonsai"[^>]*>[^<]*Profil-Deko[^<]*</option>~u', $adminProfile['body']) === 1
        && preg_match('~<option value="decor_deepsea"[^>]*>[^<]*Profil-Deko[^<]*\(nur im Set\)</option>~u', $adminProfile['body']) === 1,
        'Auswahlfeld führt Profil-Deko und kennzeichnet Set-Deko');
    inv_ok(store_cosmetic_context_label(store_static_item('decor_gramophone')) === 'Profil-Deko'
        && store_cosmetic_context_label(store_static_item('theme_fable')) === 'Profil-Theme',
        'Kontextlabels für Profil-Deko und Theme kommen aus der Registry');
    $decorSnapshot = store_inventory_snapshot($targetId);
    inv_ok(($decorSnapshot['groups'][0]['title'] ?? '') === 'Profil & Extras'
        && array_key_exists('decor_bonsai', store_static_catalog()),
        'Profil-Deko gehört zur Profil-Gruppe im Inventar');
    inv_ok(str_contains($adminProfile['body'], 'id="inventory-add-search"')
        && str_contains($adminProfile['body'], 'aria-controls="inventory-add-item"'),
        'Admin-Auswahl hat ein Suchfeld');
    inv_ok(str_contains($adminProfile['body'], 'id="inventory-admin-empty" role="status" aria-live="polite"'),
        'Leerhinweis der Suche ist als Statusregion für Screenreader ausgezeichnet');
    inv_ok(str_contains($adminProfile['body'], 'assets/js/inventory-admin.js'),
        'Suchfilter-Skript ist auf der Admin-Inventarseite geladen');
    inv_ok(str_contains($adminProfile['body'], 'data-confirm="Artikel „Kupfer-Avatar“ wirklich aus dem Inventar entfernen?"')
        && str_contains($adminProfile['body'], 'onsubmit="return confirm(this.dataset.confirm);"'),
        'Entfernen-Knöpfe fragen vor dem Löschen nach');
    $csrf = $admin->csrfFrom($adminProfile['body']);
    inv_ok($csrf !== '', 'CSRF-Token auf dem Profil gefunden');

    $add = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token'  => $csrf,
        'action'      => 'admin_inventory_add',
        'item'        => 'frame_silver',
        'inventory_q' => 'silber',
    ]);
    inv_ok(str_contains($add['body'], 'wurde dem Inventar hinzugefügt'), 'Admin kann einen Artikel hinzufügen');
    inv_ok(preg_match('~<details class="inventory-admin" open>~', $add['body']) === 1,
        'Admin-Bereich bleibt nach dem Hinzufügen geöffnet');
    inv_ok(str_contains($add['url'], 'inventory_q=silber'), 'Aktive Suche steht in der Redirect-URL');
    inv_ok(preg_match('~<input[^>]*type="search"[^>]*id="inventory-add-search"[^>]*value="silber"[^>]*>~', $add['body']) === 1,
        'Suchfeld ist nach dem Hinzufügen wieder mit dem Suchbegriff gefüllt');
    inv_ok(preg_match('~<input[^>]*type="hidden"[^>]*name="inventory_q"[^>]*value="silber"[^>]*>~', $add['body']) === 1,
        'Verstecktes Suchfeld bewahrt den Suchbegriff für weitere Aktionen');
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "frame_silver"', [$targetId]) === 1,
        'Hinzugefügter Artikel ist freigeschaltet');
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND item_key = "frame_silver"', [$targetId]) === 0,
        'Hinzufügen rüstet den Artikel nicht aus');
    $addLog = db_row(
        'SELECT * FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "inventory_add" ORDER BY id DESC LIMIT 1',
        [$adminId, $targetId]
    );
    inv_ok($addLog !== null && str_contains((string)$addLog['details'], 'Silber-Rahmen'),
        'Hinzufügen wird mit Artikelname protokolliert');
    inv_ok(admin_log_label('inventory_add') === 'Inventar-Item hinzugefügt', 'Deutsches Label für inventory_add');

    // Verdiente Artikel (earned_only) kann der Admin ebenfalls hinzufügen.
    $earnedAdd = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token' => $csrf,
        'action'     => 'admin_inventory_add',
        'item'       => 'title_sudoku_boss',
    ]);
    inv_ok(str_contains($earnedAdd['body'], 'wurde dem Inventar hinzugefügt'), 'Admin kann einen verdienten Artikel hinzufügen');
    $earnedRow = db_row(
        'SELECT kind, price_paid FROM user_entitlements WHERE user_id = ? AND item_key = "title_sudoku_boss"',
        [$targetId]
    );
    inv_ok($earnedRow !== null && (string)$earnedRow['kind'] === 'cosmetic' && (int)$earnedRow['price_paid'] === 0,
        'Verdienter Artikel wird als Kosmetik ohne Kaufpreis freigeschaltet');
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND item_key = "title_sudoku_boss"', [$targetId]) === 0,
        'Verdienter Artikel wird nicht ausgerüstet');
    inv_ok(str_contains($earnedAdd['body'], 'Verdient'), 'Hinzugefügter verdienter Artikel trägt die Markierung „Verdient“');
    $earnedLog = db_row(
        'SELECT details FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "inventory_add" ORDER BY id DESC LIMIT 1',
        [$adminId, $targetId]
    );
    inv_ok($earnedLog !== null && str_contains((string)$earnedLog['details'], 'Sudoku-Meister'),
        'Verdienter Artikel wird mit Artikelname protokolliert');

    $remove = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token'  => $csrf,
        'action'      => 'admin_inventory_remove',
        'item'        => 'avatar_copper',
        'inventory_q' => 'silber',
    ]);
    inv_ok(str_contains($remove['body'], 'wurde aus dem Inventar entfernt'), 'Admin kann einen Artikel entfernen');
    inv_ok(preg_match('~<details class="inventory-admin" open>~', $remove['body']) === 1,
        'Admin-Bereich bleibt nach dem Entfernen geöffnet');
    inv_ok(str_contains($remove['url'], 'inventory_q=silber'), 'Aktive Suche steht nach dem Entfernen in der Redirect-URL');
    inv_ok(preg_match('~<input[^>]*type="search"[^>]*id="inventory-add-search"[^>]*value="silber"[^>]*>~', $remove['body']) === 1,
        'Suchfeld ist nach dem Entfernen wieder mit dem Suchbegriff gefüllt');
    $removeQueryFields = preg_match_all('~<input[^>]*type="hidden"[^>]*name="inventory_q"[^>]*value="silber"[^>]*>~', $remove['body'], $removeQueryMatches);
    inv_ok($removeQueryFields >= 3,
        'Suchbegriff steht in Hinzufügen-, Entfernen- und Undo-Formular', 'Anzahl=' . (int)$removeQueryFields);
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "avatar_copper"', [$targetId]) === 0,
        'Entfernter Artikel ist nicht mehr freigeschaltet');
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND item_key = "avatar_copper"', [$targetId]) === 0,
        'Entfernter Artikel ist nicht mehr ausgerüstet');
    inv_ok((string)db_val('SELECT avatar FROM users WHERE id = ?', [$targetId]) === '',
        'Ausgerüstete Avatarfarbe fällt auf Standard zurück');
    $removeLog = db_row(
        'SELECT * FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "inventory_remove" ORDER BY id DESC LIMIT 1',
        [$adminId, $targetId]
    );
    inv_ok($removeLog !== null && str_contains((string)$removeLog['details'], 'war ausgerüstet'),
        'Entfernen protokolliert den ausgerüsteten Zustand');
    inv_ok($removeLog !== null && str_contains((string)$removeLog['details'], 'Preis: 120 Punkte')
        && str_contains((string)$removeLog['details'], 'Kaufdatum: 03.02.2025 10:15'),
        'Entfernen protokolliert Preis und Kaufdatum');
    inv_ok($removeLog !== null
        && str_contains(admin_log_details_text((string)$removeLog['details']), 'Kaufdatum: 03.02.2025')
        && !str_contains(admin_log_details_text((string)$removeLog['details']), '[inv:'),
        'Anzeige blendet den internen Undo-Marker aus');
    inv_ok(admin_log_label('inventory_restore') === 'Inventar-Item wiederhergestellt',
        'Deutsches Label für inventory_restore');
    $removeLogId = (int)($removeLog['id'] ?? 0);
    inv_ok(str_contains($remove['body'], 'Rückgängig')
        && str_contains($remove['body'], 'value="admin_inventory_restore"')
        && str_contains($remove['body'], 'name="log" value="' . $removeLogId . '"'),
        'Nach dem Entfernen erscheint ein Undo-Knopf für den Protokolleintrag');

    $undoNoCsrf = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'action' => 'admin_inventory_restore',
        'log'    => $removeLogId,
    ]);
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "avatar_copper"', [$targetId]) === 0,
        'CSRF-Schutz verhindert Wiederherstellen ohne Token');
    // Zwischen Entfernen und Undo wählt der Nutzer eine freie Avatarfarbe.
    dbq('UPDATE users SET avatar = "a1" WHERE id = ?', [$targetId]);
    $undo = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token'  => $csrf,
        'action'      => 'admin_inventory_restore',
        'log'         => $removeLogId,
        'inventory_q' => 'gold',
    ]);
    inv_ok(str_contains($undo['body'], 'mit den alten Werten wiederhergestellt'),
        'Admin kann das Entfernen rückgängig machen');
    inv_ok(str_contains($undo['url'], 'inventory_q=gold'),
        'Aktive Suche steht nach dem Rückgängigmachen in der Redirect-URL');
    inv_ok(preg_match('~<input[^>]*type="search"[^>]*id="inventory-add-search"[^>]*value="gold"[^>]*>~', $undo['body']) === 1,
        'Suchfeld ist nach dem Rückgängigmachen wieder mit dem Suchbegriff gefüllt');
    $restored = db_row(
        'SELECT kind, price_paid, acquired_at FROM user_entitlements WHERE user_id = ? AND item_key = "avatar_copper"',
        [$targetId]
    );
    inv_ok($restored !== null && (string)$restored['kind'] === 'cosmetic'
        && (int)$restored['price_paid'] === 120
        && (string)$restored['acquired_at'] === '2025-02-03 10:15:00',
        'Wiederhergestellter Artikel behält Preis und Kaufdatum');
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_color" AND item_key = "avatar_copper"', [$targetId]) === 1,
        'Wiederhergestellter Artikel ist wieder ausgerüstet');
    inv_ok((string)db_val('SELECT avatar FROM users WHERE id = ?', [$targetId]) === 'c7',
        'Wiederhergestellte Avatarfarbe wird auch nach neu gewählter Farbe wieder gesetzt');
    $restoreLog = db_row(
        'SELECT * FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "inventory_restore" ORDER BY id DESC LIMIT 1',
        [$adminId, $targetId]
    );
    inv_ok($restoreLog !== null && str_contains((string)$restoreLog['details'], 'Kupfer-Avatar')
        && str_contains((string)$restoreLog['details'], 'Preis: 120 Punkte')
        && str_contains((string)$restoreLog['details'], 'Kaufdatum: 03.02.2025 10:15'),
        'Wiederherstellen wird mit den alten Werten protokolliert');

    $restoreCount = (int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action = "inventory_restore"', [$targetId]);
    $undoAgain = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token' => $csrf,
        'action'     => 'admin_inventory_restore',
        'log'        => $removeLogId,
    ]);
    inv_ok(str_contains($undoAgain['body'], 'bereits im Inventar'), 'Ein zweites Undo wird abgelehnt');
    inv_ok((int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action = "inventory_restore"', [$targetId]) === $restoreCount,
        'Abgelehntes Undo erzeugt keinen Log-Eintrag');
    $undoWrongLog = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token' => $csrf,
        'action'     => 'admin_inventory_restore',
        'log'        => (int)($addLog['id'] ?? 0),
    ]);
    inv_ok(str_contains($undoWrongLog['body'], 'lässt sich nicht wiederherstellen'),
        'Hinzufügen-Eintrag lässt sich nicht als Undo nutzen');
    inv_ok((int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action = "inventory_restore"', [$targetId]) === $restoreCount,
        'Ungültiges Undo erzeugt keinen Log-Eintrag');

    // Belegter Slot: Undo stellt den Artikel wieder her, überschreibt aber
    // keinen anderen ausgerüsteten Artikel und behauptet das auch nicht.
    $removeFrame = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token' => $csrf,
        'action'     => 'admin_inventory_remove',
        'item'       => 'frame_copper',
    ]);
    inv_ok(str_contains($removeFrame['body'], 'wurde aus dem Inventar entfernt'),
        'Admin kann einen weiteren ausgerüsteten Artikel entfernen');
    $frameRemoveLogId = (int)db_val(
        'SELECT id FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "inventory_remove" ORDER BY id DESC LIMIT 1',
        [$adminId, $targetId]
    );
    dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "avatar_frame", "frame_silver")', [$targetId]);
    $undoFrame = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token' => $csrf,
        'action'     => 'admin_inventory_restore',
        'log'        => $frameRemoveLogId,
    ]);
    inv_ok(str_contains($undoFrame['body'], 'mit den alten Werten wiederhergestellt'),
        'Undo stellt den Artikel trotz belegtem Slot wieder her');
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "frame_copper"', [$targetId]) === 1,
        'Artikel ist trotz belegtem Slot wieder freigeschaltet');
    inv_ok((string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_frame"', [$targetId]) === 'frame_silver',
        'Belegter Slot wird durch Undo nicht überschrieben');
    $frameRestoreLog = db_row(
        'SELECT details FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "inventory_restore" ORDER BY id DESC LIMIT 1',
        [$adminId, $targetId]
    );
    inv_ok($frameRestoreLog !== null && !str_contains((string)$frameRestoreLog['details'], 'wieder ausgerüstet'),
        'Protokoll behauptet bei belegtem Slot keine Wiederherstellung der Ausrüstung');
    inv_ok($frameRestoreLog !== null && str_contains((string)$frameRestoreLog['details'], 'Kaufdatum:'),
        'Undo protokolliert auch ohne Ausrüstung die alten Werte');

    $logCount = (int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]);
    $noCsrf = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'action' => 'admin_inventory_add',
        'item'   => 'frame_gold',
    ]);
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "frame_gold"', [$targetId]) === 0,
        'CSRF-Schutz verhindert Hinzufügen ohne Token');
    inv_ok((int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]) === $logCount,
        'CSRF-Ablehnung erzeugt keinen Log-Eintrag');

    $duplicate = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token' => $csrf,
        'action'     => 'admin_inventory_add',
        'item'       => 'frame_silver',
    ]);
    inv_ok(str_contains($duplicate['body'], 'bereits im Inventar'), 'Doppeltes Hinzufügen wird abgelehnt');
    inv_ok((int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]) === $logCount,
        'Fehlgeschlagenes Hinzufügen erzeugt keinen Log-Eintrag');

    $notOwned = $admin->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token' => $csrf,
        'action'     => 'admin_inventory_remove',
        'item'       => 'frame_gold',
    ]);
    inv_ok(str_contains($notOwned['body'], 'nicht im Inventar'), 'Entfernen eines nicht besessenen Artikels wird abgelehnt');
    inv_ok((int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]) === $logCount,
        'Fehlgeschlagenes Entfernen erzeugt keinen Log-Eintrag');

    $stranger = new InvClient($base);
    inv_ok($stranger->login($strangerName, INV_PASSWORD), 'Nicht-Admin kann sich anmelden');
    $strangerProfile = $stranger->get('/profile.php?u=' . urlencode($targetName));
    $strangerCsrf = $stranger->csrfFrom($strangerProfile['body']);
    $stranger->request('POST', '/profile.php?u=' . urlencode($targetName), [
        'csrf_token' => $strangerCsrf,
        'action'     => 'admin_inventory_add',
        'item'       => 'frame_gold',
    ]);
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "frame_gold"', [$targetId]) === 0,
        'Nicht-Admin kann nichts hinzufügen');
    inv_ok((int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]) === $logCount,
        'Nicht-Admin erzeugt keinen Log-Eintrag');

    try {
        store_inventory_admin_add($strangerUser, $targetUser, 'frame_gold');
        inv_ok(false, 'Store-Funktion lehnt Nicht-Admin ab');
    } catch (DomainException $e) {
        inv_ok(true, 'Store-Funktion lehnt Nicht-Admin ab');
    }

    // Nicht-Kosmetik darf der Admin nicht über das Inventar entfernen.
    dbq('INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "game:1", "game", 0, NOW())', [$targetId]);
    $logBeforeNonCosmetic = (int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]);
    try {
        store_inventory_admin_remove($adminUser, $targetUser, 'game:1');
        inv_ok(false, 'Nicht-Kosmetik kann nicht entfernt werden');
    } catch (DomainException $e) {
        inv_ok(true, 'Nicht-Kosmetik kann nicht entfernt werden');
    }
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "game:1"', [$targetId]) === 1,
        'Nicht-Kosmetik bleibt freigeschaltet');
    inv_ok((int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]) === $logBeforeNonCosmetic,
        'Nicht-Kosmetik erzeugt keinen Log-Eintrag');

    // Alte unbekannte Artikel bleiben entfernbar; ihre Ausrüstung wird erkannt.
    dbq('INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "legacy_unknown", "cosmetic", 0, NOW())', [$targetId]);
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_color"', [$targetId]);
    dbq('INSERT INTO user_cosmetic_equipment (user_id, slot, item_key) VALUES (?, "avatar_color", "legacy_unknown")', [$targetId]);
    dbq('UPDATE users SET avatar = "c7" WHERE id = ?', [$targetId]);
    try {
        $unknownMessage = store_inventory_admin_remove($adminUser, $targetUser, 'legacy_unknown');
        inv_ok(str_contains($unknownMessage, 'entfernt'), 'Unbekannter Artikel lässt sich entfernen');
    } catch (DomainException $e) {
        inv_ok(false, 'Unbekannter Artikel lässt sich entfernen', $e->getMessage());
    }
    inv_ok((int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = "legacy_unknown"', [$targetId]) === 0,
        'Unbekannter Artikel ist entfernt');
    inv_ok((string)db_val('SELECT avatar FROM users WHERE id = ?', [$targetId]) === '',
        'Unbekannte ausgerüstete Avatarfarbe wird zurückgesetzt');
    $unknownLog = db_row(
        'SELECT details FROM admin_actions WHERE actor_id = ? AND target_id = ? AND action = "inventory_remove" ORDER BY id DESC LIMIT 1',
        [$adminId, $targetId]
    );
    inv_ok($unknownLog !== null && str_contains((string)$unknownLog['details'], 'war ausgerüstet'),
        'Unbekannte Ausrüstung wird protokolliert');

    // Zielkonto muss existieren und aktiv sein.
    $logBeforeTargetChecks = (int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]);
    try {
        store_inventory_admin_add($adminUser, ['id' => 999999999], 'frame_gold');
        inv_ok(false, 'Hinzufügen für unbekanntes Konto wird abgelehnt');
    } catch (DomainException $e) {
        inv_ok(str_contains($e->getMessage(), 'Nutzer nicht gefunden'), 'Hinzufügen für unbekanntes Konto wird abgelehnt');
    }
    try {
        store_inventory_admin_remove($adminUser, ['id' => 999999999], 'frame_gold');
        inv_ok(false, 'Entfernen für unbekanntes Konto wird abgelehnt');
    } catch (DomainException $e) {
        inv_ok(str_contains($e->getMessage(), 'Nutzer nicht gefunden'), 'Entfernen für unbekanntes Konto wird abgelehnt');
    }

    dbq('UPDATE users SET is_active = 0 WHERE id = ?', [$targetId]);
    try {
        store_inventory_admin_add($adminUser, $targetUser, 'frame_gold');
        inv_ok(false, 'Gesperrtes Konto kann nichts hinzufügen');
    } catch (DomainException $e) {
        inv_ok(str_contains($e->getMessage(), 'gesperrt'), 'Gesperrtes Konto kann nichts hinzufügen');
    }
    try {
        store_inventory_admin_remove($adminUser, $targetUser, 'frame_gold');
        inv_ok(false, 'Gesperrtes Konto kann nichts entfernen');
    } catch (DomainException $e) {
        inv_ok(str_contains($e->getMessage(), 'gesperrt'), 'Gesperrtes Konto kann nichts entfernen');
    }
    $blockedProfile = $admin->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($blockedProfile['body'], 'Profil nicht gefunden'), 'Gesperrtes Konto hat kein öffentliches Profil');
    dbq('UPDATE users SET is_active = 1 WHERE id = ?', [$targetId]);
    inv_ok((int)db_val('SELECT COUNT(*) FROM admin_actions WHERE target_id = ? AND action IN ("inventory_add", "inventory_remove")', [$targetId]) === $logBeforeTargetChecks,
        'Zielprüfungen erzeugen keinen Log-Eintrag');

    // ------------------------------------------------------------ Sichtbarkeit
    dbq('UPDATE users SET inventory_visibility = "friends" WHERE id = ?', [$targetId]);
    $guest = new InvClient($base);
    $guestPage = $guest->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($guestPage['body'], 'zeigt das Kosmetik-Inventar nur Freunden'), 'Gast sieht den Freunde-Hinweis');
    inv_ok(!str_contains($guestPage['body'], 'Silber-Rahmen'), 'Gast sieht keine Inventar-Artikel');

    $friend = new InvClient($base);
    inv_ok($friend->login($friendName, INV_PASSWORD), 'Freund kann sich anmelden');
    $friendPage = $friend->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($friendPage['body'], 'Kosmetik &amp; Inventar'), 'Freund sieht die Inventar-Karte');
    inv_ok(str_contains($friendPage['body'], 'Silber-Rahmen'), 'Freund sieht die Inventar-Artikel');

    $strangerPage = $stranger->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($strangerPage['body'], 'zeigt das Kosmetik-Inventar nur Freunden'), 'Nicht-Freund sieht den Freunde-Hinweis');
    inv_ok(!str_contains($strangerPage['body'], 'Silber-Rahmen'), 'Nicht-Freund sieht keine Inventar-Artikel');

    // Offene Freundschaftsanfragen in beide Richtungen zählen nicht als Freunde.
    $incoming = new InvClient($base);
    inv_ok($incoming->login($incomingName, INV_PASSWORD), 'Absender einer offenen Anfrage kann sich anmelden');
    $incomingPage = $incoming->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($incomingPage['body'], 'zeigt das Kosmetik-Inventar nur Freunden'),
        'Offene eingehende Anfrage sieht den Freunde-Hinweis');
    inv_ok(!str_contains($incomingPage['body'], 'Silber-Rahmen'),
        'Offene eingehende Anfrage sieht keine Inventar-Artikel');

    $outgoing = new InvClient($base);
    inv_ok($outgoing->login($outgoingName, INV_PASSWORD), 'Empfänger einer offenen Anfrage kann sich anmelden');
    $outgoingPage = $outgoing->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($outgoingPage['body'], 'zeigt das Kosmetik-Inventar nur Freunden'),
        'Offene ausgehende Anfrage sieht den Freunde-Hinweis');
    inv_ok(!str_contains($outgoingPage['body'], 'Silber-Rahmen'),
        'Offene ausgehende Anfrage sieht keine Inventar-Artikel');

    $adminPage = $admin->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($adminPage['body'], 'Admin: Inventar verwalten'), 'Admin sieht das Inventar trotz Freunde-Einstellung');
    inv_ok(str_contains($adminPage['body'], 'Silber-Rahmen'), 'Admin sieht die Artikel trotz Freunde-Einstellung');

    $adminOwn = $admin->get('/profile.php');
    inv_ok(!str_contains($adminOwn['body'], 'Admin: Inventar verwalten'), 'Admin sieht den Verwaltungsbereich nicht am eigenen Profil');
    inv_ok(str_contains($adminOwn['body'], 'Mein Inventar'), 'Admin sieht die eigene Inventar-Karte');
    inv_ok(str_contains($adminOwn['body'], 'Sichtbar für: Alle'), 'Leere eigene Karte zeigt die Sichtbarkeit Alle');
    inv_ok(str_contains($adminOwn['body'], 'Noch keine Kosmetik im Inventar'),
        'Leere eigene Karte zeigt die Leermeldung');
    inv_ok(preg_match('~href="[^"]*settings\.php#inventar-sichtbarkeit"~', $adminOwn['body']) === 1,
        'Leere eigene Karte verlinkt auf die Einstellungen');
    inv_ok(!str_contains($adminOwn['body'], 'inventory-own-groups'),
        'Leere eigene Karte zeigt keine Artikelliste');

    $targetClient = new InvClient($base);
    inv_ok($targetClient->login($targetName, INV_PASSWORD), 'Zielnutzer kann sich anmelden');
    $ownProfile = $targetClient->get('/profile.php');
    inv_ok(!str_contains($ownProfile['body'], 'Kosmetik &amp; Inventar'), 'Eigenes Profil zeigt die eigene statt der öffentlichen Inventar-Karte');
    inv_ok(str_contains($ownProfile['body'], 'id="mein-inventar"') && str_contains($ownProfile['body'], '<h2 id="mein-inventar-title">Mein Inventar</h2>'),
        'Eigenes Profil zeigt die Karte „Mein Inventar“');
    inv_ok(preg_match('~<details class="card profile-inventory profile-inventory-own mb-3" id="mein-inventar">~', $ownProfile['body']) === 1,
        'Eigene Inventar-Karte ist ausklappbar und startet eingeklappt');
    inv_ok(str_contains($ownProfile['body'], '<summary class="profile-inventory-summary">')
        && str_contains($ownProfile['body'], 'profile-inventory-toggle-open">Anzeigen<')
        && str_contains($ownProfile['body'], 'profile-inventory-toggle-close">Ausblenden<'),
        'Zusammenfassung nennt Anzeigen und Ausblenden');
    inv_ok(str_contains($ownProfile['body'], 'Sichtbar für: Nur Freunde'), 'Eigene Karte zeigt die Sichtbarkeit Nur Freunde');
    inv_ok(!str_contains($ownProfile['body'], 'Sichtbar für: Alle'), 'Eigene Karte zeigt nicht gleichzeitig Alle');
    inv_ok(preg_match('~href="[^"]*settings\.php#inventar-sichtbarkeit"~', $ownProfile['body']) === 1
        && str_contains($ownProfile['body'], 'Sichtbarkeit ändern'),
        'Eigene Karte verlinkt auf die Inventar-Sichtbarkeit in den Einstellungen');
    inv_ok(str_contains($ownProfile['body'], 'inventory-own-groups') && str_contains($ownProfile['body'], 'Profil &amp; Extras'),
        'Eigene Karte gruppiert die Artikel');
    inv_ok(str_contains($ownProfile['body'], 'profile-inventory-body')
        && str_contains($ownProfile['body'], 'Sichtbarkeit für andere Profile'),
        'Aufgeklappte Karte enthält Sichtbarkeitszeile und Artikelgruppen');
    inv_ok(str_contains($ownProfile['body'], 'Silber-Rahmen') && str_contains($ownProfile['body'], 'Kupfer-Avatar'),
        'Eigene Karte listet die gesammelten Artikel');
    inv_ok(!str_contains($ownProfile['body'], 'admin_inventory_') && !str_contains($ownProfile['body'], 'inventory-admin-form')
        && !str_contains($ownProfile['body'], 'inventory-remove-form'),
        'Eigene Karte ist schreibgeschützt und enthält keine Verwaltungsformulare');
    $ownCardPos = strpos($ownProfile['body'], 'id="mein-inventar"');
    $playtimePos = strpos($ownProfile['body'], 'id="playtime-title"');
    inv_ok($ownCardPos !== false && $playtimePos !== false && $ownCardPos < $playtimePos,
        'Eigene Karte steht schon vor Spielzeit und Tageskarten');

    $settings = $targetClient->get('/settings.php');
    inv_ok(str_contains($settings['body'], 'Inventar-Sichtbarkeit'), 'Einstellungen zeigen die Inventar-Sichtbarkeit');
    inv_ok(str_contains($settings['body'], 'value="friends" checked'), 'Gespeicherte Freunde-Einstellung ist ausgewählt');
    $settingsCsrf = $targetClient->csrfFrom($settings['body']);
    $noToken = $targetClient->request('POST', '/settings.php', [
        'action'               => 'inventory_visibility',
        'inventory_visibility' => 'all',
    ]);
    inv_ok($noToken['code'] === 403, 'CSRF-Schutz in den Einstellungen lehnt Speichern ohne Token ab', 'HTTP ' . $noToken['code']);
    inv_ok((string)db_val('SELECT inventory_visibility FROM users WHERE id = ?', [$targetId]) === 'friends',
        'Sichtbarkeit bleibt ohne Token auf friends');
    $badToken = $targetClient->request('POST', '/settings.php', [
        'csrf_token'           => str_repeat('0', 64),
        'action'               => 'inventory_visibility',
        'inventory_visibility' => 'all',
    ]);
    inv_ok($badToken['code'] === 403, 'CSRF-Schutz in den Einstellungen lehnt falsches Token ab', 'HTTP ' . $badToken['code']);
    inv_ok((string)db_val('SELECT inventory_visibility FROM users WHERE id = ?', [$targetId]) === 'friends',
        'Sichtbarkeit bleibt bei falschem Token auf friends');
    $save = $targetClient->request('POST', '/settings.php', [
        'csrf_token'           => $settingsCsrf,
        'action'               => 'inventory_visibility',
        'inventory_visibility' => 'all',
    ]);
    inv_ok(str_contains($save['body'], 'für alle Besucher sichtbar'), 'Einstellung lässt sich auf Alle speichern');
    inv_ok((string)db_val('SELECT inventory_visibility FROM users WHERE id = ?', [$targetId]) === 'all',
        'Sichtbarkeit steht als all in der Datenbank');

    $ownAll = $targetClient->get('/profile.php');
    inv_ok(str_contains($ownAll['body'], 'Sichtbar für: Alle'), 'Eigene Karte zeigt nach dem Speichern die Sichtbarkeit Alle');
    inv_ok(!str_contains($ownAll['body'], 'Sichtbar für: Nur Freunde'), 'Eigene Karte zeigt nach dem Speichern nicht mehr Nur Freunde');
    inv_ok(str_contains($ownAll['body'], 'id="mein-inventar"') && str_contains($ownAll['body'], 'Silber-Rahmen'),
        'Eigene Karte bleibt bei Sichtbarkeit Alle mit Artikeln sichtbar');

    $guestAll = $guest->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($guestAll['body'], 'Kosmetik &amp; Inventar'), 'Gast sieht das Inventar bei all');
    inv_ok(str_contains($guestAll['body'], 'Silber-Rahmen'), 'Gast sieht die Artikel bei all');

    $saveFriends = $targetClient->request('POST', '/settings.php', [
        'csrf_token'           => $settingsCsrf,
        'action'               => 'inventory_visibility',
        'inventory_visibility' => 'friends',
    ]);
    inv_ok(str_contains($saveFriends['body'], 'nur für Freunde sichtbar'), 'Einstellung lässt sich auf Nur Freunde speichern');
    inv_ok((string)db_val('SELECT inventory_visibility FROM users WHERE id = ?', [$targetId]) === 'friends',
        'Sichtbarkeit steht als friends in der Datenbank');
    inv_ok(str_contains($saveFriends['body'], 'value="friends" checked'), 'Gespeicherte Freunde-Einstellung ist nach dem Speichern ausgewählt');
    $ownFriends = $targetClient->get('/profile.php');
    inv_ok(str_contains($ownFriends['body'], 'Sichtbar für: Nur Freunde'), 'Eigene Karte zeigt nach dem Zurückschalten wieder Nur Freunde');
    $guestFriends = $guest->get('/profile.php?u=' . urlencode($targetName));
    inv_ok(str_contains($guestFriends['body'], 'zeigt das Kosmetik-Inventar nur Freunden'), 'Gast sieht nach dem Speichern von Nur Freunde den Hinweis');
    inv_ok(!str_contains($guestFriends['body'], 'Silber-Rahmen'), 'Gast sieht nach dem Speichern von Nur Freunde keine Artikel');

    // ------------------------------------------------------------ Admin-Seiten
    $adminUserPage = $admin->get('/admin/user.php?id=' . $targetId);
    inv_ok(str_contains($adminUserPage['body'], 'Inventar-Verlauf'), 'Nutzerdetails zeigen die Inventar-Karte');
    inv_ok(str_contains($adminUserPage['body'], 'Inventar-Item hinzugefügt'), 'Nutzerdetails zeigen den Inventar-Verlauf');
    inv_ok(str_contains($adminUserPage['body'], 'Inventar-Item entfernt') && str_contains($adminUserPage['body'], 'Inventar-Item wiederhergestellt'),
        'Nutzerdetails zeigen Entfernen und Wiederherstellen');
    inv_ok(str_contains($adminUserPage['body'], 'Kaufdatum: 03.02.2025'), 'Nutzerdetails zeigen das Kaufdatum im Protokoll');
    inv_ok(!str_contains($adminUserPage['body'], '[inv:'), 'Nutzerdetails zeigen keinen internen Undo-Marker');

    $adminUsersPage = $admin->get('/admin/users.php?q=' . urlencode($targetName));
    inv_ok(str_contains($adminUsersPage['body'], 'Inventar-Item hinzugefügt'), 'Admin-Übersicht zeigt Inventar-Änderungen');
    inv_ok(!str_contains($adminUsersPage['body'], '[inv:'), 'Admin-Übersicht zeigt keinen internen Undo-Marker');
} catch (Throwable $e) {
    inv_ok(false, 'Unerwarteter Fehler', $e->getMessage());
} finally {
    inv_cleanup($createdIds, $createdNames);
    $createdIds = [];
    $createdNames = [];
}

echo $failures === 0
    ? "\nAlle Inventar-Prüfungen bestanden.\n"
    : "\n{$failures} Inventar-Prüfung(en) fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
