<?php
/**
 * Gemeinsames Seiten-Header-Template (Navigation + <head>).
 * Aufruf: page_header(['title' => '...', 'css' => ['pfad.css'], 'js' => ['pfad.js'], 'nav' => 'games']);
 *
 * Wichtig: Der Wrapper heißt site-main, nicht main – die Seiten bringen ihr
 * eigenes <main>-Element mit. So gibt es genau eine Hauptregion pro Dokument.
 */

function page_header(array $opts = []): void
{
    $user  = current_user();
    // Angemeldete Seiten enthalten Benutzername/CSRF-Metadaten und dürfen
    // nicht als Offline-HTML im Service-Worker-Cache landen.
    if ($user && !headers_sent()) header('Cache-Control: no-store, private');
    $title = $opts['title'] ?? APP_NAME;
    $nav   = $opts['nav'] ?? (str_contains($_SERVER['REQUEST_URI'] ?? '', '/games/') ? 'games' : '');
    $css   = array_merge(['assets/css/style.css'], $opts['css'] ?? []);
    // Looks laden nur auf Spielseiten; die Regeln sind dort auf die
    // bestehenden Spiel-Namespaces begrenzt.
    if (str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/games/')) {
        $css[] = 'assets/css/game-looks.css';
        $css[] = 'assets/css/game-settings.css';
    }
    $GLOBALS['page_js'] = $opts['js'] ?? [];
    $gameKey = game_settings_game_key_from_uri();
    $gameSettings = $gameKey !== '' ? game_settings_header_data($gameKey, $user) : null;
    $calmMode = comfort_calm_mode_enabled($user);
    $htmlClasses = [];
    if ($gameSettings && $gameSettings['effective']['reduce_motion']) $htmlClasses[] = 'reduce-motion';
    if ($calmMode) $htmlClasses[] = 'calm-mode';
    $htmlClassAttr = $htmlClasses ? ' class="' . e(implode(' ', $htmlClasses)) . '"' : '';

    [$lvl] = $user ? level_from_xp((int)$user['total_xp']) : [1];
    $questNav = $user ? quest_nav_summary((int)$user['id']) : ['done' => 0, 'total' => 0];
    $balance = $user ? max(0, (int)$user['total_points'] - (int)($user['points_spent'] ?? 0)) : 0;
    $navGame = $nav === 'games';
    $navCommunity = $nav === 'leaderboard';
    $navAchievements = $nav === 'achievements';
    // Serien-Hinweis für angemeldete Konten, außer auf der Daily selbst:
    // Dort steht die Challenge bereits im Mittelpunkt. Auf Spielseiten
    // erscheint nur der kompakte Pill in der festen Navigation, damit das
    // Spielfeld nicht nach unten rutscht.
    $streakWarning = ($user && $nav !== 'daily')
        ? daily_streak_warning((int)$user['id'])
        : null;
    if ($streakWarning && !in_array('assets/js/daily.js', $GLOBALS['page_js'], true)) {
        $GLOBALS['page_js'][] = 'assets/js/daily.js';
    }
    $accountNav = static fn(string $key): string => $nav === $key ? ' aria-current="page"' : '';
?>
<!DOCTYPE html>
<html lang="de"<?= $gameKey !== '' ? ' data-game-key="' . e($gameKey) . '"' : '' ?><?= $htmlClassAttr ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="api-base" content="<?= e(url('api')) ?>">
    <meta name="analytics-consent" content="<?= analytics_allowed($user) ? '1' : '0' ?>">
    <title><?= e($title) ?></title>

    <!-- PWA: App-Installation (Android/Chrome) + iOS-Home-Screen -->
    <link rel="manifest" href="<?= asset_url('manifest.json') ?>">
    <meta name="asset-version" content="<?= e(asset_version()) ?>">
    <meta name="theme-color" content="<?= $calmMode ? '#0a0b0e' : '#101114' ?>">
    <link rel="icon" href="<?= asset_url('assets/img/favicon.svg') ?>" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= asset_url('assets/img/apple-touch-icon.png') ?>">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?= e(APP_NAME) ?>">

    <?php /* Schriften lokal ausliefern – keine Verbindung zu Google Fonts. */ ?>
    <link rel="preload" href="<?= url('assets/fonts/inter-latin-var.woff2') ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?= url('assets/fonts/manrope-latin-var.woff2') ?>" as="font" type="font/woff2" crossorigin>
    <?php foreach ($css as $href): ?>
    <link rel="stylesheet" href="<?= asset_url($href) ?>">
    <?php endforeach; ?>

    <?php if ($user): ?>
    <script type="application/json" id="platform-user"><?= json_encode([
        'id' => (int)$user['id'], 'username' => $user['username'],
        'avatar' => $user['avatar'],
        'points' => $balance,
        'level' => (int)$user['level'],
        'autostart' => array_key_exists('game_autostart', $user) && $user['game_autostart'] !== null
            ? (bool)$user['game_autostart'] : null,
        'gameSettings' => $gameSettings,
    ], JSON_UNESCAPED_UNICODE) ?></script>
    <?php endif; ?>

    <!-- platform.js im <head>, damit Platform in allen Inline-<script>-Blöcken
         des Seiteninhalts bereits definiert ist (z. B. Freunde-/Profil-Seite). -->
    <script src="<?= asset_url('assets/js/platform.js') ?>"></script>
    <script src="<?= asset_url('assets/js/analytics.js') ?>" defer></script>
</head>
<body>

<a class="skip-link" href="#main-content">Zum Inhalt springen</a>

<header class="navbar">
    <div class="container">
        <a class="brand" href="<?= url('index.php') ?>" aria-label="NEXUS Arcade – zur Startseite">
            <?= logo_mark(28) ?>
            <span class="brand-name">NEXUS <em>ARCADE</em></span>
        </a>

        <button class="nav-toggle" aria-expanded="false" aria-controls="nav-links" aria-label="Menü öffnen">
            <?= icon('menu', 18) ?>
        </button>

        <nav class="nav-main" aria-label="Hauptnavigation">
        <ul class="nav-links" id="nav-links">
            <li><a href="<?= url('games.php') ?>"<?= $navGame ? ' class="active" aria-current="page"' : '' ?>>Spiele</a></li>
            <li><a href="<?= url('games.php') ?>#kategorien">Kategorien</a></li>
            <li><a href="<?= url('leaderboard.php') ?>"<?= $navCommunity ? ' class="active" aria-current="page"' : '' ?>>Community</a></li>
            <?php if ($user): ?>
            <li><a href="<?= url('achievements.php') ?>"<?= $navAchievements ? ' class="active" aria-current="page"' : '' ?>>Erfolge</a></li>
            <?php endif; ?>

            <?php if ($user): ?>
            <li class="nav-mobile-only nav-mobile-divider"><a href="<?= url('profile.php') ?>"<?= $accountNav('profile') ?>>Profil</a></li>
            <li class="nav-mobile-only"><a href="<?= url('daily.php') ?>"<?= $accountNav('daily') ?>>Tägliche Challenge</a></li>
            <li class="nav-mobile-only"><a href="<?= url('friends.php') ?>"<?= $accountNav('friends') ?>>Freunde</a></li>
            <li class="nav-mobile-only"><a href="<?= url('shop.php') ?>"<?= $accountNav('shop') ?>>Punkte-Shop</a></li>
            <li class="nav-mobile-only"><a href="<?= url('settings.php') ?>"<?= $accountNav('settings') ?>>Einstellungen</a></li>
            <?php if (($user['role'] ?? 'user') === 'admin'): ?>
            <li class="nav-mobile-only"><a href="<?= url('admin/index.php') ?>"<?= $accountNav('admin') ?>>Admin</a></li>
            <?php endif; ?>
            <li class="nav-mobile-only nav-mobile-divider"><a href="<?= url('logout.php') ?>">Abmelden</a></li>
            <?php else: ?>
            <li class="nav-mobile-only nav-mobile-divider"><a href="<?= url('login.php') ?>">Anmelden</a></li>
            <li class="nav-mobile-only"><a href="<?= url('register.php') ?>">Kostenlos registrieren</a></li>
            <?php endif; ?>

            <li class="nav-mobile-only nav-mobile-search">
                <form class="nav-search" action="<?= url('games.php') ?>" method="get" role="search">
                    <label class="sr-only" for="nav-q-mobile">Spiele suchen</label>
                    <?= icon('search', 15) ?>
                    <input type="search" id="nav-q-mobile" name="q" placeholder="Spiele suchen" autocomplete="off">
                </form>
            </li>
        </ul>
        </nav>

        <div class="nav-right">
            <form class="nav-search" action="<?= url('games.php') ?>" method="get" role="search">
                <label class="sr-only" for="nav-q">Spiele suchen</label>
                <?= icon('search', 15) ?>
                <input type="search" id="nav-q" name="q" placeholder="Spiele suchen" autocomplete="off">
            </form>

            <?php if ($user): ?>
                <?php if ($streakWarning): ?>
                <a class="nav-streak" id="nav-streak" href="<?= e($streakWarning['url']) ?>" title="Serie retten – deine Serie von <?= nf((int)$streakWarning['streak']) ?> <?= (int)$streakWarning['streak'] === 1 ? 'Tag' : 'Tagen' ?> läuft heute um Mitternacht ab" aria-label="Serie retten – deine Serie von <?= nf((int)$streakWarning['streak']) ?> <?= (int)$streakWarning['streak'] === 1 ? 'Tag' : 'Tagen' ?> läuft heute um Mitternacht ab">
                    <?= icon('flame', 15) ?><span><?= nf((int)$streakWarning['streak']) ?></span><span class="nav-streak-label">Serie retten</span>
                </a>
                <?php endif; ?>
                <?php if ((int)$questNav['total'] > 0): ?>
                <a class="nav-quest<?= (int)$questNav['done'] >= (int)$questNav['total'] ? ' is-complete' : '' ?>" href="<?= url('profile.php') ?>#quests" title="Tagesquests: <?= (int)$questNav['done'] ?> von <?= (int)$questNav['total'] ?> abgeschlossen">
                    <?= icon('target', 15) ?><span><?= (int)$questNav['done'] ?>/<?= (int)$questNav['total'] ?></span>
                </a>
                <?php endif; ?>
                <a class="nav-invite-link" id="nav-invites" href="<?= url('friends.php') ?>" hidden title="Spieleinladungen & laufende Partien" aria-label="Spieleinladungen">
                    <?= icon('gamepad', 17) ?><span class="nav-badge" id="nav-invite-badge" hidden></span>
                </a>
                <a class="points-pill" href="<?= url('shop.php') ?>" title="Verfügbare Punkte: <?= nf($balance) ?> · Insgesamt gesammelt: <?= nf($user['total_points']) ?>">
                    <?= icon('coin', 14) ?> <?= nf($balance) ?>
                </a>

                <details class="account-menu">
                    <summary aria-label="Konto-Menü von <?= e($user['username']) ?>">
                        <?= avatar_html($user, 26, 'account-avatar') ?>
                        <?= icon('chevron-down', 14, 'account-caret') ?>
                    </summary>
                    <div class="account-panel">
                        <div class="account-head">
                            <strong><?= e($user['username']) ?></strong>
                            <span>Level <?= (int)$lvl ?> · <?= nf($balance) ?> Punkte</span>
                        </div>
                        <nav aria-label="Konto">
                            <a href="<?= url('profile.php') ?>"<?= $accountNav('profile') ?>><?= icon('user') ?> Profil</a>
                            <a href="<?= url('achievements.php') ?>"<?= $accountNav('achievements') ?>><?= icon('trophy') ?> Erfolge</a>
                            <a href="<?= url('daily.php') ?>"<?= $accountNav('daily') ?>><?= icon('calendar') ?> Tägliche Challenge</a>
                            <a href="<?= url('friends.php') ?>"<?= $accountNav('friends') ?>><?= icon('users') ?> Freunde</a>
                            <a href="<?= url('shop.php') ?>"<?= $accountNav('shop') ?>><?= icon('store') ?> Punkte-Shop</a>
                            <a href="<?= url('settings.php') ?>"<?= $accountNav('settings') ?>><?= icon('settings') ?> Einstellungen</a>
                            <?php if ($questNav['total'] > 0): ?>
                            <a href="<?= url('profile.php') ?>#quests"><?= icon('target') ?> Quests <span style="margin-left:auto;color:var(--muted);font-variant-numeric:tabular-nums;"><?= (int)$questNav['done'] ?>/<?= (int)$questNav['total'] ?></span></a>
                            <?php endif; ?>
                            <?php if (($user['role'] ?? 'user') === 'admin'): ?>
                            <a href="<?= url('admin/index.php') ?>"<?= $accountNav('admin') ?>><?= icon('shield') ?> Admin</a>
                            <?php endif; ?>
                        </nav>
                        <div class="account-sep"></div>
                        <nav aria-label="Abmelden">
                            <a class="is-danger" href="<?= url('logout.php') ?>"><?= icon('logout') ?> Abmelden</a>
                        </nav>
                    </div>
                </details>
            <?php else: ?>
                <div class="nav-auth">
                    <a class="btn btn-ghost btn-sm" href="<?= url('login.php') ?>">Anmelden</a>
                    <a class="btn btn-primary btn-sm" href="<?= url('register.php') ?>">Registrieren</a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</header>

<?php if ($streakWarning && $gameKey === ''): ?>
<aside class="streak-warning" id="streak-warning" aria-label="Hinweis zur Tages-Serie">
    <div class="container streak-warning-inner">
        <span class="streak-warning-icon"><?= icon('flame', 18) ?></span>
        <div class="streak-warning-text">
            <strong>Deine Serie von <?= nf((int)$streakWarning['streak']) ?> <?= (int)$streakWarning['streak'] === 1 ? 'Tag' : 'Tagen' ?> läuft heute um Mitternacht ab.</strong>
            <span>
                <?php if ($streakWarning['attempt_label'] !== null): ?>
                Dein Versuch bei <?= e((string)$streakWarning['attempt_label']) ?> läuft noch. Schließe ihn ab, um die Serie zu halten.
                <?php else: ?>
                Du hast heute noch keine Tages-Challenge gespielt. Spiel eine, um die Serie zu halten.
                <?php endif; ?>
                Endet in <strong data-countdown data-ends-in="<?= (int)$streakWarning['ends_in'] ?>"><?= e(format_remaining((int)$streakWarning['ends_in'])) ?></strong>.
            </span>
        </div>
        <a class="btn btn-primary btn-sm streak-warning-cta" href="<?= e($streakWarning['url']) ?>"><?= icon($streakWarning['attempt_label'] !== null ? 'play' : 'calendar', 13) ?> <?= e($streakWarning['cta']) ?></a>
    </div>
</aside>
<?php endif; ?>

<div id="main-content" class="site-main" tabindex="-1">
<?php
}

/**
 * Gemeinsames Seiten-Footer-Template. Lädt seitenspezifische JS-Dateien.
 */
function page_footer(): void
{
    $js = $GLOBALS['page_js'] ?? [];
    $user = current_user();
?>
<?= achievement_strip(null, $user ? (int)$user['id'] : null) ?>
</div>

<footer class="footer">
    <div class="container">
        <div class="footer-main">
            <div class="footer-brand">
                <a class="brand" href="<?= url('index.php') ?>" aria-label="NEXUS Arcade – Startseite">
                    <?= logo_mark(24) ?>
                    <span class="brand-name">NEXUS <em>ARCADE</em></span>
                </a>
                <p class="footer-note">Browserspiele mit Fortschritt: Bestwerte, tägliche Challenges und Ranglisten, ohne Download.</p>
            </div>
            <div class="footer-cols">
                <div class="footer-col">
                    <h4>Spielen</h4>
                    <nav aria-label="Spielen">
                        <a href="<?= url('games.php') ?>">Alle Spiele</a>
                        <a href="<?= url('daily.php') ?>">Tägliche Challenge</a>
                        <a href="<?= url('leaderboard.php') ?>">Ranglisten</a>
                        <a href="<?= url('shop.php') ?>">Punkte-Shop</a>
                    </nav>
                </div>
                <div class="footer-col">
                    <h4>Gemeinschaft</h4>
                    <nav aria-label="Gemeinschaft">
                        <a href="<?= url('friends.php') ?>">Freunde</a>
                        <a href="<?= url('profile.php') ?>">Profil</a>
                        <a href="<?= url('achievements.php') ?>">Erfolge</a>
                        <a href="<?= url('leaderboard.php?board=friends') ?>">Freundes-Rangliste</a>
                    </nav>
                </div>
                <div class="footer-col">
                    <h4>Über Nexus</h4>
                    <nav aria-label="Rechtliches">
                        <a href="<?= url('impressum.php') ?>">Impressum</a>
                        <a href="<?= url('nutzungsbedingungen.php') ?>">Nutzungsbedingungen</a>
                        <a href="<?= url('datenschutz.php') ?>">Datenschutz</a>
                        <a href="<?= url('kontakt.php') ?>">Kontakt</a>
                        <?php if (is_admin()): ?>
                        <a href="<?= url('check.php') ?>">System-Check</a>
                        <?php endif; ?>
                    </nav>
                </div>
            </div>
        </div>
        <div class="footer-bottom">
            <span>© <?= date('Y') ?> <?= e(APP_NAME) ?></span>
            <div class="footer-bottom-actions">
                <?php if (!$user): ?>
                <button type="button" class="footer-calm-toggle" data-calm-toggle aria-pressed="false"
                        aria-label="Ruhiger Modus (Hoher Kontrast)"
                        title="Ohne Hintergrundbilder und mit stärkeren Kontrasten">Ruhiger Modus</button>
                <?php endif; ?>
                <nav aria-label="Rechtliches">
                    <a href="<?= url('impressum.php') ?>">Impressum</a>
                    <a href="<?= url('datenschutz.php') ?>">Datenschutz</a>
                    <a href="<?= url('nutzungsbedingungen.php') ?>">Nutzungsbedingungen</a>
                    <a href="<?= url('kontakt.php') ?>">Kontakt</a>
                </nav>
            </div>
        </div>
    </div>
</footer>

<?php render_consent_modal(); ?>
<?= achievement_icon_sprite() ?>

<?php
// Gemeinsamer Result-Hub: nur auf Spielseiten und vor den Spielskripten laden.
$needsResultHub = false;
foreach ($js as $src) {
    if (str_starts_with((string)$src, 'games/')) { $needsResultHub = true; break; }
}
?>
<?php if ($needsResultHub): ?>
<script src="<?= asset_url('assets/js/game-settings.js') ?>"></script>
<script src="<?= asset_url('assets/js/game-result.js') ?>"></script>
<?php endif; ?>
<?php foreach ($js as $src): ?>
<script src="<?= asset_url($src) ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}
