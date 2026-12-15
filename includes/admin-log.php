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

/**
 * Interne Notizen sind nur für Admins sichtbar. Nach dieser Frist wird nur der
 * Notiztext geleert; der Protokolleintrag bleibt als Nachweis erhalten.
 */
const ADMIN_LOG_NOTE_DAYS = 180;

/** Ist die Protokoll-Tabelle migriert? */
function admin_log_ready(): bool
{
    return db_table_exists('admin_actions');
}

/** Ist die Spalte für interne Notizen migriert? */
function admin_log_notes_ready(): bool
{
    return admin_log_ready() && db_table_has_column('admin_actions', 'note');
}

/**
 * Eine Admin-Aktion protokollieren. Wirft bei Fehlern, damit die Aktion
 * nicht ohne Protokolleintrag als erfolgreich gilt.
 *
 * $note ist ein kurzer interner Vermerk („watch“, „Support-Fall“) und wird
 * nur im Admin-Bereich angezeigt. Ohne die Notiz-Migration wird er verworfen,
 * damit die Aktion trotzdem gespeichert wird.
 */
function admin_log_action(array $actor, string $action, array $target, string $details = '', string $note = ''): int
{
    if (!admin_log_ready()) {
        throw new RuntimeException('Tabelle admin_actions fehlt – bitte die Migration ausführen.');
    }

    $note = trim($note);
    $note = $note !== '' ? mb_substr($note, 0, 200) : '';
    $notesReady = admin_log_notes_ready();

    $params = [
        (int)($actor['id'] ?? 0),
        (string)($actor['username'] ?? ''),
        $action,
        (int)($target['id'] ?? 0),
        (string)($target['username'] ?? ''),
        $details !== '' ? $details : null,
    ];
    if ($notesReady) $params[] = $note !== '' ? $note : null;

    dbq(
        'INSERT INTO admin_actions
            (actor_id, actor_username, action, target_id, target_username, details'
            . ($notesReady ? ', note' : '') . ', created_at)
         VALUES (?, ?, ?, ?, ?, ?' . ($notesReady ? ', ?' : '') . ', NOW())',
        $params
    );
    return (int)db()->lastInsertId();
}

/**
 * Alte interne Notizen leeren. Der Protokolleintrag bleibt erhalten.
 *
 * Läuft höchstens einmal pro Tag, damit normale Admin-Aufrufe nicht bei jedem
 * Seitenaufruf schreiben. $force nutzt der Aufräum-Befehl.
 *
 * @return int Anzahl der geleerten Notizen
 */
function admin_log_cleanup_notes(bool $force = false): int
{
    if (!admin_log_notes_ready()) return 0;
    if (!$force && session_status() === PHP_SESSION_ACTIVE
        && ($_SESSION['admin_log_note_cleanup_day'] ?? '') === date('Y-m-d')) {
        return 0;
    }

    $count = dbq(
        'UPDATE admin_actions SET note = NULL
          WHERE note IS NOT NULL
            AND created_at < DATE_SUB(NOW(), INTERVAL ' . ADMIN_LOG_NOTE_DAYS . ' DAY)'
    )->rowCount();

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['admin_log_note_cleanup_day'] = date('Y-m-d');
    }
    return $count;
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
    callable $change,
    string $note = ''
): int {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $change();
        $detailText = $details instanceof Closure ? (string)$details() : $details;
        $logId = admin_log_action($actor, $action, $target, $detailText, $note);
        $pdo->commit();
        return $logId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Protokolldetails für die Anzeige aufbereiten. Interne Marker (z. B. die
 * alten Werte für ein Inventar-Undo) stehen nur in der Datenbank und werden
 * hier entfernt.
 */
function admin_log_details_text(string $details): string
{
    return (string)preg_replace('/\s*\[inv:[A-Za-z0-9+\/=]+\]$/', '', $details);
}

/**
 * Neueste interne Notiz je Konto, für die Nutzerliste.
 *
 * Eine Abfrage für die ganze Seite. Konten ohne Notiz fehlen im Ergebnis.
 *
 * @param list<int|string> $userIds
 * @return array<int,string>
 */
function admin_log_latest_notes(array $userIds): array
{
    if (!$userIds || !admin_log_notes_ready()) return [];

    $ids = array_map('intval', $userIds);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = dbq(
        "SELECT a.target_id, a.note
           FROM admin_actions a
           JOIN (SELECT target_id, MAX(id) AS latest_id
                   FROM admin_actions
                  WHERE note IS NOT NULL AND note <> '' AND target_id IN ({$in})
                  GROUP BY target_id) last ON last.latest_id = a.id",
        $ids
    )->fetchAll();

    $notes = [];
    foreach ($rows as $row) {
        $notes[(int)$row['target_id']] = (string)$row['note'];
    }
    return $notes;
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
        'SELECT id, actor_username, action, target_username, details'
            . (admin_log_notes_ready() ? ', note' : ', NULL AS note')
            . ', created_at FROM admin_actions ORDER BY id DESC LIMIT ' . $limit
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
        'inventory_add'      => 'Inventar-Item hinzugefügt',
        'inventory_remove'   => 'Inventar-Item entfernt',
        'inventory_restore'  => 'Inventar-Item wiederhergestellt',
        'wordle_word_add'    => 'Wörtle-Wort hinzugefügt',
        'wordle_word_remove' => 'Wörtle-Wort entfernt',
        default     => $action,
    };
}
