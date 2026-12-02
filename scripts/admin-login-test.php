<?php
/**
 * NEXUS Arcade – Regressionstest: Admin-Login ohne user_stats-Zeile
 * ============================================================================
 * Konten, die von Hand in der Datenbank angelegt wurden (typisch: der erste
 * Admin), haben oft keine Zeile in `user_stats`. Der INNER JOIN in
 * current_user() hat solche Konten nach dem Login wieder verworfen, sodass
 * dashboard.php zurück auf login.php?redirect=%2Fdashboard.php schickte –
 * eine Login-Schleife ohne Fehlermeldung.
 *
 * Der Test legt genau so ein Admin-Konto an, meldet sich per HTTP an und
 * prüft Weiterleitung, Dashboard, Admin-Panel und die nachgezogene
 * Statistik-Zeile. Ein normaler Nutzer darf am Admin-Panel weiter scheitern.
 *
 * Aufruf (Server läuft, z. B. php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .):
 *   php -d extension=pdo_mysql scripts/admin-login-test.php http://127.0.0.1:8080
 *
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

if (PHP_SAPI !== 'cli') exit("Nur CLI.\n");

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$failures = 0;

$probe = @file_get_contents($base . '/login.php', false, stream_context_create([
    'http' => ['timeout' => 5, 'ignore_errors' => true],
]));
if ($probe === false) {
    fwrite(STDERR, "Server nicht erreichbar: {$base}\nStarte ihn zuerst, z. B.:\n  php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .\n");
    exit(2);
}

function ok(bool $cond, string $label, string $detail = ''): void
{
    global $failures;
    if ($cond) {
        echo "  ✓ {$label}\n";
        return;
    }
    $failures++;
    echo "  ✗ {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
}

final class Client
{
    private string $base;
    private string $jar;
    public string $csrf = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'adm_login_');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /** @return array{code:int, url:string, body:string} */
    public function get(string $path): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $body = (string)curl_exec($ch);
        $res  = [
            'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'url'  => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
            'body' => $body,
        ];
        curl_close($ch);
        return $res;
    }

    public function login(string $user, string $pass): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;

        $ch = curl_init($this->base . '/login.php');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'csrf_token' => $m[1],
                'identity'   => $user,
                'password'   => $pass,
                'redirect'   => '',
            ]),
        ]);
        $body = (string)curl_exec($ch);
        $url  = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $body, $mm)) $this->csrf = $mm[1];
        return !str_contains($url, '/login.php');
    }
}

/** Legt ein Konto an; $withStats steuert die user_stats-Zeile. */
function make_user(string $name, string $role, bool $withStats): int
{
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, ?, NOW())',
        [$name, $name . '@example.invalid', password_hash('Testpasswort123!', PASSWORD_DEFAULT), $role]
    );
    $id = (int)db()->lastInsertId();
    if ($withStats) dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    return $id;
}

$suffix   = bin2hex(random_bytes(3));
$adminName = 'admt_' . $suffix;
$userName  = 'usrt_' . $suffix;
$adminId   = 0;
$userId    = 0;

try {
    $adminId = make_user($adminName, 'admin', false);   // Admin ohne Statistik-Zeile
    $userId  = make_user($userName, 'user', true);

    ok((int)db_val('SELECT COUNT(*) FROM user_stats WHERE user_id = ?', [$adminId]) === 0,
        'Admin startet ohne user_stats-Zeile');

    // ---------------------------------------------------------------- Admin
    $admin = new Client($base);
    $loggedIn = $admin->login($adminName, 'Testpasswort123!');
    ok($loggedIn, 'Login führt nicht zurück auf login.php');

    $dash = $admin->get('/dashboard.php');
    ok(str_contains($dash['url'], '/dashboard.php'), 'Dashboard bleibt erreichbar', $dash['url']);
    ok(str_contains($dash['body'], 'Dashboard') && !str_contains($dash['body'], 'Willkommen zurück'),
        'Dashboard wird gerendert', 'Seite wirkt wie das Login-Formular');

    $panel = $admin->get('/admin/index.php');
    ok($panel['code'] === 200 && !str_contains($panel['body'], 'Kein Zugriff'),
        'Admin-Panel öffnet sich', 'HTTP ' . $panel['code']);

    ok((int)db_val('SELECT COUNT(*) FROM user_stats WHERE user_id = ?', [$adminId]) === 1,
        'Fehlende Statistik-Zeile wurde nachgezogen');

    // ---------------------------------------------------------------- Kontrolle
    $user = new Client($base);
    ok($user->login($userName, 'Testpasswort123!'), 'Normaler Nutzer meldet sich an');
    $userPanel = $user->get('/admin/index.php');
    ok($userPanel['code'] === 403, 'Normaler Nutzer bekommt kein Admin-Panel', 'HTTP ' . $userPanel['code']);

    echo "\nErgebnis: " . ($failures === 0 ? 'alle Prüfungen bestanden' : $failures . ' Fehler') . "\n";
} catch (Throwable $e) {
    $failures++;
    echo 'ABBRUCH: ' . $e->getMessage() . "\n";
} finally {
    if ($adminId) {
        try { dbq('DELETE FROM user_stats WHERE user_id = ?', [$adminId]); } catch (Throwable $e) {}
    }
    if ($adminId && $userId) {
        try { dbq('DELETE FROM users WHERE id IN (?, ?)', [$adminId, $userId]); } catch (Throwable $e) {}
    }
    echo "Testkonten gelöscht.\n";
}

exit($failures === 0 ? 0 : 1);
