<?php
/**
 * NEXUS Arcade – Shop-Schema prüfen
 * ============================================================================
 * Prüft die Tabelle store_catalog_overrides in der aktuell konfigurierten
 * Datenbank. In CI läuft das direkt nach dem Import von database/database.sql
 * und stellt sicher, dass eine frische Installation dieselbe Struktur erhält
 * wie eine gewachsene Installation.
 *
 * Aufruf:
 *   php -d extension=pdo_mysql scripts/check-store-schema.php
 *
 * Exit-Code 0 = Schema in Ordnung, 1 = Abweichung.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require __DIR__ . '/../includes/init.php';

// Optional eine andere Datenbank prüfen (z. B. einen frisch importierten Dump).
$database = trim((string)($argv[1] ?? ''));
if ($database !== '') {
    if (preg_match('/^[A-Za-z0-9_]+$/', $database) !== 1) {
        fwrite(STDERR, "Ungültiger Datenbankname. Erlaubt sind Buchstaben, Ziffern und _\n");
        exit(2);
    }
    try {
        dbq('USE `' . $database . '`');
    } catch (Throwable $e) {
        fwrite(STDERR, "Datenbank nicht auswählbar: {$database}\n");
        exit(2);
    }
}

$table = 'store_catalog_overrides';
$failures = 0;
function shop_schema_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    if (!$ok) $failures++;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $label . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}
function shop_schema_null_default(?string $default): bool
{
    return $default === null || strtoupper($default) === 'NULL';
}

echo "Shop-Schema: {$table} @ " . (string)db_val('SELECT DATABASE()') . "\n";

try {
    shop_schema_check('Tabelle vorhanden', db_table_exists($table));

    $tableRow = db_row(
        'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table]
    );
    shop_schema_check(
        'InnoDB + utf8mb4_unicode_ci',
        (string)($tableRow['ENGINE'] ?? '') === 'InnoDB'
        && (string)($tableRow['TABLE_COLLATION'] ?? '') === 'utf8mb4_unicode_ci',
        (string)($tableRow['ENGINE'] ?? 'fehlt') . ' / ' . (string)($tableRow['TABLE_COLLATION'] ?? 'fehlt')
    );

    $columns = dbq(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
          ORDER BY ORDINAL_POSITION',
        [$table]
    )->fetchAll();
    $col = array_column($columns, null, 'COLUMN_NAME');
    shop_schema_check(
        'sechs Spalten in stabiler Reihenfolge',
        array_column($columns, 'COLUMN_NAME')
            === ['item_key', 'price', 'min_level', 'is_active', 'updated_by', 'updated_at']
    );
    shop_schema_check(
        'item_key varchar(64) NOT NULL',
        (string)($col['item_key']['COLUMN_TYPE'] ?? '') === 'varchar(64)'
        && (string)($col['item_key']['IS_NULLABLE'] ?? '') === 'NO'
    );
    foreach (['price', 'min_level', 'updated_by'] as $name) {
        shop_schema_check(
            "{$name} unsigned int NULL",
            preg_match('/^int(?:\(\d+\))? unsigned$/', (string)($col[$name]['COLUMN_TYPE'] ?? '')) === 1
            && (string)($col[$name]['IS_NULLABLE'] ?? '') === 'YES'
            && shop_schema_null_default($col[$name]['COLUMN_DEFAULT'] ?? null)
        );
    }
    shop_schema_check(
        'is_active tinyint(1) NOT NULL DEFAULT 1',
        (string)($col['is_active']['COLUMN_TYPE'] ?? '') === 'tinyint(1)'
        && (string)($col['is_active']['IS_NULLABLE'] ?? '') === 'NO'
        && (string)($col['is_active']['COLUMN_DEFAULT'] ?? '') === '1'
    );
    shop_schema_check(
        'updated_at datetime mit ON UPDATE',
        (string)($col['updated_at']['COLUMN_TYPE'] ?? '') === 'datetime'
        && (string)($col['updated_at']['IS_NULLABLE'] ?? '') === 'NO'
        && str_contains(strtolower((string)($col['updated_at']['COLUMN_DEFAULT'] ?? '')), 'current_timestamp')
        && str_contains(strtolower((string)($col['updated_at']['EXTRA'] ?? '')), 'on update current_timestamp')
    );

    $primary = dbq(
        "SELECT COLUMN_NAME FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY'
          ORDER BY SEQ_IN_INDEX",
        [$table]
    )->fetchAll(PDO::FETCH_COLUMN);
    shop_schema_check('Primärschlüssel nur auf item_key', $primary === ['item_key'], implode(', ', $primary));

    $fks = dbq(
        'SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
           FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
            AND REFERENCED_TABLE_NAME IS NOT NULL',
        [$table]
    )->fetchAll();
    $fk = $fks[0] ?? [];
    shop_schema_check(
        'genau ein Fremdschlüssel fk_store_override_user auf users(id)',
        count($fks) === 1
        && (string)($fk['CONSTRAINT_NAME'] ?? '') === 'fk_store_override_user'
        && (string)($fk['COLUMN_NAME'] ?? '') === 'updated_by'
        && (string)($fk['REFERENCED_TABLE_NAME'] ?? '') === 'users'
        && (string)($fk['REFERENCED_COLUMN_NAME'] ?? '') === 'id',
        count($fks) . ' Fremdschlüssel'
    );

    $rule = db_row(
        'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?
            AND CONSTRAINT_NAME = ?',
        [$table, 'fk_store_override_user']
    );
    shop_schema_check('Fremdschlüssel löscht auf SET NULL',
        (string)($rule['DELETE_RULE'] ?? '') === 'SET NULL',
        (string)($rule['DELETE_RULE'] ?? 'fehlt')
    );

    if (getenv('NEXUS_STORE_SCHEMA_EXPECT_EMPTY') === '1') {
        shop_schema_check(
            'frische Installation startet ohne Override-Zeilen',
            (int)db_val('SELECT COUNT(*) FROM store_catalog_overrides') === 0
        );
    }
} catch (Throwable $e) {
    echo '  ✗ Prüfung abgebrochen: ' . $e->getMessage() . "\n";
    $failures++;
}

echo $failures === 0 ? "\nShop-Schema OK\n" : "\n{$failures} Abweichung(en)\n";
exit($failures === 0 ? 0 : 1);
