<?php
/**
 * Installationsprüfung – prüft Datenbank, Tabellen, PHP-Umgebung und Verzeichnisse.
 * Diese Datei ist zugleich die Grundlage für admin/check.php und muss auf dem
 * Server bleiben, solange der System-Check im Admin-Bereich verlinkt ist.
 */
require_once __DIR__ . '/includes/init.php';

// Wird von admin/check.php gesetzt. Direkt aufgerufen bleibt der Check die
// öffentliche Installationsprüfung.
$adminCheck = $adminCheck ?? false;

/**
 * Diese Seite zeigt interne Systemdetails (Datenbankname, Versionen, Tabellen).
 * Deshalb ist sie nur für Administratoren sichtbar.
 *
 * Ausnahme: Solange noch kein Admin existiert (frische Installation) oder die
 * Rolle-Spalte fehlt, muss der Check erreichbar bleiben – sonst könnte man die
 * Installation nicht prüfen, bevor man sich zum Admin macht.
 */
$hasAdmin = false;
try {
    $hasAdmin = (int) db_val("SELECT COUNT(*) FROM users WHERE role = 'admin'") > 0;
} catch (Throwable $e) {
    $hasAdmin = false;
}
if ($hasAdmin) {
    require_admin();
}

// Einzelheiten (PHP-/MySQL-Version, Datenbankname, Tabellen, Pfade) zeigen wir
// nur angemeldeten Admins. Ohne Admin – also bei der Erstinstallation – bleibt
// nur das Gesamtergebnis sichtbar.
$showDetails = $hasAdmin;

$checks = [];
$add = function (string $group, string $name, bool $ok, string $detail = '', bool $warn = false) use (&$checks) {
    $checks[$group][] = ['name' => $name, 'ok' => $ok, 'detail' => $detail, 'warn' => $warn];
};

// ---------------------------------------------------------------- PHP-Umgebung
$versionOk = version_compare(PHP_VERSION, '7.4.0', '>=');
$add('PHP-Umgebung', 'PHP-Version ≥ 7.4', $versionOk, 'Installiert: PHP ' . PHP_VERSION . ($versionOk ? '' : ' – ZU ALT!'));

foreach (['pdo_mysql' => 'MySQL-Treiber (PDO)', 'json' => 'JSON', 'session' => 'Sessions', 'mbstring' => 'Multibyte-Strings', 'filter' => 'Filter', 'hash' => 'Hashing'] as $ext => $label) {
    $add('PHP-Umgebung', $label, extension_loaded($ext), 'Extension: ' . $ext);
}

$funcsOk = function_exists('password_hash') && function_exists('password_verify') && function_exists('random_bytes');
$add('PHP-Umgebung', 'Sicherheitsfunktionen verfügbar', $funcsOk, 'password_hash, password_verify, random_bytes');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || (($_SERVER['SERVER_PORT'] ?? '') === '443')
      || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$add('PHP-Umgebung', 'HTTPS aktiv', $https, $https ? 'Verbindung verschlüsselt' : 'Achtung: Ohne HTTPS sind Cookies nicht "secure" – Zertifikat aktivieren!', !$https);

// ---------------------------------------------------------------- Konfiguration
$configured = !(DB_NAME === 'gaming_platform' && DB_USER === 'benutzername');
$add('Konfiguration', 'config.php Zugangsdaten', true,
    'Datenbank: ' . e(DB_NAME) . ' @ ' . e(DB_HOST) . ($configured ? '' : ' – NOCH STANDARDWERTE! Bitte echte Zugangsdaten eintragen.'), !$configured);

// ---------------------------------------------------------------- Datenbank
$dbOk = false;
try {
    $pdo = db(true);
    $dbOk = true;
    $serverInfo = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    $add('Datenbank', 'Verbindung erfolgreich', true, 'MySQL/MariaDB ' . $serverInfo);
} catch (Exception $e) {
    $add('Datenbank', 'Verbindung fehlgeschlagen', false, 'Zugangsdaten in includes/config.php prüfen! (Details im Fehlerlog)');
}

$requiredTables = ['users', 'user_stats', 'games', 'game_scores', 'game_saves', 'game_sessions',
                   'point_transactions', 'xp_transactions', 'friendships', 'remember_tokens',
                   'login_attempts', 'contact_requests', 'achievements', 'user_achievements', 'leaderboard_cache',
                   'game_rooms', 'game_invitations', 'game_participants', 'multiplayer_matches',
                   'chess_ratings', 'chess_rating_history', 'analytics_pageviews', 'analytics_daily',
                   'daily_challenges', 'daily_attempts', 'user_daily_streaks', 'user_quest_claims',
                   'user_entitlements', 'user_cosmetic_equipment', 'user_showcase', 'user_profile_looks', 'user_profile_look_previous', 'user_trophy_showcase', 'user_consumables',
                   'store_catalog_overrides', 'wordle_words', 'wordle_daily_words', 'admin_actions', 'user_game_settings'];
if ($dbOk) {
    $existing = db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($requiredTables as $t) {
        $ok = in_array($t, $existing, true);
        $add('Datenbank', 'Tabelle "' . $t . '"', $ok, $ok ? 'existiert' : 'FEHLT – database.sql importieren bzw. Migration ausführen!');
    }

    // Nachträglich ergänzte Spalten: Tabelle => [Spalte => zuständige Migration]
    $requiredColumns = [
        'users' => [
            'birthdate'           => 'migrate-consent-analytics.sql',
            'terms_accepted_at'   => 'migrate-consent-analytics.sql',
            'analytics_consent'   => 'migrate-consent-analytics.sql',
            'analytics_consent_at' => 'migrate-consent-analytics.sql',
            'username_changes'    => 'migrate-store_5-username-change.sql',
            'game_autostart'      => 'migrate-game-autostart.sql',
            'game_quick_start'    => 'migrate-game-settings.sql',
            'game_reduce_motion'  => 'migrate-game-settings.sql',
            'calm_mode'           => 'migrate-calm-mode.sql',
            'inventory_visibility' => 'migrate-profile-inventory-visibility.sql',
            'showcase_visibility' => 'migrate-profile-showcase-visibility.sql',
            'is_test'             => 'migrate-test-accounts.sql',
        ],
        'user_stats' => [
            'points_spent' => 'migrate-store.sql',
        ],
        'games' => [
            'is_premium' => 'migrate-store.sql',
            'unlock_price' => 'migrate-store.sql',
            'unlock_min_level' => 'migrate-store.sql',
            'boss_enabled' => 'migrate-store.sql',
            'boss_price' => 'migrate-store.sql',
            'boss_min_level' => 'migrate-store.sql',
        ],
        'game_scores' => [
            'assisted' => 'migrate-store.sql',
        ],
        'daily_attempts' => [
            'assisted' => 'migrate-store-daily-assisted.sql',
        ],
        'chess_ratings' => [
            'assessed_at' => 'migrate-chess-selfassessment.sql',
        ],
        'admin_actions' => [
            'note' => 'migrate-admin-action-notes.sql',
        ],
        'user_game_settings' => [
            'quick_start'   => 'migrate-game-settings.sql',
            'reduce_motion' => 'migrate-game-settings.sql',
            'updated_at'    => 'migrate-game-settings.sql',
        ],
    ];
    foreach ($requiredColumns as $table => $columns) {
        if (!in_array($table, $existing, true)) continue;
        $present = db()->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($columns as $column => $migration) {
            $ok = in_array($column, $present, true);
            $add('Datenbank', 'Spalte ' . $table . '.' . $column, $ok,
                $ok ? 'existiert' : 'FEHLT – database/' . $migration . ' importieren!');
        }
    }

    // Migrationsstand: Dateien aus database/ gegen schema_migrations
    $pendingMigrations = migration_pending();
    $migrationDetail = $pendingMigrations
        ? count($pendingMigrations) . ' offen: ' . implode(', ', array_slice($pendingMigrations, 0, 3))
            . (count($pendingMigrations) > 3 ? ' …' : '') . ' – php scripts/migrate.php ausführen'
        : 'alle ' . count(migration_files()) . ' Migrationen registriert';
    $add('Datenbank', 'Migrationen eingespielt', $pendingMigrations === [], $migrationDetail, true);

    // Konten ohne Statistik-Zeile können sich zwar anmelden (Login zieht die
    // Zeile nach), ihre Punkte/XP wären bis dahin aber unsichtbar. Deshalb als
    // Warnung sichtbar machen, statt still zu bleiben.
    $missingStats = (int)db_val(
        'SELECT COUNT(*) FROM users u LEFT JOIN user_stats s ON s.user_id = u.id WHERE s.user_id IS NULL'
    );
    $add('Datenbank', 'Alle Konten haben eine Statistik-Zeile', $missingStats === 0,
        $missingStats === 0
            ? 'keine Lücken'
            : $missingStats . ' Konto/Konten ohne user_stats-Zeile – database/migrate-user-stats-backfill.sql einspielen (php scripts/migrate.php)',
        true);

    $gameCount = (int)db_val('SELECT COUNT(*) FROM games');
    $achCount  = (int)db_val('SELECT COUNT(*) FROM achievements');
    $add('Datenbank', 'Spiele-Seed-Daten', $gameCount >= 12, $gameCount . ' Spiele registriert (erwartet: mindestens 12)');
    $add('Datenbank', 'Achievement-Seed-Daten', $achCount >= 76, $achCount . ' Achievements definiert (erwartet: mindestens 76)');
}

// ---------------------------------------------------------------- Verzeichnisse
foreach (['storage/logs' => 'Fehler-Logs', 'storage/uploads' => 'Uploads (reserviert)'] as $dir => $label) {
    $path = APP_ROOT . '/' . $dir;
    if (!is_dir($path)) @mkdir($path, 0775, true);
    $ok = is_dir($path) && is_writable($path);
    $add('Verzeichnisse', $label . ' (' . $dir . ')', $ok, $ok ? 'beschreibbar' : 'NICHT beschreibbar – Rechte prüfen (z. B. 755/775)', !$ok);
}

page_header(['title' => ($adminCheck ? 'System-Check – Admin – ' : 'System-Check – ') . APP_NAME, 'nav' => $adminCheck ? 'admin' : 'check']);
?>

<main>
    <div class="container section" style="max-width: 860px;">
        <?php if ($adminCheck): ?>
        <?= admin_subnav('check') ?>
        <?php endif; ?>

        <div class="section-head">
            <div>
                <h1>System-Check</h1>
                <p class="sub">Prüft Datenbank, Tabellen, PHP-Umgebung und Verzeichnisse</p>
            </div>
        </div>

        <?php
        $allOk = true; $anyFail = false; $failGroups = [];
        foreach ($checks as $group => $items) {
            $groupFail = false;
            foreach ($items as $c) {
                if (!$c['ok'] && !$c['warn']) { $anyFail = true; $groupFail = true; }
                if (!$c['ok']) $allOk = false;
            }
            if ($groupFail) $failGroups[] = $group;
        }

        if ($showDetails) {
            foreach ($checks as $group => $items) {
                echo '<div class="card mb-2"><h3 style="margin-bottom:12px;">' . e($group) . '</h3>';
                foreach ($items as $c) {
                    $stateIcon = $c['ok'] ? icon('check', 15) : ($c['warn'] ? icon('alert', 15) : icon('close', 15));
                    $color = $c['ok'] ? 'var(--success)' : ($c['warn'] ? 'var(--warning)' : 'var(--danger)');
                    echo '<div class="flex items-center gap-1 mb-1" style="padding:9px 12px; background:var(--bg-soft); border-radius:var(--radius-sm); border:1px solid var(--border);">'
                       . '<strong style="color:' . $color . '; width:22px;">' . $stateIcon . '</strong>'
                       . '<div style="flex:1;"><strong>' . e($c['name']) . '</strong>'
                       . ($c['detail'] ? '<br><span class="text-muted" style="font-size:.82rem;">' . $c['detail'] . '</span>' : '')
                       . '</div></div>';
                }
                echo '</div>';
            }
        }
        ?>

        <div class="card center <?= $anyFail ? '' : '' ?>">
            <?php if (!$showDetails): ?>
            <p class="text-muted">
                Details (PHP-/MySQL-Version, Datenbankname, Tabellen, Pfade) sehen nur angemeldete Administratoren.
                <?php if ($failGroups): ?><br>Betroffene Bereiche: <?= e(implode(', ', $failGroups)) ?>.<?php endif; ?>
                <br><a href="<?= url('login.php?redirect=check.php') ?>">Als Admin anmelden</a>
            </p>
            <?php endif; ?>
            <?php if ($anyFail): ?>
                <h3 style="color:var(--danger);">Es gibt Probleme</h3>
                <p class="text-muted">Behebe die roten Punkte (database.sql importieren, config.php ausfüllen) und lade diese Seite neu.</p>
                <a class="btn btn-secondary" href="<?= url($adminCheck ? 'admin/check.php' : 'check.php') ?>">Prüfung wiederholen</a>
            <?php else: ?>
                <h3 style="color:var(--success);">Alles bereit</h3>
                <p class="text-muted">Die Plattform ist vollständig installiert und einsatzbereit.
                Der Check ist auch im Admin-Bereich unter "System-Check" verlinkt.</p>
                <a class="btn btn-primary" href="<?= url('admin/index.php') ?>">Admin Panel</a>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php page_footer();
