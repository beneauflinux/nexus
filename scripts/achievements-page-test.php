<?php
declare(strict_types=1);

/**
 * NEXUS Arcade – Eigene Erfolgsseite
 * ============================================================================
 * Prüft die Seite achievements.php mit echten HTTP-Aufrufen:
 *   - Zugriff: Gäste werden zum Login geleitet, fremde Spieler sind öffentlich
 *     sichtbar, unbekannte Namen zeigen die Fehlerseite,
 *   - Fortschritt: Gesamtzahl, Prozent, Fast-geschafft- und Selten-Zähler,
 *     Balken und Karten mit Fortschritt für gesperrte Erfolge,
 *   - Seltenste eigene Erfolge: Sortierung nach Spieleranteil, Selten-Abzeichen,
 *     Links zur Erfolgskarte,
 *   - Freunde-Vergleich: nur bestätigte, aktive Freunde, Rang, Abstand,
 *     Hervorhebung der eigenen Zeile, leerer Zustand,
 *   - Filter: Status, Spiel, Seltenheit, Suche, Sortierung, Kombinationen,
 *     Zurücksetzen, leere Trefferliste und ungültige Werte,
 *   - Sprungziel ?erfolg=: öffnet nur die Zielgruppe, markiert und fokussiert
 *     die Karte, gesperrte/unbekannte IDs öffnen nichts; alte Profil-Links
 *     leiten auf die Erfolgsseite um,
 *   - direkte Vitrinen-Auswahl (trophy_pick) auf der eigenen Seite samt
 *     Meldung in der Zielkarte, Fehlermeldung oben und CSRF-Schutz,
 *   - kompaktes Profil: Fortschritt und seltenste Erfolge mit Link zur
 *     Erfolgsseite statt der vollständigen Kartenliste.
 *
 * Aufruf:
 *   NEXUS_TEST_DB=1 php -d extension=pdo_mysql scripts/achievements-page-test.php [URL]
 *
 * Es werden nur Wegwerfkonten und temporäre Erfolge angelegt; der
 * finally-Block löscht alles wieder.
 */

$baseUrl = rtrim((string)($argv[1] ?? (getenv('NEXUS_BASE_URL') ?: 'http://127.0.0.1:8080')), '/');
putenv('NEXUS_BASE_URL=' . $baseUrl);

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/lib/test-guard.php';
test_guard('scripts/achievements-page-test.php');

const APX_PASSWORD = 'AchPageTest123!';

$checks = 0;
$failures = 0;

function apx_check(string $label, bool $ok, string $detail = ''): void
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

final class AchPageClient
{
    public string $csrf = '';
    private string $base;
    private string $jar;

    public function __construct(string $base)
    {
        $this->base = $base;
        $this->jar = (string)tempnam(sys_get_temp_dir(), 'nx_apx_');
    }

    public function __destruct()
    {
        if ($this->jar !== '') @unlink($this->jar);
    }

    /** @return array{code:int,body:string,location:string} */
    public function request(string $method, string $path, $body = null, bool $follow = true, bool $withCsrf = true): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['X-Requested-With: fetch'];
        if ($withCsrf && $this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
        ]);
        if ($method === 'POST') curl_setopt($ch, CURLOPT_POST, true);
        elseif ($method !== 'GET') curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $res = [
            'code'     => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body'     => is_string($raw) ? $raw : '',
            'location' => (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL),
        ];
        curl_close($ch);
        return $res;
    }

    public function get(string $path, bool $follow = true): array
    {
        return $this->request('GET', $path, null, $follow);
    }

    public function postForm(string $path, array $fields, bool $follow = true, bool $withCsrf = true): array
    {
        return $this->request('POST', $path, $fields, $follow, $withCsrf);
    }

    public function login(string $identity, string $password): bool
    {
        $page = $this->get('/login.php');
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m)) return false;
        $this->postForm('/login.php', [
            'csrf_token' => $m[1],
            'identity'   => $identity,
            'password'   => $password,
            'redirect'   => '',
        ]);
        $page = $this->get('/achievements.php');
        if (!str_contains($page['body'], 'id="achievements"')) return false;
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $page['body'], $mm)) {
            $this->csrf = $mm[1];
            return true;
        }
        return false;
    }
}

function apx_user(string $username, bool $active = true, int $wins = 0, int $games = 0, int $points = 0): int
{
    dbq(
        'INSERT INTO users (username, email, password_hash, avatar, birthdate, terms_accepted_at, is_active, role, created_at)
         VALUES (?, ?, ?, "", "1990-01-01", NOW(), ?, "user", NOW())',
        [$username, $username . '@example.invalid', password_hash(APX_PASSWORD, PASSWORD_DEFAULT), $active ? 1 : 0]
    );
    $id = (int)db()->lastInsertId();
    dbq(
        'INSERT INTO user_stats (user_id, total_points, total_xp, level, games_played, wins) VALUES (?, ?, ?, 1, ?, ?)',
        [$id, $points, $points, $games, $wins]
    );
    return $id;
}

function apx_achievement(string $key, string $name, string $desc, string $icon, string $type, int $value, int $sort): int
{
    dbq(
        'INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, 10, 10, ?)',
        [$key, $name, $desc, $icon, $type, $value, $sort]
    );
    return (int)db()->lastInsertId();
}

function apx_grant(int $userId, int $achievementId, string $date = '2026-01-02 10:00:00'): void
{
    dbq(
        'INSERT IGNORE INTO user_achievements (user_id, achievement_id, unlocked_at) VALUES (?, ?, ?)',
        [$userId, $achievementId, $date]
    );
}

/** @return list<int> Karten-IDs auf der Seite. */
function apx_card_ids(string $html): array
{
    preg_match_all('/id="erfolg-(\d+)"/', $html, $m);
    return array_map('intval', $m[1] ?? []);
}

/** Ausschnitt einer Section anhand eines Textstücks im Start-Tag. */
function apx_section(string $html, string $needle): string
{
    $start = strpos($html, $needle);
    if ($start === false) return '';
    $end = strpos($html, '</section>', $start);
    return $end === false ? '' : substr($html, $start, $end - $start + 10);
}

/** Vollständiges <div>-Element anhand eines Markers im Start-Tag. */
function apx_div_block(string $html, string $needle): string
{
    $markerPos = strpos($html, $needle);
    if ($markerPos === false) return '';
    $open = strrpos(substr($html, 0, $markerPos), '<div');
    if ($open === false) return '';
    $depth = 0;
    $pos = $open;
    $len = strlen($html);
    while ($pos < $len) {
        $nextOpen = strpos($html, '<div', $pos);
        $nextClose = strpos($html, '</div>', $pos);
        if ($nextClose === false) return '';
        if ($nextOpen !== false && $nextOpen < $nextClose) {
            $depth++;
            $pos = $nextOpen + 4;
        } else {
            $depth--;
            $pos = $nextClose + 6;
            if ($depth === 0) return substr($html, $open, $pos - $open);
        }
    }
    return '';
}

/** Einzelne Erfolgskarte anhand ihrer ID. */
function apx_card(string $html, int $achievementId): string
{
    $marker = 'id="erfolg-' . $achievementId . '"';
    $pos = strpos($html, $marker);
    if ($pos === false) return '';
    $start = strrpos(substr($html, 0, $pos), '<div class="ach-card');
    if ($start === false) return '';
    $next = strpos($html, '<div class="ach-card', $pos);
    $end = $next === false ? strlen($html) : $next;
    return substr($html, $start, $end - $start);
}

/** Steht die Meldung einmalig im Bereich ab id="achievements"? */
function apx_flash_in_list(string $body, string $text, string $role): bool
{
    $list = strpos($body, 'id="achievements"');
    if ($list === false) return false;
    $pattern = '/<div class="alert alert-(?:success|error)" role="' . preg_quote($role, '/') . '">(?:(?!<\/div>).)*?'
        . preg_quote($text, '/') . '/s';
    if (preg_match_all($pattern, $body, $matches, PREG_OFFSET_CAPTURE) !== 1) return false;
    return (int)($matches[0][0][1] ?? 0) > $list;
}

/** Steht die Meldung in genau der Zielkarte? */
function apx_flash_in_card(string $body, string $text, string $role, int $achievementId): bool
{
    $card = apx_card($body, $achievementId);
    if ($card === '') return false;
    return preg_match(
        '/<div class="alert alert-(?:success|error)" role="' . preg_quote($role, '/') . '">(?:(?!<\/div>).)*?'
        . preg_quote($text, '/') . '/s',
        $card
    ) === 1;
}

$createdUserIds = [];
$createdAchievementIds = [];

function apx_cleanup(): void
{
    global $createdUserIds, $createdAchievementIds;
    foreach (array_reverse($createdUserIds) as $id) {
        try { dbq('DELETE FROM users WHERE id = ?', [(int)$id]); } catch (Throwable $e) {}
    }
    $createdUserIds = [];
    foreach (array_reverse($createdAchievementIds) as $id) {
        try { dbq('DELETE FROM achievements WHERE id = ?', [(int)$id]); } catch (Throwable $e) {}
    }
    $createdAchievementIds = [];
}
register_shutdown_function('apx_cleanup');

try {
    $suffix = bin2hex(random_bytes(5));
    $nameA = 'apx_a_' . $suffix;
    $nameB = 'apx_b_' . $suffix;
    $nameC = 'apx_c_' . $suffix;
    $nameD = 'apx_d_' . $suffix;
    $nameE = 'apx_e_' . $suffix;
    $nameF = 'apx_f_' . $suffix;

    $idA = apx_user($nameA, true, 8, 5, 1234);
    $idB = apx_user($nameB, true, 0, 0, 0);
    $idC = apx_user($nameC, true, 0, 0, 0);
    $idD = apx_user($nameD, true, 0, 0, 0);
    $idE = apx_user($nameE, false, 0, 0, 0);
    $idF = apx_user($nameF, true, 0, 0, 0);
    $createdUserIds = array_merge($createdUserIds, [$idA, $idB, $idC, $idD, $idE, $idF]);

    // Genug aktive Spielkonten für die Seltenheitsgrenze (ab 20 Spielern).
    $fillerIds = [];
    for ($i = 0; $i < 25; $i++) {
        $fillerName = 'apx_f' . $i . '_' . $suffix;
        $fillerIds[] = apx_user($fillerName, true);
    }
    $createdUserIds = array_merge($createdUserIds, $fillerIds);

    // Bestätigte, offene und inaktive Freundschaften.
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$idA, $idB]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$idC, $idA]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status) VALUES (?, ?, "pending")', [$idA, $idD]);
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$idA, $idE]);

    $sortBase = 9000;
    $s1 = apx_achievement('apx_alpha_' . $suffix, 'Alpha seltener Erfolg', 'Selten und alt für Test A.', 'trophy', 'stat:wins', 1, $sortBase + 1);
    $s2 = apx_achievement('apx_beta_' . $suffix, 'Beta Schlangen-Erfolg', 'Gilt nur für Snake.', 'flask', 'gamecount:snake', 1, $sortBase + 2);
    $s3 = apx_achievement('apx_gamma_' . $suffix, 'Gamma fast geschafft', 'Noch zwei Siege bis zum Ziel.', 'target', 'stat:wins', 10, $sortBase + 3);
    $s4 = apx_achievement('apx_delta_' . $suffix, 'Delta offenes Ziel', 'Noch viele Partien offen.', 'lock', 'stat:games_played', 100, $sortBase + 4);
    $s5 = apx_achievement('apx_epsilon_' . $suffix, 'Epsilon Meilenstein', 'Allgemeiner Meilenstein für drei Spieler.', 'star', 'stat:total_points', 999999, $sortBase + 5);
    $s6 = apx_achievement('apx_zeta_' . $suffix, 'Zeta offener Schlangen-Erfolg', 'Noch nicht erreicht in Snake.', 'rocket', 'gamecount:snake', 99, $sortBase + 6);
    $createdAchievementIds = [$s1, $s2, $s3, $s4, $s5, $s6];

    // A: drei Erfolge, davon Alpha nur bei A und Beta bei A und C. B/C als Freunde.
    apx_grant($idA, $s1, '2026-01-02 10:00:00');
    apx_grant($idA, $s2, '2026-01-03 10:00:00');
    apx_grant($idA, $s5, '2026-01-04 10:00:00');
    apx_grant($idB, $s5, '2026-01-01 10:00:00');
    apx_grant($idC, $s2, '2026-01-02 10:00:00');
    apx_grant($idC, $s5, '2026-01-03 10:00:00');
    apx_grant($idD, $s4, '2026-01-02 10:00:00');
    apx_grant($idE, $s4, '2026-01-02 10:00:00');

    $totalAchievements = (int)db_val('SELECT COUNT(*) FROM achievements');
    $rarityStats = achievement_rarity_stats();
    $rarityS1 = achievement_rarity($s1, $rarityStats);
    $rarityS2 = achievement_rarity($s2, $rarityStats);
    $rarityS5 = achievement_rarity($s5, $rarityStats);
    $summary = achievement_user_summary($idA, null, null, 5);
    $expectedRareIds = [];
    foreach (dbq('SELECT id FROM achievements ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $achIdRow) {
        if (achievement_rarity((int)$achIdRow, $rarityStats)['rare']) $expectedRareIds[] = (int)$achIdRow;
    }
    sort($expectedRareIds);
    $progressS3 = achievement_progress($idA, 'stat:wins', 10);
    $progressS4 = achievement_progress($idA, 'stat:games_played', 100);
    $pctA = (int)round(3 * 100 / max(1, $totalAchievements));

    echo "Zugriff & Grunddaten\n";
    $guest = new AchPageClient($baseUrl);
    $guestRedirect = $guest->get('/achievements.php', false);
    apx_check('Gast wird mit Rücksprungziel zum Login geleitet',
        $guestRedirect['code'] === 302
        && str_contains($guestRedirect['location'], 'login.php?redirect=achievements.php'),
        json_encode($guestRedirect, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $guestTargetRedirect = $guest->get('/achievements.php?erfolg=' . $s2, false);
    apx_check('Gast mit Erfolgs-Sprungziel wird zum Login mit Ziel geleitet',
        $guestTargetRedirect['code'] === 302
        && str_contains($guestTargetRedirect['location'], 'login.php?redirect=achievements.php%3Ferfolg%3D' . $s2),
        $guestTargetRedirect['location']);

    $foreignGuest = $guest->get('/achievements.php?u=' . rawurlencode($nameA));
    apx_check('Gast sieht fremde Erfolgsseite mit Fortschritt und Titeln',
        $foreignGuest['code'] === 200
        && str_contains($foreignGuest['body'], 'Erfolge von ' . e($nameA))
        && str_contains($foreignGuest['body'], '<h2 id="ach-progress-title">3 von ' . $totalAchievements . ' Erfolgen</h2>')
        && str_contains($foreignGuest['body'], 'Seltenste Erfolge von ' . e($nameA))
        && !str_contains($foreignGuest['body'], 'value="trophy_pick"')
        && str_contains($foreignGuest['body'], 'Anmelden und vergleichen')
        && !str_contains($foreignGuest['body'], 'ach-compare-list'),
        substr($foreignGuest['body'], 0, 500));

    $notFound = $guest->get('/achievements.php?u=gibt-es-nicht-' . $suffix);
    apx_check('Unbekannter Spielername zeigt die Fehlerseite',
        $notFound['code'] === 200
        && str_contains($notFound['body'], 'Erfolge nicht gefunden')
        && str_contains($notFound['body'], 'gibt-es-nicht-' . $suffix));

    $clientA = new AchPageClient($baseUrl);
    apx_check('A kann sich anmelden', $clientA->login($nameA, APX_PASSWORD));
    $own = $clientA->get('/achievements.php');
    $ownBody = $own['body'];
    apx_check('Eigene Erfolgsseite lädt mit Fortschritt, Prozent und Zählern',
        $own['code'] === 200
        && str_contains($ownBody, '<h1>Meine Erfolge</h1>')
        && str_contains($ownBody, 'id="achievements"')
        && str_contains($ownBody, '<h2 id="ach-progress-title">3 von ' . $totalAchievements . ' Erfolgen</h2>')
        && str_contains($ownBody, 'class="ach-progress-percent">' . $pctA . ' %</strong>')
        && str_contains($ownBody, 'role="progressbar" aria-label="Erfolgsfortschritt" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $pctA . '"')
        && str_contains($ownBody, '<strong>' . (int)$summary['near_count'] . '</strong><span>fast geschafft</span>')
        && str_contains($ownBody, '<strong>' . (int)$summary['rare_count'] . '</strong><span>selten</span>')
        && str_contains($ownBody, '<strong>' . ($totalAchievements - 3) . '</strong><span>offen</span>')
        && str_contains($ownBody, 'id="ach-vitrine-title"') === false,
        substr($ownBody, 0, 700));

    apx_check('Navigation markiert die Erfolgsseite und verlinkt sie im Kopf und Footer',
        preg_match('/<a href="[^"]*achievements\.php" class="active" aria-current="page">Erfolge<\/a>/', $ownBody) === 1
        && preg_match('/<a href="[^"]*achievements\.php">Erfolge<\/a>/', $ownBody) === 1
        && substr_count($ownBody, 'achievements.php') >= 3);

    apx_check('Eigene Seite zeigt alle Erfolge standardmäßig in geschlossenen Gruppen',
        apx_card_ids($ownBody) !== []
        && count(array_unique(apx_card_ids($ownBody))) === $totalAchievements
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $ownBody) === 0
        && !str_contains($ownBody, 'is-target')
        && str_contains($ownBody, 'Nach Spiel gruppiert'));

    // ---------------------------------------------------------- Seltenste eigene Erfolge
    echo "\nSeltenste eigene Erfolge\n";
    $rarestSection = apx_section($ownBody, 'class="card ach-rarest"');
    $posS1 = strpos($rarestSection, 'Alpha seltener Erfolg');
    $posS2 = strpos($rarestSection, 'Beta Schlangen-Erfolg');
    $posS5 = strpos($rarestSection, 'Epsilon Meilenstein');
    apx_check('Seltenste eigene Erfolge stehen nach Spieleranteil sortiert',
        $rarestSection !== ''
        && $rarityS1['rare'] && $rarityS2['rare']
        && $rarityS1['percent'] <= $rarityS2['percent']
        && $posS1 !== false && $posS2 !== false && $posS5 !== false
        && $posS1 < $posS2 && $posS2 < $posS5
        && !str_contains($rarestSection, 'Gamma fast geschafft')
        && !str_contains($rarestSection, 'Delta offenes Ziel')
        && str_contains($rarestSection, e($rarityS1['text']))
        && str_contains($rarestSection, 'ach-rare-badge')
        && str_contains($rarestSection, 'achievements.php?erfolg=' . $s2 . '#erfolg-' . $s2),
        json_encode([$rarityS1, $rarityS2, $rarityS5], JSON_UNESCAPED_UNICODE));
    apx_check('Seltenheitshelfer liefert für unbekannte Benutzer eine leere Liste',
        achievement_rarest_unlocked(0) === []
        && achievement_rarest_unlocked($idB, $rarityStats, 5) !== []
        && achievement_friend_comparison(0)['total'] === 0);

    // ---------------------------------------------------------- Freundesvergleich
    echo "\nVergleich mit Freunden\n";
    $friendsSection = apx_section($ownBody, 'class="card ach-friends"');
    $posOwnRow = strpos($friendsSection, e($nameA));
    $posCRow = strpos($friendsSection, e($nameC));
    $posBRow = strpos($friendsSection, e($nameB));
    apx_check('Freundesvergleich zeigt nur bestätigte aktive Freunde und die eigene Zeile',
        $friendsSection !== ''
        && str_contains($friendsSection, 'Platz 1 von 3 · 2 Freunde')
        && str_contains($friendsSection, 'Du führst vor deinen Freunden.')
        && $posOwnRow !== false && $posCRow !== false && $posBRow !== false
        && $posOwnRow < $posCRow && $posCRow < $posBRow
        && str_contains($friendsSection, '1 weniger als du')
        && str_contains($friendsSection, '2 weniger als du')
        && str_contains($friendsSection, 'Dein Stand')
        && str_contains($friendsSection, 'badge-ach">Du<')
        && str_contains($friendsSection, '3 von ' . $totalAchievements . ' · ' . $pctA . ' %')
        && !str_contains($friendsSection, e($nameD))
        && !str_contains($friendsSection, e($nameE)),
        $friendsSection);

    $comparison = achievement_friend_comparison($idA);
    apx_check('Vergleichshelfer zählt Abstand und Rang korrekt',
        $comparison['friend_count'] === 2
        && $comparison['own_unlocked'] === 3
        && $comparison['own_rank'] === 1
        && $comparison['ahead'] === 0 && $comparison['behind'] === 2 && $comparison['tied'] === 0
        && count($comparison['rows']) === 3
        && $comparison['rows'][0]['is_own'] === true
        && $comparison['rows'][1]['username'] === $nameC
        && $comparison['rows'][2]['username'] === $nameB);

    // C bekommt zwei weitere Erfolge: überholt A im Vergleich.
    apx_grant($idC, $s3, '2026-01-05 10:00:00');
    apx_grant($idC, $s4, '2026-01-05 10:00:00');
    $ownAfterLead = $clientA->get('/achievements.php');
    $friendsAfterLead = apx_section($ownAfterLead['body'], 'class="card ach-friends"');
    apx_check('Freund mit mehr Erfolgen wird vor der eigenen Zeile geführt',
        str_contains($friendsAfterLead, 'Platz 2 von 3 · 2 Freunde')
        && str_contains($friendsAfterLead, '1 Freund hat mehr Erfolge als du.')
        && str_contains($friendsAfterLead, '+1 mehr als du')
        && strpos($friendsAfterLead, e($nameC)) < strpos($friendsAfterLead, e($nameA)),
        $friendsAfterLead);
    $comparisonAhead = achievement_friend_comparison($idA);
    apx_check('Vergleichshelfer meldet einen Freund mit Vorsprung',
        $comparisonAhead['own_rank'] === 2 && $comparisonAhead['ahead'] === 1 && $comparisonAhead['behind'] === 1);

    // ---------------------------------------------------------- Fortschritt & Filter
    echo "\nFortschritt & Filter\n";
    $cardS3 = apx_card($ownBody, $s3);
    $cardS4 = apx_card($ownBody, $s4);
    apx_check('Gesperrte Karten zeigen Fortschritt, Balken und Fast-geschafft-Markierung',
        str_contains($cardS3, 'class="ach-card locked is-near"')
        && str_contains($cardS3, 'title="Fast geschafft · ' . e((string)$progressS3['text']) . '"')
        && str_contains($cardS3, 'ach-progress-text">' . e((string)$progressS3['text']) . '<')
        && str_contains($cardS3, '<span class="ach-progress-near">Fast geschafft</span>')
        && str_contains($cardS3, 'style="width:' . (int)$progressS3['percent'] . '%"')
        && str_contains($cardS4, 'class="ach-card locked"')
        && str_contains($cardS4, 'title="Noch gesperrt · ' . e((string)$progressS4['text']) . '"')
        && str_contains($cardS4, 'ach-progress-text">' . e((string)$progressS4['text']) . '<')
        && !str_contains($cardS4, 'Fast geschafft'),
        $cardS3 . "\n---\n" . $cardS4);

    $filteredUnlocked = $clientA->get('/achievements.php?status=unlocked')['body'];
    $unlockedIds = apx_card_ids($filteredUnlocked);
    sort($unlockedIds);
    $expectedUnlockedIds = [$s1, $s2, $s5];
    sort($expectedUnlockedIds);
    apx_check('Filter Freigeschaltet zeigt nur die eigenen Erfolge und öffnet die Gruppen',
        $unlockedIds === $expectedUnlockedIds
        && str_contains($filteredUnlocked, '3 von ' . $totalAchievements . ' Erfolgen passen zu den Filtern')
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $filteredUnlocked) >= 1
        && str_contains($filteredUnlocked, 'Treffer')
        && str_contains($filteredUnlocked, 'Zurücksetzen'),
        implode(',', $unlockedIds));

    $filteredLocked = $clientA->get('/achievements.php?status=locked')['body'];
    $lockedIds = apx_card_ids($filteredLocked);
    apx_check('Filter Offen blendet freigeschaltete Erfolge aus',
        !in_array($s1, $lockedIds, true) && !in_array($s2, $lockedIds, true) && !in_array($s5, $lockedIds, true)
        && in_array($s3, $lockedIds, true) && in_array($s4, $lockedIds, true)
        && count($lockedIds) === $totalAchievements - 3,
        implode(',', $lockedIds));

    $filteredNear = $clientA->get('/achievements.php?status=near')['body'];
    $nearIds = apx_card_ids($filteredNear);
    apx_check('Filter Fast geschafft zeigt nur nahe Ziele mit Markierung',
        in_array($s3, $nearIds, true)
        && !in_array($s4, $nearIds, true) && !in_array($s1, $nearIds, true)
        && str_contains(apx_card($filteredNear, $s3), 'ach-progress-near'),
        implode(',', $nearIds));

    $filteredSnake = $clientA->get('/achievements.php?game=snake')['body'];
    $snakeIds = apx_card_ids($filteredSnake);
    apx_check('Spiel-Filter zeigt nur Erfolge des gewählten Spiels',
        in_array($s2, $snakeIds, true) && in_array($s6, $snakeIds, true)
        && !in_array($s1, $snakeIds, true) && !in_array($s3, $snakeIds, true)
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $filteredSnake) === 1
        && str_contains($filteredSnake, '<option value="snake" selected>Schlange</option>'),
        implode(',', $snakeIds));

    $filteredGeneral = $clientA->get('/achievements.php?game=__all__')['body'];
    $generalIds = apx_card_ids($filteredGeneral);
    apx_check('Filter Allgemein zeigt übergreifende Erfolge ohne Spielgruppen',
        in_array($s1, $generalIds, true) && in_array($s3, $generalIds, true)
        && !in_array($s2, $generalIds, true) && !in_array($s6, $generalIds, true)
        && str_contains($filteredGeneral, '<option value="__all__" selected>Allgemein</option>'),
        implode(',', $generalIds));

    $filteredRare = $clientA->get('/achievements.php?rarity=rare')['body'];
    $rareIds = apx_card_ids($filteredRare);
    sort($rareIds);
    apx_check('Seltenheitsfilter zeigt genau die seltenen Erfolge',
        $rareIds === $expectedRareIds
        && in_array($s1, $rareIds, true) && in_array($s2, $rareIds, true)
        && str_contains($filteredRare, '<option value="rare" selected>Selten</option>'),
        'erwartet=' . implode(',', $expectedRareIds) . ' erhalten=' . implode(',', $rareIds));

    $filteredCommon = $clientA->get('/achievements.php?rarity=common')['body'];
    apx_check('Filter Nicht selten zeigt die übrigen Erfolge',
        count(apx_card_ids($filteredCommon)) === $totalAchievements - count($expectedRareIds)
        && !in_array($s1, apx_card_ids($filteredCommon), true)
        && str_contains($filteredCommon, '<option value="common" selected>Nicht selten</option>'));

    $search = $clientA->get('/achievements.php?q=' . rawurlencode('Alpha seltener'));
    apx_check('Suche filtert nach Namen und öffnet die passende Gruppe',
        apx_card_ids($search['body']) === [$s1]
        && str_contains($search['body'], '1 von ' . $totalAchievements . ' Erfolgen passen zu den Filtern')
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $search['body']) === 1
        && str_contains($search['body'], '1 Treffer'),
        implode(',', apx_card_ids($search['body'])));

    $combined = $clientA->get('/achievements.php?status=locked&game=snake&q=' . rawurlencode('Zeta'));
    apx_check('Filter lassen sich kombinieren',
        apx_card_ids($combined['body']) === [$s6]
        && str_contains($combined['body'], '<option value="locked" selected>Offen</option>')
        && str_contains($combined['body'], '<option value="snake" selected>Schlange</option>')
        && str_contains($combined['body'], 'value="Zeta"'),
        implode(',', apx_card_ids($combined['body'])));

    $sortedNewest = $clientA->get('/achievements.php?game=__all__&status=unlocked&sort=newest')['body'];
    $newestIds = apx_card_ids($sortedNewest);
    apx_check('Sortierung Neueste zuerst ordnet freigeschaltete Erfolge nach Datum',
        $newestIds === [$s5, $s1],
        implode(',', $newestIds));

    $sortedName = $clientA->get('/achievements.php?game=__all__&status=locked&q=Ziel')['body'];
    apx_check('Suche findet auch Beschreibungen',
        in_array($s4, apx_card_ids($sortedName), true),
        implode(',', apx_card_ids($sortedName)));

    $sortedAlpha = $clientA->get('/achievements.php?game=__all__&status=unlocked&sort=name')['body'];
    $nameIds = apx_card_ids($sortedAlpha);
    apx_check('Sortierung Name A–Z ordnet Karten alphabetisch',
        $nameIds === [$s1, $s5],
        implode(',', $nameIds));

    $sortedRarest = $clientA->get('/achievements.php?game=__all__&status=unlocked&sort=rarest')['body'];
    $rarestIds = apx_card_ids($sortedRarest);
    apx_check('Sortierung Seltenste zuerst beginnt mit dem seltensten Erfolg',
        $rarestIds === [$s1, $s5],
        implode(',', $rarestIds));

    $sortOnly = $clientA->get('/achievements.php?sort=name')['body'];
    apx_check('Nur Sortierung öffnet keine Gruppen und gilt nicht als Filter',
        count(array_unique(apx_card_ids($sortOnly))) === $totalAchievements
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $sortOnly) === 0
        && !str_contains($sortOnly, 'passen zu den Filtern')
        && !str_contains($sortOnly, 'ach-group-hits')
        && str_contains($sortOnly, 'Nach Spiel gruppiert – sortiert nach Name A–Z.')
        && str_contains($sortOnly, '<option value="name" selected>Name A–Z</option>')
        && str_contains($sortOnly, 'Zurücksetzen'),
        substr($sortOnly, 0, 300));

    $empty = $clientA->get('/achievements.php?q=zzzzzz-kein-treffer');
    apx_check('Leere Trefferliste zeigt Hinweis und Zurücksetzen',
        apx_card_ids($empty['body']) === []
        && str_contains($empty['body'], 'Keine Erfolge passen zu den Filtern.')
        && str_contains($empty['body'], 'Zurücksetzen')
        && str_contains($empty['body'], '0 von ' . $totalAchievements . ' Erfolgen passen zu den Filtern'),
        substr($empty['body'], 0, 300));

    $invalid = $clientA->get('/achievements.php?status=foo&game=bar&rarity=baz&sort=qux');
    apx_check('Ungültige Filterwerte fallen sicher auf die Grundstellung zurück',
        $invalid['code'] === 200
        && count(array_unique(apx_card_ids($invalid['body']))) === $totalAchievements
        && !str_contains($invalid['body'], 'Warnung')
        && !str_contains($invalid['body'], 'Fatal error'));

    // ---------------------------------------------------------- Sprungziel
    echo "\nSprungziel ?erfolg=\n";
    $target = $clientA->get('/achievements.php?erfolg=' . $s2);
    $targetBody = $target['body'];
    $targetPos = strpos($targetBody, 'id="erfolg-' . $s2 . '"');
    $beforeTarget = $targetPos !== false ? substr($targetBody, 0, $targetPos) : '';
    $lastDetails = strrpos($beforeTarget, '<details');
    $targetGroupTag = $lastDetails !== false ? substr($beforeTarget, $lastDetails, 120) : '';
    apx_check('Sprungziel öffnet nur die Zielgruppe, markiert und fokussiert die Karte',
        $targetPos !== false
        && str_contains($targetGroupTag, ' open>')
        && preg_match('/<div class="ach-card\s+is-target" id="erfolg-' . $s2 . '" tabindex="-1"/', $targetBody) === 1
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $targetBody) === 1
        && str_contains($targetBody, "getElementById('erfolg-" . $s2 . "')")
        && str_contains($targetBody, 'target.focus({ preventScroll: true })'),
        $targetGroupTag);

    $targetHidden = $clientA->get('/achievements.php?status=locked&erfolg=' . $s2)['body'];
    apx_check('Durch Filter ausgeblendetes Sprungziel nennt den Grund und bietet Zurücksetzen',
        str_contains($targetHidden, 'Der gewählte Erfolg ist durch die Filter ausgeblendet.')
        && str_contains($targetHidden, 'Filter zurücksetzen')
        && !str_contains($targetHidden, 'id="erfolg-' . $s2 . '"'),
        substr($targetHidden, 0, 300));

    $lockedTarget = $clientA->get('/achievements.php?erfolg=' . $s3)['body'];
    $unknownTarget = $clientA->get('/achievements.php?erfolg=999999')['body'];
    $badTarget = $clientA->get('/achievements.php?erfolg=abc')['body'];
    apx_check('Gesperrte und ungültige Sprungziele öffnen keine Gruppe und markieren nichts',
        preg_match_all('/<details class="ach-group[^"]*" open>/', $lockedTarget) === 0
        && !str_contains($lockedTarget, 'is-target')
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $unknownTarget) === 0
        && !str_contains($unknownTarget, 'is-target')
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $badTarget) === 0
        && !str_contains($badTarget, 'is-target'));

    $foreignTarget = $guest->get('/achievements.php?u=' . rawurlencode($nameA) . '&erfolg=' . $s2)['body'];
    apx_check('Gast springt auf fremder Erfolgsseite zur markierten Karte',
        preg_match('/<div class="ach-card\s+is-target" id="erfolg-' . $s2 . '" tabindex="-1"/', $foreignTarget) === 1
        && preg_match_all('/<details class="ach-group[^"]*" open>/', $foreignTarget) === 1
        && !str_contains($foreignTarget, 'value="trophy_pick"'));

    $legacyOwn = $clientA->get('/profile.php?erfolg=' . $s2, false);
    $legacyForeign = $guest->get('/profile.php?u=' . rawurlencode($nameA) . '&erfolg=' . $s2, false);
    apx_check('Alte Profil-Sprunglinks leiten auf die Erfolgsseite um',
        $legacyOwn['code'] === 302
        && str_contains($legacyOwn['location'], 'achievements.php?erfolg=' . $s2 . '#erfolg-' . $s2)
        && $legacyForeign['code'] === 302
        && str_contains($legacyForeign['location'], 'achievements.php?u=' . rawurlencode($nameA) . '&erfolg=' . $s2 . '#erfolg-' . $s2),
        json_encode([$legacyOwn['location'], $legacyForeign['location']], JSON_UNESCAPED_SLASHES));

    // ---------------------------------------------------------- Vitrine & Profil
    echo "\nVitrine & kompaktes Profil\n";
    // Profilaufrufe vergeben automatisch alle erfüllten Standard-Erfolge. Die
    // Statistik wird darum auf Null gesetzt, damit die kompakte Karte weiterhin
    // genau die drei Test-Erfolge zeigt.
    dbq('UPDATE user_stats SET wins = 0, games_played = 0, total_points = 0, total_xp = 0, level = 1 WHERE user_id = ?', [$idA]);
    $beforePick = $clientA->get('/achievements.php')['body'];
    apx_check('Ohne Vitrine zeigt die Erfolgsseite keine direkten Vitrinen-Knöpfe',
        !str_contains($beforePick, 'value="trophy_pick"')
        && str_contains($beforePick, 'Sammeln &amp; filtern'));

    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "trophy_showcase", "cosmetic", 0, NOW())',
        [$idA]
    );
    dbq(
        'INSERT IGNORE INTO user_entitlements (user_id, item_key, kind, price_paid, acquired_at) VALUES (?, "trophy_slot_2", "cosmetic", 0, NOW())',
        [$idA]
    );
    dbq('INSERT INTO user_trophy_showcase (user_id, achievement_id, position) VALUES (?, ?, 1)', [$idA, $s1]);
    $withVitrine = $clientA->get('/achievements.php')['body'];
    $cardS1 = apx_card($withVitrine, $s1);
    $cardS2 = apx_card($withVitrine, $s2);
    $cardS3v = apx_card($withVitrine, $s3);
    apx_check('Eigene Erfolgsseite bietet Vitrinen-Knöpfe an freigeschalteten Karten',
        str_contains($withVitrine, 'id="ach-vitrine-title"')
        && str_contains($withVitrine, '1 von 2 Plätzen belegt')
        && str_contains($cardS1, 'name="action" value="trophy_pick"')
        && str_contains($cardS1, 'name="op" value="remove"')
        && str_contains($cardS1, 'Platz 1 in der Vitrine')
        && str_contains($cardS2, 'name="op" value="add"')
        && str_contains($cardS2, 'In die Vitrine')
        && !str_contains($cardS3v, 'value="trophy_pick"'),
        substr($cardS2, 0, 400));

    $pickNoCsrf = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $s2, 'op' => 'add',
    ], true, false);
    apx_check('Direkte Auswahl ohne CSRF-Token wird abgelehnt',
        $pickNoCsrf['code'] === 403
        && trophy_showcase_ids($idA) === [$s1]);

    $pickAdd = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $s2, 'op' => 'add',
    ]);
    apx_check('Direkte Auswahl nimmt einen Erfolg auf und meldet es in der Zielkarte',
        $pickAdd['code'] === 200
        && trophy_showcase_slots($idA) === [1 => $s1, 2 => $s2, 3 => 0]
        && apx_flash_in_list($pickAdd['body'], 'In die Vitrine aufgenommen (Platz 2).', 'status')
        && apx_flash_in_card($pickAdd['body'], 'In die Vitrine aufgenommen (Platz 2).', 'status', $s2)
        && str_contains(apx_card($pickAdd['body'], $s2), 'Platz 2 in der Vitrine')
        && substr_count($pickAdd['body'], 'In die Vitrine aufgenommen (Platz 2).') === 1,
        substr($pickAdd['body'], 0, 500));

    $pickDup = $clientA->postForm('/profile.php', [
        'action' => 'trophy_pick', 'achievement_id' => $s1, 'op' => 'add',
    ]);
    apx_check('Fehler bei der direkten Auswahl erscheint oben im Erfolgsbereich',
        $pickDup['code'] === 200
        && apx_flash_in_list($pickDup['body'], 'Dieser Erfolg steht bereits in deiner Vitrine.', 'alert')
        && trophy_showcase_ids($idA) === [$s1, $s2],
        substr($pickDup['body'], 0, 400));

    // Vitrine leeren: Der Profilaufruf würde sonst automatisch die Vitrine-Erfolge
    // für zwei belegte Plätze nachtragen und die erwartete Zahl verschieben.
    dbq('DELETE FROM user_trophy_showcase WHERE user_id = ?', [$idA]);
    // Die direkte Auswahl hat automatisch die Vitrine-Erfolge vergeben; für die
    // kompakte Profilkarte zählen wieder nur die drei Test-Erfolge.
    dbq(
        'DELETE FROM user_achievements WHERE user_id = ? AND achievement_id NOT IN (?, ?, ?)',
        [$idA, $s1, $s2, $s5]
    );
    $ownProfile = $clientA->get('/profile.php')['body'];
    $profileCard = apx_div_block($ownProfile, 'class="card mb-3 ach-profile-card"');
    $ownCardChecks = [
        'profile'          => $ownProfile !== '',
        'card_start'       => str_contains($ownProfile, 'class="card mb-3 ach-profile-card" id="achievements"'),
        'card_block'       => $profileCard !== '',
        'count'            => str_contains($profileCard, '3 von ' . $totalAchievements . ' freigeschaltet · ' . $pctA . ' %'),
        'open_link'        => str_contains($profileCard, 'Erfolgsseite öffnen') && str_contains($profileCard, 'achievements.php'),
        'rarest_heading'   => str_contains($profileCard, 'Seltenste Erfolge'),
        'rarest_names'     => str_contains($profileCard, 'Alpha seltener Erfolg') && str_contains($profileCard, 'Beta Schlangen-Erfolg'),
        'edit_link'        => str_contains($profileCard, 'Vitrine bearbeiten'),
        'no_full_list'     => !str_contains($profileCard, 'class="ach-group') && !str_contains($profileCard, 'value="trophy_pick"'),
        'no_card_anchor'   => !str_contains($ownProfile, 'id="erfolg-'),
    ];
    apx_check('Eigenes Profil zeigt kompakte Erfolgskarte statt der vollen Liste',
        !in_array(false, $ownCardChecks, true),
        json_encode($ownCardChecks, JSON_UNESCAPED_UNICODE) . ' ' . substr($profileCard, 0, 300));

    $foreignProfile = $guest->get('/profile.php?u=' . rawurlencode($nameA))['body'];
    $foreignProfileCard = apx_div_block($foreignProfile, 'class="card mb-3 ach-profile-card"');
    apx_check('Fremdes Profil verlinkt kompakt auf die Erfolgsseite des Spielers',
        $foreignProfileCard !== ''
        && str_contains($foreignProfileCard, 'Alle Erfolge ansehen')
        && str_contains($foreignProfileCard, 'achievements.php?u=' . rawurlencode($nameA))
        && str_contains($foreignProfileCard, 'Seltenste Erfolge')
        && !str_contains($foreignProfileCard, 'Vitrine bearbeiten')
        && !str_contains($foreignProfileCard, 'value="trophy_pick"')
        && !str_contains($foreignProfile, 'id="erfolg-'),
        substr($foreignProfileCard, 0, 500));

    // Freundesvergleich ohne Freunde: Konto ohne Freundschaften.
    $clientF = new AchPageClient($baseUrl);
    apx_check('Konto ohne Freunde kann sich anmelden', $clientF->login($nameF, APX_PASSWORD));
    $noFriends = $clientF->get('/achievements.php')['body'];
    $noFriendsSection = apx_section($noFriends, 'class="card ach-friends"');
    if ($noFriendsSection === '') {
        $noFriendsSection = 'Titel=' . (preg_match('/<title>([^<]*)<\/title>/', $noFriends, $tm) ? $tm[1] : '?') . ' Laenge=' . strlen($noFriends);
    }
    apx_check('Erfolgsseite ohne Freunde zeigt Hinweis und Link zur Freundessuche',
        str_contains($noFriendsSection, 'Noch keine Freunde zum Vergleichen.')
        && str_contains($noFriendsSection, 'Freunde finden')
        && str_contains($noFriendsSection, 'friends.php')
        && !str_contains($noFriendsSection, 'ach-compare-row'),
        $noFriendsSection);

    // Gleichstand: F hat dieselben drei Test-Erfolge wie A und wird Freund.
    dbq('INSERT INTO friendships (user_id_a, user_id_b, status, responded_at) VALUES (?, ?, "accepted", NOW())', [$idA, $idF]);
    apx_grant($idF, $s1, '2026-01-02 10:00:00');
    apx_grant($idF, $s2, '2026-01-03 10:00:00');
    apx_grant($idF, $s5, '2026-01-04 10:00:00');
    $tiedPage = $clientF->get('/achievements.php')['body'];
    $tiedSection = apx_section($tiedPage, 'class="card ach-friends"');
    apx_check('Gleichstand an der Spitze zeigt gemeinsamen Rang und passende Zusammenfassung',
        str_contains($tiedSection, 'Platz 1 von 2 · 1 Freund')
        && str_contains($tiedSection, 'Gleichauf mit deinen Freunden.')
        && substr_count($tiedSection, '>#1<') === 2
        && substr_count($tiedSection, 'Gleichstand') === 1,
        $tiedSection);
    $comparisonTiedF = achievement_friend_comparison($idF);
    $comparisonTiedA = achievement_friend_comparison($idA);
    $rankA = [];
    foreach ($comparisonTiedA['rows'] as $row) $rankA[(string)$row['username']] = (int)$row['rank'];
    apx_check('Wettkampf-Rangliste vergibt bei gleicher Erfolgszahl denselben Rang',
        $comparisonTiedF['own_rank'] === 1 && $comparisonTiedF['ahead'] === 0
        && $comparisonTiedF['behind'] === 0 && $comparisonTiedF['tied'] === 1
        && $comparisonTiedA['own_rank'] === 2 && $comparisonTiedA['ahead'] === 1
        && $comparisonTiedA['tied'] === 1 && $comparisonTiedA['behind'] === 1
        && ($rankA[$nameC] ?? 0) === 1 && ($rankA[$nameA] ?? 0) === 2
        && ($rankA[$nameF] ?? 0) === 2 && ($rankA[$nameB] ?? 0) === 4,
        json_encode([$rankA, $comparisonTiedA], JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    apx_check('Erfolgsseiten-Test ohne Ausnahme', false, $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
} finally {
    apx_cleanup();
}

echo "\n";
echo $failures === 0
    ? "Erfolgsseite: alle {$checks} Prüfungen bestanden.\n"
    : "Erfolgsseite: {$failures} von {$checks} Prüfungen fehlgeschlagen.\n";
exit($failures === 0 ? 0 : 1);
