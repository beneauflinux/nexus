<?php
/**
 * Baut die vorberechneten 8×8-Grundlayouts für Kronendoku neu.
 *
 * Aufruf:
 *   php -d extension=pdo_mysql scripts/meowdoku-bank-build.php
 *
 * Das Skript nutzt den echten PHP-Generator (ohne die Bank selbst), validiert
 * jedes Layout und schreibt:
 *   - includes/meowdoku-bank-hard.php   (Regionen + Lösungen, nur Server)
 *   - games/meowdoku/bank.js            (nur Regionen, Gast-Browser)
 *   - scripts/fixtures/meowdoku-hard-8.json (PHP/JS-Paritätsfixtures)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require_once __DIR__ . '/../includes/init.php';

$target = 64;
$entries = [];
$seen = [];
for ($i = 0; count($entries) < $target && $i < 400; $i++) {
    $seed = (0x9E3779B9 + $i * 2246822519) & 0xFFFFFFFF;
    try {
        $p = meowdoku_generate('hard', $seed, false);
    } catch (Throwable $e) {
        continue;
    }
    $regions = array_map('intval', $p['regions']);
    $sizes = array_count_values($regions);
    if (max($sizes) > 12 || min($sizes) < 2) continue;
    if (meowdoku_count_solutions(8, $regions, 2) !== 1) continue;
    $key = implode(',', $regions);
    if (isset($seen[$key])) continue;
    $seen[$key] = true;
    $entries[] = [
        'regions' => $regions,
        'solution' => array_map('intval', $p['solution']),
    ];
    fwrite(STDERR, 'bank ' . count($entries) . ' seed=' . $seed . ' max=' . max($sizes) . "\n");
}

if (count($entries) < 32) {
    fwrite(STDERR, "Zu wenige gültige Grundlayouts.\n");
    exit(1);
}

$php = "<?php\n// Vorberechnete, geprüfte 8×8-Grundlayouts. Wird serverseitig nur für\n// schwere Rätsel verwendet; der Client erhält niemals diese Lösungen.\nreturn " . var_export($entries, true) . ";\n";
// var_export() hängt an "key =>" ein Leerzeichen vor den Zeilenumbruch.
$php = preg_replace('/[ \t]+$/m', '', $php) ?? $php;
file_put_contents(__DIR__ . '/../includes/meowdoku-bank-hard.php', $php);

$jsRegions = array_map(static fn(array $e): array => $e['regions'], $entries);
$js = "/* Vorberechnete 8×8-Regionen (ohne Lösungen) für den Gastgenerator.\n   Die Lösung wird lokal aus der eindeutigen Regionsaufteilung berechnet. */\nwindow.MEOWDOKU_HARD_BANK = " . json_encode($jsRegions, JSON_UNESCAPED_SLASHES) . ";\n";
file_put_contents(__DIR__ . '/../games/meowdoku/bank.js', $js);

// Die Fixtures werden mit dem echten Generator erzeugt (die Bank ist nur
// Fallback). Der JS-Test vergleicht damit seine Auswahl und Transformation
// mit PHP.
$fixtureSeeds = [
    3006791469, 1239915634, 2619515328, 0, 42, 1999,
    meowdoku_level_seed(0x6D2B79F5, 1),
    meowdoku_level_seed(0x6D2B79F5, 50),
    meowdoku_level_seed(0x6D2B79F5, 100),
    meowdoku_level_seed(0x6D2B79F5, 200),
];
$fixtureSeeds = array_values(array_unique($fixtureSeeds));
$fixtures = [];
foreach ($fixtureSeeds as $seed) {
    $p = meowdoku_generate('hard', $seed);
    $fixtures[(string)$seed] = [
        'n' => $p['n'],
        'regions' => array_values($p['regions']),
        // Keine Lösung im öffentlich abrufbaren Fixture: nur ein Hash zum
        // Vergleich der JS-Lösung mit der PHP-Lösung.
        'solutionHash' => hash('sha256', implode(',', array_map('intval', $p['solution']))),
    ];
}
// Zusätzlich den erzwungenen Bank-Fallback als eigenes Fixture festhalten:
// Damit prüft der JS-Test nicht nur, dass die Bank erreichbar ist, sondern
// dass PHP und Browser bei erschöpftem Fast-Budget dasselbe Brett liefern.
$fallbackSeed = meowdoku_level_seed(0x6D2B79F5, 200);
$fallback = meowdoku_generate('hard', $fallbackSeed, true, 0, 0);
$fixtures['fallback'] = [
    'seed' => $fallbackSeed,
    'n' => $fallback['n'],
    'regions' => array_values($fallback['regions']),
    'solutionHash' => hash('sha256', implode(',', array_map('intval', $fallback['solution']))),
];
$fixtureDir = __DIR__ . '/fixtures';
if (!is_dir($fixtureDir)) mkdir($fixtureDir, 0777, true);
file_put_contents(
    $fixtureDir . '/meowdoku-hard-8.json',
    json_encode($fixtures, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"
);

echo 'Bank: ' . count($entries) . ' Grundlayouts, Fixtures: ' . count($fixtures) . "\n";
