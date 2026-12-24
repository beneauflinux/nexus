<?php
/**
 * NEXUS Arcade – Ruhiger Modus / Hoher Kontrast (Komfort-Option)
 * ============================================================================
 * Prüft Migration, Helfer, Regeln und HTTP-Ablauf:
 *   - Migration ist wiederholbar und legt users.calm_mode an (Standard 0),
 *   - Helfer erkennen nur ausdrücklich gesetzte Konten (Gäste: aus),
 *   - Darstellungskarte in den Einstellungen mit Komfort-Abzeichen, Checkbox
 *     und ohne Punktepreis; die Spiele-Standard-Karte bleibt unverändert,
 *   - Einschalten mit CSRF, Weiterleitung auf settings.php#darstellung,
 *     Meldung in der Karte, Checkbox ausgewählt; ohne CSRF keine Änderung,
 *   - `html.calm-mode` erscheint serverseitig auf Profil, Start, Shop,
 *     Einstellungen und Spielseiten (auch zusammen mit reduce-motion);
 *     Gäste und ausgeschaltete Konten bekommen die Klasse nicht,
 *   - Spiele-Standard ändert den ruhigen Modus nicht; Ausschalten entfernt
 *     die Klasse wieder,
 *   - CSS: kräftigere Kontraste (Text, Rahmen, Akzente), Fokus mit 3 px,
 *     Hintergrundbilder von Themes, Deko und Vorschauen aus, Namenseffekte
 *     als klarer Text,
 *   - kein Shop-Artikel und kein Punkteabzug (kostenlos ab 0 Punkten).
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/calm-mode-test.php [URL]
 *
 * Es wird ausschließlich ein Wegwerfkonto angelegt und am Ende gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/calm-mode-test.php');

const CLM_PASSWORD = 'CalmModeTest123!';

$checks = 0;
$failures = 0;

function clm_check(string $label, bool $ok, string $detail = ''): void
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

/** HTTP-Client mit eigenem Cookie-Jar. */
final class ClmClient
{
    private string $base;
    private string $jar;
    private string $lastError = '';
    public string $lastLocation = '';
    public string $csrf = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_calm_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** @return array{code:int, body:string, url:string, location:string} */
    public function request(string $method, string $path, $body = null, bool $follow = true): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HEADER         => true,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        $rawStr = is_string($raw) ? $raw : '';
        $headers = $headerSize > 0 ? substr($rawStr, 0, $headerSize) : '';
        $responseBody = $headerSize > 0 ? substr($rawStr, $headerSize) : $rawStr;
        $this->lastLocation = '';
        if (preg_match_all('/^Location:\s*(.+)$/mi', $headers, $m) && $m[1]) {
            $this->lastLocation = trim((string)end($m[1]));
        }
        curl_close($ch);
        return ['code' => $code, 'body' => $responseBody, 'url' => $finalUrl, 'location' => $this->lastLocation];
    }

    public function postForm(string $path, array $fields, bool $follow = true): array
    {
        return $this->request('POST', $path, $fields, $follow);
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            $this->lastError = 'CSRF-Feld auf login.php fehlt (HTTP ' . $page['code'] . ')';
            return false;
        }
        $this->postForm('/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
            'redirect'   => '',
        ]);
        $profile = $this->request('GET', '/profile.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'], $meta)) {
            $this->lastError = 'Login fehlgeschlagen (Profil ohne CSRF-Meta)';
            return false;
        }
        $this->csrf = $meta[1];
        return true;
    }
}

/** @return array<string, string> CSS-Variablen eines Blocks. */
function clm_css_vars(string $block): array
{
    $out = [];
    if (preg_match_all('/--([\w-]+)\s*:\s*([^;]+);/', $block, $m, PREG_SET_ORDER)) {
        foreach ($m as $row) {
            $out[$row[1]] = strtolower(trim($row[2]));
        }
    }
    return $out;
}

function clm_html_has_class(string $html, string $class): bool
{
    if (!preg_match('/<html\b[^>]*>/i', $html, $m)) return false;
    if (preg_match('/\bclass="([^"]*)"/i', $m[0], $c) !== 1) return false;
    return in_array($class, preg_split('/\s+/', trim($c[1])) ?: [], true);
}

/** @return array{0:int, 1:string} */
function clm_card_html(string $html, string $id): array
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    $node = (new DOMXPath($doc))->query('//*[@id="' . $id . '"]')->item(0);
    if (!$node instanceof DOMElement) return [0, ''];
    $out = (string)$doc->saveHTML($node);
    return [strlen($out), $out];
}

$createdIds = [];
register_shutdown_function(static function () use (&$createdIds): void {
    try {
        foreach ($createdIds as $id) {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        }
    } catch (Throwable $e) {
        // Nächster Lauf räumt Reste über das Muster auf.
    }
});

$staleWhere = 'username LIKE "clm\\\\_%" AND email LIKE "clm\\\\_%@example.invalid"';
$staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);
echo "  ℹ {$staleRemoved} Reste abgebrochener Läufe entfernt.\n";

try {
    echo "\nMigration und Helfer\n";
    migration_run_file('migrate-calm-mode.sql');
    migration_run_file('migrate-calm-mode.sql');
    clm_check('Migration ist wiederholbar und Spalte users.calm_mode existiert',
        db_table_has_column('users', 'calm_mode'));
    clm_check('Migration hängt nicht von einer anderen Spaltenposition ab',
        preg_match('/\bAFTER\s+/i', (string)file_get_contents(APP_ROOT . '/database/migrate-calm-mode.sql')) !== 1);
    clm_check('Helfer meldet die Spalte als bereit', comfort_calm_mode_ready());

    clm_check('Helfer: aktiv nur bei gesetztem Flag',
        comfort_calm_mode_enabled(['calm_mode' => 1]) === true
        && comfort_calm_mode_enabled(['calm_mode' => 0]) === false
        && comfort_calm_mode_enabled(['calm_mode' => null]) === false
        && comfort_calm_mode_enabled([]) === false);

    echo "\nCSS: Kontraste und Hintergrundbilder\n";
    $styleCss = (string)file_get_contents(APP_ROOT . '/assets/css/style.css');
    $cosmeticsCss = (string)file_get_contents(APP_ROOT . '/assets/css/cosmetics.css');
    $calmBlock = '';
    if (preg_match('/html\.calm-mode\s*\{([^}]+)\}/', $styleCss, $calmMatch) === 1) {
        $calmBlock = $calmMatch[1];
    }
    $vars = clm_css_vars($calmBlock);
    $rootBlock = '';
    if (preg_match('/:root\s*\{([^}]+)\}/', $styleCss, $rootMatch) === 1) {
        $rootBlock = $rootMatch[1];
    }
    $rootVars = clm_css_vars($rootBlock);

    foreach (['bg', 'bg-soft', 'surface', 'surface-2', 'surface-3', 'border', 'border-strong',
              'text', 'text-dim', 'muted', 'green', 'green-strong', 'blue', 'amber', 'red'] as $need) {
        clm_check("Ruhiger Modus setzt --{$need}",
            isset($vars[$need]) && preg_match('/^#[0-9a-f]{6}$/', $vars[$need]) === 1,
            $vars[$need] ?? 'fehlt');
    }

    $ratio = static function (string $fg, string $bg): float {
        return game_palette_ratio($fg, $bg);
    };
    $textRatio = isset($vars['text'], $vars['bg']) ? $ratio($vars['text'], $vars['bg']) : 0.0;
    $dimRatio = isset($vars['text-dim'], $vars['surface-3']) ? $ratio($vars['text-dim'], $vars['surface-3']) : 0.0;
    $mutedRatio = isset($vars['muted'], $vars['surface-3']) ? $ratio($vars['muted'], $vars['surface-3']) : 0.0;
    $blueRatio = isset($vars['blue'], $vars['surface']) ? $ratio($vars['blue'], $vars['surface']) : 0.0;
    $greenRatio = isset($vars['green'], $vars['surface']) ? $ratio($vars['green'], $vars['surface']) : 0.0;
    $borderRatio = isset($vars['border'], $vars['surface-3']) ? $ratio($vars['border'], $vars['surface-3']) : 0.0;
    $borderStrongRatio = isset($vars['border-strong'], $vars['surface-3']) ? $ratio($vars['border-strong'], $vars['surface-3']) : 0.0;
    $oldMutedRatio = isset($rootVars['muted'], $rootVars['surface']) ? $ratio($rootVars['muted'], $rootVars['surface']) : 0.0;
    $oldBorderRatio = isset($rootVars['border'], $rootVars['surface-3']) ? $ratio($rootVars['border'], $rootVars['surface-3']) : 0.0;

    clm_check('Haupttext erreicht mindestens 7:1', $textRatio >= 7.0, sprintf('%.2f:1', $textRatio));
    clm_check('Gedämpfter Text erreicht mindestens 7:1 (auch auf hellster Fläche)',
        $dimRatio >= 7.0 && $mutedRatio >= 7.0,
        sprintf('dim=%.2f:1 muted=%.2f:1', $dimRatio, $mutedRatio));
    clm_check('Akzentfarben für Links und Erfolg erreichen mindestens 7:1',
        $blueRatio >= 7.0 && $greenRatio >= 7.0,
        sprintf('blau=%.2f:1 grün=%.2f:1', $blueRatio, $greenRatio));
    clm_check('Rahmen erreichen mindestens 3:1, kräftige Rahmen mindestens 7:1 (auch auf hellster Fläche)',
        $borderRatio >= 3.0 && $borderStrongRatio >= 7.0,
        sprintf('border=%.2f:1 strong=%.2f:1', $borderRatio, $borderStrongRatio));
    clm_check('Kontraste liegen über der Standarddarstellung',
        $mutedRatio > $oldMutedRatio && $borderRatio >= 3.0 && $borderRatio > $oldBorderRatio,
        sprintf('Text %.2f→%.2f, Rahmen %.2f→%.2f', $oldMutedRatio, $mutedRatio, $oldBorderRatio, $borderRatio));

    clm_check('Fokus ist im ruhigen Modus 3 px weiß mit dunkler Außenkante',
        preg_match('/html\.calm-mode\s+:where\([^)]*\):focus-visible\s*\{[^}]*outline:\s*3px solid #ffffff\s*!important[^}]*outline-offset:\s*2px[^}]*box-shadow:\s*0 0 0 7px #000000\s*!important/s', $styleCss) === 1);
    clm_check('Namenseffekte werden zu klarem Text ohne Animation',
        preg_match('/html\.calm-mode\s+\[class\*="name-effect-"\]\s*\{[^}]*background:\s*none\s*!important[^}]*color:\s*var\(--text\)\s*!important[^}]*animation:\s*none\s*!important/s', $styleCss) === 1);
    $calmThemeClasses = ['theme-deepsea', 'theme-clockwork', 'theme-fable', 'theme-aurora', 'theme-lagoon', 'theme-autumn', 'theme-vulcan', 'theme-station', 'theme-arcade', 'theme-winter', 'theme-canyon', 'theme-library', 'theme-observatory', 'theme-greenhouse', 'theme-recordshop'];
    $calmProfileThemesOk = preg_match('/html\.calm-mode\s+\.profile-view:is\(([^)]*)\)\s+\.profile-card::before/', $cosmeticsCss, $calmProfileMatch) === 1;
    $calmPreviewThemesOk = preg_match('/html\.calm-mode\s+\.theme-preview:is\(([^)]*)\)/', $cosmeticsCss, $calmPreviewMatch) === 1;
    foreach ($calmThemeClasses as $calmThemeClass) {
        if (!$calmProfileThemesOk || !str_contains($calmProfileMatch[1], '.' . $calmThemeClass)) $calmProfileThemesOk = false;
        if (!$calmPreviewThemesOk || !str_contains($calmPreviewMatch[1], '.' . $calmThemeClass)) $calmPreviewThemesOk = false;
    }
    clm_check('Gemalte Themes und Deko werden im ruhigen Modus ausgeblendet',
        str_contains($cosmeticsCss, 'html.calm-mode .profile-view.has-theme .profile-card')
        && preg_match('/html\.calm-mode\s+\.profile-view\.has-theme\s+\.profile-card\s*\{[^}]*background-image:\s*none\s*!important/s', $cosmeticsCss) === 1
        && preg_match('/html\.calm-mode\s+\.profile-decor\s*\{\s*display:\s*none\s*!important/s', $cosmeticsCss) === 1
        && $calmProfileThemesOk);
    clm_check('Vorschauen (Theme, Deko) zeigen keine Hintergrundbilder',
        $calmPreviewThemesOk
        && preg_match('/html\.calm-mode\s+\.decor-preview-art\s*\{[^}]*background-image:\s*none\s*!important/s', $cosmeticsCss) === 1
        && preg_match('/html\.calm-mode\s+\.decor-preview::after\s*\{[^}]*content:\s*"Ohne Bild"/s', $cosmeticsCss) === 1);
    clm_check('Profil-Banner und Banner-Vorschauen sind im ruhigen Modus ausgeblendet',
        preg_match('/html\.calm-mode\s+\.profile-banner\s*\{\s*display:\s*none\s*!important/s', $cosmeticsCss) === 1
        && preg_match('/html\.calm-mode\s+\.banner-preview-art\s*\{[^}]*background-image:\s*none\s*!important/s', $cosmeticsCss) === 1
        && preg_match('/html\.calm-mode\s+\.banner-preview::after\s*\{[^}]*content:\s*"Ohne Bild"/s', $cosmeticsCss) === 1);

    echo "\nKein Shop-Artikel\n";
    $shopHits = [];
    foreach (store_all_catalog() as $key => $item) {
        $haystack = (string)$key . ' ' . json_encode($item, JSON_UNESCAPED_UNICODE);
        if (preg_match('/calm|kontrast|ruhiger modus/i', $haystack) === 1) $shopHits[] = (string)$key;
    }
    clm_check('Ruhiger Modus ist kein Shop-Artikel', $shopHits === [], 'Treffer: ' . implode(', ', $shopHits));

    echo "\nKonto und HTTP-Ablauf\n";
    $username = 'clm_' . substr(hash('sha256', 'calm' . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(CLM_PASSWORD, PASSWORD_DEFAULT)]
    );
    $userId = (int)db()->lastInsertId();
    $createdIds[] = $userId;
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$userId]);
    clm_check('Neues Konto startet mit ausgeschaltetem ruhigem Modus',
        (int)db_val('SELECT calm_mode FROM users WHERE id = ?', [$userId]) === 0);

    $client = new ClmClient($baseUrl);
    if (!$client->login($username, CLM_PASSWORD)) {
        throw new RuntimeException('Login fehlgeschlagen: ' . $client->error());
    }
    $guest = new ClmClient($baseUrl);
    $post = static function (array $fields, bool $follow = true) use ($client): array {
        return $client->postForm('/settings.php', $fields + ['csrf_token' => $client->csrf], $follow);
    };

    $settings = $client->request('GET', '/settings.php');
    [$cardLength, $cardHtml] = clm_card_html($settings['body'], 'darstellung');
    clm_check('Einstellungen zeigen die Darstellungs-Karte mit Komfort-Abzeichen',
        $cardLength > 0
        && str_contains($cardHtml, '<h2>Darstellung</h2>')
        && str_contains($cardHtml, '>Komfort</span>')
        && str_contains($cardHtml, 'name="action" value="calm_mode"')
        && str_contains($cardHtml, 'name="calm_mode" value="1"')
        && str_contains($cardHtml, 'Ruhiger Modus (Hoher Kontrast)')
        && str_contains($cardHtml, 'Darstellung speichern')
        && str_contains($cardHtml, 'Hintergrundbilder')
        && str_contains($cardHtml, 'Kontraste'));
    clm_check('Komfort-Option verlangt keine Punkte',
        !str_contains($cardHtml, 'Punkte') && !str_contains($cardHtml, 'kaufen')
        && (int)db_val('SELECT total_points FROM user_stats WHERE user_id = ?', [$userId]) === 0);
    clm_check('Spiele-Karte behält „Animationen kürzen“',
        str_contains($settings['body'], 'id="spiele"')
        && str_contains($settings['body'], 'name="game_reduce_motion"'));
    clm_check('Angemeldete Konten bekommen keinen Gast-Schalter in der Fußzeile',
        !str_contains($settings['body'], 'data-calm-toggle'));

    $profileBefore = $client->request('GET', '/profile.php')['body'];
    $gameBefore = $client->request('GET', '/games/sudoku/')['body'];
    $homeBefore = $client->request('GET', '/')['body'];
    clm_check('Ohne Einstellung fehlt calm-mode auf Profil, Spiel und Startseite',
        !clm_html_has_class($profileBefore, 'calm-mode')
        && !clm_html_has_class($gameBefore, 'calm-mode')
        && !clm_html_has_class($homeBefore, 'calm-mode'));
    clm_check('Theme-Farbe bleibt im Standard #101114',
        str_contains($profileBefore, '<meta name="theme-color" content="#101114">'));

    $client->postForm('/settings.php', ['action' => 'calm_mode', 'calm_mode' => '1']);
    clm_check('POST ohne CSRF schaltet den ruhigen Modus nicht ein',
        (int)db_val('SELECT calm_mode FROM users WHERE id = ?', [$userId]) === 0);

    $enabled = $post(['action' => 'calm_mode', 'calm_mode' => '1'], false);
    clm_check('Einschalten leitet auf settings.php#darstellung um',
        $enabled['code'] >= 300 && $enabled['code'] < 400
        && str_contains($enabled['location'], 'settings.php')
        && str_contains($enabled['location'], '#darstellung'),
        'HTTP ' . $enabled['code'] . ' ' . $enabled['location']);
    clm_check('Einschalten wird gespeichert',
        (int)db_val('SELECT calm_mode FROM users WHERE id = ?', [$userId]) === 1);

    $settingsOn = $client->request('GET', '/settings.php')['body'];
    [$onLength, $onCard] = clm_card_html($settingsOn, 'darstellung');
    clm_check('Meldung erscheint in der Darstellungs-Karte, Checkbox ist ausgewählt',
        $onLength > 0
        && str_contains($onCard, 'Ruhiger Modus aktiviert')
        && str_contains($onCard, 'alert-success')
        && preg_match('~name="calm_mode" value="1"\s+checked~', $onCard) === 1);
    $settingsAgain = $client->request('GET', '/settings.php')['body'];
    clm_check('Meldung erscheint nach dem Neuladen nicht erneut',
        !str_contains($settingsAgain, 'Ruhiger Modus aktiviert'));

    $profileOn = $client->request('GET', '/profile.php');
    clm_check('Profil trägt serverseitig calm-mode und dunklere Theme-Farbe',
        clm_html_has_class($profileOn['body'], 'calm-mode')
        && str_contains($profileOn['body'], '<meta name="theme-color" content="#0a0b0e">'));
    clm_check('Start, Shop und Einstellungen tragen calm-mode',
        clm_html_has_class($client->request('GET', '/')['body'], 'calm-mode')
        && clm_html_has_class($client->request('GET', '/shop.php')['body'], 'calm-mode')
        && clm_html_has_class($settingsOn, 'calm-mode'));
    $guestHome = $guest->request('GET', '/')['body'];
    clm_check('Gast bekommt serverseitig kein calm-mode',
        !clm_html_has_class($guestHome, 'calm-mode')
        && !clm_html_has_class($guest->request('GET', '/profile.php?u=' . rawurlencode($username))['body'], 'calm-mode'));
    clm_check('Gast sieht den lokalen Komfort-Schalter in der Fußzeile',
        str_contains($guestHome, 'data-calm-toggle')
        && str_contains($guestHome, 'Ruhiger Modus (Hoher Kontrast)')
        && str_contains($guestHome, 'aria-pressed="false"'));
    clm_check('Plattformskript speichert den Gast-Modus lokal',
        str_contains((string)file_get_contents(APP_ROOT . '/assets/js/platform.js'), "nexus_calm_mode_v1")
        && str_contains((string)file_get_contents(APP_ROOT . '/assets/js/platform.js'), 'Platform.setCalmMode'));

    $defaultsSaved = $post([
        'action' => 'game_defaults',
        'game_quick_start' => '0',
        'game_reduce_motion' => '1',
    ]);
    clm_check('Spiele-Standard speichert und lässt calm_mode unberührt',
        !empty($defaultsSaved['code'])
        && (int)db_val('SELECT game_reduce_motion FROM users WHERE id = ?', [$userId]) === 1
        && (int)db_val('SELECT calm_mode FROM users WHERE id = ?', [$userId]) === 1);
    $gameOn = $client->request('GET', '/games/sudoku/')['body'];
    clm_check('Spielseite trägt calm-mode und reduce-motion gemeinsam',
        clm_html_has_class($gameOn, 'calm-mode')
        && clm_html_has_class($gameOn, 'reduce-motion')
        && str_contains($gameOn, 'data-game-key="sudoku"'));

    $post(['action' => 'game_defaults']);
    $gameOnlyCalm = $client->request('GET', '/games/sudoku/')['body'];
    clm_check('Ohne reduzierte Animationen bleibt calm-mode auf der Spielseite',
        clm_html_has_class($gameOnlyCalm, 'calm-mode')
        && !clm_html_has_class($gameOnlyCalm, 'reduce-motion'));

    $tampered = $post(['action' => 'calm_mode', 'calm_mode' => 'ja']);
    clm_check('Ungültiger Wert schaltet aus statt ein',
        !empty($tampered['code'])
        && (int)db_val('SELECT calm_mode FROM users WHERE id = ?', [$userId]) === 0);
    $post(['action' => 'calm_mode', 'calm_mode' => '1']);
    $disabled = $post(['action' => 'calm_mode'], false);
    clm_check('Ausschalten speichert und leitet auf die Karte um',
        (int)db_val('SELECT calm_mode FROM users WHERE id = ?', [$userId]) === 0
        && str_contains($disabled['location'], 'settings.php')
        && str_contains($disabled['location'], '#darstellung'));
    $settingsOff = $client->request('GET', '/settings.php')['body'];
    [, $offCard] = clm_card_html($settingsOff, 'darstellung');
    clm_check('Ausschalten meldet Erfolg und entfernt die Auswahl',
        str_contains($offCard, 'Ruhiger Modus deaktiviert')
        && preg_match('~name="calm_mode" value="1"\s+checked~', $offCard) !== 1);
    $profileOff = $client->request('GET', '/profile.php')['body'];
    clm_check('Nach dem Ausschalten fehlt calm-mode wieder',
        !clm_html_has_class($profileOff, 'calm-mode')
        && str_contains($profileOff, '<meta name="theme-color" content="#101114">'));
} catch (Throwable $e) {
    $failures++;
    echo "  ✗ Abbruch: " . $e->getMessage() . "\n";
}

echo "\nErgebnis: {$checks} Prüfungen, {$failures} Fehler.\n";
exit($failures === 0 ? 0 : 1);
