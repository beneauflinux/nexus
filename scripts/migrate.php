<?php
/**
 * Migrations-Runner (nur Kommandozeile)
 * ============================================================
 * Spielt alle noch nicht registrierten Migrationen aus database/ ein.
 * Welche das sind, steht in der Tabelle `schema_migrations`.
 *
 *   php scripts/migrate.php                 # ausstehende Migrationen einspielen
 *   php scripts/migrate.php --dry-run       # nur zeigen, was laufen würde
 *   php scripts/migrate.php --status        # Übersicht: eingespielt / offen
 *   php scripts/migrate.php --baseline      # alle Dateien als erledigt eintragen,
 *                                           # OHNE sie auszuführen (bestehende DB,
 *                                           # die von Hand gepflegt wurde)
 *   php scripts/migrate.php --baseline --except=migrate-stack-grow.sql
 *                                           # übernehmen, aber eine Datei offen lassen
 *
 * Wichtig: Migrationen müssen wiederholbar geschrieben sein. DDL in MySQL
 * committet sofort, ein Rollback bei Fehlern gibt es deshalb nicht.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Dieses Skript läuft nur auf der Kommandozeile.');
}

require_once __DIR__ . '/../includes/init.php';

$optDirs = [
    'dry' => false,
    'baseline' => false,
    'status' => false,
    'except' => [],
];

function migrate_usage(): void
{
    echo <<<TXT
NEXUS Arcade – Migrationen einspielen

  php scripts/migrate.php                 ausstehende Migrationen ausführen
  php scripts/migrate.php --dry-run       nur anzeigen, was laufen würde
  php scripts/migrate.php --status        Übersicht eingespielt/offen
  php scripts/migrate.php --baseline      alles als erledigt eintragen (ohne Ausführung)
          --except=datei.sql[,datei.sql]  ... außer diesen Dateien
  php scripts/migrate.php --help          diese Hilfe

TXT;
}

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $optDirs['dry'] = true;
    } elseif ($arg === '--baseline') {
        $optDirs['baseline'] = true;
    } elseif ($arg === '--status') {
        $optDirs['status'] = true;
    } elseif (strncmp($arg, '--except=', 9) === 0) {
        $optDirs['except'] = array_values(array_filter(array_map('trim', explode(',', substr($arg, 9))), static fn($v) => $v !== ''));
    } elseif ($arg === '--help' || $arg === '-h') {
        migrate_usage();
        exit(0);
    } else {
        fwrite(STDERR, "Unbekannte Option: {$arg}\n\n");
        migrate_usage();
        exit(2);
    }
}

$files   = migration_files();
$applied = migration_applied();
$pending = array_values(array_diff($files, array_keys($applied)));

echo "NEXUS Arcade – Migrationen\n";
echo "  Datenbank: " . DB_NAME . " @ " . DB_HOST . "\n";
echo "  Dateien:   " . count($files) . " in database/\n";
echo "  Registriert: " . count($applied) . " · offen: " . count($pending) . "\n";

// ------------------------------------------------------------------ Status
if ($optDirs['status']) {
    echo "\n";
    foreach ($files as $file) {
        $done = $applied[$file] ?? null;
        if ($done) {
            echo "  ✓ {$file}  ({$done['applied_at']}, {$done['source']})\n";
        } else {
            echo "  · {$file}  (offen)\n";
        }
    }
    echo "\n";
    exit(0);
}

// ------------------------------------------------------------------ Trockenlauf
if ($optDirs['dry']) {
    if (!$pending) {
        echo "\nNichts zu tun – alle Migrationen sind registriert.\n\n";
        exit(0);
    }
    echo "\nWürde ausgeführt (" . count($pending) . "):\n";
    foreach ($pending as $file) {
        echo "  → {$file}\n";
    }
    echo "\nTrockenlauf: Es wurde nichts geändert. Anwenden mit: php scripts/migrate.php\n\n";
    exit(0);
}

// ------------------------------------------------------------------ Baseline
if ($optDirs['baseline']) {
    $unknown = array_diff($optDirs['except'], $files);
    if ($unknown) {
        fwrite(STDERR, "Unbekannte Datei(en) in --except: " . implode(', ', $unknown) . "\n");
        exit(2);
    }

    $targets = array_values(array_diff($files, $optDirs['except']));
    migration_ensure_table();
    echo "\nAls bereits eingespielt eintragen (" . count($targets) . ", ohne Ausführung):\n";
    foreach ($targets as $file) {
        migration_mark($file, 'baseline');
        echo "  ✓ {$file}\n";
    }
    if ($optDirs['except']) {
        echo "\nAusgenommen (bleiben offen): " . implode(', ', $optDirs['except']) . "\n";
        echo "Diese mit `php scripts/migrate.php` einspielen.\n";
    }
    echo "\n";
    exit(0);
}

// ------------------------------------------------------------------ Ausführen
if (!$pending) {
    echo "\nNichts zu tun – alle Migrationen sind eingespielt.\n\n";
    exit(0);
}

migration_ensure_table();
echo "\nFühre " . count($pending) . " Migration(en) aus:\n";
$failed = 0;
foreach ($pending as $file) {
    try {
        $count = migration_run_file($file);
        migration_mark($file, 'run');
        echo "  ✓ {$file} ({$count} Anweisung" . ($count === 1 ? '' : 'en') . ")\n";
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "  ✗ {$file}: " . $e->getMessage() . "\n");
        fwrite(STDERR, "\nAbbruch – diese Migration ist NICHT registriert und läuft beim nächsten Aufruf erneut.\n");
        break;
    }
}

if ($failed > 0) {
    exit(1);
}

echo "\nFertig – " . count($pending) . " Migration(en) eingespielt.\n\n";
exit(0);
