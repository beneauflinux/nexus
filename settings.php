<?php
/**
 * Kontoeinstellungen: Benutzername, E-Mail, Passwort, Spielstart, Newsletter,
 * Privatsphäre und Kontolöschung. Das Profil zeigt nur noch die öffentlichen
 * Inhalte und den Kosmetik-Editor.
 */
require_once __DIR__ . '/includes/init.php';
require_login();

$me = current_user();
$notice = $error = '';
$gameNotice = '';
$usernameDraft = '';
$newsletterMailFailed = false;
$gameAutostartReady = array_key_exists('game_autostart', $me) && $me['game_autostart'] !== null;
$gameDefaultsReady = game_settings_global_ready();
$gameDefaults = $gameDefaultsReady ? game_settings_defaults($me) : ['quick_start' => false, 'reduce_motion' => false];
$calmModeReady = comfort_calm_mode_ready();
$calmMode = comfort_calm_mode_enabled($me);
$calmNotice = '';
$inventoryVisibilityReady = store_inventory_visibility_ready();
$inventoryVisibility = store_inventory_visibility($me);
$showcaseVisibilityReady = showcase_visibility_ready();
$showcaseVisibility = showcase_visibility($me);

// Erfolgsmeldung nach einer Benutzername-Änderung: Der Redirect lädt den
// Header mit dem neuen Namen neu, statt die alte current_user()-Kopie zu zeigen.
$flash = $_SESSION['settings_flash'] ?? null;
if (is_array($flash)) {
    unset($_SESSION['settings_flash']);
    if (($flash['type'] ?? '') === 'success') $notice = (string)($flash['message'] ?? '');
    else $error = (string)($flash['message'] ?? '');
    if (($flash['target'] ?? '') === 'spiele') {
        $gameNotice = $notice;
        $notice = '';
    } elseif (($flash['target'] ?? '') === 'darstellung') {
        $calmNotice = $notice;
        $notice = '';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'username') {
        $result = account_change_username(
            (int)$me['id'],
            (string)($_POST['new_username'] ?? ''),
            (string)($_POST['current_password'] ?? '')
        );
        if (!empty($result['ok'])) {
            $_SESSION['settings_flash'] = [
                'type' => 'success',
                'message' => (string)($result['message'] ?? 'Benutzername geändert.'),
            ];
            // Ohne Anker: Die Erfolgsmeldung steht oben und bleibt sichtbar.
            redirect('settings.php');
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
    } elseif ($action === 'game_start') {
        if (!$gameAutostartReady) {
            $error = 'Die Datenbank-Migration für das Startverhalten fehlt. Bitte den Administrator informieren.';
        } else {
            $value = $_POST['game_autostart'] ?? '';
            if (!in_array($value, ['0', '1'], true)) {
                $error = 'Bitte wähle, ob Runden automatisch oder erst auf Klick starten.';
            } else {
                dbq('UPDATE users SET game_autostart = ? WHERE id = ?', [(int)$value, $me['id']]);
                $_SESSION['settings_flash'] = [
                    'type' => 'success',
                    'target' => 'spiele',
                    'message' => (int)$value === 1
                        ? 'Spiele starten Runden jetzt automatisch.'
                        : 'Spiele warten jetzt auf den Klick auf „Runde starten“.',
                ];
                redirect('settings.php#spiele');
            }
        }
    } elseif ($action === 'game_defaults') {
        if (!$gameDefaultsReady) {
            $error = 'Die Datenbank-Migration für Spiele-Einstellungen fehlt. Bitte den Administrator informieren.';
        } else {
            $quick = (isset($_POST['game_quick_start']) && $_POST['game_quick_start'] === '1') ? 1 : 0;
            $motion = (isset($_POST['game_reduce_motion']) && $_POST['game_reduce_motion'] === '1') ? 1 : 0;
            dbq(
                'UPDATE users SET game_quick_start = ?, game_reduce_motion = ? WHERE id = ?',
                [$quick, $motion, (int)$me['id']]
            );
            $_SESSION['settings_flash'] = [
                'type' => 'success',
                'target' => 'spiele',
                'message' => 'Standardeinstellungen gespeichert. Sie gelten für alle Spiele ohne eigene Auswahl.',
            ];
            redirect('settings.php#spiele');
        }
    } elseif ($action === 'calm_mode') {
        if (!$calmModeReady) {
            $error = 'Die Datenbank-Migration für den ruhigen Modus fehlt. Bitte den Administrator informieren.';
        } else {
            $enabled = (isset($_POST['calm_mode']) && $_POST['calm_mode'] === '1') ? 1 : 0;
            dbq('UPDATE users SET calm_mode = ? WHERE id = ?', [$enabled, (int)$me['id']]);
            $_SESSION['settings_flash'] = [
                'type' => 'success',
                'target' => 'darstellung',
                'message' => $enabled
                    ? 'Ruhiger Modus aktiviert: Hintergrundbilder sind aus, die Kontraste sind stärker.'
                    : 'Ruhiger Modus deaktiviert.',
            ];
            redirect('settings.php#darstellung');
        }
    } elseif ($action === 'inventory_visibility') {
        if (!$inventoryVisibilityReady) {
            $error = 'Die Datenbank-Migration für die Inventar-Sichtbarkeit fehlt. Bitte den Administrator informieren.';
        } else {
            $value = (string)($_POST['inventory_visibility'] ?? '');
            if (!in_array($value, ['all', 'friends'], true)) {
                $error = 'Bitte wähle, wer dein Inventar sehen darf.';
            } else {
                dbq('UPDATE users SET inventory_visibility = ? WHERE id = ?', [$value, $me['id']]);
                $me['inventory_visibility'] = $value;
                $inventoryVisibility = $value;
                $notice = $value === 'all'
                    ? 'Dein Inventar ist jetzt für alle Besucher sichtbar.'
                    : 'Dein Inventar ist jetzt nur für Freunde sichtbar.';
            }
        }
    } elseif ($action === 'showcase_visibility') {
        if (!$showcaseVisibilityReady) {
            $error = 'Die Datenbank-Migration für die Vitrine-Sichtbarkeit fehlt. Bitte den Administrator informieren.';
        } else {
            $rawVisibility = $_POST['showcase_visibility'] ?? '';
            if (!is_string($rawVisibility) || ($rawVisibility !== '' && $rawVisibility !== 'friends')) {
                $error = 'Bitte wähle eine gültige Sichtbarkeit für deine Vitrine.';
            } else {
                $value = $rawVisibility === 'friends' ? 'friends' : 'all';
                dbq('UPDATE users SET showcase_visibility = ? WHERE id = ?', [$value, $me['id']]);
                $me['showcase_visibility'] = $value;
                $showcaseVisibility = $value;
                $notice = $value === 'friends'
                    ? 'Deine Vitrine ist jetzt nur für Freunde sichtbar.'
                    : 'Deine Vitrine ist jetzt für alle Besucher sichtbar.';
            }
        }
    } elseif ($action === 'email') {
        $result = account_change_email(
            (int)$me['id'],
            (string)($_POST['new_email'] ?? ''),
            (string)($_POST['current_password'] ?? '')
        );
        if ($result['ok']) {
            $me['email'] = (string)($result['email'] ?? '');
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

$newsletter = newsletter_subscriber((int)$me['id']);
$usernameChange = account_username_change_state((int)$me['id']);
$usernameBalance = user_points_balance((int)$me['id']);
$gameAutostart = $gameAutostartReady ? (int)$me['game_autostart'] : 1;

page_header(['title' => 'Einstellungen – ' . APP_NAME, 'nav' => 'settings']);
?>

<main>
    <div class="container section settings-page">
        <?php if ($notice): ?><div class="alert alert-success"><?= icon('check', 15) ?> <?= e($notice) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= icon('alert', 15) ?> <?= e($error) ?></div><?php endif; ?>

        <div class="settings-head">
            <div>
                <span class="settings-kicker">Konto</span>
                <h1>Einstellungen</h1>
                <p class="text-muted">Benutzername, E-Mail, Passwort, Spiele, Darstellung, Newsletter und Privatsphäre – alles an einem Ort.</p>
            </div>
            <a class="btn btn-ghost" href="<?= url('profile.php') ?>"><?= icon('arrow-left', 15) ?> Zurück zum Profil</a>
        </div>

        <div class="grid-2">
            <div>
                <div class="card mb-3" id="username">
                    <div class="card-head">
                        <h2>Benutzername</h2>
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

                        <form method="post" action="<?= url('settings.php') ?>">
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

                <div class="card mb-3" id="email">
                    <div class="card-head"><h2>E-Mail-Adresse</h2></div>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Aktuell: <strong><?= e($me['email']) ?></strong>
                    </p>
                    <div class="alert alert-warning" style="margin-bottom:14px;">
                        <strong>Wichtig beim Ändern:</strong>
                        Ein bestehendes Newsletter-Abo wird beendet und die alte Adresse aus dem Newsletter entfernt.
                        Du musst dich danach mit der neuen Adresse neu für den Newsletter anmelden.
                    </div>
                    <form method="post" action="<?= url('settings.php') ?>">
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

                <div class="card">
                    <div class="card-head"><h2>Passwort ändern</h2></div>
                    <form method="post" action="<?= url('settings.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="password">
                        <div class="field"><label for="password-current">Aktuelles Passwort</label>
                            <input class="input" type="password" id="password-current" name="current_password" required autocomplete="current-password"></div>
                        <div class="field"><label for="password-new">Neues Passwort (mind. 8 Zeichen)</label>
                            <input class="input" type="password" id="password-new" name="new_password" minlength="8" required autocomplete="new-password"></div>
                        <div class="field"><label for="password-new-confirm">Neues Passwort bestätigen</label>
                            <input class="input" type="password" id="password-new-confirm" name="new_password_confirm" minlength="8" required autocomplete="new-password"></div>
                        <button type="submit" class="btn btn-primary btn-sm">Passwort ändern</button>
                    </form>
                </div>
            </div>

            <div>
                <div class="card mb-3" id="spiele">
                    <div class="card-head"><h2>Spiele</h2></div>
                    <?php if ($gameNotice): ?>
                    <div class="alert alert-success"><?= icon('check', 15) ?> <?= e($gameNotice) ?></div>
                    <?php endif; ?>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Lege fest, ob neue Solo-Runden beim Öffnen direkt beginnen oder erst nach deinem Klick.
                    </p>

                    <?php if ($gameAutostartReady): ?>
                    <form method="post" action="<?= url('settings.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="game_start">
                        <div class="settings-choice-list" role="radiogroup" aria-label="Startverhalten für Spiele">
                            <label class="settings-choice">
                                <input type="radio" name="game_autostart" value="1" <?= $gameAutostart === 1 ? 'checked' : '' ?>>
                                <span><strong>Runde automatisch starten</strong>
                                    <small>Beim Öffnen eines Spiels beginnt direkt eine neue Runde.</small></span>
                            </label>
                            <label class="settings-choice">
                                <input type="radio" name="game_autostart" value="0" <?= $gameAutostart === 0 ? 'checked' : '' ?>>
                                <span><strong>Erst nach Klick auf „Runde starten“</strong>
                                    <small>Du entscheidest, wann die Runde beginnt.</small></span>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">Startverhalten speichern</button>
                    </form>
                    <?php else: ?>
                    <div class="alert alert-warning" style="margin-bottom:0;">
                        Die Datenbank-Migration <code>database/migrate-game-autostart.sql</code> fehlt.
                        Bitte den Administrator informieren.
                    </div>
                    <?php endif; ?>

                    <h3 class="settings-games-subhead">Standard für alle Spiele</h3>
                    <p class="text-muted" style="font-size:.85rem;">
                        Diese Werte gelten, solange du im Spiel unter „Einstellungen“ nichts anderes wählst.
                        Pro Spiel kannst du sie einzeln überschreiben.
                    </p>

                    <?php if ($gameDefaultsReady): ?>
                    <form method="post" action="<?= url('settings.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="game_defaults">
                        <div class="settings-choice-list" role="group" aria-label="Standardeinstellungen für alle Spiele">
                            <label class="settings-choice">
                                <input type="checkbox" name="game_quick_start" value="1" <?= $gameDefaults['quick_start'] ? 'checked' : '' ?>>
                                <span><strong>Schnellstart</strong>
                                    <small>Ergebnis-Hub überspringen und direkt die nächste Runde starten.</small></span>
                            </label>
                            <label class="settings-choice">
                                <input type="checkbox" name="game_reduce_motion" value="1" <?= $gameDefaults['reduce_motion'] ? 'checked' : '' ?>>
                                <span><strong>Animationen kürzen</strong>
                                    <small>Deutlich kürzere Übergänge und weniger Wartezeit.</small></span>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">Spiele-Standard speichern</button>
                    </form>
                    <?php else: ?>
                    <div class="alert alert-warning" style="margin-bottom:0;">
                        Die Datenbank-Migration <code>database/migrate-game-settings.sql</code> fehlt.
                        Bitte den Administrator informieren.
                    </div>
                    <?php endif; ?>

                    <p class="settings-games-note">
                        Snake, Flattervogel und Stack Tower starten immer per Tippen.
                        Tages-Challenges und 1v1-Partien starten immer manuell.
                        Pause gibt es nur bei Sudoku und Snake.
                    </p>
                </div>

                <div class="card mb-3" id="darstellung">
                    <div class="card-head">
                        <h2>Darstellung</h2>
                        <span class="badge">Komfort</span>
                    </div>
                    <?php if ($calmNotice): ?>
                    <div class="alert alert-success"><?= icon('check', 15) ?> <?= e($calmNotice) ?></div>
                    <?php endif; ?>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Eine kostenlose Komfort-Option für ruhigeres Lesen und Bedienen. Sie gilt für die ganze Seite.
                    </p>

                    <?php if ($calmModeReady): ?>
                    <form method="post" action="<?= url('settings.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="calm_mode">
                        <div class="settings-choice-list" role="group" aria-label="Darstellung">
                            <label class="settings-choice">
                                <input type="checkbox" name="calm_mode" value="1" <?= $calmMode ? 'checked' : '' ?>>
                                <span><strong>Ruhiger Modus (Hoher Kontrast)</strong>
                                    <small>Blendet Hintergrundbilder aus und verstärkt Kontraste bei Text, Rahmen und Fokus.</small></span>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">Darstellung speichern</button>
                    </form>
                    <?php else: ?>
                    <div class="alert alert-warning" style="margin-bottom:0;">
                        Die Datenbank-Migration <code>database/migrate-calm-mode.sql</code> fehlt.
                        Bitte den Administrator informieren.
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (newsletter_schema_ready()): ?>
                <div class="card mb-3" id="newsletter">
                    <div class="card-head">
                        <h2>Newsletter</h2>
                        <?php if ($newsletter && $newsletter['status'] === 'active'): ?>
                            <span class="badge badge-level">Aktiv</span>
                        <?php elseif ($newsletter && $newsletter['status'] === 'pending'): ?>
                            <span class="badge">Wartet auf Bestätigung</span>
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
                        <form method="post" action="<?= url('settings.php') ?>" onsubmit="return confirm('Newsletter wirklich abbestellen?');">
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
                            <form method="post" action="<?= url('settings.php') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="newsletter">
                                <button type="submit" class="btn btn-secondary btn-sm">Bestätigungsmail erneut senden</button>
                            </form>
                            <form method="post" action="<?= url('settings.php') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="newsletter">
                                <input type="hidden" name="newsletter_action" value="unsubscribe">
                                <button type="submit" class="btn btn-ghost btn-sm">Anmeldung abbrechen</button>
                            </form>
                        </div>
                    <?php else: ?>
                        <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                            Du bekommst Neuigkeiten, neue Spiele und Aktionen per E-Mail. Die Anmeldung ist freiwillig
                            und jederzeit in den Einstellungen oder über den Abbestelllink in jeder Mail kündbar.
                        </p>
                        <form method="post" action="<?= url('settings.php') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="newsletter">
                            <button type="submit" class="btn btn-primary btn-sm">Newsletter abonnieren</button>
                        </form>
                        <p class="text-muted" style="font-size:.78rem; margin:10px 0 0;">
                            Double-Opt-in: Du bekommst zuerst eine Bestätigungsmail. Erst nach dem Klick bist du angemeldet.
                        </p>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <div class="card mb-3" id="newsletter">
                    <div class="card-head"><h2>Newsletter</h2></div>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Der Newsletter ist in dieser Installation noch nicht eingerichtet.
                    </p>
                </div>
                <?php endif; ?>

                <div class="card mb-3" id="inventar-sichtbarkeit">
                    <div class="card-head"><h2>Inventar-Sichtbarkeit</h2></div>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Lege fest, wer die Kosmetik-Liste auf deinem Profil sehen darf. Dein ausgerüsteter
                        Profil-Look (Theme, Titel, Rahmen) bleibt sichtbar.
                    </p>
                    <?php if ($inventoryVisibilityReady): ?>
                    <form method="post" action="<?= url('settings.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="inventory_visibility">
                        <div class="settings-choice-list" role="radiogroup" aria-label="Sichtbarkeit des Inventars">
                            <label class="settings-choice">
                                <input type="radio" name="inventory_visibility" value="all" <?= $inventoryVisibility === 'all' ? 'checked' : '' ?>>
                                <span><strong>Alle</strong>
                                    <small>Auch nicht angemeldete Besucher sehen dein Inventar.</small></span>
                            </label>
                            <label class="settings-choice">
                                <input type="radio" name="inventory_visibility" value="friends" <?= $inventoryVisibility === 'friends' ? 'checked' : '' ?>>
                                <span><strong>Nur Freunde</strong>
                                    <small>Nur bestätigte Freunde sehen dein Inventar. Gäste und andere Spieler sehen einen Hinweis.</small></span>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">Sichtbarkeit speichern</button>
                    </form>
                    <?php else: ?>
                    <div class="alert alert-warning" style="margin-bottom:0;">
                        Die Datenbank-Migration <code>database/migrate-profile-inventory-visibility.sql</code> fehlt.
                        Bitte den Administrator informieren.
                    </div>
                    <?php endif; ?>
                </div>

                <div class="card mb-3" id="vitrine-sichtbarkeit">
                    <div class="card-head"><h2>Vitrine-Sichtbarkeit</h2></div>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Lege fest, wer deine Trophäen-Vitrine im Profil und die Mini-Vitrine in Ranglisten,
                        Freundeslisten und 1v1-Spielen sieht. Das gilt unabhängig von der Inventar-Sichtbarkeit;
                        dein Profil-Look bleibt wie dort eingestellt sichtbar.
                    </p>
                    <?php if ($showcaseVisibilityReady): ?>
                    <form method="post" action="<?= url('settings.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="showcase_visibility">
                        <div class="settings-choice-list" role="group" aria-label="Sichtbarkeit der Vitrine">
                            <label class="settings-choice">
                                <input type="checkbox" name="showcase_visibility" value="friends" <?= $showcaseVisibility === 'friends' ? 'checked' : '' ?>>
                                <span><strong>Vitrine nur für Freunde</strong>
                                    <small>Nur bestätigte Freunde sehen deine Trophäen-Vitrine und die Mini-Vitrine. Gäste und andere Spieler sehen keine Vitrine; du selbst und Admins sehen sie immer.</small></span>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-secondary btn-sm">Vitrine-Sichtbarkeit speichern</button>
                    </form>
                    <?php else: ?>
                    <div class="alert alert-warning" style="margin-bottom:0;">
                        Die Datenbank-Migration <code>database/migrate-profile-showcase-visibility.sql</code> fehlt.
                        Bitte den Administrator informieren.
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (consent_schema_ready()): ?>
                <div class="card mb-3">
                    <div class="card-head"><h2>Daten &amp; Privatsphäre</h2></div>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Geburtsdatum: <strong><?= !empty($me['birthdate']) ? e(date('d.m.Y', strtotime($me['birthdate']))) : '–' ?></strong>
                        <?php if (!empty($me['birthdate'])): ?>· Volljährigkeit bestätigt<?php endif; ?>
                    </p>
                    <form method="post" action="<?= url('settings.php') ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="analytics">
                        <label class="checkbox-row consent-check" style="margin-bottom:12px;">
                            <input type="checkbox" name="analytics_consent" value="1" <?= !empty($me['analytics_consent']) ? 'checked' : '' ?>>
                            <span><strong>Analyse-Tracking erlauben</strong> (freiwillig): anonyme Seitenaufrufe, Gerät, Browser, Bildschirmgröße und grobe Region. Keine Werbung, keine Weitergabe an Dritte. Jederzeit widerrufbar.</span>
                        </label>
                        <button type="submit" class="btn btn-secondary btn-sm">Einstellung speichern</button>
                        <a class="btn btn-ghost btn-sm" href="<?= url('datenschutz.php') ?>">Datenschutz</a>
                    </form>
                </div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-head"><h2>Konto löschen</h2></div>
                    <p class="text-muted" style="font-size:.85rem; margin-top:0;">
                        Löscht dein Konto <strong>sofort und endgültig</strong> – ohne Wartezeit und ohne 30-Tage-Frist.
                        Punkte, Bestwerte, Erfolge, Freunde, Partien und Statistiken werden mitgelöscht.
                        Das lässt sich nicht rückgängig machen.
                    </p>
                    <form method="post" action="<?= url('settings.php') ?>"
                          onsubmit="return confirm('Konto wirklich sofort und endgültig löschen?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_account">
                        <div class="field"><label for="delete-password">Aktuelles Passwort</label>
                            <input class="input" type="password" id="delete-password" name="current_password" required autocomplete="current-password"></div>
                        <div class="field"><label for="delete-confirm">Zur Bestätigung „LÖSCHEN“ eintippen</label>
                            <input class="input" type="text" id="delete-confirm" name="confirm" required autocomplete="off" placeholder="LÖSCHEN"></div>
                        <button type="submit" class="btn btn-danger btn-sm">Konto endgültig löschen</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php page_footer();
