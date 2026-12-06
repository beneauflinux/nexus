<?php
/**
 * Datenbankverbindung (PDO Singleton)
 * Connect-Fehler werden nicht angezeigt, sondern sauber geloggt
 * und mit einer neutralen Fehlerseite quittiert.
 */

/**
 * Datenbankverbindung (PDO Singleton).
 * $throwOnFailure = true → wirft PDOException (z. B. für check.php).
 * Standard: zeigt neutrale Wartungsseite und beendet (kein Credential-Leak).
 */
function db(bool $throwOnFailure = false): PDO
{
    static $pdo = null;
    static $failed = false;
    if ($pdo !== null) return $pdo;
    if ($failed && !$throwOnFailure) {
        // Bereits bekannter Verbindungsfehler → sauber abbrechen
        http_response_code(503);
        die('<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Wartung</title>'
            . '<style>body{background:#101114;color:#f2f3f5;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;display:grid;place-items:center;min-height:100vh;margin:0}'
            . '.box{max-width:520px;text-align:center;padding:40px;border:1px solid #2a2d35;border-radius:10px;background:#1d2026}h1{color:#36d399;margin-top:0}a{color:#58a6ff}</style></head>'
            . '<body><div class="box"><h1>Datenbank nicht erreichbar</h1>'
            . '<p>Die Datenbankverbindung konnte nicht aufgebaut werden.</p>'
            . '<p>Bitte prüfe die Zugangsdaten in <code>includes/config.php</code> und rufe '
            . '<a href="../check.php">check.php</a> auf, um die Installation zu prüfen.</p></div></body></html>');
    }

    // Host mit optionalem Port unterstützen (z. B. "127.0.0.1:3307")
    $host = DB_HOST;
    $port = null;
    if (str_contains($host, ':')) {
        [$host, $port] = explode(':', $host, 2);
    }
    $dsn = 'mysql:host=' . $host . ($port !== null ? ';port=' . $port : '') . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);

        // Zeitzone der PHP-Laufzeit an MySQL weitergeben, damit PHP time()
        // und MySQL NOW() immer dieselbe Uhr verwenden. Ohne dies waeren
        // Anti-Cheat-Zeitpruefungen (z. B. "Ergebnis zu schnell") auf Hosts
        // mit abweichender MySQL-Zeitzone unzuverlaessig.
        try {
            $offset = (new DateTimeImmutable('now'))->format('P'); // z. B. "+01:00"
            $pdo->exec("SET time_zone = '" . $offset . "'");
        } catch (Throwable $e) {
            error_log('[GamingPlatform] Zeitzone konnte nicht gesetzt werden: ' . $e->getMessage());
        }

        $failed = false;
    } catch (PDOException $e) {
        $failed = true;
        error_log('[GamingPlatform] DB-Verbindung fehlgeschlagen: ' . $e->getMessage());
        if ($throwOnFailure) throw $e;
        if (APP_DEBUG) {
            die('DB-Fehler (DEBUG): ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
        http_response_code(503);
        die('<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Wartung</title>'
            . '<style>body{background:#101114;color:#f2f3f5;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;display:grid;place-items:center;min-height:100vh;margin:0}'
            . '.box{max-width:520px;text-align:center;padding:40px;border:1px solid #2a2d35;border-radius:10px;background:#1d2026}h1{color:#36d399;margin-top:0}a{color:#58a6ff}</style></head>'
            . '<body><div class="box"><h1>Datenbank nicht erreichbar</h1>'
            . '<p>Die Datenbankverbindung konnte nicht aufgebaut werden.</p>'
            . '<p>Bitte prüfe die Zugangsdaten in <code>includes/config.php</code> und rufe '
            . '<a href="../check.php">check.php</a> auf, um die Installation zu prüfen.</p></div></body></html>');
    }

    return $pdo;
}

/** Helper: prepared statement ausführen und Statement zurückgeben */
function dbq(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

/** Helper: Einzelzeile holen */
function db_row(string $sql, array $params = []): ?array
{
    $row = dbq($sql, $params)->fetch();
    return $row === false ? null : $row;
}

/** Helper: Einzelwert holen */
function db_val(string $sql, array $params = [])
{
    $val = dbq($sql, $params)->fetchColumn();
    return $val === false ? null : $val;
}
