<?php
/**
 * NEXUS Arcade – Spiele-Bibliothek: Sortierung „Meine Spiele“
 * ============================================================================
 * Prüft die persönliche Sortierung der Spiele-Bibliothek:
 *   - Gäste sehen weder den Umschalter „Meine Spiele“ noch den Hinweis,
 *     alle Kacheln tragen 0 eigene Runden und kein Lieblingsspiel,
 *   - angemeldete Konten sehen den Umschalter und den (anfangs versteckten)
 *     Hinweis mit Mindestrunden,
 *   - eigene Runden je Spiel stehen als data-mine an der Kachel,
 *   - das Lieblingsspiel aus dem ausgerüsteten Pin trägt data-fav="1",
 *     das Abzeichen „Lieblingsspiel“ und die Klasse is-favorite,
 *   - ohne ausgerüsteten Pin gibt es kein Lieblingsspiel, auch wenn eine
 *     Auswahl in user_showcase steht,
 *   - ohne eigene Auswahl greift der automatische Pin (meistgespieltes Spiel),
 *   - die Kategorie-Chips tragen ihren Katalogstand als data-total.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/games-library-test.php [URL]
 *
 * Es werden ausschließlich Wegwerfkonten angelegt und am Ende gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/games-library-test.php');

const GLL_PASSWORD = 'GamesLibrary123!';

$checks = 0;
$failures = 0;

function gll_check(string $label, bool $ok, string $detail = ''): void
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

/** HTTP-Client mit eigenem Cookie-Jar für die angemeldeten Prüfungen. */
final class GllClient
{
    private string $base;
    private string $jar;
    private string $lastError = '';

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_games_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    public function error(): string
    {
        return $this->lastError;
    }

    /** @return array{code:int, body:string, url:string} */
    public function request(string $method, string $path, $body = null, bool $follow = true): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $this->lastError = $raw === false ? (string)curl_error($ch) : '';
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : '', 'url' => $finalUrl];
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
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $profile['body'])) {
            $this->lastError = 'Login fehlgeschlagen (Profil ohne CSRF-Meta)';
            return false;
        }
        return true;
    }
}

/** @return array{id:int, username:string, password:string} */
function gll_user(string $tag): array
{
    $username = 'gll_' . substr(hash('sha256', $tag . random_bytes(6)), 0, 16);
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(GLL_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, 0, 0, 1)', [$id]);
    return ['id' => $id, 'username' => $username, 'password' => GLL_PASSWORD];
}

/** @return array{id:int, name:string, category:string} */
function gll_game(string $key): array
{
    $row = db_row('SELECT id, name, category FROM games WHERE game_key = ? AND is_active = 1', [$key]);
    if (!$row) throw new RuntimeException('Spiel fehlt oder ist inaktiv: ' . $key);
    return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'category' => (string)$row['category']];
}

/** Eigene gewertete Runden eines Spiels anlegen. */
function gll_add_rounds(int $userId, int $gameId, int $rounds): void
{
    for ($i = 0; $i < $rounds; $i++) {
        dbq(
            'INSERT INTO game_scores (user_id, game_id, difficulty, score_value, points_earned, xp_earned, created_at)
             VALUES (?, ?, "easy", 1, 0, 0, NOW())',
            [$userId, $gameId]
        );
    }
}

/** Lieblingsspiel-Pin ausrüsten; $gameId = null lässt die Auswahl automatisch. */
function gll_equip_pin(int $userId, ?int $gameId): void
{
    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid)
         VALUES (?, "showcase_pin", "cosmetic", 0)
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
        [$userId]
    );
    dbq(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key)
         VALUES (?, "showcase", "showcase_pin")
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key)',
        [$userId]
    );
    if ($gameId !== null) {
        dbq(
            'INSERT INTO user_showcase (user_id, game_id) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE game_id = VALUES(game_id)',
            [$userId, $gameId]
        );
    }
}

function gll_xpath(string $html): DOMXPath
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($doc);
}

/**
 * Kacheln der Spiele-Bibliothek nach Spielnamen.
 *
 * @return array<string, array{cat:string, mine:int, fav:bool, badge:bool, badgeText:string, favoriteCard:bool, srText:string, plays:int}>
 */
function gll_slots(string $html): array
{
    $xp = gll_xpath($html);
    $out = [];
    foreach ($xp->query('//div[contains(concat(" ", normalize-space(@class), " "), " game-slot ")]') as $slot) {
        /** @var DOMElement $slot */
        $name = $slot->getAttribute('data-name');
        $badge = $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " game-fav-badge ")]', $slot)->item(0);
        $badgeText = '';
        if ($badge instanceof DOMElement) {
            $badgeText = trim((string)preg_replace('/\s+/u', ' ', $badge->textContent));
        }
        $out[$name] = [
            'cat'          => $slot->getAttribute('data-cat'),
            'mine'         => (int)$slot->getAttribute('data-mine'),
            'fav'          => $slot->getAttribute('data-fav') === '1',
            'badge'        => $badge instanceof DOMElement,
            'badgeText'    => $badgeText,
            'favoriteCard' => $xp->query('.//article[contains(concat(" ", normalize-space(@class), " "), " is-favorite ")]', $slot)->length > 0,
            'srText'       => (function () use ($xp, $slot): string {
                $sr = $xp->query('.//*[contains(concat(" ", normalize-space(@class), " "), " game-fav-sr ")]', $slot)->item(0);
                return $sr instanceof DOMElement ? trim((string)preg_replace('/\s+/u', ' ', $sr->textContent)) : '';
            })(),
            'plays'        => (int)$slot->getAttribute('data-plays'),
        ];
    }
    return $out;
}

/** @return array{exists:bool, text:string, title:string, pressed:string} */
function gll_mine_button(string $html): array
{
    $xp = gll_xpath($html);
    $btn = $xp->query('//*[@id="games-sort"]//button[@data-sort="mine"]')->item(0);
    if (!$btn instanceof DOMElement) return ['exists' => false, 'text' => '', 'title' => '', 'pressed' => ''];
    return [
        'exists'  => true,
        'text'    => trim((string)preg_replace('/\s+/u', ' ', $btn->textContent)),
        'title'   => $btn->getAttribute('title'),
        'pressed' => $btn->getAttribute('aria-pressed'),
    ];
}

/** @return array{exists:bool, hidden:bool, text:string, role:string} */
function gll_sort_note(string $html): array
{
    $xp = gll_xpath($html);
    $note = $xp->query('//*[@id="games-sort-note"]')->item(0);
    if (!$note instanceof DOMElement) return ['exists' => false, 'hidden' => false, 'text' => '', 'role' => ''];
    return [
        'exists' => true,
        'hidden' => $note->hasAttribute('hidden'),
        'text'   => trim((string)preg_replace('/\s+/u', ' ', $note->textContent)),
        'role'   => $note->getAttribute('role'),
    ];
}

/** @return array<string, array{count:int, total:int}> */
function gll_chips(string $html): array
{
    $xp = gll_xpath($html);
    $out = [];
    foreach ($xp->query('//*[@id="games-chips"]//button[@data-cat]') as $btn) {
        /** @var DOMElement $btn */
        $span = $xp->query('.//span[contains(concat(" ", normalize-space(@class), " "), " chip-count ")]', $btn)->item(0);
        $out[$btn->getAttribute('data-cat')] = [
            'count' => $span instanceof DOMElement ? (int)trim($span->textContent) : -1,
            'total' => $span instanceof DOMElement ? (int)$span->getAttribute('data-total') : -1,
        ];
    }
    return $out;
}

/** @return array{mineMin:?string} */
function gll_grid_attrs(string $html): array
{
    $xp = gll_xpath($html);
    $grid = $xp->query('//*[@id="games-grid"]')->item(0);
    if (!$grid instanceof DOMElement) return ['mineMin' => null];
    return ['mineMin' => $grid->hasAttribute('data-mine-min') ? $grid->getAttribute('data-mine-min') : null];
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

$staleWhere = 'username LIKE "gll\\\\_%" AND email LIKE "gll\\\\_%@example.invalid"';
$staleRemoved = (int)db_val('SELECT COUNT(*) FROM users WHERE ' . $staleWhere);
if ($staleRemoved > 0) dbq('DELETE FROM users WHERE ' . $staleWhere);
echo "  ℹ {$staleRemoved} Reste abgebrochener Läufe entfernt.\n";

try {
    $connectFour = gll_game('connect-four');
    $wordle = gll_game('wordle');
    $sudoku = gll_game('sudoku');
    $snake = gll_game('snake');
    $chess = gll_game('chess');
    $catalogCount = (int)db_val('SELECT COUNT(*) FROM games WHERE is_active = 1');

    $userA = gll_user('a');
    $userB = gll_user('b');
    $userC = gll_user('c');
    $createdIds = [$userA['id'], $userB['id'], $userC['id']];

    // A und B haben dieselben eigenen Runden; A wählt Schlange (nur 1 Runde)
    // ausdrücklich als Lieblingsspiel, B nutzt den automatischen Pin.
    foreach ([$userA['id'], $userB['id']] as $uid) {
        gll_add_rounds($uid, $connectFour['id'], 5);
        gll_add_rounds($uid, $wordle['id'], 3);
        gll_add_rounds($uid, $sudoku['id'], 2);
        gll_add_rounds($uid, $snake['id'], 1);
    }
    gll_equip_pin($userA['id'], $snake['id']);
    gll_equip_pin($userB['id'], null);

    // C hat ebenfalls Runden und eine Auswahl in user_showcase, aber keinen
    // ausgerüsteten Pin – daraus darf kein Lieblingsspiel werden.
    gll_add_rounds($userC['id'], $sudoku['id'], 2);
    dbq('INSERT INTO user_showcase (user_id, game_id) VALUES (?, ?)', [$userC['id'], $snake['id']]);

    $clientA = new GllClient($baseUrl);
    $clientB = new GllClient($baseUrl);
    $clientC = new GllClient($baseUrl);
    $guest = new GllClient($baseUrl);
    gll_check('Testkonto A meldet sich an', $clientA->login($userA['username'], GLL_PASSWORD), $clientA->error());
    gll_check('Testkonto B meldet sich an', $clientB->login($userB['username'], GLL_PASSWORD), $clientB->error());
    gll_check('Testkonto C meldet sich an', $clientC->login($userC['username'], GLL_PASSWORD), $clientC->error());

    echo "\nGast\n";
    $guestPage = $guest->request('GET', '/games.php');
    $guestSlots = gll_slots($guestPage['body']);
    gll_check('Gastseite lädt mit allen Spielen', $guestPage['code'] === 200 && count($guestSlots) === $catalogCount,
        'HTTP ' . $guestPage['code'] . ' Kacheln=' . count($guestSlots) . ' Katalog=' . $catalogCount);
    gll_check('Gäste sehen den Umschalter „Meine Spiele“ und den Hinweis nicht',
        !gll_mine_button($guestPage['body'])['exists']
        && !gll_sort_note($guestPage['body'])['exists']);
    gll_check('Gastseite hat die Mindestrunden für „Meine Spiele“ und nur 0 eigene Runden',
        gll_grid_attrs($guestPage['body'])['mineMin'] === '2'
        && count(array_filter($guestSlots, static fn(array $s): bool => $s['mine'] !== 0)) === 0
        && count(array_filter($guestSlots, static fn(array $s): bool => $s['fav'])) === 0);
    gll_check('Gastseite zeigt kein Lieblingsspiel-Abzeichen',
        !str_contains($guestPage['body'], 'game-fav-badge')
        && !str_contains($guestPage['body'], 'game-fav-sr'));

    echo "\nKonto ohne ausgerüsteten Pin\n";
    $pageC = $clientC->request('GET', '/games.php');
    $slotsC = gll_slots($pageC['body']);
    $mineBtnC = gll_mine_button($pageC['body']);
    $noteC = gll_sort_note($pageC['body']);
    $chipsC = gll_chips($pageC['body']);
    gll_check('Umschalter „Meine Spiele“ ist vorhanden und noch nicht aktiv',
        $pageC['code'] === 200
        && $mineBtnC['exists'] && $mineBtnC['text'] === 'Meine Spiele'
        && $mineBtnC['pressed'] === 'false'
        && $mineBtnC['title'] === 'Lieblingsspiel oben anheften, selten gespielte ausblenden',
        json_encode($mineBtnC, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    gll_check('Hinweis zur Sortierung steht versteckt im HTML, nennt die Mindestrunden und ist eine Statusmeldung',
        $noteC['exists'] && $noteC['hidden'] && $noteC['role'] === 'status'
        && str_contains($noteC['text'], 'Meine Spiele: Dein Lieblingsspiel steht oben und bleibt sichtbar; Spiele mit weniger als 2 eigenen Runden sind ausgeblendet.'),
        json_encode($noteC, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    gll_check('Eigene Runden je Spiel stehen an den Kacheln',
        ($slotsC[$sudoku['name']]['mine'] ?? -1) === 2
        && ($slotsC[$chess['name']]['mine'] ?? -1) === 0
        && ($slotsC[$connectFour['name']]['mine'] ?? -1) === 0,
        'Sudoku=' . ($slotsC[$sudoku['name']]['mine'] ?? 'fehlt'));
    gll_check('Ohne ausgerüsteten Pin gibt es kein Lieblingsspiel, auch nicht mit Auswahl in user_showcase',
        count(array_filter($slotsC, static fn(array $s): bool => $s['fav'])) === 0
        && !str_contains($pageC['body'], 'game-fav-badge')
        && count(array_filter($slotsC, static fn(array $s): bool => $s['favoriteCard'])) === 0
        && count(array_filter($slotsC, static fn(array $s): bool => $s['srText'] !== '')) === 0);
    gll_check('Kategorie-Chips tragen Katalogstand und Anzahl als data-total',
        ($chipsC['all']['total'] ?? -1) === $catalogCount
        && ($chipsC['all']['count'] ?? -1) === $catalogCount
        && count($chipsC) > 1
        && count(array_filter($chipsC, static fn(array $c): bool => $c['count'] !== $c['total'])) === 0,
        'Alle=' . ($chipsC['all']['count'] ?? '?') . '/' . ($chipsC['all']['total'] ?? '?'));

    echo "\nKonto mit ausgewähltem Lieblingsspiel (Schlange, 1 eigene Runde)\n";
    $pageA = $clientA->request('GET', '/games.php');
    $slotsA = gll_slots($pageA['body']);
    $favSlotsA = array_keys(array_filter($slotsA, static fn(array $s): bool => $s['fav']));
    $snakeA = $slotsA[$snake['name']] ?? null;
    gll_check('Genau das gewählte Lieblingsspiel trägt data-fav und das Abzeichen „Lieblingsspiel“',
        $pageA['code'] === 200
        && $favSlotsA === [$snake['name']]
        && is_array($snakeA)
        && $snakeA['badge'] && $snakeA['badgeText'] === 'Lieblingsspiel'
        && $snakeA['favoriteCard']
        && str_contains($snakeA['srText'], 'Lieblingsspiel')
        && ($slotsA[$connectFour['name']]['srText'] ?? 'x') === '',
        'fav=' . json_encode($favSlotsA, JSON_UNESCAPED_UNICODE) . ' badge=' . json_encode($snakeA, JSON_UNESCAPED_UNICODE));
    gll_check('Nur das Lieblingsspiel trägt Abzeichen und is-favorite',
        count(array_filter($slotsA, static fn(array $s): bool => $s['badge'])) === 1
        && count(array_filter($slotsA, static fn(array $s): bool => $s['favoriteCard'])) === 1
        && !($slotsA[$connectFour['name']]['badge'] ?? true)
        && !($slotsA[$connectFour['name']]['favoriteCard'] ?? true));
    gll_check('Kacheln tragen die eigenen Runden (auch unter der Mindestrunden-Grenze)',
        ($slotsA[$snake['name']]['mine'] ?? -1) === 1
        && ($slotsA[$connectFour['name']]['mine'] ?? -1) === 5
        && ($slotsA[$wordle['name']]['mine'] ?? -1) === 3
        && ($slotsA[$sudoku['name']]['mine'] ?? -1) === 2
        && ($slotsA[$chess['name']]['mine'] ?? -1) === 0,
        'Schlange=' . ($slotsA[$snake['name']]['mine'] ?? '?')
        . ' Vier=' . ($slotsA[$connectFour['name']]['mine'] ?? '?')
        . ' Wörtle=' . ($slotsA[$wordle['name']]['mine'] ?? '?'));
    gll_check('Der vorhandene Lieblingsspiel-Pin bleibt oben in der Bibliothek sichtbar',
        str_contains($pageA['body'], 'pinned-game-kicker')
        && str_contains($pageA['body'], 'Dein Lieblingsspiel')
        && gll_grid_attrs($pageA['body'])['mineMin'] === '2');

    echo "\nKonto mit automatischem Pin\n";
    $pageB = $clientB->request('GET', '/games.php');
    $slotsB = gll_slots($pageB['body']);
    $favSlotsB = array_keys(array_filter($slotsB, static fn(array $s): bool => $s['fav']));
    gll_check('Ohne eigene Auswahl ist das meistgespielte Spiel das angeheftete Lieblingsspiel',
        $pageB['code'] === 200 && $favSlotsB === [$connectFour['name']]
        && ($slotsB[$connectFour['name']]['badge'] ?? false)
        && ($slotsB[$snake['name']]['fav'] ?? true) === false,
        'fav=' . json_encode($favSlotsB, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    gll_check('Test ohne Ausnahme', false, $e->getMessage());
} finally {
    foreach ($createdIds as $id) {
        try {
            dbq('DELETE FROM users WHERE id = ?', [(int)$id]);
        } catch (Throwable $e) {
            // Shutdown-Funktion versucht es erneut.
        }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Spiele-Bibliothek-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Spiele-Bibliothek-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
