#!/usr/bin/env php
<?php
/**
 * Prüft die GitHub-Workflows auf YAML- und Actions-Fehler.
 *
 *   php scripts/check-workflows.php
 *   php scripts/check-workflows.php --dir=Pfad/zu/.github/workflows
 *
 * Ist actionlint installiert (oder über ACTIONLINT gesetzt), läuft die
 * vollständige Prüfung. Andernfalls eine konservative Vorprüfung, die vor
 * allem unquotierte Doppelpunkte in name-Werten findet.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Dieses Skript läuft nur auf der Kommandozeile.\n");
}

$root        = dirname(__DIR__);
$workflowDir = $root . '/.github/workflows';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "NEXUS Arcade – Workflow-Prüfung\n\n";
        echo "  php scripts/check-workflows.php\n";
        echo "  php scripts/check-workflows.php --dir=Pfad/zu/.github/workflows\n\n";
        echo "Ohne --dir wird .github/workflows im Projekt geprüft.\n";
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

$actionlint = find_actionlint();
if ($actionlint !== null) {
    echo "actionlint: {$actionlint}\n\n";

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

echo "actionlint ist nicht installiert – konservative YAML-Vorprüfung.\n";
echo "Vollständige Prüfung: https://github.com/rhysd/actionlint/releases\n\n";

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
 * Sucht actionlint in PATH oder über die Umgebungsvariable ACTIONLINT.
 */
function find_actionlint(): ?string
{
    $override = getenv('ACTIONLINT');
    if (is_string($override) && $override !== '') {
        return is_file($override) ? $override : null;
    }

    $which = DIRECTORY_SEPARATOR === '\\'
        ? 'where actionlint 2>NUL'
        : 'command -v actionlint 2>/dev/null';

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

        if (!preg_match('/^(\s*)(?:-\s+)?([A-Za-z0-9_.-]+):(?:\s*)(.*)$/', $line, $match)) {
            continue;
        }

        $keyIndent = strlen($match[1]);
        $key       = $match[2];
        $value     = rtrim($match[3]);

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
