<?php
/**
 * Spiele-Einstellungen: Schnellstart und kürzere Animationen.
 * ============================================================
 * Global liegen die Standardwerte in `users`, pro Spiel in
 * `user_game_settings`. NULL in der Spiel-Tabelle bedeutet: globaler Standard.
 * Gäste speichern ihre Auswahl im Browser (assets/js/platform.js).
 */

/** Sind die globalen Spalten vorhanden? */
function game_settings_global_ready(): bool
{
    return db_table_has_column('users', 'game_quick_start')
        && db_table_has_column('users', 'game_reduce_motion');
}

/** Ist die Tabelle für Spiel-Ausnahmen vorhanden? */
function game_settings_ready(): bool
{
    return game_settings_global_ready() && db_table_exists('user_game_settings');
}

/** Aktueller Spielschlüssel aus der Seiten-URL (/games/<key>/). */
function game_settings_game_key_from_uri(?string $uri = null): string
{
    $path = parse_url($uri ?? (string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (!is_string($path) || $path === '') return '';
    if (preg_match('~\/games\/([a-z0-9-]{1,40})(?:\/|$)~', $path, $m) !== 1) return '';
    return (string)$m[1];
}

/**
 * Globale Standardwerte eines Kontos (Gäste: alles aus).
 *
 * @return array{quick_start: bool, reduce_motion: bool}
 */
function game_settings_defaults(?array $user = null): array
{
    $user = $user ?? current_user();
    $flag = static function (string $column) use ($user): bool {
        return is_array($user) && array_key_exists($column, $user) && $user[$column] !== null
            ? (bool)$user[$column] : false;
    };
    return [
        'quick_start'   => $flag('game_quick_start'),
        'reduce_motion' => $flag('game_reduce_motion'),
    ];
}

/**
 * Spiel-Ausnahmen des Kontos. Fehlende oder NULL-Werte bedeuten „Standard“.
 *
 * @return array<string, array{quick_start: ?bool, reduce_motion: ?bool}>
 */
function game_settings_overrides(?array $user = null): array
{
    $user = $user ?? current_user();
    if (!is_array($user) || empty($user['id']) || !game_settings_ready()) return [];

    // Header, Panel und Effektivwerte fragen im selben Request mehrfach ab.
    static $cache = [];
    $userId = (int)$user['id'];
    if (array_key_exists($userId, $cache)) return $cache[$userId];

    try {
        $rows = dbq(
            'SELECT game_key, quick_start, reduce_motion FROM user_game_settings WHERE user_id = ?',
            [(int)$user['id']]
        )->fetchAll();
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($rows as $row) {
        $quick = $row['quick_start'] === null ? null : (bool)(int)$row['quick_start'];
        $motion = $row['reduce_motion'] === null ? null : (bool)(int)$row['reduce_motion'];
        if ($quick === null && $motion === null) continue;
        $out[(string)$row['game_key']] = [
            'quick_start'   => $quick,
            'reduce_motion' => $motion,
        ];
    }
    $cache[$userId] = $out;
    return $out;
}

/**
 * Effektive Werte eines Spiels (Ausnahme vor globalem Standard).
 *
 * @return array{quick_start: bool, reduce_motion: bool}
 */
function game_settings_effective(string $gameKey, ?array $user = null): array
{
    $defaults = game_settings_defaults($user);
    $overrides = game_settings_overrides($user);
    $own = $overrides[$gameKey] ?? [];
    return [
        'quick_start'   => $own['quick_start'] ?? $defaults['quick_start'],
        'reduce_motion' => $own['reduce_motion'] ?? $defaults['reduce_motion'],
    ];
}

/**
 * Daten für das platform-user-JSON und das <html>-Attribut.
 *
 * @return array{defaults: array, overrides: array, effective: array}|null
 */
function game_settings_header_data(string $gameKey, ?array $user = null): ?array
{
    $user = $user ?? current_user();
    if (!is_array($user)) return null;
    return [
        'defaults'  => game_settings_defaults($user),
        'overrides' => game_settings_overrides($user),
        'effective' => game_settings_effective($gameKey, $user),
    ];
}

/**
 * Einstellungs-Button und Popover für eine Spielseite.
 * $extraHtml nimmt spielspezifische Optionen auf (z. B. Minesweeper-Steuerung).
 */
function game_settings_panel(string $gameKey, string $extraHtml = ''): string
{
    $user = current_user();
    $defaults = game_settings_defaults($user);
    $overrides = game_settings_overrides($user);
    $effective = game_settings_effective($gameKey, $user);
    $own = $overrides[$gameKey] ?? [];
    $panelId = 'game-settings-panel-' . preg_replace('~[^a-z0-9-]~', '', $gameKey);
    $label = static function (string $key) use ($defaults): string {
        return 'Standard: ' . ($defaults[$key] ? 'an' : 'aus');
    };
    $checked = static function (string $key) use ($effective): string {
        return $effective[$key] ? ' checked' : '';
    };
    $resetHidden = static function (string $key) use ($own): string {
        return ($own[$key] ?? null) === null ? ' hidden' : '';
    };

    $extra = trim($extraHtml);
    if ($extra !== '') {
        $extra = '<div class="game-settings-extra">' . $extra . '</div>';
    }

    return '<div class="game-settings" data-game-settings data-game-key="' . e($gameKey) . '">'
        . '<button type="button" class="btn btn-ghost btn-sm game-settings-btn" data-game-settings-btn'
        . ' aria-expanded="false" aria-controls="' . e($panelId) . '">'
        . icon('settings', 12) . ' Einstellungen</button>'
        . '<div class="game-settings-panel" id="' . e($panelId) . '" role="group"'
        . ' aria-label="Einstellungen für dieses Spiel" hidden>'
        . '<p class="game-settings-title">Einstellungen</p>'
        . '<div class="game-setting" data-game-setting-row="quick_start">'
        . '<label class="game-setting-option">'
        . '<input type="checkbox" data-game-setting="quick_start"' . $checked('quick_start') . '>'
        . '<span class="game-setting-text"><strong>Schnellstart</strong>'
        . '<small>Ergebnis-Hub überspringen und direkt die nächste Runde starten.</small></span></label>'
        . '<div class="game-setting-meta"><span class="game-setting-default" data-game-setting-state="quick_start">'
        . $label('quick_start') . '</span>'
        . '<button type="button" class="game-setting-reset" data-game-setting-reset="quick_start"' . $resetHidden('quick_start') . '>Auf Standard</button></div>'
        . '</div>'
        . '<div class="game-setting" data-game-setting-row="reduce_motion">'
        . '<label class="game-setting-option">'
        . '<input type="checkbox" data-game-setting="reduce_motion"' . $checked('reduce_motion') . '>'
        . '<span class="game-setting-text"><strong>Animationen kürzen</strong>'
        . '<small>Deutlich kürzere Übergänge und weniger Wartezeit.</small></span></label>'
        . '<div class="game-setting-meta"><span class="game-setting-default" data-game-setting-state="reduce_motion">'
        . $label('reduce_motion') . '</span>'
        . '<button type="button" class="game-setting-reset" data-game-setting-reset="reduce_motion"' . $resetHidden('reduce_motion') . '>Auf Standard</button></div>'
        . '</div>'
        . $extra
        . '<p class="game-settings-hint">Gilt nur für dieses Spiel. '
        . '<a href="' . e(url('settings.php#spiele')) . '">Für alle Spiele</a></p>'
        . '<p class="game-settings-status" aria-live="polite"></p>'
        . '</div></div>';
}

/** Looks-Balken mit Einstellungen und (falls vorhanden) Looks-Link. */
function game_tools_bar(string $gameKey, string $extraHtml = ''): string
{
    $looks = '';
    if (game_cosmetic_items_for_game($gameKey)) {
        $href = url('shop.php?tab=looks&game=' . rawurlencode($gameKey));
        $looks = '<a class="btn btn-ghost btn-sm" href="' . e($href) . '">'
            . icon('spark', 12) . ' Looks</a>';
    }
    return '<div class="game-looks-bar">' . game_settings_panel($gameKey, $extraHtml) . $looks . '</div>';
}
