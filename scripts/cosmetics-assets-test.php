<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Assets der Hochlevel-Kosmetik
 * ============================================================================
 * Prüft die lokalen Artworks unter assets/img/cosmetics/ und ihre Einbindung:
 *   - jedes Theme hat Hintergrund, Overlay und Vorschau als WebP,
 *   - jede Profil-Deko hat mittlere Ebene, vordere Ebene und Vorschau,
 *   - jeder Profil-Banner hat breites Bild, Vorschau und SVG-Quelle,
 *   - alle WebP-Dateien sind gültig (RIFF/WEBP-Header) und nicht zu groß,
 *   - die SVG-Quellen sind vorhanden,
 *   - cosmetics.css verlinkt ausschließlich lokale Assets und lädt keine
 *     externen URLs,
 *   - jedes Bild in cosmetics.css existiert im Projekt,
 *   - Profil- und Shop-Seite laden cosmetics.css, andere Seiten nicht.
 *
 * Aufruf:
 *   php -d extension=pdo_mysql scripts/cosmetics-assets-test.php
 *
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

require_once __DIR__ . '/../includes/init.php';

$checks = 0;
$failures = 0;

function ca_check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? ' – ' . $detail : '') . "\n";
}

/** WebP mit Alpha-Kanal? Lossy-WebP mit Transparenz nutzt VP8X und das Alpha-Bit. */
function ca_webp_has_alpha(string $path): bool
{
    $header = (string)file_get_contents($path, false, null, 0, 24);
    return strlen($header) >= 24
        && substr($header, 12, 4) === 'VP8X'
        && (ord($header[20]) & 0x10) === 0x10;
}

/** @return list<string> */
function ca_webp_files(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) return $out;
    foreach (new DirectoryIterator($dir) as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'webp') {
            $out[] = $file->getPathname();
        }
    }
    sort($out);
    return $out;
}

$themes = ['deepsea', 'clockwork', 'fable', 'aurora', 'lagoon', 'autumn', 'vulcan', 'station', 'arcade', 'winter', 'canyon', 'library', 'observatory', 'greenhouse', 'recordshop'];
$decors = ['deepsea', 'clockwork', 'fable', 'bonsai', 'telescope', 'gramophone', 'vulcan', 'station', 'arcade', 'winter', 'canyon', 'library'];
$banners = ['sudoku-boss', 'flappy-boss', 'stack-boss', 'snake-boss', 'minesweeper-boss', 'pong-boss', 'boss'];
$base = APP_ROOT . '/assets/img/cosmetics';

$themeSpecs = [
    'bg-1280.webp'      => [1280, 640, false],
    'overlay-1280.webp' => [1280, 640, true],
    'thumb-320.webp'    => [320, 200, false],
];
$decorSpecs = [
    'decor-mid-640.webp'     => [640, 640, true],
    'decor-front-640.webp'   => [640, 640, true],
    'decor-preview-320.webp' => [320, 200, false],
];
$bannerSpecs = [
    'banner-1280.webp'        => [1280, 360, false],
    'banner-preview-320.webp' => [320, 90, false],
];

foreach ($themes as $slug) {
    foreach ($themeSpecs as $file => [$width, $height, $needsAlpha]) {
        $path = "{$base}/{$slug}/{$file}";
        $exists = is_file($path);
        $size = $exists ? (int)filesize($path) : 0;
        $header = $exists ? (string)file_get_contents($path, false, null, 0, 12) : '';
        $info = $exists ? getimagesize($path) : false;
        $alphaOk = !$needsAlpha || ($exists && ca_webp_has_alpha($path));
        ca_check(
            "Theme {$slug}: {$file} ist ein gültiges WebP in {$width}×{$height}" . ($needsAlpha ? ' mit Transparenz' : ''),
            $exists && $header !== '' && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP'
                && $size > 500 && $size < 120000
                && is_array($info) && (int)$info[0] === $width && (int)$info[1] === $height
                && $alphaOk,
            $exists ? "Größe {$size}, Maße " . (is_array($info) ? $info[0] . '×' . $info[1] : '?') . ', Alpha ' . (ca_webp_has_alpha($path) ? 'ja' : 'nein') : 'Datei fehlt'
        );
    }
    ca_check(
        "Theme {$slug}: SVG-Quellen liegen bei",
        is_file("{$base}/src/theme-{$slug}.svg") && is_file("{$base}/src/theme-{$slug}-overlay.svg")
    );
}

foreach ($decors as $slug) {
    foreach ($decorSpecs as $file => [$width, $height, $needsAlpha]) {
        $path = "{$base}/{$slug}/{$file}";
        $exists = is_file($path);
        $size = $exists ? (int)filesize($path) : 0;
        $header = $exists ? (string)file_get_contents($path, false, null, 0, 12) : '';
        $info = $exists ? getimagesize($path) : false;
        $alphaOk = !$needsAlpha || ($exists && ca_webp_has_alpha($path));
        ca_check(
            "Profil-Deko {$slug}: {$file} ist ein gültiges WebP in {$width}×{$height}" . ($needsAlpha ? ' mit Transparenz' : ''),
            $exists && $header !== '' && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP'
                && $size > 500 && $size < 120000
                && is_array($info) && (int)$info[0] === $width && (int)$info[1] === $height
                && $alphaOk,
            $exists ? "Größe {$size}, Maße " . (is_array($info) ? $info[0] . '×' . $info[1] : '?') . ', Alpha ' . (ca_webp_has_alpha($path) ? 'ja' : 'nein') : 'Datei fehlt'
        );
    }
    ca_check(
        "Profil-Deko {$slug}: SVG-Quellen liegen bei",
        is_file("{$base}/src/decor-{$slug}-mid.svg") && is_file("{$base}/src/decor-{$slug}-front.svg")
    );
}

foreach ($banners as $slug) {
    foreach ($bannerSpecs as $file => [$width, $height, $needsAlpha]) {
        $path = "{$base}/banner-{$slug}/{$file}";
        $exists = is_file($path);
        $size = $exists ? (int)filesize($path) : 0;
        $header = $exists ? (string)file_get_contents($path, false, null, 0, 12) : '';
        $info = $exists ? getimagesize($path) : false;
        ca_check(
            "Profil-Banner {$slug}: {$file} ist ein gültiges WebP in {$width}×{$height}",
            $exists && $header !== '' && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP'
                && $size > 500 && $size < 120000
                && is_array($info) && (int)$info[0] === $width && (int)$info[1] === $height
                && (!$needsAlpha || ca_webp_has_alpha($path)),
            $exists ? "Größe {$size}, Maße " . (is_array($info) ? $info[0] . '×' . $info[1] : '?') : 'Datei fehlt'
        );
    }
    ca_check(
        "Profil-Banner {$slug}: SVG-Quelle liegt bei",
        is_file("{$base}/src/banner-{$slug}.svg")
    );
}

$allWebp = [];
foreach (array_unique(array_merge($themes, $decors)) as $slug) {
    $allWebp = array_merge($allWebp, ca_webp_files("{$base}/{$slug}"));
}
foreach ($banners as $slug) {
    $allWebp = array_merge($allWebp, ca_webp_files("{$base}/banner-{$slug}"));
}
$totalBytes = array_sum(array_map(static fn(string $path): int => (int)filesize($path), $allWebp));
ca_check(
    'Gesamtgröße aller Kosmetik-WebPs bleibt leichtgewichtig',
    count($allWebp) >= 95 && $totalBytes < 1800 * 1024,
    count($allWebp) . ' Dateien, ' . round($totalBytes / 1024) . ' KB'
);

$cssPath = APP_ROOT . '/assets/css/cosmetics.css';
$css = (string)file_get_contents($cssPath);
ca_check('cosmetics.css ist vorhanden', $css !== '');

ca_check(
    'cosmetics.css enthält keine externen URLs',
    preg_match('~(?:https?:)?//~i', preg_replace('~/\*.*?\*/~s', '', $css)) === 0
);

// Jede url('../img/...') muss als Datei existieren.
preg_match_all("~url\\('\\.\\./img/([^']+)'\\)~", $css, $urlMatches);
$missing = [];
foreach (array_unique($urlMatches[1] ?? []) as $relative) {
    if (!is_file(APP_ROOT . '/assets/img/' . $relative)) $missing[] = $relative;
}
ca_check(
    'Alle in cosmetics.css verlinkten Bilder existieren',
    ($urlMatches[1] ?? []) !== [] && $missing === [],
    $missing !== [] ? implode(', ', $missing) : ''
);

foreach (array_merge($themes, $decors) as $slug) {
    ca_check("cosmetics.css bindet {$slug} ein", str_contains($css, "cosmetics/{$slug}/"));
}
foreach ($banners as $slug) {
    ca_check(
        "cosmetics.css bindet Banner {$slug} mit Bild, Rahmenfarbe und Vorschau ein",
        str_contains($css, "cosmetics/banner-{$slug}/banner-1280.webp")
            && str_contains($css, "cosmetics/banner-{$slug}/banner-preview-320.webp")
            && str_contains($css, '.profile-banner.banner-' . $slug . ' {')
            && str_contains($css, '.banner-preview.banner-' . $slug . ' .banner-preview-art {')
    );
}
ca_check(
    'Profil-Banner hat eigenen Streifen, Bildfläche und Scrim',
    preg_match('/\.profile-banner\s*\{[^}]*--pb-art:\s*none[^}]*height:\s*clamp\(/s', $css) === 1
        && preg_match('/\.profile-banner \.pb-art\s*\{[^}]*background-image:\s*var\(--pb-art\)/s', $css) === 1
        && preg_match('/\.profile-banner::after\s*\{[^}]*background:\s*linear-gradient/s', $css) === 1
);
foreach ($banners as $slug) {
    ca_check(
        "Banner {$slug}: eigene Rahmenfarbe als CSS-Variable",
        preg_match('/\.profile-banner\.banner-' . preg_quote($slug, '/') . '\s*\{[^}]*--pb-line:\s*#[0-9a-f]{6}/s', $css) === 1
    );
}

// Seiten-Einbindung: nur Profil und Shop laden die schwere Kosmetik-CSS.
$profilePhp = (string)file_get_contents(APP_ROOT . '/profile.php');
$shopPhp = (string)file_get_contents(APP_ROOT . '/shop.php');
ca_check(
    'Profil und Shop laden cosmetics.css über page_header',
    str_contains($profilePhp, "'css'   => ['assets/css/cosmetics.css']")
        && preg_match("/'css'\\s*=>[^\\n]*'assets\\/css\\/cosmetics\\.css'/", $shopPhp) === 1
        && preg_match("/'css'\\s*=>[^\\n]*'assets\\/css\\/look-try\\.css'/", $shopPhp) === 1
);
$otherPages = ['index.php', 'games.php', 'leaderboard.php', 'settings.php', 'admin/index.php'];
$leak = [];
foreach ($otherPages as $page) {
    $source = @file_get_contents(APP_ROOT . '/' . $page);
    if (is_string($source) && str_contains($source, 'cosmetics.css')) $leak[] = $page;
}
ca_check('Andere Seiten laden cosmetics.css nicht', $leak === [], implode(', ', $leak));

ca_check(
    'Profil-Deko ist im Profil-Markup mit aria-hidden und Ebenen angelegt',
    str_contains($profilePhp, '<div class="profile-decor <?= e($decorClass) ?>" aria-hidden="true">')
        && str_contains($profilePhp, 'pd-mid') && str_contains($profilePhp, 'pd-front')
);
ca_check(
    'Profil-Banner ist im Profil-Markup über der Karte und in der Editor-Vorschau angelegt',
    str_contains($profilePhp, '<div class="profile-banner <?= e($bannerClass) ?>" role="img" aria-label="Profil-Banner: <?= e($bannerName) ?>">')
        && str_contains($profilePhp, '<span class="pb-art" aria-hidden="true"></span>')
        && str_contains($profilePhp, 'data-preview-banner')
        && str_contains($profilePhp, 'has-banner')
);
$reducedMotionOk = preg_match('/@media \(prefers-reduced-motion: reduce\) \{(.*?)\n\}/s', $css, $prefersBlock) === 1
    && preg_match('/\.reduce-motion \.profile-decor \.pd-layer,(.*?)\{\s*animation: none !important;/s', $css, $classBlock) === 1;
if ($reducedMotionOk) {
    foreach ($themes as $slug) {
        if (!str_contains($prefersBlock[1], '.profile-view.theme-' . $slug . ' .profile-card::before')
            || !str_contains($classBlock[1], '.reduce-motion .profile-view.theme-' . $slug . ' .profile-card::before')) {
            $reducedMotionOk = false;
        }
    }
    if (!str_contains($prefersBlock[1], '.profile-banner .pb-art')
        || !str_contains($classBlock[1], '.reduce-motion .profile-banner .pb-art')) {
        $reducedMotionOk = false;
    }
}
ca_check(
    'Profil-Deko, Profil-Banner und alle gemalten Themes bleiben bei prefers-reduced-motion und .reduce-motion ruhig',
    $reducedMotionOk
);

echo "\nKosmetik-Assets: {$checks} Prüfungen, {$failures} Fehler.\n";
exit($failures === 0 ? 0 : 1);
