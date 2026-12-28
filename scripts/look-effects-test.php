<?php
/**
 * Look-Effekte: Katalog, Zustand, Attribute, Kauf, Migration und Shop.
 * ============================================================================
 * Prüft den Look-Slot „Effekt“ für Pong, Schlange, 2048, Stack Tower,
 * Block Blast und Blockfill:
 *   - Katalog: je Spiel 2 kaufbare und 1 verdienten Effekt, gültige Kennungen,
 *     Farben, Vorschau-Typ, keine Effekte in Sets, Erfolgszuordnung.
 *   - Zustand und Attribute: nur ausgerüstet und besessen, kein Leck zwischen
 *     Spielen, Ersetzen, Entfernen, ungültige Kennungen, Gast ohne Effekt.
 *   - Kauf und Ausrüsten über die bestehende Shop-Logik inklusive Level-,
 *     Punkte- und Erfolgs-Gate.
 *   - Migration `_110`: wiederholbar, trägt alle sechs Effekte nach, rüstet
 *     nichts aus.
 *   - Shop-HTML: Abschnitt „Effekte“ zwischen „Einzelne Looks“ und „Verdient“,
 *     „Effekt · Verdient“, Hinweistext, Karten, Kaufen/Entfernen, Spielseiten
 *     laden game-effects.js vor game.js.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/look-effects-test.php [URL]
 *
 * Es werden ausschließlich Wegwerfkonten angelegt und im finally-Block
 * wieder gelöscht.
 */

declare(strict_types=1);

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/look-effects-test.php');

const LE_PASSWORD = 'LookEffects123!';
const LE_MIGRATION = 'migrate-store_110-effect-looks.sql';

$checks = 0;
$failures = 0;
$createdIds = [];

function le_check(string $label, bool $ok, string $detail = ''): void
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

/** @return array{id:int,username:string,password:string} */
function le_user(string $tag, int $points = 0, int $level = 30): array
{
    global $createdIds;
    $username = 'le_' . $tag . '_' . bin2hex(random_bytes(4));
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), 1, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(LE_PASSWORD, PASSWORD_DEFAULT)]
    );
    $id = (int)db()->lastInsertId();
    dbq('INSERT INTO user_stats (user_id, total_points, total_xp, level) VALUES (?, ?, ?, ?)',
        [$id, $points, xp_for_level($level), $level]);
    $createdIds[] = $id;
    return ['id' => $id, 'username' => $username, 'password' => LE_PASSWORD];
}

function le_fetch(int $id): array
{
    store_clear_cache();
    $user = db_row(
        'SELECT u.*, s.total_points, s.points_spent, s.total_xp, s.level
           FROM users u JOIN user_stats s ON s.user_id = u.id WHERE u.id = ?',
        [$id]
    );
    if (!$user) throw new RuntimeException('Testkonto fehlt: ' . $id);
    $user['cosmetics'] = store_equipped($id);
    return $user;
}

function le_own(int $userId, string $itemKey): void
{
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
         VALUES (?, ?, "cosmetic", 0, NOW())',
        [$userId, $itemKey]
    );
}

function le_equip(int $userId, string $slot, string $itemKey): void
{
    dbq(
        'INSERT INTO user_cosmetic_equipment (user_id, slot, item_key, updated_at)
         VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE item_key = VALUES(item_key), updated_at = NOW()',
        [$userId, $slot, $itemKey]
    );
    store_clear_cache();
}

function le_grant_games(int $userId): void
{
    foreach (['pong', 'snake', 'g2048', 'stack', 'blockblast', 'blockfill'] as $gameKey) {
        $game = db_row('SELECT id FROM games WHERE game_key = ?', [$gameKey]);
        if ($game) {
            dbq(
                'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at)
                 VALUES (?, ?, "game", 0, NOW())',
                [$userId, 'game:' . (int)$game['id']]
            );
        }
    }
}

function le_run_migration(string $filename): void
{
    $sql = (string)file_get_contents(APP_ROOT . '/database/' . $filename);
    $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        db()->exec($statement);
    }
}

/** HTTP-Client mit eigenem Cookie-Jar. */
final class LeClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nxs_le_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    /** @return array{code:int, body:string, location:string} */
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
        if ($method === 'POST') curl_setopt($ch, CURLOPT_POST, true);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($raw) ? $raw : '', 'location' => $location];
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->request('GET', '/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->request('POST', '/login.php', [
            'csrf_token' => $m[1], 'identity' => $identity, 'password' => $password,
        ]);
        $dash = $this->request('GET', '/dashboard.php');
        if (!preg_match('/<meta name="csrf-token" content="([^"]+)"/', $dash['body'], $mm)) return false;
        $this->csrf = $mm[1];
        return true;
    }

    public function get(string $path): string
    {
        return $this->request('GET', $path)['body'];
    }

    public function postForm(string $path, array $fields): array
    {
        $fields['csrf_token'] = $this->csrf;
        return $this->request('POST', $path, $fields);
    }
}

/** Liest eine Karte (article) anhand ihrer Kennung. */
function le_card(string $html, string $key): string
{
    $anchor = strpos($html, 'id="item-' . $key . '"');
    if ($anchor === false) return '';
    $start = strrpos(substr($html, 0, $anchor), '<article');
    if ($start === false) return '';
    $end = strpos($html, '</article>', $start);
    return $end === false ? '' : substr($html, $start, $end - $start + 10);
}

$expected = [
    'pong' => [
        'canvas' => true,
        'buyable' => ['pong_effect_trail' => ['trail', 250, 6], 'pong_effect_comet' => ['comet', 350, 12]],
        'earned' => ['pong_effect_aurora' => ['aurora', 'pong_10']],
    ],
    'snake' => [
        'canvas' => true,
        'buyable' => ['snake_effect_neon' => ['trail', 250, 6], 'snake_effect_glitter' => ['sparkle', 350, 12]],
        'earned' => ['snake_effect_stars' => ['stars', 'snake_25']],
    ],
    'g2048' => [
        'canvas' => false,
        'buyable' => ['g2048_effect_sparks' => ['sparks', 250, 6], 'g2048_effect_stars' => ['stars', 350, 12]],
        'earned' => ['g2048_effect_gold' => ['gold', 't2048_512']],
    ],
    'stack' => [
        'canvas' => true,
        'buyable' => ['stack_effect_dust' => ['dust', 250, 6], 'stack_effect_ember' => ['ember', 350, 12]],
        'earned' => ['stack_effect_perfect' => ['gold', 'stack_perfect']],
    ],
    'blockblast' => [
        'canvas' => false,
        'buyable' => ['blockblast_effect_dust' => ['dust', 250, 6], 'blockblast_effect_ember' => ['ember', 350, 12]],
        'earned' => ['blockblast_effect_gold' => ['gold', 'blast_triple']],
    ],
    'blockfill' => [
        'canvas' => false,
        'buyable' => ['blockfill_effect_dust' => ['dust', 250, 6], 'blockfill_effect_ember' => ['ember', 350, 12]],
        'earned' => ['blockfill_effect_gold' => ['gold', 'blockfill_all']],
    ],
];

try {
    echo "\nKatalog\n";
    $games = game_cosmetic_games();
    $items = game_cosmetic_items();
    $sets = game_cosmetic_sets();
    $effectSlotGames = array_keys(array_filter($games, static fn(array $g): bool => ($g['slots']['effect'] ?? '') === 'Effekt'));
    $expectedGameOrder = ['snake', 'stack', 'g2048', 'blockblast', 'blockfill', 'pong'];
    le_check('Genau sechs Spiele haben den Slot „Effekt“ in fester Reihenfolge',
        $effectSlotGames === $expectedGameOrder
        && array_keys($games['pong']['slots']) === ['board', 'paddles', 'ball', 'effect']
        && array_keys($games['stack']['slots']) === ['blocks', 'sky', 'effect']
        && array_keys($games['g2048']['slots']) === ['tiles', 'board', 'effect']
        && array_keys($games['snake']['slots']) === ['skin', 'food', 'board', 'effect']
        && !isset($games['flappy']['slots']['effect']),
        json_encode($effectSlotGames));

    $catalogProblems = [];
    $setItemKeys = [];
    foreach ($sets as $setKey => $set) {
        foreach ((array)($set['items'] ?? []) as $part) {
            if (is_array($part) && isset($part['key'])) $setItemKeys[(string)$part['key']] = (string)$setKey;
        }
    }
    foreach ($expected as $gameKey => $def) {
        $gameItems = array_filter($items, static fn(array $i): bool => ($i['game_key'] ?? '') === $gameKey && ($i['slot'] ?? '') === 'effect');
        $buyable = array_filter($gameItems, static fn(array $i): bool => empty($i['earned_only']));
        $earned = array_filter($gameItems, static fn(array $i): bool => !empty($i['earned_only']));
        if (count($gameItems) !== 3 || count($buyable) !== 2 || count($earned) !== 1) {
            $catalogProblems[] = $gameKey . ':Anzahl';
        }
        foreach ($def['buyable'] as $key => [$effectId, $price, $level]) {
            $item = $items[$key] ?? null;
            if ($item === null || ($item['kind'] ?? '') !== 'cosmetic' || ($item['slot'] ?? '') !== 'effect'
                || ($item['game_key'] ?? '') !== $gameKey || ($item['effect'] ?? '') !== $effectId
                || (int)$item['price'] !== $price || (int)$item['min_level'] !== $level
                || !empty($item['earned_only']) || ($item['is_active'] ?? true) !== true
                || store_item($key) === null) {
                $catalogProblems[] = $key;
            }
            if (isset($setItemKeys[$key])) $catalogProblems[] = $key . ':imSet';
        }
        foreach ($def['earned'] as $key => [$effectId, $achKey]) {
            $item = $items[$key] ?? null;
            if ($item === null || ($item['slot'] ?? '') !== 'effect' || ($item['effect'] ?? '') !== $effectId
                || empty($item['earned_only']) || !empty($item['is_active']) || (int)$item['price'] !== 900
                || (int)$item['min_level'] !== 1 || ($item['unlock_achievement'] ?? '') !== $achKey
                || db_row('SELECT id FROM achievements WHERE ach_key = ?', [$achKey]) === null
                || !in_array($key, game_cosmetic_reward_keys($achKey), true)
                || store_item($key) === null) {
                $catalogProblems[] = $key;
            }
            if (isset($setItemKeys[$key])) $catalogProblems[] = $key . ':imSet';
        }
        foreach ($buyable + $earned as $key => $item) {
            $effectId = (string)($item['effect'] ?? '');
            if (preg_match('/^[a-z][a-z0-9_]*$/', $effectId) !== 1) $catalogProblems[] = $key . ':kennung';
            if (game_cosmetic_preview_type($item) !== 'effect') $catalogProblems[] = $key . ':vorschauTyp';
            $preview = game_cosmetic_preview($item);
            if (!str_contains($preview, 'look-preview-effect') || substr_count($preview, '--p') < 2) {
                $catalogProblems[] = $key . ':vorschau';
            }
            if ($def['canvas']) {
                $glow = (string)($item['palette']['effect_glow'] ?? '');
                $core = (string)($item['palette']['effect_core'] ?? '');
                if (preg_match('/^#[0-9a-f]{6}$/', $glow) !== 1 || preg_match('/^#[0-9a-f]{6}$/', $core) !== 1) {
                    $catalogProblems[] = $key . ':palette';
                }
            } else {
                $c1 = (string)($item['css']['effect-color'] ?? '');
                $c2 = (string)($item['css']['effect-color-2'] ?? '');
                if (preg_match('/^#[0-9a-f]{6}$/', $c1) !== 1 || preg_match('/^#[0-9a-f]{6}$/', $c2) !== 1) {
                    $catalogProblems[] = $key . ':css';
                }
            }
        }
    }
    le_check('Je Spiel 2 kaufbare (250/350 P., Level 6/12) und 1 verdienter Effekt mit gültiger Kennung, Farben und Vorschau',
        $catalogProblems === [], implode(', ', $catalogProblems));
    le_check('Effekte stehen in keinem Set', array_filter(array_keys($items), static fn(string $k): bool
        => ($items[$k]['slot'] ?? '') === 'effect' && isset($setItemKeys[$k])) === []);
    le_check('Ungültige Effekt-Kennungen werden verworfen',
        game_cosmetic_effect_id(['effect' => 'trail']) === 'trail'
        && game_cosmetic_effect_id(['effect' => 'gold_2']) === 'gold_2'
        && game_cosmetic_effect_id(['effect' => 'Trail']) === ''
        && game_cosmetic_effect_id(['effect' => 'trail!']) === ''
        && game_cosmetic_effect_id(['effect' => '']) === ''
        && game_cosmetic_effect_id([]) === '');
    $styleCss = (string)file_get_contents(APP_ROOT . '/assets/css/style.css');
    le_check('CSS enthält die statische Effekt-Vorschau', str_contains($styleCss, '.look-preview-effect .look-preview-art::before')
        && str_contains($styleCss, '.look-preview-effect .look-preview-art::after'));

    echo "\nZustand und Attribute\n";
    le_check('Gast bekommt keinen Effekt', !str_contains(game_cosmetic_attrs('pong', 0), 'data-look-effect'));
    $guestProblems = [];
    foreach (array_keys($expected) as $gameKey) {
        if (str_contains(game_cosmetic_attrs($gameKey, 0), 'data-look-effect')) $guestProblems[] = $gameKey;
    }
    le_check('Gast bleibt in allen sechs Spielen ohne data-look-effect', $guestProblems === [], implode(', ', $guestProblems));

    $noOwn = le_user('noown');
    // Berechtigung mit anderer Art: Der Fremdschlüssel erlaubt die Ausrüstung,
    // aber store_owned(..., 'cosmetic') zählt sie nicht als Besitz.
    dbq(
        'INSERT INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, ?, "boss", 0, NOW())',
        [$noOwn['id'], 'pong_effect_trail']
    );
    le_equip($noOwn['id'], 'pong.effect', 'pong_effect_trail');
    le_check('Ausgerüsteter Effekt ohne Besitz wird ignoriert',
        game_cosmetic_state('pong', $noOwn['id'])['effect'] === ''
        && !str_contains(game_cosmetic_attrs('pong', $noOwn['id']), 'data-look-effect'));

    $stateUser = le_user('state');
    le_own($stateUser['id'], 'pong_effect_trail');
    le_check('Besitz ohne Ausrüstung zeigt keinen Effekt',
        game_cosmetic_state('pong', $stateUser['id'])['effect'] === ''
        && !str_contains(game_cosmetic_attrs('pong', $stateUser['id']), 'data-look-effect'));
    $r = store_equip_cosmetic(le_fetch($stateUser['id']), 'pong_effect_trail');
    $statePong = game_cosmetic_state('pong', $stateUser['id']);
    $attrsPong = game_cosmetic_attrs('pong', $stateUser['id']);
    $decodedLooks = [];
    if (preg_match('/data-looks="([^"]*)"/', $attrsPong, $looksMatch) === 1) {
        $decodedLooks = json_decode(html_entity_decode($looksMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true) ?: [];
    }
    le_check('Ausgerüsteter Effekt setzt data-look-effect und liefert seine Farben',
        !empty($r['ok']) && $statePong['effect'] === 'trail'
        && ($statePong['palette']['effect_glow'] ?? '') === '#38bdf8'
        && ($statePong['palette']['effect_core'] ?? '') === '#e0f2fe'
        && str_contains($attrsPong, 'data-look-effect="trail"')
        && ($decodedLooks['effect_glow'] ?? '') === '#38bdf8'
        && ($decodedLooks['effect_core'] ?? '') === '#e0f2fe'
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "pong.effect"', [$stateUser['id']]) === 'pong_effect_trail',
        $attrsPong);

    le_own($stateUser['id'], 'pong_effect_comet');
    $r = store_equip_cosmetic(le_fetch($stateUser['id']), 'pong_effect_comet');
    $equipCount = (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "pong.effect"', [$stateUser['id']]);
    le_check('Zweiter Effekt ersetzt den ersten im selben Slot',
        !empty($r['ok']) && $equipCount === 1
        && game_cosmetic_state('pong', $stateUser['id'])['effect'] === 'comet'
        && str_contains(game_cosmetic_attrs('pong', $stateUser['id']), 'data-look-effect="comet"')
        && !str_contains(game_cosmetic_attrs('pong', $stateUser['id']), 'data-look-effect="trail"'));

    le_own($stateUser['id'], 'snake_effect_neon');
    $r = store_equip_cosmetic(le_fetch($stateUser['id']), 'snake_effect_neon');
    le_check('Effekt eines anderen Spiels leckt nicht ins gewählte Spiel',
        !empty($r['ok']) && game_cosmetic_state('snake', $stateUser['id'])['effect'] === 'trail'
        && game_cosmetic_state('pong', $stateUser['id'])['effect'] === 'comet'
        && str_contains(game_cosmetic_attrs('snake', $stateUser['id']), 'data-look-effect="trail"'));

    $r = store_unequip_cosmetic(le_fetch($stateUser['id']), 'pong.effect');
    le_check('Entfernen nimmt data-look-effect wieder weg',
        !empty($r['ok']) && game_cosmetic_state('pong', $stateUser['id'])['effect'] === ''
        && !str_contains(game_cosmetic_attrs('pong', $stateUser['id']), 'data-look-effect')
        && game_cosmetic_state('snake', $stateUser['id'])['effect'] === 'trail');

    le_own($stateUser['id'], 'g2048_effect_sparks');
    le_equip($stateUser['id'], 'g2048.effect', 'g2048_effect_sparks');
    $attrs2048 = game_cosmetic_attrs('g2048', $stateUser['id']);
    le_check('2048 erhält Effektkennung und CSS-Variablen für Funken',
        str_contains($attrs2048, 'data-look-effect="sparks"')
        && str_contains($attrs2048, '--look-effect-color:#fbbf24;')
        && str_contains($attrs2048, '--look-effect-color-2:#fef3c7;')
        && (game_cosmetic_state('g2048', $stateUser['id'])['effect'] ?? '') === 'sparks');
    le_check('2048-Farbvariablen lecken nicht in andere Spiele',
        !str_contains(game_cosmetic_attrs('pong', $stateUser['id']), '--look-effect-color'));

    $earnedTest = le_user('earned');
    $r = store_buy_entitlement(le_fetch($earnedTest['id']), 'pong_effect_aurora');
    le_check('Verdienter Effekt ist nicht kaufbar',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Erfolg')
        && !user_owns($earnedTest['id'], 'pong_effect_aurora'));

    echo "\nKauf und Gates\n";
    $buyer = le_user('buy', 5000, 30);
    le_grant_games($buyer['id']);
    $r = store_buy_entitlement(le_fetch($buyer['id']), 'snake_effect_neon');
    le_check('Kaufbarer Effekt wird gekauft, bezahlt und direkt angelegt',
        !empty($r['ok']) && (int)db_val('SELECT points_spent FROM user_stats WHERE user_id = ?', [$buyer['id']]) === 250
        && user_owns($buyer['id'], 'snake_effect_neon')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "snake.effect"', [$buyer['id']]) === 'snake_effect_neon',
        json_encode($r));
    $r = store_unequip_cosmetic(le_fetch($buyer['id']), 'snake.effect');
    le_check('Effekt lässt sich wieder ablegen und erneut anlegen',
        !empty($r['ok'])
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "snake.effect"', [$buyer['id']]) === ''
        && !empty(store_equip_cosmetic(le_fetch($buyer['id']), 'snake_effect_neon')['ok']));

    $lowLevel = le_user('lowlevel', 5000, 3);
    le_grant_games($lowLevel['id']);
    $r = store_buy_entitlement(le_fetch($lowLevel['id']), 'pong_effect_trail');
    le_check('Effekt unter Mindestlevel (6) nicht kaufbar',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Level 6'));

    $poor = le_user('poor', 100, 30);
    le_grant_games($poor['id']);
    $r = store_buy_entitlement(le_fetch($poor['id']), 'stack_effect_ember');
    le_check('Effekt ohne genug Punkte nicht kaufbar',
        empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Punkte'));

    $locked = le_user('locked', 5000, 30);
    $r = store_buy_entitlement(le_fetch($locked['id']), 'blockblast_effect_dust');
    $blockblastGame = db_row('SELECT * FROM games WHERE game_key = "blockblast"');
    $needsUnlock = $blockblastGame && !store_game_unlocked($locked['id'], $blockblastGame);
    le_check('Effekt-Kauf folgt der Spiel-Freischaltung',
        $needsUnlock ? (empty($r['ok']) && str_contains((string)($r['error'] ?? ''), 'Schalte zuerst')) : !empty($r['ok']),
        json_encode($r));

    echo "\nMigration _110\n";
    $old = le_user('old', 0, 30);
    dbq('DELETE FROM user_entitlements WHERE user_id = ?', [$old['id']]);
    dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ?', [$old['id']]);
    dbq('DELETE FROM user_achievements WHERE user_id = ?', [$old['id']]);
    $achKeys = [];
    foreach ($expected as $def) {
        foreach ($def['earned'] as [$effectId, $achKey]) $achKeys[] = $achKey;
    }
    foreach ($achKeys as $achKey) {
        dbq(
            'INSERT INTO user_achievements (user_id, achievement_id)
             SELECT ?, id FROM achievements WHERE ach_key = ?',
            [$old['id'], $achKey]
        );
    }
    le_run_migration(LE_MIGRATION);
    le_run_migration(LE_MIGRATION);
    $migMissing = [];
    $migCountBad = [];
    foreach ($expected as $def) {
        foreach ($def['earned'] as $key => [$effectId, $achKey]) {
            $n = (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key = ? AND kind = "cosmetic"', [$old['id'], $key]);
            if ($n === 0) $migMissing[] = $key;
            if ($n !== 1) $migCountBad[] = $key . '=' . $n;
        }
    }
    le_check('Migration trägt alle sechs verdienten Effekte genau einmal nach (wiederholbar)',
        $migMissing === [] && $migCountBad === [], implode(', ', array_merge($migMissing, $migCountBad)));
    le_check('Migration rüstet nichts aus',
        (int)db_val('SELECT COUNT(*) FROM user_cosmetic_equipment WHERE user_id = ?', [$old['id']]) === 0);
    $otherEarned = (int)db_val('SELECT COUNT(*) FROM user_entitlements WHERE user_id = ? AND item_key NOT IN ("pong_effect_aurora","snake_effect_stars","g2048_effect_gold","stack_effect_perfect","blockblast_effect_gold","blockfill_effect_gold")', [$old['id']]);
    le_check('Migration vergibt keine fremden Looks', $otherEarned === 0);
    le_check('Migration liegt in der Migrationsliste hinter _109',
        ($pos110 = array_search(LE_MIGRATION, migration_files(), true)) !== false
        && ($pos109 = array_search('migrate-store_109-look-gaps.sql', migration_files(), true)) !== false
        && $pos110 > $pos109);

    echo "\nShop und Spielseiten (HTTP)\n";
    $shopUser = le_user('shop', 10000, 30);
    le_grant_games($shopUser['id']);
    $client = new LeClient($baseUrl);
    le_check('Shop-Testkonto kann sich einloggen', $client->login($shopUser['username'], LE_PASSWORD));

    $pongShop = $client->get('/shop.php?tab=looks&game=pong');
    $posSingle = strpos($pongShop, 'Einzelne Looks');
    $posEffects = strpos($pongShop, '>Effekte <span>2</span>');
    $posEarned = strpos($pongShop, '>Verdient <span>5</span>');
    $trailCard = le_card($pongShop, 'pong_effect_trail');
    $cometCard = le_card($pongShop, 'pong_effect_comet');
    $auroraCard = le_card($pongShop, 'pong_effect_aurora');
    le_check('Pong-Shop zeigt „Effekte“ zwischen „Einzelne Looks“ und „Verdient“',
        $posSingle !== false && $posEffects !== false && $posEarned !== false
        && $posSingle < $posEffects && $posEffects < $posEarned
        && str_contains($pongShop, 'Effekte einzeln')
        && str_contains($pongShop, 'rein sichtbare Effekte')
        && $trailCard !== '' && str_contains($trailCard, 'looks-slot">Effekt<')
        && str_contains($trailCard, 'look-preview-effect')
        && str_contains($trailCard, 'value="buy"') && str_contains($trailCard, 'name="item" value="pong_effect_trail"')
        && $cometCard !== '' && str_contains($cometCard, 'look-preview-effect'));
    le_check('Verdienter Effekt steht unter „Verdient“ mit „Effekt · Verdient“',
        $auroraCard !== '' && str_contains($auroraCard, 'Effekt · Verdient')
        && str_contains($auroraCard, 'Ballkünstler') && str_contains($auroraCard, 'look-preview-effect'));

    $stackShop = $client->get('/shop.php?tab=looks&game=stack');
    $sSingle = strpos($stackShop, 'Einzelne Looks');
    $sEffects = strpos($stackShop, '>Effekte <span>2</span>');
    $sEarned = strpos($stackShop, '>Verdient <span>8</span>');
    le_check('Stack-Shop zeigt Effekte nach den einzelnen Looks und hält die Anprobe frei von Effekten',
        $sSingle !== false && $sEffects !== false && $sEarned !== false
        && $sSingle < $sEffects && $sEffects < $sEarned
        && le_card($stackShop, 'stack_effect_dust') !== ''
        && le_card($stackShop, 'stack_effect_perfect') !== ''
        && !str_contains($stackShop, '<option value="stack_effect_dust"')
        && !str_contains($stackShop, '<option value="stack_effect_perfect"'));

    $bfShop = $client->get('/shop.php?tab=looks&game=blockfill');
    $bbShop = $client->get('/shop.php?tab=looks&game=blockblast');
    le_check('Blockfill und Block Blast zeigen ihre Staub-Effekte',
        str_contains($bfShop, '>Effekte <span>2</span>')
        && le_card($bfShop, 'blockfill_effect_dust') !== ''
        && le_card($bfShop, 'blockfill_effect_gold') !== ''
        && str_contains($bfShop, 'blockfill_effect_gold')
        && str_contains($bfShop, 'Goldstaub')
        && str_contains($bbShop, '>Effekte <span>2</span>')
        && le_card($bbShop, 'blockblast_effect_dust') !== ''
        && le_card($bbShop, 'blockblast_effect_ember') !== ''
        && le_card($bbShop, 'blockblast_effect_gold') !== '');

    // Kaufen, Anlegen, Spielseite, Entfernen über die echten Formulare.
    $buy = $client->postForm('/shop.php', ['action' => 'buy', 'item' => 'pong_effect_trail']);
    store_clear_cache();
    le_check('Effekt lässt sich im Shop kaufen und anlegen',
        $buy['code'] === 200 && user_owns($shopUser['id'], 'pong_effect_trail')
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "pong.effect"', [$shopUser['id']]) === 'pong_effect_trail',
        'HTTP ' . $buy['code']);
    $afterBuy = le_card($buy['body'], 'pong_effect_trail');
    le_check('Gekaufte Effekt-Karte zeigt „Angelegt“ und „Entfernen“',
        $afterBuy !== '' && str_contains($afterBuy, 'Angelegt')
        && str_contains($afterBuy, 'value="unequip"') && str_contains($afterBuy, 'value="pong.effect"'));
    $pongPage = $client->get('/games/pong/');
    $fxPos = strpos($pongPage, 'assets/js/game-effects.js');
    $gamePos = strpos($pongPage, 'games/pong/game.js');
    le_check('Pong-Seite lädt game-effects.js vor game.js und trägt data-look-effect',
        $fxPos !== false && $gamePos !== false && $fxPos < $gamePos
        && str_contains($pongPage, 'data-look-effect="trail"')
        && str_contains($pongPage, 'data-look-game="pong"'));

    $un = $client->postForm('/shop.php', ['action' => 'unequip', 'slot' => 'pong.effect']);
    store_clear_cache();
    le_check('Effekt lässt sich im Shop entfernen',
        $un['code'] === 200
        && (string)db_val('SELECT item_key FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "pong.effect"', [$shopUser['id']]) === ''
        && !str_contains($client->get('/games/pong/'), 'data-look-effect'));

    // Effekt-Arten für alle sechs Spiele ausrüsten und die Spielseiten prüfen.
    le_own($shopUser['id'], 'snake_effect_glitter');
    le_equip($shopUser['id'], 'snake.effect', 'snake_effect_glitter');
    le_own($shopUser['id'], 'g2048_effect_stars');
    le_equip($shopUser['id'], 'g2048.effect', 'g2048_effect_stars');
    le_own($shopUser['id'], 'stack_effect_perfect');
    le_equip($shopUser['id'], 'stack.effect', 'stack_effect_perfect');
    le_own($shopUser['id'], 'blockblast_effect_ember');
    le_equip($shopUser['id'], 'blockblast.effect', 'blockblast_effect_ember');
    le_own($shopUser['id'], 'blockfill_effect_gold');
    le_equip($shopUser['id'], 'blockfill.effect', 'blockfill_effect_gold');
    store_clear_cache();

    $gamePages = [
        'snake' => ['/games/snake/', 'data-look-effect="sparkle"', 'games/snake/game.js'],
        'g2048' => ['/games/2048/', 'data-look-effect="stars"', 'games/2048/game.js'],
        'stack' => ['/games/stack/', 'data-look-effect="gold"', 'games/stack/game.js'],
        'blockblast' => ['/games/block-blast/', 'data-look-effect="ember"', 'games/block-blast/game.js'],
        'blockfill' => ['/games/blockfill/', 'data-look-effect="gold"', 'games/blockfill/game.js'],
    ];
    $pageProblems = [];
    foreach ($gamePages as $gameKey => [$path, $needle, $script]) {
        $html = $client->get($path);
        $p1 = strpos($html, 'assets/js/game-effects.js');
        $p2 = strpos($html, $script);
        if ($p1 === false || $p2 === false || $p1 > $p2) $pageProblems[] = $gameKey . ':script';
        if (!str_contains($html, $needle)) $pageProblems[] = $gameKey . ':attr';
        if (!str_contains($html, 'data-look-game="' . $gameKey . '"')) $pageProblems[] = $gameKey . ':root';
    }
    le_check('Alle sechs Spielseiten laden game-effects.js vor dem Spielskript und tragen den Effekt',
        $pageProblems === [], implode(', ', $pageProblems));
    $stackPage = $client->get('/games/stack/');
    $bbPage = $client->get('/games/block-blast/');
    $bfPage = $client->get('/games/blockfill/');
    $g2048Page = $client->get('/games/2048/');
    le_check('Effekt-Ziele im Markup vorhanden (2048-Layer, Staub-Ebenen)',
        str_contains($g2048Page, '--look-effect-color:#7dd3fc;')
        && str_contains($bbPage, 'id="blast-fx"') && str_contains($bfPage, 'id="bf-fx"')
        && str_contains($stackPage, 'data-look-effect="gold"'));
} catch (Throwable $e) {
    le_check('Look-Effekte-Test ohne Ausnahme', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($createdIds as $id) {
        try { dbq('DELETE FROM users WHERE id = ?', [(int)$id]); }
        catch (Throwable $e) { fwrite(STDERR, 'Aufräumen fehlgeschlagen: ' . $e->getMessage() . "\n"); }
    }
}

echo "\n" . ($failures === 0
    ? "Alle {$checks} Look-Effekt-Prüfungen bestanden.\n"
    : "{$failures} von {$checks} Look-Effekt-Prüfungen fehlgeschlagen.\n");
exit($failures === 0 ? 0 : 1);
