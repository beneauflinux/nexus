<?php
/**
 * Einwilligungen, Altersprüfung und Pflicht-Onboarding für Bestandsnutzer.
 */

/** Alter aus einem ISO-Geburtsdatum (Y-m-d) berechnen; null bei ungültigem Datum. */
function age_from_birthdate(?string $birthdate): ?int
{
    $raw = trim((string)$birthdate);
    if ($raw === '') return null;

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if (!$date || $date->format('Y-m-d') !== $raw) return null;

    $today = new DateTimeImmutable('today');
    if ($date > $today) return null;

    return $today->diff($date)->y;
}

/** Sind alle für Einwilligungen nötigen Spalten vorhanden? */
function consent_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    return $ready = db_table_has_column('users', 'birthdate')
        && db_table_has_column('users', 'terms_accepted_at')
        && db_table_has_column('users', 'analytics_consent')
        && db_table_has_column('users', 'analytics_consent_at');
}

/** Fehlt bei diesem Nutzer noch die Pflicht-Einwilligung? */
function consent_pending(?array $user): bool
{
    if (!$user || !consent_schema_ready()) return false;
    return empty($user['birthdate']) || empty($user['terms_accepted_at']);
}

/** Fehlermeldung für das Onboarding (Session-Flash). */
function consent_set_error(string $message): void
{
    $_SESSION['consent_error'] = $message;
}

function consent_take_error(): string
{
    $msg = (string)($_SESSION['consent_error'] ?? '');
    unset($_SESSION['consent_error']);
    return $msg;
}

/** Nur projektinterne Weiterleitungsziele zulassen. */
function consent_safe_redirect(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 500) return 'dashboard.php';
    if (str_contains($raw, '..') || str_contains($raw, '://') || str_starts_with($raw, '//')) {
        return 'dashboard.php';
    }
    if (!preg_match('#^/?[A-Za-z0-9_\-./?=&%]+$#', $raw)) return 'dashboard.php';
    return ltrim($raw, '/');
}

/** Aktuellen Pfad (relativ zur Plattform) für das Redirect-Feld. */
function consent_current_path(): string
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $base = parse_url(BASE_URL, PHP_URL_PATH) ?: '';
    $base = '/' . trim($base, '/');
    if ($base !== '/' && str_starts_with($uri, $base)) {
        $uri = substr($uri, strlen($base)) ?: '/';
    }
    return '/' . ltrim($uri, '/');
}

/**
 * Blockierendes Pflicht-Popup für Bestandsnutzer.
 * Wird im Footer jeder Seite eingebunden, solange Geburtsdatum oder
 * Zustimmung fehlen. Ohne Abschluss ist keine weitere Nutzung möglich.
 */
function render_consent_modal(): void
{
    $user = current_user();
    if (!consent_pending($user)) return;

    $error = consent_take_error();
    $maxDate = date('Y-m-d', strtotime('-18 years'));
    $redirect = consent_current_path();
    ?>
    <div class="consent-overlay" id="consent-overlay" role="dialog" aria-modal="true" aria-labelledby="consent-title">
        <div class="consent-modal">
            <div class="consent-icon" aria-hidden="true">🛡️</div>
            <h2 id="consent-title">Kurz bestätigen, dann geht's weiter</h2>
            <p class="consent-intro">
                Für bestehende Accounts benötigen wir einmalig dein Geburtsdatum und deine Zustimmung
                zu den Nutzungsbedingungen und der Datenschutzerklärung.
            </p>

            <?php if ($error !== ''): ?>
            <div class="alert alert-error">⚠ <?= e($error) ?></div>
            <?php endif; ?>

            <form method="post" action="<?= url('consent.php') ?>" class="consent-form">
                <?= csrf_field() ?>
                <input type="hidden" name="redirect" value="<?= e($redirect) ?>">

                <div class="field">
                    <label for="consent-birthdate">Geburtsdatum</label>
                    <input class="input" type="date" id="consent-birthdate" name="birthdate"
                           max="<?= e($maxDate) ?>" required autocomplete="bday">
                    <div class="form-hint">Du musst mindestens 18 Jahre alt sein.</div>
                </div>

                <label class="checkbox-row consent-check">
                    <input type="checkbox" name="age_confirm" value="1" required>
                    <span>Ich bestätige, dass ich <strong>mindestens 18 Jahre alt</strong> bin.</span>
                </label>

                <label class="checkbox-row consent-check">
                    <input type="checkbox" name="terms" value="1" required>
                    <span>Ich akzeptiere die <a href="<?= url('nutzungsbedingungen.php') ?>" target="_blank" rel="noopener">Nutzungsbedingungen</a> und die <a href="<?= url('datenschutz.php') ?>" target="_blank" rel="noopener">Datenschutzerklärung</a>.</span>
                </label>

                <label class="checkbox-row consent-check">
                    <input type="checkbox" name="analytics_consent" value="1">
                    <span><strong>Optional:</strong> Anonyme Nutzungsstatistik erlauben (Seitenaufrufe, Gerät, Browser, Bildschirmgröße, grobe Region). Jederzeit im Profil widerrufbar.</span>
                </label>

                <button type="submit" class="btn btn-primary btn-block">Speichern &amp; weiter</button>
            </form>

            <p class="consent-footnote">
                Ohne Zustimmung ist keine Nutzung möglich. Besteht der begründete Verdacht, dass du unter
                18 Jahre alt bist, wird der Account gesperrt und anschließend gelöscht.
            </p>
        </div>
    </div>
    <script>document.body.classList.add('consent-open');</script>
    <?php
}

/** Account wegen fehlender Volljährigkeit sperren und endgültig löschen. */
function delete_account_minor(int $userId): void
{
    logout_user();
    dbq('DELETE FROM users WHERE id = ?', [$userId]);
    error_log('[GamingPlatform] Account wegen Altersprüfung gelöscht (user_id ' . $userId . ')');
}
