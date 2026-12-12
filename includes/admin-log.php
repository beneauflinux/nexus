<?php
/**
 * Protokoll der Admin-Aktionen.
 *
 * Rollenwechsel, Sperren/Entsperren und Tageslimit-Aktionen werden mit Admin,
 * Zielnutzer, Details und Zeitpunkt gespeichert. Die Benutzernamen liegen als
 * Text in der Zeile, damit das Protokoll auch nach einer Kontolöschung lesbar
 * bleibt.
 */

declare(strict_types=1);

/** Ist die Protokoll-Tabelle migriert? */
function admin_log_ready(): bool
{
    return db_table_exists('admin_actions');
}

/**
 * Eine Admin-Aktion protokollieren. Wirft bei Fehlern, damit die Aktion
 * nicht ohne Protokolleintrag als erfolgreich gilt.
 */
function admin_log_action(array $actor, string $action, array $target, string $details = ''): void
{
    if (!admin_log_ready()) {
        throw new RuntimeException('Tabelle admin_actions fehlt – bitte die Migration ausführen.');
    }

    dbq(
        'INSERT INTO admin_actions
            (actor_id, actor_username, action, target_id, target_username, details, created_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())',
        [
            (int)($actor['id'] ?? 0),
            (string)($actor['username'] ?? ''),
            $action,
            (int)($target['id'] ?? 0),
            (string)($target['username'] ?? ''),
            $details !== '' ? $details : null,
        ]
    );
}

/**
 * Änderung und Protokolleintrag in einer Transaktion ausführen.
 *
 * Schlägt die Änderung oder der Protokolleintrag fehl, wird beides
 * zurückgerollt. So gibt es keinen erfolgreichen Admin-Eingriff ohne Spur.
 *
 * $details darf ein String oder eine Closure sein. Eine Closure wird erst
 * nach der Änderung ausgewertet und kann so den tatsächlich gebuchten Betrag
 * protokollieren (etwa den Rest eines gedeckelten Zusatzes).
 */
function admin_audit_action(
    array $actor,
    string $action,
    array $target,
    string|Closure $details,
    callable $change
): void {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $change();
        $detailText = $details instanceof Closure ? (string)$details() : $details;
        admin_log_action($actor, $action, $target, $detailText);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Die letzten Protokolleinträge, neueste zuerst.
 *
 * @return list<array<string,mixed>>
 */
function admin_log_recent(int $limit = 20): array
{
    if (!admin_log_ready()) return [];
    $limit = max(1, min(100, $limit));
    return dbq(
        'SELECT id, actor_username, action, target_username, details, created_at
           FROM admin_actions ORDER BY id DESC LIMIT ' . $limit
    )->fetchAll();
}

/** Deutsche Bezeichnung einer protokollierten Aktion. */
function admin_log_label(string $action): string
{
    return match ($action) {
        'set_role'  => 'Rolle geändert',
        'block'     => 'Nutzer gesperrt',
        'unblock'   => 'Sperre aufgehoben',
        'reset_cap'     => 'Tageslimit zurückgesetzt (alt)',
        'add_allowance' => 'Tageszusatz gewährt',
        'set_test'      => 'Testkonto geändert',
        'free_pass'     => 'Freipass für heute (Testkonto)',
        default     => $action,
    };
}
