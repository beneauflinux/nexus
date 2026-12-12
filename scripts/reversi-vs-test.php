<?php
/**
 * NEXUS Arcade – Ablauftest für Reversi 1v1
 * ============================================================================
 * Spielt gegen einen laufenden Server den kompletten 1v1-Weg durch:
 *
 *   1. Zwei Wegwerf-Konten samt Freundschaft anlegen, beide anmelden
 *   2. Herausforderung senden, annehmen lassen, Partie-URL prüfen
 *   3. Partie bis zum Ende spielen (inkl. Aussetzen) und Sieger, Punkte,
 *      Teilnehmer-Ergebnisse und Datenbankstand prüfen
 *   4. Zweite Partie: Aufgabe muss als Sieg für den Gegner zählen
 *   5. Konten, Räume und Partien wieder löschen
 *
 * Aufruf (Server läuft, z. B. php -d extension=pdo_mysql -S 127.0.0.1:8099 -t .):
 *   php -d extension=pdo_mysql scripts/reversi-vs-test.php http://127.0.0.1:8099
 *
 * Exit-Code 0 = alle Prüfungen bestanden.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';

if (PHP_SAPI !== 'cli') exit("Nur CLI.\n");

// Keine Wegwerf-Konten in einer produktiven Datenbank anlegen – nur mit
// ausdrücklicher Freigabe (NEXUS_TEST_DB=1) laufen lassen.
test_guard('scripts/reversi-vs-test.php');

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/');
$failures = 0;

$probe = @file_get_contents($base . '/login.php', false, stream_context_create([
    'http' => ['timeout' => 5, 'ignore_errors' => true],
]));
if ($probe === false) {
    fwrite(STDERR, "Server nicht erreichbar: {$base}\nStarte ihn zuerst, z. B.:\n  php -d extension=pdo_mysql -S 127.0.0.1:8099 -t .\n");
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
    public string $csrf = '';
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'rv_vs_');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    public function request(string $method, string $path, $body = null, bool $json = false): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }
        if ($body !== null) {
            if ($json) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return ['code' => $code, 'body' => is_string($raw) ? $raw : ''];
    }

    public function api(string $method, string $path, ?array $payload = null): array
    {
        $res = $this->request($method, $path, $payload, $payload !== null);
        $json = json_decode($res['body'], true);
        return is_array($json) ? $json : ['ok' => false, 'error' => 'HTTP ' . $res['code'] . ': ' . substr($res['body'], 0, 200)];
    }

    public function login(string $user, string $pass): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->request('POST', '/login.php', ['csrf_token' => $m[1], 'identity' => $user, 'password' => $pass]);
        $dash = $this->request('GET', '/dashboard.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $dash['body'], $mm)) return false;
        $this->csrf = $mm[1];
        return true;
    }
}

function make_user(string $name): int
{
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$name, $name . '@example.invalid', password_hash('Testpasswort123!', PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id) VALUES (?)', [$id]);
    return $id;
}

$suffix = bin2hex(random_bytes(3));
$nameA = 'rva_' . $suffix;
$nameB = 'rvb_' . $suffix;
$uidA = $uidB = 0;
$roomIds = [];

try {
    $uidA = make_user($nameA);
    $uidB = make_user($nameB);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$uidA, $uidB]);

    $A = new Client($base);
    $B = new Client($base);
    ok($A->login($nameA, 'Testpasswort123!'), 'Login A');
    ok($B->login($nameB, 'Testpasswort123!'), 'Login B');

    // ---------------------------------------------------------- Einladung
    $send = $A->api('POST', '/api/invites.php', ['action' => 'send', 'user_id' => $uidB, 'game_key' => 'reversi']);
    ok(!empty($send['ok']), 'Herausforderung senden', (string)($send['error'] ?? ''));

    $list = $B->api('GET', '/api/invites.php?action=list');
    $inv = $list['incoming'][0] ?? null;
    ok(is_array($inv) && ($inv['game_key'] ?? '') === 'reversi', 'Einladung erscheint bei B', (string)($list['error'] ?? ''));

    $accept = $B->api('POST', '/api/invites.php', ['action' => 'accept', 'invitation_id' => (int)($inv['invitation_id'] ?? 0)]);
    ok(!empty($accept['ok']) && !empty($accept['match_id']), 'B nimmt an', (string)($accept['error'] ?? ''));
    $matchId = (int)($accept['match_id'] ?? 0);
    ok(($accept['game_key'] ?? '') === 'reversi' && str_contains((string)($accept['url'] ?? ''), 'games/reversi/?match='),
        'Partie-URL zeigt auf Reversi', (string)($accept['url'] ?? ''));

    $roomId = (int)db_val('SELECT room_id FROM multiplayer_matches WHERE id = ?', [$matchId]);
    if ($roomId) $roomIds[] = $roomId;

    $stateA = $A->api('GET', '/api/match.php?action=state&match_id=' . $matchId);
    $m = $stateA['match'] ?? [];
    ok(($m['game_key'] ?? '') === 'reversi', 'Zustand meldet Reversi');
    ok(strlen((string)($m['board'] ?? '')) === 64, 'Brett hat 64 Felder');
    ok(($m['counts'] ?? null) === ['X' => 2, 'O' => 2], 'Startstellung 2:2');
    ok(($m['my_symbol'] ?? '') === 'X' && !empty($m['my_turn']), 'Herausforderer spielt X und beginnt');
    ok(count($m['legal'] ?? []) === 4, 'vier eröffnende Züge für X');

    // ---------------------------------------------------------- Partie
    $moves = 0;
    $bad = '';
    $sawPass = false;
    while ($moves < 200) {
        $mA = ($A->api('GET', '/api/match.php?action=state&match_id=' . $matchId))['match'] ?? null;
        $mB = ($B->api('GET', '/api/match.php?action=state&match_id=' . $matchId))['match'] ?? null;
        if (!$mA || !$mB) { $bad = 'Zustand nicht abrufbar'; break; }
        if (($mA['status'] ?? '') !== 'active') break;

        $mover = !empty($mA['my_turn']) ? $A : (!empty($mB['my_turn']) ? $B : null);
        $state = !empty($mA['my_turn']) ? $mA : $mB;
        if (!$mover) { $bad = 'niemand ist am Zug, Partie läuft aber'; break; }

        $legal = $state['legal'] ?? [];
        if (!$legal) { $bad = 'am Zug ohne erlaubte Felder'; break; }
        if (!empty($state['pass'])) $sawPass = true;

        $res = $mover->api('POST', '/api/match.php', ['action' => 'move', 'match_id' => $matchId, 'cell' => $legal[0]]);
        if (empty($res['ok'])) { $bad = 'Zug abgelehnt: ' . ($res['error'] ?? '?'); break; }

        $nm = $res['match'];
        if (strlen((string)$nm['board']) !== 64) { $bad = 'Brettlänge nach Zug falsch'; break; }
        $counts = $nm['counts'] ?? [];
        if (((int)($counts['X'] ?? 0) + (int)($counts['O'] ?? 0)) !== 4 + (int)$nm['moves']) {
            $bad = 'Steinzahl passt nicht zur Zugzahl';
            break;
        }
        $moves++;
    }

    ok($bad === '', 'Partie lief ohne Fehler', $bad);
    ok($moves > 0 && $moves < 200, 'Partie in endlicher Zeit beendet (' . $moves . ' Züge)');
    echo '    Aussetzen kam vor: ' . ($sawPass ? 'ja' : 'nein') . "\n";

    $final = ($A->api('GET', '/api/match.php?action=state&match_id=' . $matchId))['match'] ?? [];
    ok(($final['status'] ?? '') === 'finished', 'Partie ist beendet', (string)($final['status'] ?? ''));
    $dbMatch = db_row('SELECT status, winner_user_id, state FROM multiplayer_matches WHERE id = ?', [$matchId]);
    ok(($dbMatch['status'] ?? '') === 'finished', 'Status in der Datenbank');
    $finalState = json_decode((string)($dbMatch['state'] ?? ''), true);
    ok(in_array($finalState['winner'] ?? '', ['X', 'O', 'draw'], true), 'Sieger steht im Zustand', (string)($finalState['winner'] ?? ''));

    $finalBoard = (string)($finalState['board'] ?? '');
    $x = substr_count($finalBoard, 'X');
    $o = substr_count($finalBoard, 'O');
    $expectedSymbol = $x === $o ? 'draw' : ($x > $o ? 'X' : 'O');
    ok(($finalState['winner'] ?? '') === $expectedSymbol, 'Sieger passt zur Endstellung');

    $expectedWinner = $expectedSymbol === 'draw' ? null : ($expectedSymbol === 'X' ? $uidA : $uidB);
    ok((int)($dbMatch['winner_user_id'] ?? 0) === (int)($expectedWinner ?? 0), 'Gewinner-Konto passt zum Symbol');

    $awards = $finalState['awards'] ?? [];
    ok(isset($awards[(string)$uidA]) && isset($awards[(string)$uidB]), 'beide Spieler haben eine Wertung');
    $points = $expectedSymbol === 'draw' ? 10 : 30;
    $expectedPointsA = $expectedSymbol === 'X' ? 30 : ($expectedSymbol === 'draw' ? 10 : 3);
    ok((int)($awards[(string)$uidA]['points'] ?? 0) === $expectedPointsA,
        'Punkte für A passen zum Ergebnis');
    $capAward = $awards[(string)$uidA]['daily_cap'] ?? [];
    ok((int)($capAward['limit'] ?? 0) > 0
        && (int)($capAward['full_points'] ?? 0) === $expectedPointsA
        && (int)($capAward['credited_points'] ?? 0) === $expectedPointsA
        && ($capAward['free_pass'] ?? null) === false,
        '1v1-Wertung enthält die Tageslimit-Daten für den Dialog');

    // Der gemeinsame Ledger-Helper muss auch im 1v1-Pfad Statistik und
    // Transaktionen schreiben, nicht nur die Antwortwerte liefern.
    $statsA = db_row('SELECT total_points, total_xp, games_played, wins, losses, draws
                        FROM user_stats WHERE user_id = ?', [$uidA]);
    ok((int)($statsA['games_played'] ?? 0) === 1
        && (int)($statsA['wins'] ?? 0) === ($expectedSymbol === 'X' ? 1 : 0)
        && (int)($statsA['losses'] ?? 0) === ($expectedSymbol === 'O' ? 1 : 0)
        && (int)($statsA['draws'] ?? 0) === ($expectedSymbol === 'draw' ? 1 : 0),
        '1v1-Zähler in der Statistik');
    ok((int)($statsA['total_points'] ?? 0) >= $expectedPointsA
        && (int)($statsA['total_xp'] ?? 0) >= $expectedPointsA,
        '1v1-Punkte und XP in der Statistik',
        (string)($statsA['total_points'] ?? '') . '/' . (string)($statsA['total_xp'] ?? ''));
    $ledgerPoints = db_row(
        'SELECT delta FROM point_transactions
          WHERE user_id = ? AND reason LIKE ? ORDER BY id DESC LIMIT 1',
        [$uidA, '%1v1%']
    );
    $ledgerXp = db_row(
        'SELECT delta FROM xp_transactions
          WHERE user_id = ? AND reason LIKE ? ORDER BY id DESC LIMIT 1',
        [$uidA, '%1v1%']
    );
    ok((int)($ledgerPoints['delta'] ?? 0) === $expectedPointsA
        && (int)($ledgerXp['delta'] ?? 0) === $expectedPointsA,
        '1v1-Buchungen laufen über den Ledger-Helper',
        (string)($ledgerPoints['delta'] ?? '') . '/' . (string)($ledgerXp['delta'] ?? ''));

    $results = dbq('SELECT user_id, result FROM game_participants WHERE room_id = ?', [$roomId])->fetchAll();
    ok(count($results) === 2, 'beide Teilnehmer haben ein Ergebnis');

    // ---------------------------------------------------------- Aufgabe
    $send2 = $A->api('POST', '/api/invites.php', ['action' => 'send', 'user_id' => $uidB, 'game_key' => 'reversi']);
    ok(!empty($send2['ok']), 'zweite Herausforderung nach Partieende', (string)($send2['error'] ?? ''));
    $list2 = $B->api('GET', '/api/invites.php?action=list');
    $inv2 = $list2['incoming'][0] ?? null;
    $accept2 = $B->api('POST', '/api/invites.php', ['action' => 'accept', 'invitation_id' => (int)($inv2['invitation_id'] ?? 0)]);
    ok(!empty($accept2['ok']), 'zweite Partie angenommen', (string)($accept2['error'] ?? ''));
    $match2 = (int)($accept2['match_id'] ?? 0);
    $room2 = (int)db_val('SELECT room_id FROM multiplayer_matches WHERE id = ?', [$match2]);
    if ($room2) $roomIds[] = $room2;

    $resign = $B->api('POST', '/api/match.php', ['action' => 'resign', 'match_id' => $match2]);
    ok(!empty($resign['ok']), 'B gibt auf', (string)($resign['error'] ?? ''));
    $after = $resign['match'] ?? [];
    ok((int)($after['winner_user_id'] ?? 0) === $uidA, 'Aufgabe zählt als Sieg für A');
    ok(($after['status'] ?? '') === 'finished', 'Partie nach Aufgabe beendet');

    echo "\nErgebnis: " . ($failures === 0 ? 'alle Prüfungen bestanden' : $failures . ' Fehler') . "\n";
} catch (Throwable $e) {
    $failures++;
    echo 'ABBRUCH: ' . $e->getMessage() . "\n";
} finally {
    foreach ($roomIds as $rid) {
        try { dbq('DELETE FROM game_rooms WHERE id = ?', [$rid]); } catch (Throwable $e) {}
    }
    // Sicherheitsnetz: alle Räume der Testkonten entfernen.
    if ($uidA && $uidB) {
        try { dbq('DELETE FROM game_rooms WHERE host_id IN (?, ?)', [$uidA, $uidB]); } catch (Throwable $e) {}
        try { dbq('DELETE FROM users WHERE id IN (?, ?)', [$uidA, $uidB]); } catch (Throwable $e) {}
    }
    echo "Testkonten und Partien gelöscht.\n";
}

exit($failures === 0 ? 0 : 1);
