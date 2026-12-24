<?php
require_once __DIR__ . '/includes/init.php';

$me = current_user();
$rawU = $_GET['u'] ?? '';
$param = is_scalar($rawU) ? trim((string)$rawU) : '';
$rawErfolg = $_GET['erfolg'] ?? null;
$requestedAchievementId = is_scalar($rawErfolg) ? max(0, (int)$rawErfolg) : 0;

// ---- Wen zeigen wir? ----
if ($param !== '') {
    $profile = db_row(
        'SELECT id, username, avatar FROM users WHERE username = ? AND is_active = 1',
        [$param]
    );
    if (!$profile) {
        page_header(['title' => 'Erfolge nicht gefunden – ' . APP_NAME, 'nav' => 'achievements']);
        ?>
        <main>
            <div class="container section">
                <div class="empty-state">
                    <h1>Erfolge nicht gefunden</h1>
                    <p>Der Spieler "<?= e($param) ?>" existiert nicht.</p>
                    <a class="btn btn-primary" href="<?= url($me ? 'achievements.php' : 'leaderboard.php') ?>"><?= $me ? 'Zu meinen Erfolgen' : 'Zum Leaderboard' ?></a>
                </div>
            </div>
        </main>
        <?php
        page_footer();
        exit;
    }
} elseif ($me) {
    $profile = [
        'id' => (int)$me['id'],
        'username' => (string)$me['username'],
        'avatar' => (string)($me['avatar'] ?? ''),
    ];
} else {
    $target = 'achievements.php' . ($requestedAchievementId > 0 ? '?erfolg=' . $requestedAchievementId : '');
    redirect('login.php?redirect=' . urlencode($target));
}

$profileId = (int)$profile['id'];
$profileUsername = (string)$profile['username'];
$isOwn = $me !== null && (int)$me['id'] === $profileId;

// Meldungen der direkten Vitrinen-Auswahl (profile.php?action=trophy_pick).
$notice = $error = '';
if ($isOwn) {
    $flash = $_SESSION['profile_flash'] ?? null;
    // Nur Meldungen der direkten Vitrinen-Auswahl hier lesen; Meldungen für
    // Profil oder Editor bleiben für profile.php stehen.
    if (is_array($flash) && ($flash['context'] ?? '') === 'achievements') {
        unset($_SESSION['profile_flash']);
        if (($flash['type'] ?? '') === 'success') $notice = (string)($flash['message'] ?? '');
        else $error = (string)($flash['message'] ?? '');
    }
}
$alerts = '';
if ($notice !== '') $alerts .= '<div class="alert alert-success" role="status">' . icon('check', 15) . ' ' . e($notice) . '</div>';
if ($error !== '') $alerts .= '<div class="alert alert-error" role="alert">' . icon('alert', 15) . ' ' . e($error) . '</div>';

// ---- Erfolge, Seltenheit, Fortschritt ----
$achOverview = achievement_overview($profileId);
$rarityStats = achievement_rarity_stats();
$achSummary = achievement_user_summary($profileId, $achOverview, $rarityStats, 5);
$unlockedMap = [];
foreach (dbq('SELECT achievement_id, unlocked_at FROM user_achievements WHERE user_id = ?', [$profileId])->fetchAll() as $row) {
    $unlockedMap[(int)$row['achievement_id']] = (string)$row['unlocked_at'];
}
// Sprungziel aus der Trophäen-Vitrine: nur freigeschaltete Erfolge öffnen die Gruppe.
$targetAchievementId = ($requestedAchievementId > 0 && isset($unlockedMap[$requestedAchievementId]))
    ? $requestedAchievementId
    : 0;

// ---- Filter ----
$scalarGet = static function (string $key, string $default = ''): string {
    $raw = $_GET[$key] ?? $default;
    return is_scalar($raw) ? trim((string)$raw) : $default;
};
$groupKeys = array_map('strval', array_keys($achOverview['groups']));
$fStatus = $scalarGet('status', 'all');
if (!in_array($fStatus, ['all', 'unlocked', 'locked', 'near'], true)) $fStatus = 'all';
$fGame = $scalarGet('game', '');
if ($fGame !== '' && !in_array($fGame, $groupKeys, true)) $fGame = '';
$fRarity = $scalarGet('rarity', 'all');
if (!in_array($fRarity, ['all', 'rare', 'common'], true)) $fRarity = 'all';
$fSort = $scalarGet('sort', 'default');
if (!in_array($fSort, ['default', 'rarest', 'newest', 'name'], true)) $fSort = 'default';
$fQuery = $scalarGet('q', '');
if (!mb_check_encoding($fQuery, 'UTF-8')) $fQuery = '';
$fQuery = mb_substr($fQuery, 0, 80, 'UTF-8');
$hasFilter = $fStatus !== 'all' || $fGame !== '' || $fRarity !== 'all' || $fQuery !== '';
$hasActiveFilter = $hasFilter || $fSort !== 'default';
$sortLabels = ['rarest' => 'Seltenste zuerst', 'newest' => 'Neueste zuerst', 'name' => 'Name A–Z'];

/** Interne URL auf diese Erfolgsseite (mit optionalem u= für fremde Spieler). */
$achUrl = static function (array $params = []) use ($isOwn, $profileUsername): string {
    if (!$isOwn) $params = ['u' => $profileUsername] + $params;
    return url('achievements.php' . ($params !== [] ? '?' . http_build_query($params) : ''));
};
$resetUrl = $achUrl();

// ---- Vitrine-Aktionen auf eigenen Karten ----
$trophyShowcaseAvailable = trophy_showcase_ready() ? trophy_showcase_owned_slots($profileId) : 0;
$trophyShowcaseOwned = $trophyShowcaseAvailable > 0;
$trophyShowcaseSlots = $trophyShowcaseOwned ? trophy_showcase_slots($profileId) : [];
$trophyShowcaseIds = array_values(array_filter($trophyShowcaseSlots));
$trophyShowcaseMap = [];
foreach ($trophyShowcaseSlots as $trophySlot => $trophyAchievementId) {
    if ((int)$trophyAchievementId > 0) $trophyShowcaseMap[(int)$trophyAchievementId] = (int)$trophySlot;
}
$trophyShowcaseFull = $trophyShowcaseOwned && count($trophyShowcaseIds) >= $trophyShowcaseAvailable;
$trophyFullTitle = $trophyShowcaseOwned ? trophy_showcase_full_message($trophyShowcaseAvailable) : '';
$canPick = $isOwn && $trophyShowcaseOwned;

// ---- Gefilterte und sortierte Gruppen ----
$visibleGroups = [];
$visibleCount = 0;
$targetGroupKey = null;
$originalIndex = 0;
foreach ($achOverview['groups'] as $groupKey => $group) {
    $groupKey = (string)$groupKey;
    if ($fGame !== '' && $groupKey !== $fGame) continue;

    $items = [];
    foreach ($group['items'] as $a) {
        $achId = (int)$a['id'];
        if ($targetAchievementId > 0 && $achId === $targetAchievementId) $targetGroupKey = $groupKey;
        $unlocked = !empty($a['unlocked']);
        $rarity = achievement_rarity($achId, $rarityStats);

        if ($fStatus === 'unlocked' && !$unlocked) { $originalIndex++; continue; }
        if ($fStatus === 'locked' && $unlocked) { $originalIndex++; continue; }

        $progress = null;
        $progressHtml = '';
        $near = false;
        if (!$unlocked) {
            $progress = achievement_progress($profileId, (string)$a['condition_type'], (int)$a['condition_value']);
            $progressHtml = achievement_progress_html($progress);
            $near = $progressHtml !== '' && !empty($progress['near']);
        }
        if ($fStatus === 'near' && !$near) { $originalIndex++; continue; }
        if ($fRarity === 'rare' && !$rarity['rare']) { $originalIndex++; continue; }
        if ($fRarity === 'common' && $rarity['rare']) { $originalIndex++; continue; }
        if ($fQuery !== '') {
            $haystack = (string)$a['name'] . ' ' . (string)$a['description'] . ' ' . (string)$a['ach_key'];
            if (mb_stripos($haystack, $fQuery, 0, 'UTF-8') === false) { $originalIndex++; continue; }
        }

        $unlockedTs = $unlocked ? (int)strtotime((string)($unlockedMap[$achId] ?? '')) : 0;
        $a['_rarity'] = $rarity;
        $a['_progress'] = $progress;
        $a['_progress_html'] = $progressHtml;
        $a['_near'] = $near;
        $a['_unlocked_ts'] = $unlockedTs;
        $a['_order'] = $originalIndex;
        $items[] = $a;
        $originalIndex++;
    }
    if (!$items) continue;

    if ($fSort === 'rarest') {
        usort($items, static function (array $x, array $y): int {
            return ($x['_rarity']['percent'] <=> $y['_rarity']['percent'])
                ?: ($x['_rarity']['unlocked_count'] <=> $y['_rarity']['unlocked_count'])
                ?: strnatcasecmp((string)$x['name'], (string)$y['name']);
        });
    } elseif ($fSort === 'newest') {
        usort($items, static function (array $x, array $y): int {
            $xu = !empty($x['unlocked']);
            $yu = !empty($y['unlocked']);
            if ($xu !== $yu) return $xu ? -1 : 1;
            if ($xu && $yu) {
                $cmp = ($y['_unlocked_ts'] <=> $x['_unlocked_ts']);
                if ($cmp !== 0) return $cmp;
            }
            return $x['_order'] <=> $y['_order'];
        });
    } elseif ($fSort === 'name') {
        usort($items, static function (array $x, array $y): int {
            return strnatcasecmp((string)$x['name'], (string)$y['name'])
                ?: ($x['_order'] <=> $y['_order']);
        });
    }

    $visibleGroups[$groupKey] = [
        'group' => $group,
        'items' => $items,
    ];
    $visibleCount += count($items);
}
$targetVisible = false;
if ($targetAchievementId > 0 && $targetGroupKey !== null && isset($visibleGroups[$targetGroupKey])) {
    foreach ($visibleGroups[$targetGroupKey]['items'] as $item) {
        if ((int)$item['id'] === $targetAchievementId) { $targetVisible = true; break; }
    }
}
$showAlertInTarget = $alerts !== '' && $error === '' && $targetVisible;
$showAlertOnTop = $alerts !== '' && !$showAlertInTarget;

// ---- Freundesvergleich (nur auf der eigenen Seite) ----
$friendComparison = $isOwn ? achievement_friend_comparison($profileId) : null;
if (is_array($friendComparison) && !empty($friendComparison['rows'])) {
    store_attach_name_cosmetics($friendComparison['rows']);
}
if ($friendComparison !== null) {
    $friendCount = (int)$friendComparison['friend_count'];
    $ahead = (int)$friendComparison['ahead'];
    $behind = (int)$friendComparison['behind'];
    $tied = (int)$friendComparison['tied'];
    $compareLede = $friendCount === 0
        ? 'Noch keine Freunde zum Vergleichen.'
        : 'Platz ' . (int)$friendComparison['own_rank'] . ' von ' . ($friendCount + 1)
            . ' · ' . $friendCount . ($friendCount === 1 ? ' Freund' : ' Freunde');
    if ($friendCount > 0) {
        if ($ahead === 0 && $behind === 0) $compareSummary = 'Gleichauf mit deinen Freunden.';
        elseif ($ahead === 0 && $tied > 0) $compareSummary = 'Du liegst gleichauf an der Spitze.';
        elseif ($ahead === 0) $compareSummary = 'Du führst vor deinen Freunden.';
        else $compareSummary = $ahead . ($ahead === 1 ? ' Freund hat' : ' Freunde haben') . ' mehr Erfolge als du.';
    }
}

$pageTitle = $isOwn ? 'Meine Erfolge – ' . APP_NAME : 'Erfolge von ' . $profileUsername . ' – ' . APP_NAME;
page_header([
    'title' => $pageTitle,
    'nav'   => 'achievements',
]);
?>

<main class="ach-page">
    <div class="container section">
        <div class="page-head">
            <div>
                <p class="page-eyebrow"><?= icon('trophy', 13) ?> Erfolge</p>
                <h1><?= $isOwn ? 'Meine Erfolge' : 'Erfolge von ' . e($profileUsername) ?></h1>
                <p class="page-lede">
                    <?= $isOwn
                        ? 'Alle Erfolge an einem Ort: Filtere nach Status, Spiel oder Seltenheit und sieh dir deinen Fortschritt an.'
                        : 'Alle Erfolge von ' . e($profileUsername) . ' mit Fortschritt, Seltenheit und Filtermöglichkeiten.' ?>
                </p>
            </div>
            <div class="page-actions">
                <?php if ($isOwn): ?>
                <a class="btn btn-ghost" href="<?= url('profile.php') ?>"><?= icon('user', 15) ?> Mein Profil</a>
                <?php else: ?>
                <a class="btn btn-ghost" href="<?= url('profile.php?u=' . rawurlencode($profileUsername)) ?>"><?= icon('user', 15) ?> Profil ansehen</a>
                <?php if ($me): ?>
                <a class="btn btn-secondary" href="<?= url('achievements.php') ?>"><?= icon('trophy', 15) ?> Meine Erfolge</a>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="ach-top">
            <section class="card ach-progress-card" aria-labelledby="ach-progress-title">
                <div class="ach-progress-top">
                    <div>
                        <p class="ach-kicker">Fortschritt</p>
                        <h2 id="ach-progress-title"><?= (int)$achSummary['unlocked'] ?> von <?= (int)$achSummary['total'] ?> Erfolgen</h2>
                    </div>
                    <strong class="ach-progress-percent"><?= (int)$achSummary['percent'] ?> %</strong>
                </div>
                <div class="progress ach-progress-big" role="progressbar" aria-label="Erfolgsfortschritt" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$achSummary['percent'] ?>">
                    <div class="bar" style="width:<?= (int)$achSummary['percent'] ?>%"></div>
                </div>
                <div class="ach-stats">
                    <div class="ach-stat"><strong><?= (int)$achSummary['unlocked'] ?></strong><span>freigeschaltet</span></div>
                    <div class="ach-stat"><strong><?= (int)$achSummary['near_count'] ?></strong><span>fast geschafft</span></div>
                    <div class="ach-stat"><strong><?= (int)$achSummary['rare_count'] ?></strong><span>selten</span></div>
                    <div class="ach-stat"><strong><?= max(0, (int)$achSummary['total'] - (int)$achSummary['unlocked']) ?></strong><span>offen</span></div>
                </div>
            </section>

            <?php if ($isOwn && $trophyShowcaseOwned && (int)$achSummary['unlocked'] > 0): ?>
            <section class="card ach-side-card" aria-labelledby="ach-vitrine-title">
                <div class="card-head">
                    <div>
                        <h2 id="ach-vitrine-title">Trophäen-Vitrine</h2>
                        <p class="card-sub"><?= count($trophyShowcaseIds) ?> von <?= (int)$trophyShowcaseAvailable ?> Plätzen belegt</p>
                    </div>
                </div>
                <p class="text-muted ach-side-text">Zeig deine liebsten Erfolge groß in deinem Profil. Tippe bei einem freigeschalteten Erfolg unten auf „In die Vitrine“.</p>
                <a class="btn btn-secondary btn-sm" href="<?= url('profile.php?edit=1&tab=vitrine') ?>#trophy-vitrine"><?= icon('trophy', 13) ?> Vitrine bearbeiten</a>
            </section>
            <?php else: ?>
            <section class="card ach-side-card" aria-labelledby="ach-hint-title">
                <div class="card-head">
                    <div>
                        <h2 id="ach-hint-title">Sammeln &amp; filtern</h2>
                        <p class="card-sub">Die wichtigsten Filter auf einen Blick</p>
                    </div>
                </div>
                <ul class="ach-hint-list">
                    <li><?= icon('check', 13) ?> <span><strong>Fast geschafft</strong> zeigt Ziele ab 75 %.</span></li>
                    <li><?= icon('spark', 13) ?> <span><strong>Selten</strong> zeigt Erfolge, die höchstens 10 % der Spieler haben.</span></li>
                    <li><?= icon('search', 13) ?> <span><strong>Suche</strong> findet Erfolge nach Name oder Beschreibung.</span></li>
                </ul>
            </section>
            <?php endif; ?>
        </div>

        <div class="ach-spotlight">
            <section class="card ach-rarest" aria-labelledby="ach-rarest-title">
                <div class="card-head">
                    <div>
                        <h2 id="ach-rarest-title"><?= $isOwn ? 'Seltenste eigene Erfolge' : 'Seltenste Erfolge von ' . e($profileUsername) ?></h2>
                        <p class="card-sub">Nach Anteil aller aktiven Spieler sortiert.</p>
                    </div>
                </div>
                <?php if ($achSummary['rarest']): ?>
                <ol class="ach-rarest-list">
                    <?php foreach ($achSummary['rarest'] as $rarestIndex => $rarest):
                        $rarityPct = max(0, min(100, (int)$rarest['percent']));
                        $rarityLine = (string)$rarest['rarity_text'] !== '' ? (string)$rarest['rarity_text'] : 'Noch keine Spielerzahlen';
                        $rarestDate = (string)($rarest['unlocked_at'] ?? '') !== '' ? date('d.m.Y', strtotime((string)$rarest['unlocked_at'])) : '';
                        $rarestHref = $achUrl(['erfolg' => (int)$rarest['id']]) . '#erfolg-' . (int)$rarest['id'];
                    ?>
                    <li class="ach-rarest-item">
                        <span class="ach-rarest-rank" aria-hidden="true"><?= $rarestIndex + 1 ?></span>
                        <span class="ach-icon" aria-hidden="true"><?= achievement_icon((string)$rarest['icon'], 18) ?></span>
                        <span class="ach-rarest-body">
                            <a class="ach-rarest-name" href="<?= e($rarestHref) ?>"><?= e((string)$rarest['name']) ?></a>
                            <span class="ach-rarest-meta"><?= e((string)$rarest['game_name']) ?><?= $rarestDate !== '' ? ' · ' . e($rarestDate) : '' ?></span>
                            <span class="ach-rarest-rarity">
                                <span class="ach-progress-bar" aria-hidden="true"><span style="width:<?= $rarityPct ?>%"></span></span>
                                <span class="ach-rarity"><?= e($rarityLine) ?> · <?= $rarityPct ?> %</span>
                                <?php if (!empty($rarest['rare'])): ?><span class="ach-rare-badge">Selten</span><?php endif; ?>
                            </span>
                        </span>
                    </li>
                    <?php endforeach; ?>
                </ol>
                <?php else: ?>
                <div class="empty-state ach-empty-small">
                    <p>Noch keine Erfolge freigeschaltet.</p>
                    <a class="btn btn-secondary btn-sm" href="<?= url($isOwn ? 'games.php' : 'profile.php?u=' . rawurlencode($profileUsername)) ?>"><?= $isOwn ? 'Spiele entdecken' : 'Zum Profil' ?></a>
                </div>
                <?php endif; ?>
            </section>

            <section class="card ach-friends" aria-labelledby="ach-friends-title">
                <div class="card-head">
                    <div>
                        <h2 id="ach-friends-title">Vergleich mit Freunden</h2>
                        <?php if ($friendComparison !== null): ?>
                        <p class="card-sub"><?= e($compareLede) ?></p>
                        <?php else: ?>
                        <p class="card-sub">Vergleiche deine Erfolge mit deinen Freunden.</p>
                        <?php endif; ?>
                    </div>
                    <?php if ($isOwn): ?>
                    <a class="card-link" href="<?= url('friends.php') ?>">Freunde verwalten <?= icon('arrow-right', 13) ?></a>
                    <?php endif; ?>
                </div>
                <?php if ($friendComparison !== null): ?>
                    <?php if ((int)$friendComparison['friend_count'] === 0): ?>
                    <div class="empty-state ach-empty-small">
                        <p>Noch keine Freunde zum Vergleichen. Füge Freunde hinzu, um euren Erfolgsstand zu sehen.</p>
                        <a class="btn btn-secondary btn-sm" href="<?= url('friends.php') ?>"><?= icon('users', 13) ?> Freunde finden</a>
                    </div>
                    <?php else: ?>
                    <p class="ach-compare-summary"><?= e((string)$compareSummary) ?></p>
                    <ol class="ach-compare-list">
                        <?php foreach ($friendComparison['rows'] as $compareRow):
                            $rowPct = max(0, min(100, (int)$compareRow['percent']));
                            $rowOwn = !empty($compareRow['is_own']);
                            $diff = (int)$compareRow['diff'];
                            $diffText = $rowOwn
                                ? 'Dein Stand'
                                : ($diff > 0 ? '+' . $diff . ' mehr als du' : ($diff < 0 ? abs($diff) . ' weniger als du' : 'Gleichstand'));
                        ?>
                        <li class="ach-compare-row<?= $rowOwn ? ' is-own' : '' ?>">
                            <span class="ach-compare-rank" aria-label="Platz <?= (int)$compareRow['rank'] ?>">#<?= (int)$compareRow['rank'] ?></span>
                            <span class="ach-compare-user">
                                <?= avatar_html(['username' => (string)$compareRow['username'], 'avatar' => (string)$compareRow['avatar']], 28) ?>
                                <span class="ach-compare-copy">
                                    <span class="ach-compare-name-line">
                                        <a href="<?= url('profile.php?u=' . rawurlencode((string)$compareRow['username'])) ?>"><strong><?= store_user_name_html($compareRow) ?></strong></a>
                                        <?= store_user_title_html($compareRow) ?>
                                        <?php if ($rowOwn): ?><span class="badge badge-ach">Du</span><?php endif; ?>
                                    </span>
                                    <span class="ach-compare-progress">
                                        <span class="ach-progress-bar" aria-hidden="true"><span style="width:<?= $rowPct ?>%"></span></span>
                                        <span class="ach-rarity"><?= (int)$compareRow['unlocked'] ?> von <?= (int)$friendComparison['total'] ?> · <?= $rowPct ?> %</span>
                                    </span>
                                </span>
                            </span>
                            <span class="ach-compare-diff<?= !$rowOwn && $diff > 0 ? ' is-ahead' : '' ?>"><?= e($diffText) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="ach-side-text">Auf deiner eigenen Erfolgsseite siehst du, wer von deinen Freunden mehr Erfolge hat und wie weit ihr auseinanderliegt.</p>
                    <a class="btn btn-secondary btn-sm" href="<?= url($me ? 'achievements.php' : 'login.php?redirect=' . urlencode('achievements.php')) ?>"><?= icon('users', 13) ?> <?= $me ? 'Zu meinen Erfolgen' : 'Anmelden und vergleichen' ?></a>
                <?php endif; ?>
            </section>
        </div>

        <section class="card ach-list-card" id="achievements" aria-labelledby="ach-list-title">
            <div class="card-head ach-list-head">
                <div>
                    <h2 id="ach-list-title">Alle Erfolge</h2>
                    <p class="card-sub"><?php
                        if ($hasFilter) {
                            echo $visibleCount . ' von ' . (int)$achOverview['total'] . ' Erfolgen passen zu den Filtern';
                        } elseif ($fSort !== 'default') {
                            echo 'Nach Spiel gruppiert – sortiert nach ' . e($sortLabels[$fSort] ?? '') . '.';
                        } else {
                            echo 'Nach Spiel gruppiert – tippe auf ein Spiel, um alle Erfolge zu sehen.';
                        }
                    ?></p>
                </div>
            </div>

            <?php if ($showAlertOnTop): ?>
            <div class="ach-alert-top"><?= $alerts ?></div>
            <?php endif; ?>
            <?php if ($targetAchievementId > 0 && !$targetVisible): ?>
            <div class="alert alert-info ach-target-hidden" role="status">
                <?= icon('info', 15) ?> Der gewählte Erfolg ist durch die Filter ausgeblendet.
                <a href="<?= e($resetUrl) ?>#erfolg-<?= (int)$targetAchievementId ?>">Filter zurücksetzen</a>
            </div>
            <?php endif; ?>

            <form class="ach-filters" method="get" action="<?= url('achievements.php') ?>" role="search" aria-label="Erfolge filtern">
                <?php if (!$isOwn): ?><input type="hidden" name="u" value="<?= e($profileUsername) ?>"><?php endif; ?>
                <label class="ach-filter-field ach-filter-search">
                    <span>Suche</span>
                    <span class="ach-search-wrap">
                        <?= icon('search', 14) ?>
                        <input class="input" type="search" name="q" value="<?= e($fQuery) ?>" placeholder="Erfolg suchen …" autocomplete="off">
                    </span>
                </label>
                <label class="ach-filter-field">
                    <span>Status</span>
                    <select class="input ach-filter-select" name="status">
                        <option value="all"<?= $fStatus === 'all' ? ' selected' : '' ?>>Alle</option>
                        <option value="unlocked"<?= $fStatus === 'unlocked' ? ' selected' : '' ?>>Freigeschaltet</option>
                        <option value="locked"<?= $fStatus === 'locked' ? ' selected' : '' ?>>Offen</option>
                        <option value="near"<?= $fStatus === 'near' ? ' selected' : '' ?>>Fast geschafft</option>
                    </select>
                </label>
                <label class="ach-filter-field">
                    <span>Spiel</span>
                    <select class="input ach-filter-select" name="game">
                        <option value="">Alle Spiele</option>
                        <?php foreach ($achOverview['groups'] as $groupKey => $group): ?>
                        <option value="<?= e((string)$groupKey) ?>"<?= $fGame === (string)$groupKey ? ' selected' : '' ?>><?= e((string)$group['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="ach-filter-field">
                    <span>Seltenheit</span>
                    <select class="input ach-filter-select" name="rarity">
                        <option value="all"<?= $fRarity === 'all' ? ' selected' : '' ?>>Alle</option>
                        <option value="rare"<?= $fRarity === 'rare' ? ' selected' : '' ?>>Selten</option>
                        <option value="common"<?= $fRarity === 'common' ? ' selected' : '' ?>>Nicht selten</option>
                    </select>
                </label>
                <label class="ach-filter-field">
                    <span>Sortierung</span>
                    <select class="input ach-filter-select" name="sort">
                        <option value="default"<?= $fSort === 'default' ? ' selected' : '' ?>>Standard</option>
                        <option value="rarest"<?= $fSort === 'rarest' ? ' selected' : '' ?>>Seltenste zuerst</option>
                        <option value="newest"<?= $fSort === 'newest' ? ' selected' : '' ?>>Neueste zuerst</option>
                        <option value="name"<?= $fSort === 'name' ? ' selected' : '' ?>>Name A–Z</option>
                    </select>
                </label>
                <div class="ach-filter-actions">
                    <button type="submit" class="btn btn-primary btn-sm"><?= icon('filter', 13) ?> Filtern</button>
                    <?php if ($hasActiveFilter): ?>
                    <a class="btn btn-ghost btn-sm" href="<?= e($resetUrl) ?>">Zurücksetzen</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($visibleCount === 0): ?>
            <div class="empty-state ach-empty">
                <p>Keine Erfolge passen zu den Filtern.</p>
                <a class="btn btn-secondary btn-sm" href="<?= e($resetUrl) ?>">Filter zurücksetzen</a>
            </div>
            <?php else: ?>
            <div class="ach-groups">
                <?php foreach ($visibleGroups as $groupKey => $visibleGroup):
                    $group = $visibleGroup['group'];
                    $groupItems = $visibleGroup['items'];
                    $gDone  = (int)$group['unlocked'];
                    $gTotal = (int)$group['total'];
                    $gPct   = $gTotal > 0 ? (int)round($gDone * 100 / $gTotal) : 0;
                    $gDoneAll = $gTotal > 0 && $gDone === $gTotal;
                    $groupOpen = $hasFilter || ($targetVisible && (string)$groupKey === (string)$targetGroupKey);
                ?>
                <details class="ach-group<?= $gDoneAll ? ' complete' : '' ?>"<?= $groupOpen ? ' open' : '' ?>>
                    <summary>
                        <span class="ach-group-icon" aria-hidden="true"><?= game_art((string)($group['game_key'] ?? 'default')) ?></span>
                        <span class="ach-group-name"><?= e((string)$group['name']) ?></span>
                        <span class="ach-group-count"><?= $gDone ?>/<?= $gTotal ?></span>
                        <?php if ($hasFilter): ?><span class="ach-group-hits"><?= count($groupItems) ?> Treffer</span><?php endif; ?>
                        <span class="ach-group-bar" aria-hidden="true"><span style="width:<?= $gPct ?>%"></span></span>
                        <span class="ach-group-state" aria-hidden="true"><?= $gDoneAll ? icon('check', 12) : '' ?></span>
                        <span class="ach-group-caret" aria-hidden="true">▾</span>
                    </summary>
                    <div class="ach-grid">
                        <?php foreach ($groupItems as $a):
                            $unlocked = !empty($a['unlocked']);
                            $achId = (int)$a['id'];
                            $isTarget = $targetAchievementId === $achId;
                            $achRewards = achievement_reward_catalog_items((string)$a['ach_key']);
                            $achRarity = $a['_rarity'];
                            $achTrophyPos = (int)($trophyShowcaseMap[$achId] ?? 0);
                            $achIcon = trim((string)($a['icon'] ?? ''));
                            $achProgress = $a['_progress'];
                            $achProgressHtml = (string)$a['_progress_html'];
                            $achNear = !empty($a['_near']);
                            $achDate = $unlocked && isset($unlockedMap[$achId]) ? date('d.m.Y', strtotime((string)$unlockedMap[$achId])) : '';
                            $achTitle = $unlocked
                                ? 'Freigeschaltet' . ($achDate !== '' ? ' am ' . $achDate : '')
                                : ($achProgressHtml !== '' ? ($achNear ? 'Fast geschafft' : 'Noch gesperrt') . ' · ' . (string)$achProgress['text'] : 'Noch gesperrt');
                        ?>
                        <div class="ach-card <?= $unlocked ? '' : 'locked' ?><?= $achNear ? ' is-near' : '' ?><?= $isTarget ? ' is-target' : '' ?>" id="erfolg-<?= $achId ?>"<?= $isTarget ? ' tabindex="-1"' : '' ?> title="<?= e($achTitle) ?>">
                            <div class="ach-icon" aria-hidden="true"><?= $achIcon !== '' ? achievement_icon($achIcon, 18) : ($unlocked ? icon('trophy', 18) : icon('lock', 16)) ?></div>
                            <div class="ach-body">
                                <?php if ($showAlertInTarget && $isTarget): ?><?= $alerts ?><?php endif; ?>
                                <h4><?= e((string)$a['name']) ?></h4>
                                <p><?= e((string)$a['description']) ?></p>
                                <?= $achProgressHtml ?>
                                <div class="ach-meta">
                                    <span class="ach-xp"><?= $unlocked ? 'geschafft' : '+' . (int)$a['xp_reward'] . ' XP' ?></span>
                                    <?php if ($achRarity['text'] !== ''): ?><span class="ach-rarity">· <?= e($achRarity['text']) ?></span><?php endif; ?>
                                    <?php if ($achRarity['rare']): ?><span class="ach-rare-badge">Selten</span><?php endif; ?>
                                </div>
                                <?php foreach ($achRewards as $achReward):
                                    $achRewardKey = (string)($achReward['key'] ?? '');
                                    if ($achRewardKey === '') continue;
                                    $achRewardHref = store_earned_cosmetic_href($achReward);
                                    if ($achRewardHref === null) continue;
                                ?>
                                <a class="ach-reward" href="<?= e($achRewardHref) ?>" title="Kosmetik-Belohnung im Shop ansehen"><?= icon('spark', 10) ?> <?= e((string)($achReward['name'] ?? $achRewardKey)) ?></a>
                                <?php endforeach; ?>
                                <?php if ($canPick && $unlocked): ?>
                                <div class="ach-vitrine-actions">
                                    <?php if ($achTrophyPos > 0): ?>
                                    <span class="ach-vitrine-state"><?= icon('trophy', 11) ?> Platz <?= $achTrophyPos ?> in der Vitrine</span>
                                    <form method="post" action="<?= url('profile.php') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="trophy_pick">
                                        <input type="hidden" name="achievement_id" value="<?= $achId ?>">
                                        <input type="hidden" name="op" value="remove">
                                        <button type="submit" class="btn btn-ghost btn-sm" aria-label="<?= e((string)$a['name']) ?> aus der Vitrine entfernen">Aus Vitrine entfernen</button>
                                    </form>
                                    <?php else: ?>
                                    <form method="post" action="<?= url('profile.php') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="trophy_pick">
                                        <input type="hidden" name="achievement_id" value="<?= $achId ?>">
                                        <input type="hidden" name="op" value="add">
                                        <button type="submit" class="btn btn-ghost btn-sm" aria-label="<?= e((string)$a['name']) ?> in die Vitrine legen"<?= $trophyShowcaseFull ? ' disabled title="' . e($trophyFullTitle) . '"' : '' ?>><?= icon('trophy', 12) ?> In die Vitrine</button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </section>
    </div>
</main>

<?php if ($targetVisible): ?>
<script>
(function () {
    var target = document.getElementById('erfolg-<?= (int)$targetAchievementId ?>');
    if (target) target.focus({ preventScroll: true });
})();
</script>
<?php endif; ?>

<?php page_footer(); ?>
