<?php
/**
 * Datenschutzfreundliche Nutzungsstatistik.
 * ============================================================
 * - Es wird ausschließlich nach ausdrücklicher Einwilligung erfasst
 *   (analytics_consent = 1 beim angemeldeten Nutzer).
 * - Keine IP-Adressen, keine Cookies von Drittanbietern, keine Werbung.
 * - Rohdaten (eine Zeile pro Seitenaufruf) werden nach 90 Tagen
 *   automatisch zu anonymen Tages-Aggregaten verdichtet und gelöscht.
 * - Regionen werden nur grob aus Zeitzone/Sprache abgeleitet, Geräte
 *   und Browser aus dem User-Agent plus Browser-Signal (z. B. Brave),
 *   Bildschirmgröße aus dem Browser.
 */

/** Sind die Statistik-Tabellen vorhanden? */
function analytics_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    return $ready = db_table_exists('analytics_pageviews') && db_table_exists('analytics_daily');
}

/** Darf für diesen Nutzer Statistik erfasst werden? */
function analytics_allowed(?array $user): bool
{
    return $user !== null && !empty($user['analytics_consent']) && analytics_schema_ready();
}

/** Normalisierter Pfad ohne Query/Host (max. 190 Zeichen). */
function analytics_normalize_path(string $raw): string
{
    $path = parse_url($raw, PHP_URL_PATH);
    if (!is_string($path) || $path === '') $path = '/';
    $path = '/' . ltrim($path, '/');

    // Projekt-Unterverzeichnis entfernen, damit die Statistik unabhängig
    // von der Installation (Root oder Unterordner) lesbar bleibt.
    $base = parse_url(BASE_URL, PHP_URL_PATH) ?: '';
    $base = '/' . trim($base, '/');
    if ($base !== '/' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base)) ?: '/';
        if ($path[0] !== '/') $path = '/' . $path;
    }

    if (strlen($path) > 190) $path = substr($path, 0, 190);
    return $path ?: '/';
}

/** Ungefähre Region aus Zeitzone und Sprach-Raum. */
function analytics_region(?string $timezone, ?string $language): string
{
    $tz = trim((string)$timezone);
    $tz = preg_replace('/[^A-Za-z0-9_\/+\-]/', '', $tz) ?? '';
    $tz = substr($tz, 0, 64);

    $countries = [
        'Europe/Berlin'      => 'Deutschland',
        'Europe/Vienna'      => 'Österreich',
        'Europe/Zurich'      => 'Schweiz',
        'Europe/London'      => 'Vereinigtes Königreich',
        'Europe/Paris'       => 'Frankreich',
        'Europe/Madrid'      => 'Spanien',
        'Europe/Rome'        => 'Italien',
        'Europe/Amsterdam'   => 'Niederlande',
        'Europe/Brussels'    => 'Belgien',
        'Europe/Warsaw'      => 'Polen',
        'Europe/Prague'      => 'Tschechien',
        'Europe/Copenhagen'  => 'Dänemark',
        'Europe/Stockholm'   => 'Schweden',
        'Europe/Oslo'        => 'Norwegen',
        'Europe/Helsinki'    => 'Finnland',
        'Europe/Lisbon'      => 'Portugal',
        'Europe/Dublin'      => 'Irland',
        'Europe/Athens'      => 'Griechenland',
        'Europe/Budapest'    => 'Ungarn',
        'Europe/Bucharest'   => 'Rumänien',
        'Europe/Kyiv'        => 'Ukraine',
        'Europe/Istanbul'    => 'Türkei',
        'Europe/Moscow'      => 'Russland',
    ];
    if (isset($countries[$tz])) return $countries[$tz];

    $langCountry = '';
    if (is_string($language) && preg_match('/^[a-zA-Z]{2,3}[-_]([a-zA-Z]{2})$/', $language, $m)) {
        $langCountry = strtoupper($m[1]);
    }
    $langMap = [
        'DE' => 'Deutschland', 'AT' => 'Österreich', 'CH' => 'Schweiz',
        'GB' => 'Vereinigtes Königreich', 'FR' => 'Frankreich', 'ES' => 'Spanien',
        'IT' => 'Italien', 'NL' => 'Niederlande', 'BE' => 'Belgien', 'PL' => 'Polen',
        'CZ' => 'Tschechien', 'DK' => 'Dänemark', 'SE' => 'Schweden', 'NO' => 'Norwegen',
        'FI' => 'Finnland', 'PT' => 'Portugal', 'IE' => 'Irland', 'GR' => 'Griechenland',
        'HU' => 'Ungarn', 'RO' => 'Rumänien', 'UA' => 'Ukraine', 'TR' => 'Türkei',
        'US' => 'USA', 'CA' => 'Kanada', 'BR' => 'Brasilien', 'AR' => 'Argentinien',
        'MX' => 'Mexiko', 'IN' => 'Indien', 'JP' => 'Japan', 'CN' => 'China',
        'KR' => 'Südkorea', 'AU' => 'Australien', 'NZ' => 'Neuseeland',
        'ZA' => 'Südafrika', 'EG' => 'Ägypten', 'RU' => 'Russland',
    ];
    if (isset($langMap[$langCountry])) return $langMap[$langCountry];

    $continent = explode('/', $tz)[0] ?? '';
    return match ($continent) {
        'Europe'    => 'Europa (sonstige)',
        'America'   => str_starts_with($tz, 'America/Sao') || str_starts_with($tz, 'America/Argentina')
                        || str_starts_with($tz, 'America/Bogota') || str_starts_with($tz, 'America/Lima')
                        || str_starts_with($tz, 'America/Santiago')
                        ? 'Südamerika' : 'Nordamerika',
        'Asia'      => 'Asien',
        'Africa'    => 'Afrika',
        'Australia' => 'Ozeanien',
        'Pacific'   => 'Ozeanien',
        default     => 'Unbekannt',
    };
}

/** Gerät, Browser und Betriebssystem grob aus dem User-Agent ableiten. */
function analytics_client(string $ua): array
{
    $device = 'Desktop';
    if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $ua)) {
        $device = 'Tablet';
    } elseif (preg_match('/Mobi|Android|iPhone|iPod|Windows Phone/i', $ua)
              && !preg_match('/iPad/i', $ua)) {
        $device = 'Smartphone';
    }

    $browser = 'Andere';
    if (preg_match('/Edg(?:e|A|iOS)?\//i', $ua)) {
        $browser = 'Edge';
    } elseif (preg_match('/OPR\/|Opera/i', $ua)) {
        $browser = 'Opera';
    } elseif (preg_match('/SamsungBrowser/i', $ua)) {
        $browser = 'Samsung Internet';
    } elseif (preg_match('/Firefox|FxiOS/i', $ua)) {
        $browser = 'Firefox';
    } elseif (preg_match('/Brave/i', $ua)) {
        $browser = 'Brave';
    } elseif (preg_match('/Vivaldi/i', $ua)) {
        $browser = 'Vivaldi';
    } elseif (preg_match('/CriOS|Chrome|Chromium/i', $ua)) {
        $browser = 'Chrome';
    } elseif (preg_match('/Safari/i', $ua)) {
        $browser = 'Safari';
    }

    $os = 'Andere';
    if (preg_match('/iPhone|iPad|iPod/i', $ua)) {
        $os = 'iOS';
    } elseif (preg_match('/Android/i', $ua)) {
        $os = 'Android';
    } elseif (preg_match('/Windows/i', $ua)) {
        $os = 'Windows';
    } elseif (preg_match('/Mac OS X|Macintosh/i', $ua)) {
        $os = 'macOS';
    } elseif (preg_match('/Linux/i', $ua)) {
        $os = 'Linux';
    }

    return [$device, $browser, $os];
}

/**
 * Seitenaufruf speichern. Wird nur von api/analytics.php aufgerufen,
 * nachdem Login, CSRF und Einwilligung geprüft wurden.
 */
function analytics_track_pageview(array $user, array $input): bool
{
    if (!analytics_schema_ready()) return false;

    $path = analytics_normalize_path((string)($input['path'] ?? '/'));

    // Doppelte Aufrufe durch Reload-Bursts eindämmen (pro Pfad/15 s).
    $throttleKey = 'analytics_track_' . md5($path);
    if (!empty($_SESSION[$throttleKey]) && time() - (int)$_SESSION[$throttleKey] < 15) {
        return false;
    }
    $_SESSION[$throttleKey] = time();

    $tz = substr((string)($input['timezone'] ?? ''), 0, 64);
    $lang = substr((string)($input['language'] ?? ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')), 0, 16);
    $sw = (int)($input['screen_w'] ?? 0);
    $sh = (int)($input['screen_h'] ?? 0);
    if ($sw < 0 || $sw > 20000) $sw = 0;
    if ($sh < 0 || $sh > 20000) $sh = 0;

    $refHost = '';
    $refRaw = (string)($input['referrer'] ?? '');
    if ($refRaw !== '') {
        $refHost = (string)(parse_url($refRaw, PHP_URL_HOST) ?: '');
        $refHost = substr($refHost, 0, 190);
    }

    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
    [$device, $browser, $os] = analytics_client($ua);

    // Chromium-Browser wie Brave nennen sich im User-Agent "Chrome".
    // Das Browser-Signal liefert den genaueren Namen; nur bekannte Werte übernehmen.
    $clientBrowser = trim((string)($input['browser'] ?? ''));
    if (in_array($clientBrowser, ['Brave', 'Vivaldi'], true)) {
        $browser = $clientBrowser;
    }

    $region = analytics_region($tz, $lang);

    $visitor = substr(hash('sha256', session_id() . '|' . APP_NAME), 0, 32);

    try {
        dbq(
            'INSERT INTO analytics_pageviews
                (user_id, visitor_hash, path, referrer_host, region, language, timezone,
                 device, browser, os, screen_w, screen_h, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [
                (int)$user['id'], $visitor, $path, $refHost ?: null, $region,
                $lang ?: null, $tz ?: null, $device, $browser, $os, $sw, $sh,
            ]
        );
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Analytics-Insert: ' . $e->getMessage());
        return false;
    }

    // Gelegentlich alte Rohdaten anonymisieren (ca. 2 % der Aufrufe).
    try {
        if (random_int(1, 100) <= 2) analytics_cleanup();
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Analytics-Cleanup: ' . $e->getMessage());
    }

    return true;
}

/**
 * Rohdaten älter als 90 Tage in anonyme Tages-Aggregate überführen
 * und anschließend löschen. Läuft transaktional und selten.
 */
function analytics_cleanup(): void
{
    if (!analytics_schema_ready()) return;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->exec(
            'INSERT INTO analytics_daily (day, path, region, device, browser, screen, views)
             SELECT DATE(created_at), path, region, device, browser,
                    CONCAT_WS(\'x\', screen_w, screen_h) AS screen, COUNT(*) AS views
               FROM analytics_pageviews
              WHERE created_at < DATE_SUB(CURDATE(), INTERVAL 90 DAY)
              GROUP BY DATE(created_at), path, region, device, browser, screen
             ON DUPLICATE KEY UPDATE views = views + VALUES(views)'
        );
        $pdo->exec('DELETE FROM analytics_pageviews WHERE created_at < DATE_SUB(CURDATE(), INTERVAL 90 DAY)');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Kennzahlen für das Admin-Panel.
 * @return array{views30:int,visitors30:int,views7:int,today:int,lifetime:int,daily:array,pages:array,regions:array,devices:array,browsers:array,screens:array}
 */
function analytics_summary(int $days = 30): array
{
    $days = max(1, min(90, $days));

    $empty = [
        'days' => $days, 'views30' => 0, 'visitors30' => 0, 'views7' => 0,
        'today' => 0, 'lifetime' => 0, 'daily' => [], 'pages' => [],
        'regions' => [], 'devices' => [], 'browsers' => [], 'screens' => [],
    ];
    if (!analytics_schema_ready()) return $empty;

    $since = 'DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)';

    $views30    = (int)db_val('SELECT COUNT(*) FROM analytics_pageviews WHERE created_at >= ' . $since);
    $visitors30 = (int)db_val('SELECT COUNT(DISTINCT user_id) FROM analytics_pageviews WHERE created_at >= ' . $since);
    $views7     = (int)db_val('SELECT COUNT(*) FROM analytics_pageviews WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)');
    $today      = (int)db_val('SELECT COUNT(*) FROM analytics_pageviews WHERE created_at >= CURDATE()');
    $rawTotal   = (int)db_val('SELECT COUNT(*) FROM analytics_pageviews');
    $oldTotal   = (int)db_val('SELECT COALESCE(SUM(views), 0) FROM analytics_daily');

    $dailyRows = dbq(
        'SELECT DATE(created_at) AS day, COUNT(*) AS views
           FROM analytics_pageviews
          WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
          GROUP BY DATE(created_at)
          ORDER BY day'
    )->fetchAll();
    $byDay = [];
    foreach ($dailyRows as $r) $byDay[(string)$r['day']] = (int)$r['views'];

    $daily = [];
    for ($i = 13; $i >= 0; $i--) {
        $day = date('Y-m-d', strtotime('-' . $i . ' days'));
        $daily[] = ['day' => $day, 'views' => $byDay[$day] ?? 0];
    }

    $pages = dbq(
        'SELECT path, COUNT(*) AS views, COUNT(DISTINCT user_id) AS visitors
           FROM analytics_pageviews
          WHERE created_at >= ' . $since . '
          GROUP BY path
          ORDER BY views DESC
          LIMIT 12'
    )->fetchAll();

    $ist = function (string $col, int $limit = 10) use ($since): array {
        return dbq(
            'SELECT ' . $col . ' AS label, COUNT(*) AS views
               FROM analytics_pageviews
              WHERE created_at >= ' . $since . '
              GROUP BY ' . $col . '
              ORDER BY views DESC
              LIMIT ' . $limit
        )->fetchAll();
    };
    $regions  = $ist('region');
    $devices  = $ist('device', 5);
    $browsers = $ist('browser', 8);
    $screens  = dbq(
        'SELECT CONCAT_WS(\'x\', screen_w, screen_h) AS label, COUNT(*) AS views
           FROM analytics_pageviews
          WHERE created_at >= ' . $since . ' AND screen_w > 0 AND screen_h > 0
          GROUP BY screen_w, screen_h
          ORDER BY views DESC
          LIMIT 8'
    )->fetchAll();

    return [
        'days'        => $days,
        'views30'     => $views30,
        'visitors30'  => $visitors30,
        'views7'      => $views7,
        'today'       => $today,
        'lifetime'    => $rawTotal + $oldTotal,
        'daily'       => $daily,
        'pages'       => $pages,
        'regions'     => $regions,
        'devices'     => $devices,
        'browsers'    => $browsers,
        'screens'     => $screens,
    ];
}
