<?php
/**
 * NEXUS Arcade – Regressionstest: Kontaktformular und Admin-Verwaltung
 * ============================================================================
 * Prüft die Tabelle, die serverseitige Validierung, CSRF, Honeypot, Zeitfalle,
 * Rate-Limit, die öffentliche Seite, die Admin-Liste samt Aktionen, die
 * Rechtslinks, die Best-Effort-Mail und das Aufräumen.
 *
 * Aufruf (Server läuft, z. B. php -d extension=pdo_mysql -S 127.0.0.1:8080 -t .):
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/contact-test.php http://127.0.0.1:8080
 *
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

if (PHP_SAPI !== 'cli') {
    exit("Nur CLI.\n");
}
test_guard('scripts/contact-test.php');

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$failures = 0;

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

function contact_csrf(string $body): string
{
    return preg_match('/name="csrf_token" value="([^"]+)"/', $body, $m) === 1 ? $m[1] : '';
}

final class Client
{
    private string $base;
    private string $jar;
    public string $csrf = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'contact_');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /** @return array{code:int, url:string, body:string} */
    public function request(string $method, string $path, ?array $post = null, bool $follow = true): array
    {
        $headers = ['X-Requested-With: fetch'];
        if ($this->csrf !== '') {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }

        $ch = curl_init($this->base . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
        ];
        if ($post !== null) {
            if ($method === 'POST') {
                $opts[CURLOPT_POST] = true;
            } else {
                $opts[CURLOPT_CUSTOMREQUEST] = $method;
            }
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        } elseif ($method !== 'GET') {
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $body = (string)curl_exec($ch);
        $res = [
            'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'url'  => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
            'body' => $body,
        ];
        curl_close($ch);
        return $res;
    }

    /** @return array{code:int, url:string, body:string} */
    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function login(string $user, string $pass): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) {
            return false;
        }

        $res = $this->request('POST', '/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $user,
            'password'   => $pass,
            'redirect'   => '',
        ]);

        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $res['body'], $mm)) {
            $this->csrf = $mm[1];
        }
        return !str_contains($res['url'], '/login.php');
    }
}

function contact_test_user(string $name, string $role, string $password): int
{
    dbq(
        'INSERT INTO users
            (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, ?, NOW())',
        [$name, $name . '@example.invalid', password_hash($password, PASSWORD_DEFAULT), $role]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    return $id;
}

$probe = @file_get_contents($base . '/kontakt.php', false, stream_context_create([
    'http' => ['timeout' => 5, 'ignore_errors' => true],
]));
if ($probe === false) {
    fwrite(STDERR, "Server nicht erreichbar: {$base}\n");
    exit(2);
}

if (!contact_schema_ready()) {
    echo "  ✗ Tabelle contact_requests fehlt. Bitte die Migration ausführen.\n";
    exit(1);
}

// Alte Reste eines abgebrochenen Laufs entfernen.
try {
    dbq("DELETE FROM contact_requests WHERE email LIKE 'contact-test-%'");
} catch (Throwable $e) {
    fwrite(STDERR, 'Aufräumen alter Testdaten fehlgeschlagen: ' . $e->getMessage() . "\n");
    exit(2);
}

$suffix = bin2hex(random_bytes(4));
$password = 'KontaktTest123!';
$adminName = 'cttesta' . $suffix;
$userName = 'cttestu' . $suffix;
$plainName = 'cttestp' . $suffix;

$testEmails = [];
$testUserIds = [];

register_shutdown_function(static function () use (&$testEmails, &$testUserIds): void {
    try {
        if ($testEmails !== []) {
            $placeholders = implode(',', array_fill(0, count($testEmails), '?'));
            dbq('DELETE FROM contact_requests WHERE email IN (' . $placeholders . ')', $testEmails);
        }
    } catch (Throwable $e) {
        // Aufräumen darf den Testabschluss nicht verdecken.
    }

    foreach ($testUserIds as $uid) {
        try { dbq('DELETE FROM user_stats WHERE user_id = ?', [$uid]); } catch (Throwable $e) {}
        try { dbq('DELETE FROM users WHERE id = ?', [$uid]); } catch (Throwable $e) {}
    }
});

$csrfEmail = 'contact-test-csrf-' . $suffix . '@example.com';
$hpEmail = 'contact-test-honeypot-' . $suffix . '@example.com';
$email = 'contact-test-main-' . $suffix . '@example.com';
$cascadeEmail = 'contact-test-cascade-' . $suffix . '@example.com';
$oldDoneEmail = 'contact-test-cleanup-done-' . $suffix . '@example.com';
$oldOpenEmail = 'contact-test-cleanup-open-' . $suffix . '@example.com';
$trapEmail = 'contact-test-trap-' . $suffix . '@example.com';
$httpRateEmail = 'contact-test-rate-http-' . $suffix . '@example.com';
$xssEmail = 'contact-test-xss-' . $suffix . '@example.com';
$oldUnresolvedEmail = 'contact-test-cleanup-unresolved-' . $suffix . '@example.com';
$testEmails = [
    $csrfEmail, $hpEmail, $email, $cascadeEmail, $oldDoneEmail, $oldOpenEmail,
    $trapEmail, $httpRateEmail, $xssEmail, $oldUnresolvedEmail,
];

$subject = 'Kontakt-Test ' . $suffix;
$message = 'Automatische Testnachricht mit ausreichender Länge für die Prüfung.';
$validPost = [
    'name'    => 'Kontakt Test',
    'email'   => 'contact-test-validation@example.com',
    'topic'   => 'tech',
    'subject' => 'Validierungstest',
    'message' => str_repeat('x', 25),
    'privacy' => '1',
];

$requestId = 0;

try {
    // ---------------------------------------------------------------- Schema
    echo "== Datenbank ==\n";
    ok(is_file(APP_ROOT . '/database/migrate-contact-requests.sql'), 'Kontakt-Migration ist vorhanden');
    ok(
        str_contains((string)file_get_contents(APP_ROOT . '/database/migrate-contact-requests.sql'), 'CREATE TABLE IF NOT EXISTS contact_requests'),
        'Migration nutzt CREATE TABLE IF NOT EXISTS'
    );
    ok(
        str_contains((string)file_get_contents(APP_ROOT . '/database/database.sql'), 'CREATE TABLE contact_requests'),
        'Frischimport enthält contact_requests'
    );
    ok(
        str_contains((string)file_get_contents(APP_ROOT . '/check.php'), "'contact_requests'"),
        'System-Check kennt contact_requests'
    );

    $columns = dbq('SHOW COLUMNS FROM contact_requests')->fetchAll(PDO::FETCH_COLUMN);
    $expectedColumns = [
        'id', 'user_id', 'name', 'email', 'topic', 'subject', 'message', 'status',
        'ip_hash', 'created_at', 'read_at', 'handled_at', 'handled_by',
    ];
    $missingColumns = array_values(array_diff($expectedColumns, $columns));
    ok($missingColumns === [], 'Alle Kontakt-Spalten vorhanden', 'fehlt: ' . implode(', ', $missingColumns));

    $fkRules = dbq(
        "SELECT DELETE_RULE
           FROM information_schema.REFERENTIAL_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME = 'contact_requests'"
    )->fetchAll(PDO::FETCH_COLUMN);
    ok(
        in_array('CASCADE', $fkRules, true) && in_array('SET NULL', $fkRules, true),
        'Fremdschlüssel löschen Konten bzw. Bearbeiter korrekt',
        implode(', ', $fkRules)
    );

    // ------------------------------------------------------ Prüfung + Spam
    echo "\n== Prüfung und Spam-Bremse ==\n";
    $validResult = contact_validate($validPost, null);
    ok($validResult['errors'] === [], 'Gültige Anfrage besteht die Prüfung', implode('; ', $validResult['errors']));
    ok($validResult['data']['topic'] === 'tech', 'Thema wird übernommen');
    ok(contact_topic_label('tech') === 'Technik / Fehler', 'Thema wird lesbar angezeigt');
    ok(contact_is_spam(['website' => 'bot']) && !contact_is_spam(['website' => '']), 'Honeypot erkennt Bots');

    $_SESSION['contact_started_at'] = time();
    ok(contact_time_trap_failed(), 'Zeitfalle blockt sofortiges Senden');
    $_SESSION['contact_started_at'] = time() - 10;
    ok(!contact_time_trap_failed(), 'Zeitfalle lässt normale Formulare durch');
    unset($_SESSION['contact_started_at']);

    $invalid = $validPost;
    $invalid['email'] = 'keine-mail';
    $invalid['message'] = 'kurz';
    $invalid['privacy'] = '';
    $invalidResult = contact_validate($invalid, null);
    ok(count($invalidResult['errors']) >= 3, 'Ungültige Angaben werden abgelehnt', count($invalidResult['errors']) . ' Fehler');

    $fakeHash = hash('sha256', 'contact-rate-' . $suffix);
    for ($i = 0; $i < 3; $i++) {
        $rateEmail = 'contact-test-rate-' . $suffix . '-' . $i . '@example.com';
        $testEmails[] = $rateEmail;
        dbq(
            "INSERT INTO contact_requests
                (user_id, name, email, topic, subject, message, status, ip_hash, created_at)
             VALUES (NULL, 'Raten-Test', ?, 'general', 'Raten-Test', ?, 'new', ?,
                     DATE_SUB(NOW(), INTERVAL 2 MINUTE))",
            [$rateEmail, str_repeat('x', 25), $fakeHash]
        );
    }
    $rateReason = contact_rate_limit_reason($fakeHash);
    ok($rateReason !== null && str_contains($rateReason, 'Stunde'), 'Drei Anfragen pro Stunde werden begrenzt');
    dbq('DELETE FROM contact_requests WHERE ip_hash = ?', [$fakeHash]);

    $recentEmail = 'contact-test-rate-recent-' . $suffix . '@example.com';
    $testEmails[] = $recentEmail;
    dbq(
        "INSERT INTO contact_requests
            (user_id, name, email, topic, subject, message, status, ip_hash, created_at)
         VALUES (NULL, 'Raten-Test', ?, 'general', 'Raten-Test', ?, 'new', ?, NOW())",
        [$recentEmail, str_repeat('x', 25), $fakeHash]
    );
    $rateReason = contact_rate_limit_reason($fakeHash);
    ok($rateReason !== null && str_contains($rateReason, 'Minute'), 'Eine Anfrage pro Minute wird begrenzt');
    dbq('DELETE FROM contact_requests WHERE ip_hash = ?', [$fakeHash]);

    // ------------------------------------------------------------- Öffentlich
    echo "\n== Kontaktseite ==\n";
    $guest = new Client($base);
    $page = $guest->get('/kontakt.php');
    $formCsrf = contact_csrf($page['body']);
    ok($page['code'] === 200, 'Kontaktseite erreichbar', 'HTTP ' . $page['code']);
    ok($formCsrf !== '' && str_contains($page['body'], 'name="message"'), 'Kontaktformular ist vorhanden');
    ok(
        str_contains($page['body'], 'datenschutz.php') && str_contains($page['body'], 'impressum.php'),
        'Kontaktseite verlinkt die Rechtstexte'
    );

    $fakeSuccess = $guest->get('/kontakt.php?ok=999');
    ok(
        !str_contains($fakeSuccess['body'], 'Danke') && str_contains($fakeSuccess['body'], 'name="message"'),
        'Unbekannter Erfolgslink zeigt kein erfundenes Ergebnis'
    );

    $trapClient = new Client($base);
    $trapPage = $trapClient->get('/kontakt.php');
    $trapCsrf = contact_csrf($trapPage['body']);
    $trapResult = $trapClient->request('POST', '/kontakt.php', [
        'csrf_token' => $trapCsrf,
        'name'       => 'Zeitfalle',
        'email'      => $trapEmail,
        'topic'      => 'general',
        'subject'    => 'Zeitfalle',
        'message'    => str_repeat('x', 25),
        'privacy'    => '1',
    ]);
    ok(str_contains($trapResult['body'], 'kleinen Moment'), 'Zeitfalle blockt auch den HTTP-POST');
    ok(
        (int)db_val('SELECT COUNT(*) FROM contact_requests WHERE email = ?', [$trapEmail]) === 0,
        'Zu schnelle HTTP-Anfrage wird nicht gespeichert'
    );

    $csrfResult = $guest->request('POST', '/kontakt.php', [
        'name'    => 'CSRF Test',
        'email'   => $csrfEmail,
        'topic'   => 'general',
        'subject' => 'CSRF Test',
        'message' => str_repeat('x', 25),
        'privacy' => '1',
    ]);
    ok(str_contains($csrfResult['body'], 'Sitzung ist abgelaufen'), 'POST ohne CSRF wird abgelehnt');
    ok(
        (int)db_val('SELECT COUNT(*) FROM contact_requests WHERE email = ?', [$csrfEmail]) === 0,
        'Abgelehnter POST wird nicht gespeichert'
    );

    $hpResult = $guest->request('POST', '/kontakt.php', [
        'csrf_token' => $formCsrf,
        'website'    => 'bot',
        'name'       => 'Bot',
        'email'      => $hpEmail,
        'topic'      => 'general',
        'subject'    => 'Bot',
        'message'    => str_repeat('x', 25),
        'privacy'    => '1',
    ]);
    ok(str_contains($hpResult['body'], 'Danke'), 'Honeypot liefert eine neutrale Erfolgsseite');
    ok(
        (int)db_val('SELECT COUNT(*) FROM contact_requests WHERE email = ?', [$hpEmail]) === 0,
        'Honeypot speichert nichts'
    );

    $main = new Client($base);
    $mainPage = $main->get('/kontakt.php');
    $mainCsrf = contact_csrf($mainPage['body']);
    sleep(3);

    $mainResult = $main->request('POST', '/kontakt.php', [
        'csrf_token' => $mainCsrf,
        'name'       => 'Kontakt Test',
        'email'      => $email,
        'topic'      => 'tech',
        'subject'    => $subject,
        'message'    => $message,
        'privacy'    => '1',
    ]);

    $row = db_row('SELECT * FROM contact_requests WHERE email = ?', [$email]);
    $requestId = $row ? (int)$row['id'] : 0;
    ok($row !== null, 'Gültige Anfrage wird gespeichert', $row ? '' : 'DB-Zeile fehlt');
    ok($row !== null && $row['status'] === 'new', 'Neue Anfrage ist offen');
    ok($row !== null && strlen((string)$row['ip_hash']) === 64, 'IP wird nur als SHA-256-Hash gespeichert');
    ok(
        $requestId > 0 && str_contains($mainResult['body'], 'Danke') && str_contains($mainResult['body'], 'Anfrage #' . $requestId),
        'Erfolgsseite zeigt die Anfrage'
    );

    $httpRate = new Client($base);
    $httpRatePage = $httpRate->get('/kontakt.php');
    $httpRateCsrf = contact_csrf($httpRatePage['body']);
    sleep(3);
    $httpRateResult = $httpRate->request('POST', '/kontakt.php', [
        'csrf_token' => $httpRateCsrf,
        'name'       => 'Raten-Test',
        'email'      => $httpRateEmail,
        'topic'      => 'general',
        'subject'    => 'Raten-Test',
        'message'    => str_repeat('x', 25),
        'privacy'    => '1',
    ]);
    ok(str_contains($httpRateResult['body'], 'Minute'), 'Rate-Limit blockt die zweite HTTP-Anfrage');
    ok(
        (int)db_val('SELECT COUNT(*) FROM contact_requests WHERE email = ?', [$httpRateEmail]) === 0,
        'Vom Rate-Limit blockte Anfrage wird nicht gespeichert'
    );

    foreach (['/impressum.php', '/datenschutz.php', '/nutzungsbedingungen.php'] as $legalPath) {
        $legal = $guest->get($legalPath);
        ok(
            $legal['code'] === 200 && str_contains($legal['body'], 'kontakt.php'),
            'Rechtsseite ' . $legalPath . ' verlinkt das Kontaktformular',
            'HTTP ' . $legal['code']
        );
    }

    $footer = $guest->get('/games.php');
    ok($footer['code'] === 200 && str_contains($footer['body'], 'kontakt.php'), 'Footer verlinkt Kontakt');

    if ($row !== null && $requestId > 0) {
        $mail = [];
        nexus_mail_override_transport(static function (
            string $to,
            string $mailSubject,
            string $text,
            ?string $html,
            string $channel,
            array $headers
        ) use (&$mail): bool {
            $mail = [
                'to'      => $to,
                'subject' => $mailSubject,
                'text'    => $text,
                'channel' => $channel,
                'headers' => $headers,
            ];
            return true;
        });
        $mailOk = contact_notify_admin($requestId);
        nexus_mail_override_transport(null);

        ok($mailOk && ($mail['to'] ?? '') === LEGAL_EMAIL, 'Admin-Benachrichtigung geht an die Kontaktadresse');
        ok(
            str_contains((string)($mail['text'] ?? ''), 'admin/kontakt.php?id=' . $requestId),
            'Benachrichtigung enthält den Admin-Link'
        );
        ok(
            !str_contains((string)($mail['text'] ?? ''), $email) && ($mail['headers'] ?? []) === [],
            'Benachrichtigung enthält keine Kontaktdaten'
        );
    }

    // ---------------------------------------------------------------- Admin
    echo "\n== Admin ==\n";
    $adminId = contact_test_user($adminName, 'admin', $password);
    $testUserIds[] = $adminId;
    $admin = new Client($base);
    ok($admin->login($adminName, $password), 'Admin meldet sich an');

    if ($requestId > 0) {
        $savedAdminCsrf = $admin->csrf;
        $admin->csrf = '';
        $csrfAdminResult = $admin->request('POST', '/admin/kontakt.php', [
            'action' => 'done',
            'id'     => $requestId,
            'return' => 'detail',
            'status' => 'all',
            'q'      => '',
            'page'   => '1',
        ]);
        ok(str_contains($csrfAdminResult['body'], 'Sicherheitstoken'), 'Admin-POST ohne CSRF wird abgelehnt');
        ok(
            (int)db_val("SELECT COUNT(*) FROM contact_requests WHERE id = ? AND status = 'new'", [$requestId]) === 1,
            'Abgelehnter Admin-POST ändert nichts'
        );
        $admin->csrf = $savedAdminCsrf;

        dbq(
            "INSERT INTO contact_requests
                (user_id, name, email, topic, subject, message, status, ip_hash, created_at)
             VALUES (NULL, 'XSS', ?, 'general', 'XSS-Test', ?, 'new', '', NOW())",
            [$xssEmail, 'Bitte prüfen: <script>alert("x")</script> und danach normal weiter.']
        );
        $xssId = (int)db()->lastInsertId();
        $xssDetail = $admin->get('/admin/kontakt.php?id=' . $xssId);
        ok(
            !str_contains($xssDetail['body'], '<script>alert("x")</script>')
                && str_contains($xssDetail['body'], '&lt;script&gt;'),
            'Kontaktnachricht wird im Admin-Bereich escaped'
        );
        dbq('DELETE FROM contact_requests WHERE id = ?', [$xssId]);

        $list = $admin->get('/admin/kontakt.php?status=new&q=' . urlencode($subject));
        ok(
            $list['code'] === 200 && str_contains($list['body'], $subject) && str_contains($list['body'], 'Kontakt Test'),
            'Admin-Liste zeigt die Anfrage',
            'HTTP ' . $list['code']
        );
        ok(str_contains($list['body'], 'admin-subnav-count'), 'Admin-Menü zeigt den Zähler für neue Anfragen');

        $detail = $admin->get('/admin/kontakt.php?id=' . $requestId);
        ok(
            $detail['code'] === 200 && str_contains($detail['body'], $message),
            'Detailansicht zeigt die Nachricht',
            'HTTP ' . $detail['code']
        );
        ok(str_contains($detail['body'], 'Gelesen'), 'Detailansicht markiert die Anfrage als gelesen');
        ok(
            (int)db_val(
                "SELECT COUNT(*) FROM contact_requests WHERE id = ? AND status = 'read' AND read_at IS NOT NULL",
                [$requestId]
            ) === 1,
            'Gelesen-Status wird gespeichert'
        );

        $adminCsrf = contact_csrf($detail['body']) ?: $admin->csrf;
        $done = $admin->request('POST', '/admin/kontakt.php', [
            'csrf_token' => $adminCsrf,
            'action'     => 'done',
            'id'         => $requestId,
            'return'     => 'detail',
            'status'     => 'all',
            'q'          => '',
            'page'       => '1',
        ]);
        ok(
            (int)db_val(
                "SELECT COUNT(*) FROM contact_requests WHERE id = ? AND status = 'done' AND handled_by = ? AND handled_at IS NOT NULL",
                [$requestId, $adminId]
            ) === 1,
            'Erledigt-Aktion speichert Status und Bearbeiter'
        );
        ok(str_contains($done['body'], 'Wieder öffnen'), 'Detailseite bietet Wieder-Öffnen an');

        $reopen = $admin->request('POST', '/admin/kontakt.php', [
            'csrf_token' => $adminCsrf,
            'action'     => 'reopen',
            'id'         => $requestId,
            'return'     => 'detail',
            'status'     => 'all',
            'q'          => '',
            'page'       => '1',
        ]);
        ok(
            (int)db_val(
                "SELECT COUNT(*) FROM contact_requests WHERE id = ? AND status = 'read' AND handled_at IS NULL",
                [$requestId]
            ) === 1,
            'Wieder-Öffnen setzt die Anfrage zurück'
        );
        ok(str_contains($reopen['body'], 'Als erledigt markieren'), 'Detailseite bietet Erledigen wieder an');

        $delete = $admin->request('POST', '/admin/kontakt.php', [
            'csrf_token' => $adminCsrf,
            'action'     => 'delete',
            'id'         => $requestId,
            'return'     => 'list',
            'status'     => 'all',
            'q'          => '',
            'page'       => '1',
        ]);
        ok((int)db_val('SELECT COUNT(*) FROM contact_requests WHERE id = ?', [$requestId]) === 0, 'Löschen entfernt die Anfrage');
        ok(str_contains($delete['body'], 'gelöscht'), 'Löschen zeigt eine Bestätigung');
    }

    // Konto-Löschung entfernt verknüpfte Anfragen (ON DELETE CASCADE).
    $cascadeUserId = contact_test_user($userName, 'user', $password);
    $testUserIds[] = $cascadeUserId;
    dbq(
        "INSERT INTO contact_requests
            (user_id, name, email, topic, subject, message, status, ip_hash, created_at)
         VALUES (?, 'Kaskade', ?, 'general', 'Kaskade', ?, 'new', '', NOW())",
        [$cascadeUserId, $cascadeEmail, str_repeat('x', 25)]
    );
    dbq('DELETE FROM user_stats WHERE user_id = ?', [$cascadeUserId]);
    dbq('DELETE FROM users WHERE id = ?', [$cascadeUserId]);
    ok(
        (int)db_val('SELECT COUNT(*) FROM contact_requests WHERE email = ?', [$cascadeEmail]) === 0,
        'Kontolöschung entfernt verknüpfte Kontaktanfragen'
    );

    $plainId = contact_test_user($plainName, 'user', $password);
    $testUserIds[] = $plainId;
    $plain = new Client($base);
    ok($plain->login($plainName, $password), 'Normaler Nutzer meldet sich an');
    $plainAdmin = $plain->get('/admin/kontakt.php');
    ok($plainAdmin['code'] === 403, 'Normaler Nutzer bekommt kein Admin-Menü', 'HTTP ' . $plainAdmin['code']);

    $guestAdmin = (new Client($base))->get('/admin/kontakt.php');
    ok(str_contains($guestAdmin['url'], '/login.php'), 'Gast wird zum Login geleitet', $guestAdmin['url']);

    // ------------------------------------------------------------- Aufräumen
    echo "\n== Aufräumen ==\n";
    $oldHash = str_repeat('b', 64);
    dbq(
        "INSERT INTO contact_requests
            (user_id, name, email, topic, subject, message, status, ip_hash, created_at, handled_at)
         VALUES (NULL, 'Aufräumen', ?, 'general', 'Aufräumen', ?, 'done', ?,
                 DATE_SUB(NOW(), INTERVAL 200 DAY), DATE_SUB(NOW(), INTERVAL 181 DAY))",
        [$oldDoneEmail, str_repeat('x', 25), $oldHash]
    );
    dbq(
        "INSERT INTO contact_requests
            (user_id, name, email, topic, subject, message, status, ip_hash, created_at)
         VALUES (NULL, 'Aufräumen', ?, 'general', 'Aufräumen', ?, 'new', ?,
                 DATE_SUB(NOW(), INTERVAL 40 DAY))",
        [$oldOpenEmail, str_repeat('x', 25), $oldHash]
    );
    dbq(
        "INSERT INTO contact_requests
            (user_id, name, email, topic, subject, message, status, ip_hash, created_at)
         VALUES (NULL, 'Aufräumen', ?, 'general', 'Aufräumen', ?, 'new', ?,
                 DATE_SUB(NOW(), INTERVAL 400 DAY))",
        [$oldUnresolvedEmail, str_repeat('x', 25), $oldHash]
    );

    $cleanup = contact_cleanup(true);
    ok($cleanup['deleted'] >= 2, 'Alte erledigte und nicht erledigte Anfragen werden gelöscht');
    ok(
        (int)db_val('SELECT COUNT(*) FROM contact_requests WHERE email = ?', [$oldDoneEmail]) === 0,
        'Erledigte Testanfrage ist entfernt'
    );
    ok(
        (int)db_val('SELECT COUNT(*) FROM contact_requests WHERE email = ?', [$oldUnresolvedEmail]) === 0,
        'Nicht erledigte Anfragen werden nach 12 Monaten gelöscht'
    );
    $oldOpen = db_row('SELECT ip_hash FROM contact_requests WHERE email = ?', [$oldOpenEmail]);
    ok($oldOpen !== null && $oldOpen['ip_hash'] === '', 'Alter IP-Hash wird geleert');
    dbq('DELETE FROM contact_requests WHERE email = ?', [$oldOpenEmail]);
} catch (Throwable $e) {
    $failures++;
    echo "\nABBRUCH: " . $e->getMessage() . "\n";
}

echo "\nErgebnis: " . ($failures === 0 ? 'alle Prüfungen bestanden' : $failures . ' Fehler') . "\n";
exit($failures === 0 ? 0 : 1);
