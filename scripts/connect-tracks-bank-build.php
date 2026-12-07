<?php
/**
 * Baut die vorberechnete Gleiswerk-Rätselbank.
 *
 *   php -d extension=pdo_mysql scripts/connect-tracks-bank-build.php [--guest-only]
 *
 * Ergebnis:
 *   includes/connect_tracks_bank.php  – Serverbank inkl. Lösungen
 *   games/connect-tracks/bank.js      – separates Gäste-Paket (4–8) inkl. Lösungen
 *
 * Jedes Rätsel wird nach der Erzeugung noch einmal mit einem höheren
 * Suchbudget auf genau eine Lösung geprüft. Abgebrochene Solverläufe gelten
 * nicht als eindeutig und werden verworfen.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/connect_tracks.php';
require_once __DIR__ . '/../includes/connect_tracks_generator.php';

$guestOnly = in_array('--guest-only', $argv ?? [], true);
$targetServer = 20;
$targetGuest = 12;
$sizesServer = range(4, 12);
$sizesGuest = range(4, 8);

function ct_bank_signature(array $puzzle): string
{
    $cells = [];
    foreach ($puzzle['solution'] as $cell => $mask) {
        $cells[] = (int)$cell . ':' . (int)$mask;
    }
    return (int)$puzzle['size'] . '|' . (int)$puzzle['a'] . '|' . (int)$puzzle['b'] . '|'
        . implode(',', $puzzle['rows']) . '|' . implode(',', $puzzle['cols']) . '|'
        . implode(';', $cells);
}

function ct_bank_public(array $puzzle): array
{
    return connect_tracks_public_puzzle($puzzle) + [
        'solution' => array_map('intval', $puzzle['solution']),
    ];
}

/**
 * @return array<int,array>
 */
function ct_build_bank(array $sizes, int $target, int $seedBase, array &$seen, int &$nextId): array
{
    $bank = [];
    foreach ($sizes as $n) {
        $made = 0;
        $attempt = 0;
        $started = microtime(true);
        echo "Größe {$n}×{$n}: Ziel {$target}\n";
        while ($made < $target && $attempt < 800) {
            $attempt++;
            $seed = ($seedBase + $n * 100003 + $attempt * 7919) & 0xFFFFFFFF;
            $puzzle = connect_tracks_make_puzzle($n, $seed, 800000);
            if ($puzzle === null) continue;
            if (!connect_tracks_validate_solution($puzzle)) continue;

            // Letzte, teurere Kontrolle: nur ein beweisbar eindeutiges Rätsel
            // kommt in die Bank. Ein abgebrochener Solverlauf zählt nicht.
            $check = connect_tracks_solve($puzzle, 2, 2000000);
            if ($check['aborted'] || $check['count'] !== 1) continue;
            if (!connect_tracks_validate_solution($puzzle)) continue;

            $sig = ct_bank_signature($puzzle);
            if (isset($seen[$sig])) continue;
            $seen[$sig] = true;

            $puzzle['id'] = $nextId++;
            $puzzle['given_count'] = count($puzzle['givens']);
            $puzzle['rows'] = array_values(array_map('intval', $puzzle['rows']));
            $puzzle['cols'] = array_values(array_map('intval', $puzzle['cols']));
            $puzzle['givens'] = array_map('intval', $puzzle['givens']);
            $puzzle['solution'] = array_map('intval', $puzzle['solution']);
            ksort($puzzle['givens']);
            ksort($puzzle['solution']);
            $bank[] = $puzzle;
            $made++;

            if ($made % 4 === 0 || $made === $target) {
                printf(
                    "  %2d/%d  Versuche %3d  Givens %2d  Zeit %.1fs\n",
                    $made,
                    $target,
                    $attempt,
                    count($puzzle['givens']),
                    microtime(true) - $started
                );
            }
        }
        if ($made < $target) {
            fwrite(STDERR, "Nur {$made}/{$target} Rätsel für {$n}×{$n} erzeugt.\n");
            exit(1);
        }
    }
    return $bank;
}

$seen = [];
$nextServerId = 1;
$nextGuestId = 100001;
$server = [];
if ($guestOnly) {
    // Nur die Gäste-Bank neu bauen: die vorhandene Serverbank unverändert
    // übernehmen, statt sie versehentlich durch eine leere Datei zu ersetzen.
    $existing = __DIR__ . '/../includes/connect_tracks_bank.php';
    $server = is_file($existing) ? require $existing : [];
    if (!is_array($server)) $server = [];
} else {
    $server = ct_build_bank($sizesServer, $targetServer, 0x47574B31, $seen, $nextServerId);
}
$guest = ct_build_bank($sizesGuest, $targetGuest, 0x47554553, $seen, $nextGuestId);

// Serverbank -----------------------------------------------------------------
$export = (string)preg_replace('/[ \t]+$/m', '', var_export($server, true));
$php = "<?php\n"
    . "/**\n"
    . " * Gleiswerk – vorberechnete Rätselbank (nur Server).\n"
    . " * Automatisch erzeugt von scripts/connect-tracks-bank-build.php.\n"
    . " * Enthält die Lösungen und darf niemals an den Browser ausgeliefert werden.\n"
    . " */\n\n"
    . "return " . $export . ";\n";
if (file_put_contents(__DIR__ . '/../includes/connect_tracks_bank.php', $php) === false) {
    fwrite(STDERR, "Serverbank konnte nicht geschrieben werden.\n");
    exit(1);
}

// Gästebank ------------------------------------------------------------------
$guestPublic = [];
foreach ($guest as $puzzle) {
    // Die Gästebank ist ein eigenes Paket; IDs bleiben trotzdem global
    // eindeutig, damit lokale Spielstände nie auf ein anderes Rätsel zeigen.
    $guestPublic[] = ct_bank_public($puzzle);
}
$js = "/* Gleiswerk – Gäste-Rätselbank (4×4 bis 8×8, inklusive Lösungen, nur lokal).\n"
    . "   Automatisch erzeugt von scripts/connect-tracks-bank-build.php. */\n"
    . "window.CONNECT_TRACKS_GUEST_BANK = "
    . json_encode($guestPublic, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    . ";\n";
if (file_put_contents(__DIR__ . '/../games/connect-tracks/bank.js', $js) === false) {
    fwrite(STDERR, "Gästebank konnte nicht geschrieben werden.\n");
    exit(1);
}

printf(
    "Fertig: %d Server-Rätsel, %d Gäste-Rätsel.\nServer: %s\nGäste: %s\n",
    count($server),
    count($guest),
    'includes/connect_tracks_bank.php',
    'games/connect-tracks/bank.js'
);
