<?php
/**
 * NEXUS Arcade – lokale Wegwerf-Datenbank (portables MariaDB)
 * ============================================================================
 * Die Instanz gehört zum Projekt statt zum Betriebssystem:
 *
 *   Binaries   C:\dev\mariadb  (oder $MARIADB_HOME)
 *   Daten      storage/devdb/data   (nicht im Repo, jederzeit löschbar)
 *   Adresse    127.0.0.1:<Port aus DB_HOST>
 *   Datenbank  DB_NAME, Benutzer DB_USER/DB_PASS – alles aus includes/config.php
 *
 * Damit braucht die Anwendung keine andere Konfiguration als vorher, und es
 * muss kein Dienst installiert oder gestartet werden.
 *
 * Aufruf:
 *   php scripts/dev-db.php status    läuft die Instanz?
 *   php scripts/dev-db.php start     starten
 *   php scripts/dev-db.php stop      herunterfahren
 *   php scripts/dev-db.php init      Datenverzeichnis anlegen, Datenbank und
 *                                    Benutzer erstellen, database.sql importieren
 *                                    und die Migrationen als eingespielt eintragen
 *   php scripts/dev-db.php reset     Datenverzeichnis löschen, dann wie init
 *
 * Alle SQL-Aufgaben laufen über den mitgelieferten mariadb-Client; das Skript
 * selbst braucht deshalb kein PDO (und funktioniert auch, wenn pdo_mysql in der
 * php.ini fehlt).
 *
 * Hinweis zu start: Der Server wird mit "start /B" von der Konsole gelöst und
 * schreibt seine Ausgabe in storage/devdb/mysqld.log. In einem normalen
 * Terminal kehrt der Befehl sofort zurück. In einer Automationsshell (CI, Agent,
 * Skript mit Prozessgruppe) kann der Aufrufer trotzdem auf den losgelösten
 * Kindprozess warten: Dann läuft der Aufruf in sein Zeitlimit, obwohl die
 * Datenbank längst erreichbar ist – mit "status" prüfen, nicht am Rückgabewert
 * des Startbefehls aufhängen.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require __DIR__ . '/../includes/init.php';

const DDB_STATE = APP_ROOT . '/storage/devdb';

$command = strtolower((string)($argv[1] ?? 'status'));
$force   = in_array('--force', array_slice($argv, 2), true);

// ------------------------------------------------------------------ Pfade

/** Wurzel der MariaDB-Installation finden. */
function ddb_home(): ?string
{
    $candidates = [
        getenv('MARIADB_HOME') ?: '',
        'C:/dev/mariadb',
        'C:/dev/mysql',
        APP_ROOT . '/.devdb/mariadb',
    ];

    foreach ($candidates as $dir) {
        if ($dir === '') continue;
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        if (is_file($dir . '/bin/mariadbd.exe') || is_file($dir . '/bin/mysqld.exe')) {
            return $dir;
        }
    }
    return null;
}

function ddb_bin(string $home, string $name): string
{
    foreach ([$name, str_replace('mariadb', 'mysql', $name), str_replace('mariadbd', 'mysqld', $name)] as $candidate) {
        $path = $home . '/bin/' . $candidate . '.exe';
        if (is_file($path)) return $path;
    }
    return $home . '/bin/' . $name . '.exe';
}

/** Port aus DB_HOST lesen ("127.0.0.1:3306" oder "localhost"). */
function ddb_port(): int
{
    $host = (string)DB_HOST;
    if (str_contains($host, ':')) {
        [, $port] = explode(':', $host, 2);
        if (ctype_digit($port)) return (int)$port;
    }
    return 3306;
}

/** Läuft auf dem Port etwas? */
function ddb_port_open(int $port): bool
{
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);
    if ($fp === false) return false;
    fclose($fp);
    return true;
}

/** Shell-Befehl ausführen, Ausgabe zurückgeben. */
function ddb_run(string $cmd, ?int &$code = null): string
{
    $lines = [];
    $code  = 0;
    exec($cmd . ' 2>&1', $lines, $code);
    return trim(implode("\n", $lines));
}

function ddb_ini(string $home): string
{
    $ini = DDB_STATE . '/my.ini';
    if (is_file($ini)) return $ini;

    $data = str_replace('\\', '/', DDB_STATE . '/data');
    $log  = str_replace('\\', '/', DDB_STATE . '/mysqld-error.log');
    $pid  = str_replace('\\', '/', DDB_STATE . '/mysqld.pid');

    $content = "[mysqld]\r\n"
        . 'basedir=' . $home . "\r\n"
        . 'datadir=' . $data . "\r\n"
        . 'port=' . ddb_port() . "\r\n"
        . "bind-address=127.0.0.1\r\n"
        . "character-set-server=utf8mb4\r\n"
        . "collation-server=utf8mb4_unicode_ci\r\n"
        . "innodb_buffer_pool_size=128M\r\n"
        . 'log-error=' . $log . "\r\n"
        . 'pid-file=' . $pid . "\r\n";

    file_put_contents($ini, $content);
    return $ini;
}

// ------------------------------------------------------------------ Aktionen

function ddb_start(string $home): bool
{
    $port = ddb_port();
    if (ddb_port_open($port)) {
        echo "  läuft bereits auf 127.0.0.1:{$port}\n";
        return true;
    }
    if (!is_dir(DDB_STATE . '/data')) {
        fwrite(STDERR, "Kein Datenverzeichnis – zuerst: php scripts/dev-db.php init\n");
        return false;
    }

    $ini   = ddb_ini($home);
    $log   = DDB_STATE . '/mysqld.log';
    $batch = DDB_STATE . '/start-server.cmd';
    $cmd   = escapeshellarg(ddb_bin($home, 'mariadbd')) . ' --defaults-file=' . escapeshellarg($ini) . ' --console';

    // Über "start /B" lösen wir den Server von dieser Konsole, damit er nach
    // dem Skript weiterläuft. stdout/stderr gehen auf NUL, sonst erbt der
    // Server die Pipe des aufrufenden Prozesses und der Aufruf endet nie.
    file_put_contents($batch, "@echo off\r\n" . $cmd . ' > ' . escapeshellarg($log) . " 2>&1\r\n");
    $devNull = ['file', 'NUL', 'w'];
    $proc = proc_open(
        'cmd /c start "" /B ' . escapeshellarg($batch),
        [0 => ['file', 'NUL', 'r'], 1 => $devNull, 2 => $devNull],
        $pipes,
        null,
        null,
        ['bypass_shell' => true]
    );
    if (is_resource($proc)) {
        proc_close($proc);
    }

    for ($i = 0; $i < 60; $i++) {
        if (ddb_port_open($port)) {
            echo "  gestartet auf 127.0.0.1:{$port} (Datenbank " . DB_NAME . ")\n";
            return true;
        }
        usleep(500000);
    }

    fwrite(STDERR, "  Start fehlgeschlagen. Log: {$log}\n");
    $logTail = @file_get_contents(DDB_STATE . '/mysqld-error.log');
    if (is_string($logTail) && $logTail !== '') {
        fwrite(STDERR, substr($logTail, -1500) . "\n");
    }
    return false;
}

function ddb_stop(string $home): bool
{
    $port = ddb_port();
    if (!ddb_port_open($port)) {
        echo "  läuft nicht\n";
        return true;
    }

    $admin = ddb_bin($home, 'mariadb-admin');
    if (is_file($admin)) {
        ddb_run(escapeshellarg($admin) . ' --protocol=TCP -h 127.0.0.1 -P ' . $port . ' -u root shutdown', $code);
    }

    for ($i = 0; $i < 40; $i++) {
        if (!ddb_port_open($port)) {
            echo "  gestoppt\n";
            return true;
        }
        usleep(250000);
    }

    // Notnagel: PID aus der Datei beenden (kein Muster-Matching).
    $pidFile = DDB_STATE . '/mysqld.pid';
    if (is_file($pidFile)) {
        $pid = (int)trim((string)file_get_contents($pidFile));
        if ($pid > 0) {
            ddb_run('taskkill /PID ' . $pid . ' /T /F');
        }
    }
    echo ddb_port_open($port) ? "  stoppt nicht – bitte Log prüfen\n" : "  gestoppt\n";
    return !ddb_port_open($port);
}

function ddb_sql(string $home, string $sql, ?string $database = null): string
{
    $client = ddb_bin($home, 'mariadb');
    $cmd = escapeshellarg($client) . ' --protocol=TCP -h 127.0.0.1 -P ' . ddb_port() . ' -u root';
    if ($database !== null) {
        $cmd .= ' ' . escapeshellarg($database);
    }
    return ddb_run($cmd . ' -e ' . escapeshellarg($sql), $code);
}

function ddb_init(string $home): bool
{
    if (is_dir(DDB_STATE . '/data') && !ddb_needs_first_init()) {
        echo "  Datenverzeichnis existiert bereits (neu aufsetzen: --force oder reset)\n";
        return ddb_start($home);
    }

    if (!is_dir(DDB_STATE)) {
        mkdir(DDB_STATE, 0775, true);
    }

    echo "  Datenverzeichnis anlegen …\n";
    $install = ddb_bin($home, 'mariadb-install-db');
    // mariadb-install-db kennt kein --basedir; es leitet die Wurzel aus dem
    // eigenen Pfad ab und legt die Systemtabellen an.
    $out = ddb_run(
        escapeshellarg($install) . ' --datadir=' . escapeshellarg(str_replace('\\', '/', DDB_STATE . '/data')),
        $code
    );
    if ($code !== 0) {
        fwrite(STDERR, "  mariadb-install-db fehlgeschlagen:\n{$out}\n");
        return false;
    }

    if (!ddb_start($home)) {
        return false;
    }

    $db   = '`' . str_replace('`', '', (string)DB_NAME) . '`';
    $user = (string)DB_USER;
    $pass = "'" . str_replace("'", "''", (string)DB_PASS) . "'";

    echo "  Datenbank {$db} und Benutzer {$user} anlegen …\n";
    ddb_sql($home, "CREATE DATABASE IF NOT EXISTS {$db} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    ddb_sql($home, "CREATE USER IF NOT EXISTS '{$user}'@'%' IDENTIFIED BY {$pass}");
    ddb_sql($home, "ALTER USER '{$user}'@'%' IDENTIFIED BY {$pass}");
    ddb_sql($home, "GRANT ALL PRIVILEGES ON {$db}.* TO '{$user}'@'%'");
    ddb_sql($home, 'FLUSH PRIVILEGES');

    echo "  database/database.sql importieren …\n";
    $dump   = APP_ROOT . '/database/database.sql';
    $client = ddb_bin($home, 'mariadb');
    $out = ddb_run(
        escapeshellarg($client) . ' --protocol=TCP -h 127.0.0.1 -P ' . ddb_port() . ' -u root '
        . escapeshellarg((string)DB_NAME) . ' < ' . escapeshellarg($dump),
        $code
    );
    if ($code !== 0) {
        fwrite(STDERR, "  Import fehlgeschlagen:\n{$out}\n");
        return false;
    }

    // Frische Installation = aktueller Stand aus database.sql. Die vorhandenen
    // Migrationsdateien werden deshalb als eingespielt registriert (README).
    $php  = escapeshellarg(PHP_BINARY);
    $flag = extension_loaded('pdo_mysql') ? '' : ' -d extension=pdo_mysql';
    ddb_run($php . $flag . ' ' . escapeshellarg(APP_ROOT . '/scripts/migrate.php') . ' --baseline', $code);

    $games = ddb_sql($home, 'SELECT COUNT(*) FROM games', (string)DB_NAME);
    echo "  fertig: " . (trim($games) !== '' ? trim($games) : '?') . " Spiele importiert\n";
    return true;
}

/** Datenverzeichnis ohne Systemtabellen (abgebrochener init)? */
function ddb_needs_first_init(): bool
{
    return !is_file(DDB_STATE . '/data/mysql/user.frm')
        && !is_file(DDB_STATE . '/data/mysql/user.ibd');
}

// ------------------------------------------------------------------ Ausführung

$home = ddb_home();
if ($home === null) {
    fwrite(STDERR, "MariaDB nicht gefunden. Erwartet: C:/dev/mariadb/bin/mariadbd.exe\n");
    fwrite(STDERR, "Alternativ MARIADB_HOME auf das entpackte Verzeichnis setzen.\n");
    exit(2);
}

echo "MariaDB: {$home}\n";
echo "Daten:   " . DDB_STATE . "/data\n";
echo "Adresse: 127.0.0.1:" . ddb_port() . " · Datenbank " . DB_NAME . "\n\n";

switch ($command) {
    case 'status':
        echo ddb_port_open(ddb_port())
            ? "  läuft auf 127.0.0.1:" . ddb_port() . "\n"
            : "  läuft nicht\n";
        exit(0);

    case 'start':
        exit(ddb_start($home) ? 0 : 1);

    case 'stop':
        exit(ddb_stop($home) ? 0 : 1);

    case 'init':
        if ($force && is_dir(DDB_STATE . '/data')) {
            ddb_stop($home);
            ddb_remove_data();
        }
        exit(ddb_init($home) ? 0 : 1);

    case 'reset':
        ddb_stop($home);
        ddb_remove_data();
        exit(ddb_init($home) ? 0 : 1);

    default:
        fwrite(STDERR, "Unbekannter Befehl \"{$command}\". Nutze: status, start, stop, init, reset\n");
        exit(2);
}

function ddb_remove_data(): void
{
    $data = DDB_STATE . '/data';
    if (!is_dir($data)) return;
    echo "  Datenverzeichnis löschen …\n";
    ddb_run('rmdir /S /Q ' . escapeshellarg(str_replace('/', '\\', $data)));
}
