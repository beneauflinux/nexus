<?php
require_once __DIR__ . '/includes/init.php';

$me = current_user();
$param = trim($_GET['u'] ?? '');

// ---- Wen zeigen wir? ----
if ($param !== '') {
    $profile = db_row(
        // LEFT JOIN: Konten ohne user_stats-Zeile (z. B. von Hand angelegte) sind
        // trotzdem vorhanden und werden mit Startwerten angezeigt.
        'SELECT u.id, u.username, u.avatar, u.created_at, u.last_seen,
                COALESCE(s.total_points, 0) AS total_points,
                COALESCE(s.points_spent, 0) AS points_spent,
                COALESCE(s.total_xp, 0)     AS total_xp,
                COALESCE(s.level, 1)        AS level,
                COALESCE(s.games_played, 0) AS games_played,
                COALESCE(s.wins, 0)         AS wins,
                COALESCE(s.losses, 0)       AS losses,
                COALESCE(s.draws, 0)        AS draws
           FROM users u LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE u.username = ? AND u.is_active = 1',
        [$param]
    );
    if (!$profile) {
        page_header(['title' => 'Profil nicht gefunden – ' . APP_NAME]);
        echo '<main><div class="container section card center"><h1>😠 Profil nicht gefunden</h1>
              <p class="text-muted">Der Spieler "' . e($param) . '" existiert nicht.</p>
              <a class="btn btn-primary" href="' . url('leaderboard.php') . '">Zum Leaderboard</a></div></main>';
        page_footer();
        exit;
    }
} elseif ($me) {
    $profile = $me;
} else {
    redirect('login.php?redirect=' . urlencode('profile.php'));
}

$isOwn = $me && (int)$me['id'] === (int)$profile['id'];
$profile['cosmetics'] = store_equipped((int)$profile['id']);

// ---- Eigene Bearbeitung: Avatar, Benutzername & Passwort ----
$notice = $error = '';
$usernameDraft = '';
$newsletterMailFailed = false;

// Erfolgsmeldung nach einer Benutzername-Änderung: Der Redirect lädt den
// Header mit dem neuen Namen neu, statt die alte current_user()-Kopie zu zeigen.
$flash = $_SESSION['profile_flash'] ?? null;
if (is_array($flash)) {
    unset($_SESSION['profile_flash']);
    if (($flash['type'] ?? '') === 'success') $notice = (string)($flash['message'] ?? '');
    else $error = (string)($flash['message'] ?? '');
}

if ($isOwn && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'avatar') {
        $preset = $_POST['preset'] ?? '';
        if (store_avatar_allowed((int)$me['id'], (string)$preset)) {
            $avatarItem = store_avatar_item_for_value((string)$preset);
            $saved = true;
            if ($avatarItem !== null) {
                $equipResult = store_equip_cosmetic($me, (string)$avatarItem['key']);
                $saved = !empty($equipResult['ok']);
                if (!$saved) $error = (string)($equipResult['error'] ?? 'Profilbild konnte nicht gespeichert werden.');
            } else {
                dbq('UPDATE users SET avatar = ? WHERE id = ?', [$preset, $me['id']]);
                dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_color"', [$me['id']]);
            }
            if ($saved) {
                $notice = 'Profilbild aktualisiert.';
                // Profil-Daten neu laden
                $profile['avatar'] = $preset;
                $me['avatar'] = $preset;
            }
        } else {
            $error = 'Diese Profilbild-Farbe besitzt du noch nicht.';
        }
    } elseif ($action === 'showcase') {
        $result = store_set_showcase_game((int)$me['id'], (int)($_POST['game_id'] ?? 0));
        if (!empty($result['ok'])) {
            $notice = (string)($result['message'] ?? 'Lieblingsspiel gespeichert.');
        } else {
            $error = (string)($result['error'] ?? 'Lieblingsspiel konnte nicht gespeichert werden.');
        }
    } elseif ($action === 'username') {
        $result = account_change_username(
            (int)$me['id'],
            (string)($_POST['new_username'] ?? ''),
            (string)($_POST['current_password'] ?? '')
        );
        if (!empty($result['ok'])) {
            $_SESSION['profile_flash'] = [
                'type' => 'success',
                'message' => (string)($result['message'] ?? 'Benutzername geändert.'),
            ];
            redirect('profile.php#username');
        }
        $error = (string)($result['message'] ?? 'Der Benutzername konnte nicht geändert werden.');
        $usernameDraft = trim((string)($_POST['new_username'] ?? ''));
    } elseif ($action === 'password') {
        $current = $_POST['current_password'] ?? '';
        $new = $_POST['new_password'] ?? '';
        $new2 = $_POST['new_password_confirm'] ?? '';
        $row = db_row('SELECT password_hash FROM users WHERE id = ?', [$me['id']]);

        if (!$row || !password_verify($current, $row['password_hash'])) {
            $error = 'Das aktuelle Passwort ist falsch.';
        } elseif (strlen($new) < 8) {
            $error = 'Das neue Passwort muss mindestens 8 Zeichen lang sein.';
        } elseif ($new !== $new2) {
            $error = 'Die neuen Passwörter stimmen nicht überein.';
        } else {
            dbq('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            $notice = 'Passwort erfolgreich geändert.';
        }
    } elseif ($action === 'email') {
        $result = account_change_email(
            (int)$me['id'],
            (string)($_POST['new_email'] ?? ''),
            (string)($_POST['current_password'] ?? '')
        );
        if ($result['ok']) {
            $me['email'] = (string)($result['email'] ?? '');
            $profile['email'] = $me['email'];
            $notice = $result['message'];
        } else {
            $error = $result['message'];
        }
    } elseif ($action === 'delete_account') {
        // Löschung auf eigenen Wunsch: sofort und endgültig, ohne Frist.
        $current = $_POST['current_password'] ?? '';
        $confirm = trim((string)($_POST['confirm'] ?? ''));
        $row = db_row('SELECT password_hash FROM users WHERE id = ?', [$me['id']]);

        if (!$row || !password_verify($current, $row['password_hash'])) {
            $error = 'Das Passwort ist falsch – das Konto wurde nicht gelöscht.';
        } elseif (mb_strtoupper($confirm) !== 'LÖSCHEN') {
            $error = 'Bitte tippe zur Bestätigung LÖSCHEN in das Feld.';
        } else {
            $uid = (int)$me['id'];
            $username = mb_strtolower((string)$me['username']);
            $email = mb_strtolower((string)($me['email'] ?? ''));
            // Erst abmelden (Session + Remember-Me-Token), dann alle Daten löschen.
            logout_user();
            // Räume, in denen der Account nur Gast war, verschwinden nicht per CASCADE:
            // Sie gehörten dem Gegner und würden dort eine aktive Partie mit dem
            // gelöschten Namen im Spielzustand hinterlassen. Deshalb vorher mit löschen.
            dbq('DELETE FROM game_rooms WHERE id IN (SELECT room_id FROM game_participants WHERE user_id = ?)', [$uid]);
            dbq('DELETE FROM users WHERE id = ?', [$uid]);
            // Login-Versuche hängen am getippten Namen (auch E-Mail, jede Schreibweise).
            dbq('DELETE FROM login_attempts WHERE LOWER(username) IN (?, ?)', [$username, $email]);
            error_log('[GamingPlatform] Konto auf eigenen Wunsch gelöscht (user_id ' . $uid . ')');
            redirect('login.php?deleted=1');
        }
    } elseif ($action === 'analytics') {
        if (!consent_schema_ready()) {
            $error = 'Die Datenbank-Migration für Einwilligungen fehlt. Bitte den Administrator informieren.';
        } else {
            $enabled = !empty($_POST['analytics_consent']) ? 1 : 0;
            dbq(
                'UPDATE users SET analytics_consent = ?, analytics_consent_at = CASE WHEN ? = 1 THEN NOW() ELSE NULL END
                  WHERE id = ?',
                [$enabled, $enabled, $me['id']]
            );
            if (!$enabled && analytics_schema_ready()) {
                // Widerruf: noch nicht aggregierte Rohdaten sofort entfernen.
                dbq('DELETE FROM analytics_pageviews WHERE user_id = ?', [$me['id']]);
            }
            $profile['analytics_consent'] = $enabled;
            $me['analytics_consent'] = $enabled;
            $notice = $enabled
                ? 'Analyse-Tracking aktiviert. Vielen Dank – du hilfst uns, die Seite zu verbessern.'
                : 'Analyse-Tracking deaktiviert. Es werden keine Nutzungsdaten mehr erfasst.';
        }
    } elseif ($action === 'newsletter') {
        if (!newsletter_schema_ready()) {
            $error = 'Die Newsletter-Migration fehlt. Bitte den Administrator informieren.';
        } elseif (($_POST['newsletter_action'] ?? '') === 'unsubscribe') {
            if (newsletter_unsubscribe_user((int)$me['id'])) {
                $notice = 'Du hast den Newsletter abbestellt. Du erhältst keine Newsletter-Mails mehr.';
            } else {
                $error = 'Die Abmeldung konnte nicht gespeichert werden. Bitte versuche es später erneut.';
            }
        } else {
            $result = newsletter_subscribe((int)$me['id'], (string)($_SERVER['REMOTE_ADDR'] ?? ''));
            if ($result['ok']) {
                $notice = $result['message'];
            } else {
                $error = $result['message'];
                $newsletterMailFailed = ($result['status'] ?? '') === 'error';
            }
        }
    }
}

// ---- Newsletter-Status für das eigene Profil ----
$newsletter = $isOwn ? newsletter_subscriber((int)$me['id']) : null;

// ---- Daten für das Profil ----
[$lvl, $xpIn, $xpNeed, $xpPct] = level_from_xp((int)$profile['total_xp']);
$rank = 1 + (int)db_val('SELECT COUNT(*) FROM user_stats WHERE total_points > ?', [(int)$profile['total_points']]);

// Bestwerte pro Spiel
$games = dbq('SELECT * FROM games WHERE is_active = 1 ORDER BY sort_order')->fetchAll();

// Lieblingsspiel-Pin: eigene Auswahl, sonst automatisch das meistgespielte Spiel.
$showcaseEquipped = ($profile['cosmetics']['showcase'] ?? '') === 'showcase_pin';
$showcaseGame = null;
$showcaseGameId = 0;
if ($showcaseEquipped) {
    $showcaseGame = store_showcase_game((int)$profile['id']);
    if ($isOwn) $showcaseGameId = store_showcase_game_id((int)$profile['id']);
}

$usernameChange = $isOwn ? account_username_change_state((int)$me['id']) : null;
$usernameBalance = $isOwn ? user_points_balance((int)$me['id']) : 0;

$bests = [];
foreach ($games as $g) {
    $assistFilter = $g['game_key'] === 'sudoku' ? ' AND assisted = 0' : '';
    if ($g['score_mode'] === 'sum') {
        $val = db_val('SELECT COALESCE(SUM(points_earned), 0) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter, [$profile['id'], $g['id']]);
    } elseif ($g['score_direction'] === 'asc') {
        $val = db_val('SELECT MIN(score_value) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter, [$profile['id'], $g['id']]);
    } else {
        $val = db_val('SELECT MAX(score_value) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter, [$profile['id'], $g['id']]);
    }
    if ($val !== null) {
        $bests[$g['id']] = [
            'game' => $g,
            'value' => $g['game_key'] === 'sudoku' ? format_time((int)$val) : nf($val),
            'rounds' => (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND game_id = ?', [$profile['id'], $g['id']]),
        ];
    }
}

// Achievements
$allAch = dbq('SELECT * FROM achievements ORDER BY sort_order, id')->fetchAll();
$unlockedMap = [];
$rows = dbq('SELECT achievement_id, unlocked_at FROM user_achievements WHERE user_id = ?', [$profile['id']])->fetchAll();
foreach ($rows as $r) $unlockedMap[(int)$r['achievement_id']] = $r['unlocked_at'];

// Letzte Partien
$recentGames = dbq(
    'SELECT g.name, g.game_key, g.cover_key, gs.difficulty, gs.score_value, gs.won, gs.assisted, gs.created_at, g.score_label, g.score_direction
       FROM game_scores gs JOIN games g ON g.id = gs.game_id
      WHERE gs.user_id = ?
      ORDER BY gs.created_at DESC
      LIMIT 10',
    [$profile['id']]
)->fetchAll();

// Freundschaftsstatus (für Profil anderer Spieler)
$relation = 'none';
$friendRelId = (int)$profile['id'];
if ($me && !$isOwn) {
    $rel = db_row(
        'SELECT user_id_a, user_id_b, status FROM friendships
          WHERE (user_id_a = ? AND user_id_b = ?) OR (user_id_a = ? AND user_id_b = ?)',
        [$me['id'], $friendRelId, $friendRelId, $me['id']]
    );
    if ($rel) {
        if ($rel['status'] === 'accepted') $relation = 'friends';
        elseif ($rel['status'] === 'pending') $relation = ((int)$rel['user_id_a'] === (int)$me['id']) ? 'outgoing' : 'incoming';
    }
}

page_header(['title' => e($profile['username']) . ' – Profil | ' . APP_NAME, 'nav' => 'profile']);
?>

<main>
    <div class="container section">

        <?php if ($notice): ?><div class="alert alert-success">✔ <?= e($notice) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error">⚠ <?= e($error) ?></div><?php endif; ?>

        <!-- Profil-Kopf -->
        <div class="card mb-3">
            <?php
            $themeClass = store_cosmetic_class((string)($profile['cosmetics']['profile_theme'] ?? ''));
            $nameEffect = store_cosmetic_class((string)($profile['cosmetics']['name_effect'] ?? ''));
            $profileTitle = store_title_text((string)($profile['cosmetics']['title'] ?? ''));
            ?>
            <div class="profile-head <?= e($themeClass) ?>">
                <?= avatar_html($profile, 88) ?>
                <div class="ph-info">
                    <h1 class="flex items-center gap-1">
                        <span class="<?= e($nameEffect) ?>"><?= e($profile['username']) ?></span>
                        <?php if (!$isOwn): ?>
                        <span class="online-dot <?= is_online($profile['last_seen']) ? '' : 'offline' ?>" title="<?= is_online($profile['last_seen']) ? 'Online' : 'Offline · ' . time_ago($profile['last_seen']) ?>"></span>
                        <?php endif; ?>
                    </h1>
                    <?php if ($profileTitle !== ''): ?>
                    <span class="profile-title"><?= e($profileTitle) ?></span>
                    <?php endif; ?>
                    <?php if ($showcaseEquipped): ?>
                    <div class="profile-pin-row">
                        <a class="profile-pin" href="<?= e($showcaseGame ? game_url((string)$showcaseGame['game_key']) : url('games.php')) ?>">
                            📌 <?= e($showcaseGame['name'] ?? 'Lieblingsspiel') ?>
                        </a>
                        <?php if ($isOwn): ?>
                        <form class="profile-pin-form" method="post" action="<?= url('profile.php') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="showcase">
                            <select name="game_id" id="showcase-game" aria-label="Lieblingsspiel wählen">
                                <option value="0" <?= $showcaseGameId === 0 ? 'selected' : '' ?>>Automatisch: meistgespielt</option>
                                <?php foreach ($games as $pickGame): ?>
                                <option value="<?= (int)$pickGame['id'] ?>" <?= $showcaseGameId === (int)$pickGame['id'] ? 'selected' : '' ?>><?= e($pickGame['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-ghost btn-sm">Speichern</button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <p class="ph-meta">
                        Level <?= (int)$profile['level'] ?> ·
                        Rang <strong style="color:var(--accent-2)">#<?= nf($rank) ?></strong> ·
                        Mitglied seit <?= date('d.m.Y', strtotime($profile['created_at'])) ?>
                        <?php if (!$isOwn): ?> · <?= is_online($profile['last_seen']) ? '🟢 online' : 'zuletzt online ' . time_ago($profile['last_seen']) ?><?php endif; ?>
                    </p>
                    <div class="progress mt-1" style="max-width:420px;">
                        <div class="bar" style="width:<?= $xpPct ?>%"></div>
                    </div>
                    <div class="text-muted mt-1" style="font-size:.83rem;"><?= nf($xpIn) ?> / <?= nf($xpNeed) ?> XP bis Level <?= $lvl + 1 ?></div>
                </div>
                <?php if (!$isOwn && $me): ?>
                <div id="friend-action-box">
                    <?php if ($relation === 'friends'): ?>
                        <button class="btn btn-success" disabled>✔ Freunde</button>
                        <button class="btn btn-primary" id="btn-challenge" data-uid="<?= (int)$profile['id'] ?>" title="Zu Tic-Tac-Toe 1v1 herausfordern">🎮 Tic-Tac-Toe</button>
                    <?php elseif ($relation === 'outgoing'): ?>
                        <button class="btn btn-ghost" disabled>Anfrage gesendet ⏳</button>
                    <?php elseif ($relation === 'incoming'): ?>
                        <a class="btn btn-secondary" href="<?= url('friends.php') ?>">Anfrage beantworten →</a>
                    <?php else: ?>
                        <button class="btn btn-primary" id="btn-add-friend" data-uid="<?= (int)$profile['id'] ?>">+ Freund hinzufügen</button>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Statistik -->
        <div class="stats-grid mb-3">
            <div class="stat-card"><span class="stat-icon">💠</span><span class="stat-value"><?= nf($profile['total_points']) ?></span><span class="stat-label">Punkte</span></div>
            <div class="stat-card"><span class="stat-icon">🛍️</span><span class="stat-value"><?= nf(max(0, (int)$profile['total_points'] - (int)$profile['points_spent'])) ?></span><span class="stat-label">Verfügbar</span></div>
            <div class="stat-card"><span class="stat-icon">🎯</span><span class="stat-value"><?= nf($profile['games_played']) ?></span><span class="stat-label">Partien</span></div>
            <div class="stat-card"><span class="stat-icon">🥇</span><span class="stat-value"><?= nf($profile['wins']) ?></span><span class="stat-label">Siege</span></div>
            <div class="stat-card"><span class="stat-icon">📉</span><span class="stat-value"><?= nf($profile['losses']) ?></span><span class="stat-label">Niederlagen</span></div>
            <div class="stat-card"><span class="stat-icon">🤝</span><span class="stat-value"><?= nf($profile['draws']) ?></span><span class="stat-label">Unentschieden</span></div>
            <div class="stat-card"><span class="stat-icon">🏆</span><span class="stat-value"><?= count($unlockedMap) ?>/<?= count($allAch) ?></span><span class="stat-label">Achievements</span></div>
        </div>

        <!-- Schach-Elo -->
        <?php $chessElo = chess_ratings_public((int)$profile['id']); ?>
        <div class="card mb-3">
            <h3 style="margin-bottom:14px;">♟️ Schach-Elo <span class="text-muted" style="font-size:.8rem; font-weight:500;">Bullet · Blitz · Schnellschach</span></h3>
            <div class="chess-elo-row">
                <?php foreach ([['bullet', 'Bullet'], ['blitz', 'Blitz'], ['rapid', 'Schnellschach']] as [$eloKey, $eloLabel]): ?>
                <div class="chess-elo-item">
                    <span><?= e($eloLabel) ?></span>
                    <strong><?= $chessElo['provisional'] ? '–' : (int)$chessElo[$eloKey] ?></strong>
                    <small><?= (int)$chessElo['games'][$eloKey] === 1 ? '1 Partie' : (int)$chessElo['games'][$eloKey] . ' Partien' ?></small>
                </div>
                <?php endforeach; ?>
                <div class="chess-elo-item total">
                    <span>Gesamt</span>
                    <strong><?= $chessElo['provisional'] ? '–' : (int)$chessElo['overall'] ?></strong>
                    <small>Durchschnitt</small>
                </div>
            </div>
        </div>

        <div class="grid-2">
            <div>
                <!-- Bestleistungen -->
                <div class="card mb-3">
                    <h3 style="margin-bottom:14px;">🏅 Persönliche Bestleistungen</h3>
                    <?php if ($bests): ?>
                    <div class="table-scroll">
                    <table class="lb-table">
                        <tbody>
                        <?php foreach ($bests as $b): ?>
                            <tr>
                                <td style="width:52px;"><span style="font-size:1.5rem;"><?= game_icon($b['game']['cover_key']) ?></span></td>
                                <td><a href="<?= game_url($b['game']['game_key']) ?>"><strong><?= e($b['game']['name']) ?></strong></a><br>
                                    <span class="text-muted" style="font-size:.8rem;"><?= (int)$b['rounds'] ?> Partien · <?= e($b['game']['score_label']) ?></span></td>
                                <td style="text-align:right;"><strong style="color:var(--accent-2); font-size:1.05rem;"><?= $b['value'] ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Partien gespielt.</p>
                    <?php endif; ?>
                </div>

                <!-- Letzte Partien -->
                <div class="card">
                    <h3 style="margin-bottom:14px;">⏱️ Letzte Partien</h3>
                    <?php if ($recentGames): ?>
                    <div class="table-scroll">
                    <table class="lb-table">
                        <tbody>
                        <?php foreach ($recentGames as $g): ?>
                            <tr>
                                <td style="width:44px;"><span style="font-size:1.25rem;"><?= game_icon($g['cover_key']) ?></span></td>
                                <td>
                                    <strong><?= e($g['name']) ?></strong>
                                    <span class="badge badge-<?= e($g['difficulty']) ?>" style="margin-left:6px;"><?= e(difficulty_label($g['difficulty'])) ?></span><br>
                                    <?php if (!empty($g['assisted'])): ?><span class="badge badge-ach" title="Mit gekauften Tipps gespielt">💡 Tipp</span><br><?php endif; ?>
                                    <span class="text-muted" style="font-size:.8rem;"><?= time_ago($g['created_at']) ?></span>
                                </td>
                                <td style="text-align:right;">
                                    <strong><?= $g['game_key'] === 'sudoku' ? format_time((int)$g['score_value']) : nf($g['score_value']) ?></strong><br>
                                    <span class="text-success" style="font-size:.8rem;"><?= $g['won'] ? '✔ gewonnen' : '' ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Partien gespielt.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <!-- Achievements -->
                <?php $achOverview = achievement_overview((int)$profile['id']); ?>
                <div class="card mb-3">
                    <h3 style="margin-bottom:6px;">🏆 Achievements (<?= (int)$achOverview['unlocked'] ?>/<?= (int)$achOverview['total'] ?>)</h3>
                    <p class="text-muted" style="font-size:.82rem; margin:0 0 14px;">
                        Nach Spiel gruppiert – tippe auf ein Spiel, um alle Erfolge und die noch fehlenden zu sehen.
                    </p>
                    <div class="ach-groups">
                        <?php foreach ($achOverview['groups'] as $group):
                            $gDone  = (int)$group['unlocked'];
                            $gTotal = (int)$group['total'];
                            $gPct   = $gTotal > 0 ? (int)round($gDone * 100 / $gTotal) : 0;
                            $gDoneAll = $gDone === $gTotal;
                        ?>
                        <details class="ach-group<?= $gDoneAll ? ' complete' : '' ?>">
                            <summary>
                                <span class="ach-group-icon" aria-hidden="true"><?= $group['icon'] ?></span>
                                <span class="ach-group-name"><?= e($group['name']) ?></span>
                                <span class="ach-group-count"><?= $gDone ?>/<?= $gTotal ?></span>
                                <span class="ach-group-bar" aria-hidden="true"><span style="width:<?= $gPct ?>%"></span></span>
                                <span class="ach-group-state" aria-hidden="true"><?= $gDoneAll ? '✔' : '' ?></span>
                                <span class="ach-group-caret" aria-hidden="true">▾</span>
                            </summary>
                            <div class="ach-grid">
                                <?php foreach ($group['items'] as $a): $unlocked = !empty($a['unlocked']); ?>
                                <div class="ach-card <?= $unlocked ? '' : 'locked' ?>" title="<?= $unlocked ? 'Freigeschaltet am ' . date('d.m.Y', strtotime($unlockedMap[(int)$a['id']])) : 'Noch gesperrt' ?>">
                                    <div class="ach-icon"><?= $unlocked ? $a['icon'] : '🔒' ?></div>
                                    <div>
                                        <h4><?= e($a['name']) ?></h4>
                                        <p><?= e($a['description']) ?></p>
                                        <span class="ach-xp"><?= $unlocked ? '✔ geschafft' : '+' . (int)$a['xp_reward'] . ' XP' ?></span>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if ($isOwn): ?>
                <!-- Eigene Einstellungen -->
                <div class="card mb-3">
                    <div class="flex items-center gap-1" style="justify-content:space-between; flex-wrap:wrap; margin-bottom:14px;">
                        <h3 style="margin:0;">🎨 Profilbild wählen</h3>
                        <a class="btn btn-secondary btn-sm" href="<?= url('shop.php') ?>">Punkte-Shop</a>
                    </div>
                    <form method="post" action="<?= url('profile.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="avatar">
                        <div class="flex gap-1 flex-wrap">
                            <?php foreach (store_available_avatars((int)$profile['id']) as $p):
                                $pv = $profile; $pv['avatar'] = $p; ?>
                            <label style="cursor:pointer; position:relative;">
                                <input type="radio" name="preset" value="<?= e($p) ?>" <?= $profile['avatar'] === $p ? 'checked' : '' ?> style="position:absolute; opacity:0; inset:0; cursor:pointer;">
                                <?= avatar_html($pv, 46) ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm mt-2">Speichern</button>
                    </form>
                </div>

                <div class="card mb-3" id="username">
                    <div class="flex items-center gap-1" style="justify-content:space-between; flex-wrap:wrap; margin-bottom:14px;">
                        <h3 style="margin:0;">✏️ Benutzername</h3>
                        <?php if (!empty($usernameChange['ready'])): ?>
                            <span class="badge <?= $usernameChange['free'] ? 'badge-level' : 'badge-cat' ?>">
                                <?= $usernameChange['free'] ? '1 Änderung kostenlos' : 'kostenpflichtig' ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Aktuell: <strong><?= e($me['username']) ?></strong>
                    </p>

                    <?php if (empty($usernameChange['ready'])): ?>
                        <div class="alert alert-warning" style="margin-bottom:0;">
                            Die Benutzername-Änderung ist noch nicht verfügbar, weil die Datenbank-Migration fehlt.
                            Bitte den Administrator informieren.
                        </div>
                    <?php else: ?>
                        <p class="text-muted" style="font-size:.85rem;">
                            <?php if ($usernameChange['free']): ?>
                                Deine erste Änderung ist <strong>kostenlos</strong>. Danach kostet jede weitere
                                Änderung <strong><?= nf($usernameChange['price']) ?> Punkte</strong>.
                            <?php else: ?>
                                Deine kostenlose Änderung ist verbraucht. Jede weitere Änderung kostet
                                <strong><?= nf($usernameChange['price']) ?> Punkte</strong>.
                                Verfügbar: <strong><?= nf($usernameBalance) ?> Punkte</strong>.
                            <?php endif; ?>
                        </p>
                        <?php if (!$usernameChange['free'] && $usernameBalance < $usernameChange['price']): ?>
                            <div class="alert alert-warning" style="margin-bottom:14px;">
                                Dir fehlen <strong><?= nf($usernameChange['price'] - $usernameBalance) ?> Punkte</strong>
                                für die nächste Änderung. Sammle zuerst weitere Punkte.
                            </div>
                        <?php endif; ?>

                        <form method="post" action="<?= url('profile.php') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="username">
                            <div class="field">
                                <label for="username-new">Neuer Benutzername</label>
                                <input class="input" type="text" id="username-new" name="new_username"
                                       maxlength="20" pattern="[A-Za-z0-9_]{3,20}" required
                                       value="<?= e($usernameDraft) ?>" autocomplete="username"
                                       placeholder="z. B. PixelHunter">
                                <div class="form-hint">3–20 Zeichen, nur Buchstaben, Zahlen und _</div>
                            </div>
                            <div class="field">
                                <label for="username-current-password">Aktuelles Passwort</label>
                                <input class="input" type="password" id="username-current-password"
                                       name="current_password" required autocomplete="current-password">
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm">
                                <?= $usernameChange['free']
                                    ? 'Kostenlos ändern'
                                    : 'Für ' . nf($usernameChange['price']) . ' Punkte ändern' ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>

                <?php if (consent_schema_ready()): ?>
                <div class="card mb-3">
                    <h3 style="margin-bottom:14px;">🛡️ Daten &amp; Privatsphäre</h3>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Geburtsdatum: <strong><?= !empty($profile['birthdate']) ? e(date('d.m.Y', strtotime($profile['birthdate']))) : '–' ?></strong>
                        <?php if (!empty($profile['birthdate'])): ?>· Volljährigkeit bestätigt<?php endif; ?>
                    </p>
                    <form method="post" action="<?= url('profile.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="analytics">
                        <label class="checkbox-row consent-check" style="margin-bottom:12px;">
                            <input type="checkbox" name="analytics_consent" value="1" <?= !empty($profile['analytics_consent']) ? 'checked' : '' ?>>
                            <span><strong>Analyse-Tracking erlauben</strong> (freiwillig): anonyme Seitenaufrufe, Gerät, Browser, Bildschirmgröße und grobe Region. Keine Werbung, keine Weitergabe an Dritte. Jederzeit widerrufbar.</span>
                        </label>
                        <button type="submit" class="btn btn-secondary btn-sm">Einstellung speichern</button>
                        <a class="btn btn-ghost btn-sm" href="<?= url('datenschutz.php') ?>">Datenschutz</a>
                    </form>
                </div>
                <?php endif; ?>

                <div class="card mb-3" id="email">
                    <h3 style="margin-bottom:14px;">📧 E-Mail-Adresse</h3>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Aktuell: <strong><?= e($me['email']) ?></strong>
                    </p>
                    <div class="alert alert-warning" style="margin-bottom:14px;">
                        <strong>⚠ Wichtig beim Ändern:</strong>
                        Ein bestehendes Newsletter-Abo wird beendet und die alte Adresse aus dem Newsletter entfernt.
                        Du musst dich danach mit der neuen Adresse neu für den Newsletter anmelden.
                    </div>
                    <form method="post" action="<?= url('profile.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="email">
                        <div class="field">
                            <label for="email-new">Neue E-Mail-Adresse</label>
                            <input class="input" type="email" id="email-new" name="new_email"
                                   maxlength="190" required autocomplete="email">
                        </div>
                        <div class="field">
                            <label for="email-current-password">Aktuelles Passwort</label>
                            <input class="input" type="password" id="email-current-password"
                                   name="current_password" required autocomplete="current-password">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">E-Mail-Adresse ändern</button>
                    </form>
                </div>

                <?php if (newsletter_schema_ready()): ?>
                <div class="card mb-3" id="newsletter">
                    <div class="flex items-center gap-1" style="justify-content:space-between; flex-wrap:wrap; margin-bottom:8px;">
                        <h3 style="margin:0;">📬 Newsletter</h3>
                        <?php if ($newsletter && $newsletter['status'] === 'active'): ?>
                            <span class="badge badge-level">✓ Aktiv</span>
                        <?php elseif ($newsletter && $newsletter['status'] === 'pending'): ?>
                            <span class="badge">⏳ Wartet auf Bestätigung</span>
                        <?php else: ?>
                            <span class="badge">Nicht abonniert</span>
                        <?php endif; ?>
                    </div>

                    <?php if ($newsletter && $newsletter['status'] === 'active'): ?>
                        <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                            Du bist mit <strong><?= e($newsletter['email']) ?></strong> für den Newsletter angemeldet.
                            Du bekommst gelegentlich Neuigkeiten, neue Spiele und Aktionen per E-Mail.
                            Jede Mail enthält unten einen Abbestelllink.
                        </p>
                        <form method="post" action="<?= url('profile.php') ?>" onsubmit="return confirm('Newsletter wirklich abbestellen?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="newsletter">
                            <input type="hidden" name="newsletter_action" value="unsubscribe">
                            <button type="submit" class="btn btn-ghost btn-sm">Newsletter abbestellen</button>
                        </form>
                    <?php elseif ($newsletter && $newsletter['status'] === 'pending'): ?>
                        <?php if ($newsletterMailFailed): ?>
                        <div class="alert alert-error" style="margin-bottom:12px;">
                            <strong>Die Bestätigungsmail konnte nicht versendet werden.</strong>
                            Deine Anmeldung ist gespeichert, aber noch nicht aktiv. Bitte prüfe die Mailkonfiguration
                            oder versuche es später erneut.
                        </div>
                        <?php else: ?>
                        <div class="alert alert-success" style="margin-bottom:12px;">
                            Fast geschafft: Wir haben dir eine Bestätigungsmail an <strong><?= e($newsletter['email']) ?></strong> geschickt.
                            <strong>Erst nach dem Klick auf den Link bist du angemeldet.</strong>
                            Prüfe auch den Spam-Ordner.
                        </div>
                        <?php endif; ?>
                        <div class="flex gap-1 flex-wrap">
                            <form method="post" action="<?= url('profile.php') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="newsletter">
                                <button type="submit" class="btn btn-secondary btn-sm">Bestätigungsmail erneut senden</button>
                            </form>
                            <form method="post" action="<?= url('profile.php') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="newsletter">
                                <input type="hidden" name="newsletter_action" value="unsubscribe">
                                <button type="submit" class="btn btn-ghost btn-sm">Anmeldung abbrechen</button>
                            </form>
                        </div>
                    <?php else: ?>
                        <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                            Du bekommst Neuigkeiten, neue Spiele und Aktionen per E-Mail. Die Anmeldung ist freiwillig
                            und jederzeit im Profil oder über den Abbestelllink in jeder Mail kündbar.
                        </p>
                        <form method="post" action="<?= url('profile.php') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="newsletter">
                            <button type="submit" class="btn btn-primary btn-sm">Newsletter abonnieren</button>
                        </form>
                        <p class="text-muted" style="font-size:.78rem; margin:10px 0 0;">
                            Double-Opt-in: Du bekommst zuerst eine Bestätigungsmail. Erst nach dem Klick bist du angemeldet.
                        </p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="card mb-3">
                    <h3 style="margin-bottom:14px;">🗑️ Konto löschen</h3>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Löscht dein Konto <strong>sofort und endgültig</strong> – ohne Wartezeit und ohne 30-Tage-Frist.
                        Punkte, Bestwerte, Erfolge, Freunde, Partien und Statistiken werden mitgelöscht.
                        Das lässt sich nicht rückgängig machen.
                    </p>
                    <form method="post" action="<?= url('profile.php') ?>"
                          onsubmit="return confirm('Konto wirklich sofort und endgültig löschen?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_account">
                        <div class="field"><label>Aktuelles Passwort</label>
                            <input class="input" type="password" name="current_password" required autocomplete="current-password"></div>
                        <div class="field"><label>Zur Bestätigung „LÖSCHEN“ eintippen</label>
                            <input class="input" type="text" name="confirm" required autocomplete="off" placeholder="LÖSCHEN"></div>
                        <button type="submit" class="btn btn-danger btn-sm">Konto endgültig löschen</button>
                    </form>
                </div>

                <div class="card">
                    <h3 style="margin-bottom:14px;">🔑 Passwort ändern</h3>
                    <form method="post" action="<?= url('profile.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="password">
                        <div class="field"><label>Aktuelles Passwort</label>
                            <input class="input" type="password" name="current_password" required></div>
                        <div class="field"><label>Neues Passwort (mind. 8 Zeichen)</label>
                            <input class="input" type="password" name="new_password" minlength="8" required></div>
                        <div class="field"><label>Neues Passwort bestätigen</label>
                            <input class="input" type="password" name="new_password_confirm" minlength="8" required></div>
                        <button type="submit" class="btn btn-primary btn-sm">Passwort ändern</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<?php if (!$isOwn && $me && $relation === 'none'): ?>
<script>
document.getElementById('btn-add-friend')?.addEventListener('click', async function () {
    const btn = this;
    btn.disabled = true;
    btn.textContent = 'Sende…';
    const res = await Platform.post('/friends.php', { action: 'send', user_id: <?= (int)$profile['id'] ?> });
    if (res.ok) {
        Platform.toast(res.message || 'Anfrage gesendet!', 'success');
        btn.textContent = 'Anfrage gesendet ⏳';
    } else {
        Platform.toast(res.error || 'Fehler beim Senden.', 'error');
        btn.disabled = false;
        btn.textContent = '+ Freund hinzufügen';
    }
});
</script>
<?php endif; ?>

<?php if (!$isOwn && $me && $relation === 'friends'): ?>
<script>
document.getElementById('btn-challenge')?.addEventListener('click', async function () {
    const btn = this;
    btn.disabled = true;
    btn.textContent = 'Fordere heraus…';
    const res = await Platform.post('/invites.php', { action: 'send', user_id: <?= (int)$profile['id'] ?>, game_key: 'tic-tac-toe' });
    if (res.ok) {
        Platform.toast(res.message || 'Herausforderung gesendet!', 'success');
        btn.textContent = '🎮 Tic-Tac-Toe';
        btn.disabled = false;
    } else {
        Platform.toast(res.error || 'Fehler beim Senden.', 'error');
        btn.textContent = '🎮 Tic-Tac-Toe';
        btn.disabled = false;
    }
});
</script>
<?php endif; ?>

<?php page_footer();
