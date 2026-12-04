#!/usr/bin/env php
<?php
/**
 * Prüft die GitHub-Workflows auf YAML- und Actions-Fehler.
 *
 *   php scripts/check-workflows.php
 *   php scripts/check-workflows.php --dir=Pfad/zu/.github/workflows
 *   php scripts/check-workflows.php --no-download
 *   php scripts/check-workflows.php --fallback
 *
 * Ist actionlint installiert (oder über ACTIONLINT gesetzt), läuft die
 * vollständige Prüfung. Fehlt es, lädt das Skript einmalig die in
 * .github/actionlint.env gepinnte Version samt SHA-256-Prüfung nach
 * .git/nexus-tools/ und prüft damit identisch zu CI. Ohne Netz oder mit
 * --no-download bleibt die konservative YAML-Vorprüfung, die vor allem
 * unquotierte Doppelpunkte in name-Werten findet.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Dieses Skript läuft nur auf der Kommandozeile.\n");
}

$root          = dirname(__DIR__);
$workflowDir   = $root . '/.github/workflows';
$allowDownload = getenv('CHECK_WORKFLOWS_NO_DOWNLOAD') !== '1';
$forceFallback = getenv('CHECK_WORKFLOWS_FORCE_FALLBACK') === '1';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "NEXUS Arcade – Workflow-Prüfung\n\n";
        echo "  php scripts/check-workflows.php\n";
        echo "  php scripts/check-workflows.php --dir=Pfad/zu/.github/workflows\n";
        echo "  php scripts/check-workflows.php --no-download\n";
        echo "  php scripts/check-workflows.php --fallback\n\n";
        echo "Ohne --dir wird .github/workflows im Projekt geprüft.\n";
        echo "actionlint wird bei Bedarf in der gepinnten Version geladen.\n";
        exit(0);
    }

    if (str_starts_with($arg, '--dir=')) {
        $dir = substr($arg, 6);
        if ($dir === '') {
            fwrite(STDERR, "✗ --dir= braucht einen Pfad.\n");
            exit(2);
        }
        if (!is_absolute_path($dir)) {
            $dir = $root . '/' . $dir;
        }
        $workflowDir = $dir;
        continue;
    }

    if ($arg === '--no-download') {
        $allowDownload = false;
        continue;
    }

    if ($arg === '--fallback') {
        $forceFallback = true;
        continue;
    }

    fwrite(STDERR, "✗ Unbekannte Option: {$arg}\n");
    fwrite(STDERR, "  Hilfe: php scripts/check-workflows.php --help\n");
    exit(2);
}

$workflowDir = rtrim(str_replace('\\', '/', $workflowDir), '/');
$files       = is_dir($workflowDir) ? glob($workflowDir . '/*.{yml,yaml}', GLOB_BRACE) : [];
$files       = array_values(array_filter($files ?: [], 'is_file'));
sort($files);

echo "NEXUS Arcade – Workflow-Prüfung\n";
echo "  Verzeichnis: {$workflowDir}\n";
echo '  Dateien:     ' . count($files) . "\n\n";

if ($files === []) {
    fwrite(STDERR, "✗ Keine Workflow-Dateien in {$workflowDir} gefunden.\n");
    exit(2);
}

$actionlint = null;
if ($forceFallback) {
    echo "actionlint übersprungen – konservative YAML-Vorprüfung.\n\n";
} else {
    $actionlint = resolve_actionlint($root, load_actionlint_pin($root), $allowDownload);
}

if ($actionlint !== null) {
    $version = actionlint_version($actionlint);
    echo "actionlint: {$actionlint}" . ($version !== null ? " ({$version})" : '') . "\n\n";

    $command = escapeshellarg($actionlint) . ' -color -shellcheck= -pyflakes=';
    foreach ($files as $file) {
        $command .= ' ' . escapeshellarg($file);
    }

    $exitCode = 1;
    passthru($command, $exitCode);
    if ($exitCode !== 0) {
        fwrite(STDERR, "\n✗ actionlint hat Fehler gefunden.\n");
        exit($exitCode > 0 ? $exitCode : 1);
    }

    echo "\n✓ Workflow-Dateien sind sauber.\n";
    exit(0);
}

if (!$forceFallback) {
    echo "actionlint ist nicht verfügbar – konservative YAML-Vorprüfung.\n";
    echo "Vollständige Prüfung: https://github.com/rhysd/actionlint/releases\n\n";
}

$errors = [];
foreach ($files as $file) {
    foreach (workflow_fallback_errors($file) as $error) {
        $errors[] = $error;
    }
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, "✗ {$error}\n");
    }
    fwrite(STDERR, "\n✗ " . count($errors) . " Workflow-Fehler gefunden.\n");
    echo "Tipp: Wert in Anführungszeichen setzen, z. B. name: \"Frischimport: Shop-Schema prüfen\".\n";
    exit(1);
}

echo "✓ Keine offensichtlichen YAML-Fehler gefunden.\n";
exit(0);

function is_absolute_path(string $path): bool
{
    return str_starts_with($path, '/')
        || str_starts_with($path, '\\')
        || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;
}

/**
 * Liest Version und Prüfsummen aus .github/actionlint.env.
 *
 * @return array<string, string>
 */
function load_actionlint_pin(string $root): array
{
    $file = $root . '/.github/actionlint.env';
    if (!is_file($file)) {
        return [];
    }

    $values = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim(str_replace("\r", '', $line));
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $separator = strpos($line, '=');
        if ($separator === false) {
            continue;
        }
        $key   = trim(substr($line, 0, $separator));
        $value = trim(substr($line, $separator + 1));
        if ($key !== '' && $value !== '') {
            $values[$key] = $value;
        }
    }

    return $values;
}

/**
 * Ermittelt Download-Ziel, Archiv und Prüfsumme für die lokale Plattform.
 *
 * @param array<string, string> $pin
 * @return array{version:string, os:string, arch:string, sha256:string, asset:string, url:string, binary:string, zip:bool}|null
 */
function actionlint_target(array $pin): ?array
{
    $version = $pin['ACTIONLINT_VERSION'] ?? '';
    if ($version === '') {
        return null;
    }

    $os = match (PHP_OS_FAMILY) {
        'Windows' => 'windows',
        'Linux'   => 'linux',
        'Darwin'  => 'darwin',
        default   => null,
    };

    $arch = strtolower(php_uname('m'));
    $arch = match (true) {
        in_array($arch, ['x86_64', 'amd64'], true) => 'amd64',
        in_array($arch, ['aarch64', 'arm64'], true)  => 'arm64',
        default                                     => null,
    };

    if ($os === null || $arch === null) {
        return null;
    }

    $sha = $pin['ACTIONLINT_SHA256_' . strtoupper($os) . '_' . strtoupper($arch)] ?? '';
    if ($sha === '') {
        return null;
    }

    $isZip = $os === 'windows';
    $asset = "actionlint_{$version}_{$os}_{$arch}." . ($isZip ? 'zip' : 'tar.gz');

    return [
        'version' => $version,
        'os'      => $os,
        'arch'    => $arch,
        'sha256'  => strtolower($sha),
        'asset'   => $asset,
        'url'     => "https://github.com/rhysd/actionlint/releases/download/v{$version}/{$asset}",
        'binary'  => $isZip ? 'actionlint.exe' : 'actionlint',
        'zip'     => $isZip,
    ];
}

/**
 * Pfad des zwischengespeicherten actionlint-Binaries.
 *
 * @param array{version:string, binary:string} $target
 */
function actionlint_cache_binary(string $root, array $target): string
{
    $gitDir = $root . '/.git';
    $base   = is_dir($gitDir) ? $gitDir . '/nexus-tools' : sys_get_temp_dir() . '/nexus-tools';

    return $base . '/actionlint-' . $target['version'] . '/' . $target['binary'];
}

/**
 * Bevorzugt ACTIONLINT, dann den Cache, dann PATH; lädt die gepinnte
 * Version bei Bedarf und fällt sonst auf die lokale Vorprüfung zurück.
 *
 * @param array<string, string> $pin
 */
function resolve_actionlint(string $root, array $pin, bool $allowDownload): ?string
{
    $expected = $pin['ACTIONLINT_VERSION'] ?? null;
    $target   = actionlint_target($pin);

    $override = getenv('ACTIONLINT');
    if (is_string($override) && $override !== '') {
        if (is_file($override)) {
            warn_actionlint_version($override, $expected, 'ACTIONLINT');
            return $override;
        }
        fwrite(STDERR, "! ACTIONLINT zeigt auf keine Datei: {$override}\n");
    }

    if ($target !== null) {
        $cached = actionlint_cache_binary($root, $target);
        if (is_file($cached)) {
            if (actionlint_version($cached) === $target['version']) {
                return $cached;
            }
            @unlink($cached);
        }
    }

    $pathBinary = find_command('actionlint');
    if ($pathBinary !== null) {
        $actual = actionlint_version($pathBinary);
        if ($expected === null || $actual === $expected) {
            return $pathBinary;
        }

        fwrite(STDERR, '! actionlint ' . ($actual ?? 'unbekannt') . " im PATH, CI prüft mit {$expected}.\n");
        if ($allowDownload && $target !== null) {
            $fetched = fetch_actionlint($root, $target);
            if ($fetched !== null) {
                return $fetched;
            }
        }
        fwrite(STDERR, "! Es bleibt bei der lokalen Version – Ergebnisse können von CI abweichen.\n");
        return $pathBinary;
    }

    if ($target === null) {
        if ($expected !== null) {
            fwrite(STDERR, '! Für ' . PHP_OS_FAMILY . '/' . php_uname('m') . " ist kein Download hinterlegt.\n");
        }
        return null;
    }

    if (!$allowDownload) {
        fwrite(STDERR, "! Automatischer Download ist deaktiviert – lokale Prüfung nutzt den Fallback.\n");
        return null;
    }

    return fetch_actionlint($root, $target);
}

/**
 * Lädt das gepinnte Archiv, prüft die SHA-256-Summe und entpackt es.
 *
 * @param array{version:string, sha256:string, asset:string, url:string, binary:string, zip:bool} $target
 */
function fetch_actionlint(string $root, array $target): ?string
{
    $binary = actionlint_cache_binary($root, $target);
    $dir    = dirname($binary);

    if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        fwrite(STDERR, "✗ Cache-Verzeichnis konnte nicht angelegt werden: {$dir}\n");
        return null;
    }

    echo "actionlint {$target['version']} wird einmalig heruntergeladen …\n";
    $archive = $dir . '/' . $target['asset'];

    if (!download_file($target['url'], $archive)) {
        @unlink($archive);
        fwrite(STDERR, "! Download fehlgeschlagen – lokale Prüfung nutzt den Fallback.\n");
        return null;
    }

    $actual = hash_file('sha256', $archive);
    if (!is_string($actual) || !hash_equals($target['sha256'], strtolower($actual))) {
        @unlink($archive);
        fwrite(STDERR, "✗ SHA-256-Prüfung fehlgeschlagen – Download verworfen.\n");
        return null;
    }

    if (!extract_actionlint($target, $archive, $dir)) {
        @unlink($archive);
        fwrite(STDERR, "✗ actionlint konnte nicht entpackt werden.\n");
        return null;
    }
    @unlink($archive);

    if (DIRECTORY_SEPARATOR !== '\\') {
        @chmod($binary, 0755);
    }

    $version = actionlint_version($binary);
    if ($version !== $target['version']) {
        @unlink($binary);
        fwrite(STDERR, '✗ actionlint meldet Version ' . ($version ?? 'unbekannt') . ", erwartet {$target['version']}.\n");
        return null;
    }

    echo "  ✓ {$binary}\n";
    return $binary;
}

/**
 * Entpackt actionlint.exe aus dem ZIP bzw. actionlint aus dem Tarball.
 *
 * @param array{binary:string, zip:bool} $target
 */
function extract_actionlint(array $target, string $archive, string $dir): bool
{
    if ($target['zip'] && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($archive) === true) {
            $ok = $zip->extractTo($dir, $target['binary']);
            $zip->close();
            if ($ok) {
                return true;
            }
        }
    }

    $tar = 'tar';
    if ($target['zip'] && DIRECTORY_SEPARATOR === '\\' && is_file('C:\\Windows\\System32\\tar.exe')) {
        $tar = 'C:\\Windows\\System32\\tar.exe';
    }

    $command = escapeshellarg($tar) . ' ' . ($target['zip'] ? '-xf' : '-xzf')
        . ' ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($dir);
    $output  = [];
    $code    = 1;
    @exec($command . ' 2>&1', $output, $code);

    return $code === 0;
}

/**
 * Lädt eine Datei über die curl-Erweiterung, die curl-CLI oder Streams.
 */
function download_file(string $url, string $destination): bool
{
    if (function_exists('curl_init')) {
        $handle = @fopen($destination, 'wb');
        if ($handle === false) {
            return false;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            fclose($handle);
            return false;
        }

        curl_setopt_array($curl, [
            CURLOPT_FILE           => $handle,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR    => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 180,
            CURLOPT_USERAGENT      => 'nexus-workflow-check',
        ]);
        $ok     = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        fclose($handle);

        if ($ok === true && $status === 200) {
            return true;
        }
        @unlink($destination);
    }

    $curl = find_command('curl');
    if ($curl !== null) {
        $command = escapeshellarg($curl)
            . ' -fsSL --connect-timeout 15 --max-time 180'
            . ' -o ' . escapeshellarg($destination)
            . ' ' . escapeshellarg($url);
        $output = [];
        $code   = 1;
        @exec($command . ' 2>&1', $output, $code);
        if ($code === 0 && is_file($destination)) {
            return true;
        }
        @unlink($destination);
    }

    return false;
}

/**
 * Sucht ein ausführbares Kommando in PATH.
 */
function find_command(string $name): ?string
{
    $which = DIRECTORY_SEPARATOR === '\\'
        ? 'where ' . $name . ' 2>NUL'
        : 'command -v ' . $name . ' 2>/dev/null';

    $output = @shell_exec($which);
    if (!is_string($output)) {
        return null;
    }

    foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || !is_file($line)) {
            continue;
        }
        if (DIRECTORY_SEPARATOR === '\\' || is_executable($line)) {
            return $line;
        }
    }

    return null;
}

/**
 * Liest die Version aus `actionlint --version`.
 */
function actionlint_version(string $binary): ?string
{
    $output = @shell_exec(escapeshellarg($binary) . ' --version 2>&1');
    if (!is_string($output)) {
        return null;
    }

    return preg_match('/\b(\d+\.\d+\.\d+)\b/', $output, $match) === 1 ? $match[1] : null;
}

/**
 * Warnt, wenn eine explizit gesetzte lokale Version von CI abweicht.
 */
function warn_actionlint_version(string $binary, ?string $expected, string $source): void
{
    if ($expected === null || $expected === '') {
        return;
    }

    $actual = actionlint_version($binary);
    if ($actual === null) {
        fwrite(STDERR, "! Version von {$source} nicht erkennbar: {$binary}\n");
        return;
    }

    if ($actual !== $expected) {
        fwrite(STDERR, "! {$source} nutzt actionlint {$actual}, CI prüft mit {$expected}.\n");
    }
}

/**
 * Konservative YAML-Vorprüfung ohne externe Abhängigkeiten.
 *
 * Sie ersetzt actionlint nicht, findet aber den häufigsten Fehler in
 * Workflow-Dateien: einen unquotierten Doppelpunkt in einem name-Wert, etwa
 * "name: Frischimport: Shop-Schema prüfen".
 *
 * @return list<string>
 */
function workflow_fallback_errors(string $file): array
{
    $relative = '.github/workflows/' . basename($file);
    $lines    = file($file, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return ["{$relative}: konnte nicht gelesen werden"];
    }

    $errors      = [];
    $blockIndent = null;

    foreach ($lines as $index => $line) {
        $lineNo = $index + 1;
        $line   = str_replace("\r", '', $line);

        if ($index === 0 && str_starts_with($line, "\xEF\xBB\xBF")) {
            $line = substr($line, 3);
        }

        if (trim($line) === '' || preg_match('/^\s*#/', $line)) {
            continue;
        }

        $indent = strlen($line) - strlen(ltrim($line, ' '));

        // Inhalt eines Block-Skalars (run: |, options: >-) nicht als YAML lesen.
        if ($blockIndent !== null) {
            if ($indent > $blockIndent) {
                continue;
            }
            $blockIndent = null;
        }

        if (preg_match('/^ *\t/', $line)) {
            $errors[] = "{$relative}:{$lineNo}: Tabulator in der Einrückung";
            continue;
        }

        if (!preg_match('/^(\s*)(-\s+)?([A-Za-z0-9_.-]+):(?:\s*)(.*)$/', $line, $match)) {
            continue;
        }

        // Schlüsselspalte, nicht Spalte des Listendashs – sonst gelten
        // Geschwisterzeilen fälschlich als Inhalt eines Block-Skalars.
        $keyIndent = strlen($match[1]) + strlen($match[2] ?? '');
        $key       = $match[3];
        $value     = rtrim($match[4]);

        if (preg_match('/^[|>][+-]?\d?[+-]?(?:\s+#.*)?$/', $value)) {
            $blockIndent = $keyIndent;
            continue;
        }

        if ($key !== 'name') {
            continue;
        }

        // Unquotierten Kommentar abschneiden.
        $checkValue = preg_replace('/\s+#.*$/', '', $value) ?? $value;
        $checkValue = trim($checkValue);
        if ($checkValue === '') {
            continue;
        }

        $first = $checkValue[0];
        if (in_array($first, ['"', "'", '[', '{', '|', '>', '*', '&', '!', '#'], true)) {
            continue;
        }

        if (preg_match('/:(?:\s|$)/', $checkValue)) {
            $errors[] = "{$relative}:{$lineNo}: unquotierter Doppelpunkt im name-Wert";
        }
    }

    return $errors;
}
