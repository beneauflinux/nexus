<?php
/**
 * NEXUS Arcade – Prüfung interner Sprungmarken
 * ============================================================================
 * Durchsucht die App-Quellen nach internen Fragment-Links (`#ziel`) und prüft,
 * ob die jeweilige Zieldatei ein Element mit passender ID enthält. Der Test
 * braucht weder Datenbank noch Webserver und läuft im Gesamtlauf mit.
 *
 * Aufruf:
 *   php scripts/anchor-check.php
 * Exit-Code 0 = alle geprüften Sprungmarken haben ein Ziel.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$skipDirs = [
    '/.git/',
    '/storage/',
    '/vendor/',
    '/node_modules/',
    '/scripts/',
    '/games/chess/engine/',
];

$sources = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') continue;
    $absolute = str_replace('\\', '/', $file->getPathname());
    $relative = ltrim(str_replace(str_replace('\\', '/', $root), '', $absolute), '/');
    foreach ($skipDirs as $skip) {
        if (str_contains('/' . $relative, $skip)) continue 2;
    }
    $sources[$relative] = (string)file_get_contents($absolute);
}
ksort($sources);

/** Pfad aus einem Linkkandidaten entfernen (Query/Fragment abschneiden). */
function anchor_target_path(string $candidate): ?string
{
    $candidate = trim($candidate);
    if ($candidate === '' || $candidate[0] === '#') return null;
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $candidate)) return null;
    if (str_contains($candidate, '<?=')) return null;

    $path = preg_split('/[?#]/', $candidate, 2)[0] ?? '';
    $path = ltrim($path, './');
    return $path !== '' ? $path : null;
}

/**
 * Zielpfad einer Zeile bestimmen. Zuerst werden echte URL-Aufrufe ausgewertet;
 * reine `href="#..."`-Links bleiben in der aktuellen Datei.
 */
function anchor_target_file(string $line, string $currentFile): string
{
    $candidates = [];
    if (preg_match_all('/(?:url|redirect|newsletter_absolute_url)\s*\(\s*[\'"]([^\'"]+)[\'"]/', $line, $m)) {
        $candidates = array_merge($candidates, $m[1]);
    }
    if (preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/', $line, $m)) {
        $candidates = array_merge($candidates, $m[1]);
    }

    foreach (array_reverse($candidates) as $candidate) {
        $path = anchor_target_path($candidate);
        if ($path !== null) return $path;
    }
    return $currentFile;
}

$checked = [];
$failures = [];
foreach ($sources as $sourceFile => $source) {
    foreach (preg_split('/\R/', $source) as $line) {
        if (!preg_match('/href\s*=|url\s*\(|redirect\s*\(|newsletter_absolute_url\s*\(/', $line)) continue;
        if (!preg_match_all('/#([A-Za-z][A-Za-z0-9_-]*)/', $line, $matches)) continue;

        foreach (array_unique($matches[1]) as $fragment) {
            $targetFile = anchor_target_file($line, $sourceFile);
            $key = $sourceFile . '|' . $fragment . '|' . $targetFile;
            if (isset($checked[$key])) continue;

            $target = $sources[$targetFile] ?? null;
            if ($target === null) {
                $failures[] = "{$sourceFile}: #{$fragment} → Zieldatei {$targetFile} fehlt";
                $checked[$key] = true;
                continue;
            }

            $literal = str_contains($target, 'id="' . $fragment . '"')
                || str_contains($target, "id='" . $fragment . "'");
            // Dynamische Karten-IDs wie item-<key> enden im Quelltext auf ein
            // Präfix; der konkrete Schlüssel wird erst zur Laufzeit eingesetzt.
            $dynamic = str_ends_with($fragment, '-')
                && (str_contains($target, 'id="' . $fragment)
                    || str_contains($target, "id='" . $fragment));

            if (!$literal && !$dynamic) {
                $failures[] = "{$sourceFile}: #{$fragment} → kein Ziel in {$targetFile}";
            }
            $checked[$key] = true;
        }
    }
}

echo "Interne Ankerprüfung\n";
foreach (array_keys($checked) as $key) {
    [$sourceFile, $fragment, $targetFile] = explode('|', $key, 3);
    echo "  ✓ {$sourceFile}: #{$fragment} → {$targetFile}\n";
}

if ($failures) {
    foreach ($failures as $failure) echo "  ✗ {$failure}\n";
    fwrite(STDERR, sprintf("Ankerprüfung fehlgeschlagen: %d von %d Sprungmarken ohne Ziel.\n", count($failures), count($checked)));
    exit(1);
}

printf("Ankerprüfung bestanden: %d interne Sprungmarken.\n", count($checked));
exit(0);
