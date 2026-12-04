<?php
/**
 * Gemeinsames Seiten-Header-Template (Navbar + <head>).
 * Aufruf: page_header(['title' => '...', 'css' => ['pfad.css'], 'js' => ['pfad.js'], 'nav' => 'games']);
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
    $GLOBALS['page_js'] = $opts['js'] ?? [];

    [$lvl] = $user ? level_from_xp((int)$user['total_xp']) : [1];
?>
<!DOCTYPE html>
<html lang="de">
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
    <meta name="theme-color" content="#0b0d14">
    <link rel="apple-touch-icon" href="<?= asset_url('assets/img/apple-touch-icon.png') ?>">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?= e(APP_NAME) ?>">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Orbitron:wght@600;700;800;900&display=swap" rel="stylesheet">
    <?php foreach ($css as $href): ?>
    <link rel="stylesheet" href="<?= asset_url($href) ?>">
    <?php endforeach; ?>

    <?php $user = current_user(); if ($user): ?>
    <script type="application/json" id="platform-user"><?= json_encode([
        'id' => (int)$user['id'], 'username' => $user['username'],
        'avatar' => $user['avatar'],
        'points' => max(0, (int)$user['total_points'] - (int)($user['points_spent'] ?? 0)),
        'level' => (int)$user['level'],
    ], JSON_UNESCAPED_UNICODE) ?></script>
    <?php endif; ?>

    <!-- WICHTIG: platform.js im <head>, damit Platform in allen Inline-<script>-Blöcken
         des Seiteninhalts bereits definiert ist (z. B. Freunde-/Profil-Seite). -->
    <script src="<?= asset_url('assets/js/platform.js') ?>"></script>
    <script src="<?= asset_url('assets/js/analytics.js') ?>" defer></script>
</head>
<body>

<header class="navbar">
    <div class="container">
        <a class="brand" href="<?= url('index.php') ?>" aria-label="NEXUS Arcade – zur Startseite">
            <span class="logo">⬢</span> NEXUS <span class="accent">ARCADE</span>
        </a>

        <button class="nav-toggle" aria-expanded="false" aria-controls="nav-links" aria-label="Menü öffnen">☰</button>

        <ul class="nav-links" id="nav-links">
            <li><a href="<?= url('games.php') ?>" class="<?= $nav === 'games' ? 'active' : '' ?>">Spiele</a></li>
            <li><a href="<?= url('leaderboard.php') ?>" class="<?= $nav === 'leaderboard' ? 'active' : '' ?>">Leaderboard</a></li>
            <?php if ($user): ?>
            <li><a href="<?= url('daily.php') ?>" class="<?= $nav === 'daily' ? 'active' : '' ?>">Daily</a></li>
            <li><a href="<?= url('friends.php') ?>" class="<?= $nav === 'friends' ? 'active' : '' ?>">Freunde</a></li>
            <li><a href="<?= url('dashboard.php') ?>" class="<?= $nav === 'dashboard' ? 'active' : '' ?>">Dashboard</a></li>
            <li><a href="<?= url('shop.php') ?>" class="<?= $nav === 'shop' ? 'active' : '' ?>">Shop</a></li>
            <?php if (($user['role'] ?? 'user') === 'admin'): ?>
            <li><a href="<?= url('admin/index.php') ?>" class="<?= $nav === 'admin' ? 'active' : '' ?>">Admin</a></li>
            <?php endif; ?>
            <?php endif; ?>
            <?php // Auf dem Handy liegen Login/Logout im Menü (Platz in der Navbar) ?>
            <?php if ($user): ?>
            <li class="nav-mobile-only nav-mobile-divider"><a href="<?= url('logout.php') ?>">Logout</a></li>
            <?php else: ?>
            <li class="nav-mobile-only nav-mobile-divider"><a href="<?= url('login.php') ?>">Login</a></li>
            <li class="nav-mobile-only"><a href="<?= url('register.php') ?>">Registrieren</a></li>
            <?php endif; ?>
        </ul>

        <div class="nav-right">
            <?php if ($user): ?>
                <a class="nav-invite-link" id="nav-invites" href="<?= url('friends.php') ?>" hidden title="Spieleinladungen & laufende Partien">🎮<span class="nav-badge" id="nav-invite-badge" hidden></span></a>
                <?php $questNav = quest_nav_summary((int)$user['id']); ?>
                <?php if ($questNav['total'] > 0): ?>
                <a class="nav-quest<?= $questNav['done'] >= $questNav['total'] ? ' is-complete' : '' ?>" href="<?= url('dashboard.php') ?>"
                   title="Tagesquests: <?= $questNav['done'] ?> von <?= $questNav['total'] ?> erledigt">
                    <span aria-hidden="true">🎯</span><span><?= $questNav['done'] ?>/<?= $questNav['total'] ?></span>
                </a>
                <?php endif; ?>
                <?php $balance = max(0, (int)$user['total_points'] - (int)($user['points_spent'] ?? 0)); ?>
                <a class="points-pill" href="<?= url('shop.php') ?>" title="Verfügbare Punkte: <?= nf($balance) ?> · Insgesamt gesammelt: <?= nf($user['total_points']) ?>">💠 <?= nf($balance) ?></a>
                <a class="user-chip" href="<?= url('profile.php') ?>" title="Dein Profil (Level <?= (int)$user['level'] ?>)">
                    <?= avatar_html($user, 34) ?>
                    <span class="chip-text">
                        <span class="chip-name"><?= e($user['username']) ?></span>
                        <span class="chip-meta">Level <?= (int)$user['level'] ?></span>
                    </span>
                </a>
                <a class="btn btn-ghost btn-sm" href="<?= url('logout.php') ?>">Logout</a>
            <?php else: ?>
                <a class="btn btn-ghost btn-sm" href="<?= url('login.php') ?>">Login</a>
                <a class="btn btn-primary btn-sm" href="<?= url('register.php') ?>">Registrieren</a>
            <?php endif; ?>
        </div>
    </div>
</header>

<main class="site-main">
<?php
}

/**
 * Gemeinsames Seiten-Footer-Template. Lädt platform.js + seitenspezifische JS-Dateien.
 */
function page_footer(): void
{
    $js = $GLOBALS['page_js'] ?? [];
    $user = current_user();
?>
<?php // Spielseiten: Erfolge des Spiels unter der Partie (einklappbar). ?>
<?= achievement_strip(null, $user ? (int)$user['id'] : null) ?>
</main>

<footer class="footer">
    <div class="container">
        <div>© <?= date('Y') ?> <?= e(APP_NAME) ?> – Deine Browser-Gaming-Community</div>
        <nav>
            <a href="<?= url('games.php') ?>">Spiele</a>
            <a href="<?= url('leaderboard.php') ?>">Leaderboard</a>
            <a href="<?= url('friends.php') ?>">Freunde</a>
            <a href="<?= url('impressum.php') ?>">Impressum</a>
            <a href="<?= url('nutzungsbedingungen.php') ?>">Nutzungsbedingungen</a>
            <a href="<?= url('datenschutz.php') ?>">Datenschutz</a>
            <?php if (is_admin()): ?>
            <a href="<?= url('check.php') ?>">System-Check</a>
            <?php endif; ?>
        </nav>
    </div>
</footer>

<?php render_consent_modal(); ?>

<?php foreach ($js as $src): ?>
<script src="<?= asset_url($src) ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}
