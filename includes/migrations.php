<?php
/**
 * Migrations-Runner (Basis für scripts/migrate.php, check.php und Adminbereich)
 * ============================================================
 * Die Migrationen liegen als SQL-Dateien in database/ (migrate-*.sql bzw.
 * migration-*.sql). Welche bereits gelaufen sind, steht in der Tabelle
 * `schema_migrations` – damit lässt sich jederzeit sagen, was noch fehlt.
 *
 * Regeln:
 *  - Migrationen müssen wiederholbar (idempotent) geschrieben sein.
 *  - Neue Dateien bekommen bei Bedarf ein numerisches Präfix (0001-…), wenn
 *    die alphabetische Reihenfolge nicht zur Abhängigkeit passt.
 *  - Eine bestehende Datenbank, die schon von Hand gepflegt wurde, wird mit
 *    `php scripts/migrate.php --baseline` registriert (ohne Ausführung).
 */

/** Verzeichnis mit den Migrationsdateien. */
function migration_dir(): string
{
    return APP_ROOT . '/database';
}

/**
 * Alle Migrationsdateien in Ausführungsreihenfolge.
 *
 * Dateien mit numerischem Präfix (0001-…) werden zuerst nach dieser Zahl
 * sortiert, alle übrigen danach alphabetisch.
 *
 * @return list<string> Dateinamen ohne Pfad
 */
function migration_files(): array
{
    $paths = array_merge(
        glob(migration_dir() . '/migrate-*.sql') ?: [],
        glob(migration_dir() . '/migration-*.sql') ?: []
    );
    $names = array_map('basename', $paths);

    usort($names, static function (string $a, string $b): int {
        $pa = preg_match('/^(\d+)-/', $a, $ma) === 1 ? (int)$ma[1] : PHP_INT_MAX;
        $pb = preg_match('/^(\d+)-/', $b, $mb) === 1 ? (int)$mb[1] : PHP_INT_MAX;
        if ($pa !== $pb) {
            return $pa <=> $pb;
        }
        return strcmp($a, $b);
    });

    return array_values($names);
}

/** Existiert die Verwaltungstabelle schon? */
function migration_table_exists(): bool
{
    try {
        db_val('SELECT COUNT(*) FROM schema_migrations');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** Verwaltungstabelle anlegen (idempotent). */
function migration_ensure_table(): void
{
    dbq(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            migration  VARCHAR(190) NOT NULL,
            applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            source     ENUM(\'run\', \'baseline\') NOT NULL DEFAULT \'run\',
            PRIMARY KEY (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/**
 * Bereits registrierte Migrationen.
 *
 * @return array<string, array{migration: string, applied_at: string, source: string}>
 */
function migration_applied(): array
{
    if (!migration_table_exists()) {
        return [];
    }
    $rows = dbq('SELECT migration, applied_at, source FROM schema_migrations ORDER BY migration')->fetchAll();
    $out = [];
    foreach ($rows as $row) {
        $out[(string)$row['migration']] = [
            'migration'  => (string)$row['migration'],
            'applied_at' => (string)$row['applied_at'],
            'source'     => (string)$row['source'],
        ];
    }
    return $out;
}

/**
 * Noch nicht registrierte Migrationen in Ausführungsreihenfolge.
 *
 * @return list<string>
 */
function migration_pending(): array
{
    $done = array_keys(migration_applied());
    return array_values(array_diff(migration_files(), $done));
}

/**
 * SQL-Datei in einzelne Anweisungen zerlegen.
 *
 * Beachtet Anführungszeichen und Kommentare, damit Semikolons in Texten
 * nicht als Statement-Ende gelten.
 *
 * @return list<string>
 */
function migration_statements(string $sql): array
{
    $out = [];
    $buf = '';
    $inSingle = $inDouble = $inBacktick = false;
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch   = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';

        // Kommentare überspringen
        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-') {
                $nl = strpos($sql, "\n", $i);
                $i = $nl === false ? $len : $nl;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
        }

        $buf .= $ch;

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            if ($inSingle && $next === "'") {   // '' als Escape
                $buf .= "'";
                $i++;
                continue;
            }
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
            $inDouble = !$inDouble;
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        } elseif ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $stmt = trim($buf);
            if ($stmt !== '') {
                $out[] = $stmt;
            }
            $buf = '';
        }
    }

    $stmt = trim($buf);
    if ($stmt !== '') {
        $out[] = $stmt;
    }

    return $out;
}

/**
 * Eine Migration ausführen (ohne sie zu registrieren).
 *
 * @return int Anzahl ausgeführter Anweisungen
 */
function migration_run_file(string $name): int
{
    $path = migration_dir() . '/' . $name;
    if (!is_file($path)) {
        throw new RuntimeException('Migrationsdatei fehlt: ' . $name);
    }
    $sql = (string)file_get_contents($path);
    $statements = migration_statements($sql);
    if (!$statements) {
        throw new RuntimeException('Keine Anweisungen in ' . $name);
    }

    $pdo = db();
    $count = 0;
    foreach ($statements as $statement) {
        // query() + closeCursor() statt exec(): Anweisungen wie EXECUTE einer
        // vorbereiteten Abfrage liefern ein Ergebnisset zurück. Bleibt das
        // offen, bricht die nächste Anweisung mit "Cannot execute queries
        // while other unbuffered queries are active" ab.
        $result = $pdo->query($statement);
        if ($result instanceof PDOStatement) {
            if ($result->columnCount() > 0) {
                $result->fetchAll();
            }
            $result->closeCursor();
        }
        $count++;
    }
    return $count;
}

/** Migration als erledigt registrieren (run = ausgeführt, baseline = übernommen). */
function migration_mark(string $name, string $source = 'run'): void
{
    dbq(
        'INSERT INTO schema_migrations (migration, source) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE applied_at = NOW(), source = VALUES(source)',
        [$name, $source]
    );
}
