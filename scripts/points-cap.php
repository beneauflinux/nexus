<?php
/**
 * Punkte-Tageslimit prüfen (nur lesend)
 * ============================================================================
 * Erklärt, warum ein Konto pro Runde nur noch den Mindestpunkt bekommt
 * (+1 Punkt, +1 XP) – egal in welchem Spiel und unabhängig vom Benutzernamen.
 *
 * Drei Ursachen kommen in Frage:
 *   1. Das Tageslimit aus cap_reward() (POINTS_DAILY_CAP) ist ausgeschöpft.
 *      Dann bringen alle weiteren Runden bis Mitternacht den Mindestpunkt.
 *   2. Die Runde selbst ergab 0 Punkte (z. B. ein sofortiges Aus in einem
 *      Arcade-Spiel). Jede abgeschlossene Partie sichert mindestens einen
 *      Punkt – auch ohne Limit.
 *   3. Das Ergebnis war von Haus aus schwach: Manche Spiele zahlen für ein
 *      kleines Ergebnis regulär nur einen Punkt (Block Blast etwa unter 50
 *      Rohpunkten). Dann ist +1 weder Fehler noch Limit.
 *
 * Ein Admin kann das Limit befristet erhöhen: +500 Punkte für heute oder ein
 * Freipass bis Mitternacht. Beides steht in `user_stats` und wird hier
 * mitgerechnet. Der alte Reset (`daily_cap_reset_at`) wird nur noch als
 * Altdatum angezeigt. Er startet das Tagesfenster nicht neu.
 *
 * Wichtig für Altdaten: Früher zählte die Abfrage nur `created_at >= CURDATE()`
 * ohne Obergrenze. Eine positive Buchung mit einem Datum in der Zukunft (falsch
 * gestellte Serveruhr oder manuelle Korrektur) erfüllte das für immer – das
 * Limit war dauerhaft "erreicht", obwohl seit Tagen nichts verdient wurde.
 * Seit der Korrektur zählt nur das Fenster des aktuellen Kalendertages. Dieses
 * Skript listet solche Zukunftsbuchungen auf und ändert selbst nichts.
 *
 * Aufruf:
 *   php scripts/points-cap.php                    # Konten, die am Limit hängen
 *   php scripts/points-cap.php <Benutzername|ID>  # ein Konto im Detail
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur auf der Kommandozeile.\n");
}

require_once __DIR__ . '/../includes/init.php';

const PC_DETAIL_ROWS = 10;

function pc_nf($value): string
{
    return number_format((float)$value, 0, ',', '.');
}

$cap = (int)POINTS_DAILY_CAP;
$arg = trim((string)($argv[1] ?? ''));

echo "Punkte-Tageslimit – Diagnose\n";
echo str_repeat('=', 27) . "\n";
echo 'Datenbank: ' . DB_NAME . ' auf ' . DB_HOST . ' · ' . date('d.m.Y H:i') . "\n";
echo 'Basis-Tageslimit (POINTS_DAILY_CAP): ' . pc_nf($cap) . " Punkte\n";

// ---------------------------------------------------------------- Sammelmodus

if ($arg === '') {
    echo "\nKonten, bei denen alle positiven Buchungen seit Mitternacht das\n";
    echo "individuelle Tageslimit erreichen (inkl. Zusatz, ohne Freipass):\n\n";

    $rows = dbq(
        'SELECT u.id, u.username, SUM(t.delta) AS earned_today,
                s.daily_cap_bonus, s.daily_cap_bonus_date, s.daily_cap_free_pass_date,
                (s.daily_cap_bonus_date = CURDATE()) AS bonus_today,
                (s.daily_cap_free_pass_date = CURDATE()) AS free_pass_today
           FROM point_transactions t
           JOIN users u ON u.id = t.user_id
           LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE ' . points_daily_window_sql() . '
          GROUP BY u.id, u.username, s.daily_cap_bonus, s.daily_cap_bonus_date, s.daily_cap_free_pass_date
         HAVING earned_today >= ?
          ORDER BY earned_today DESC
          LIMIT 50',
        [$cap]
    )->fetchAll();

    $atLimit = [];
    foreach ($rows as $row) {
        $bonus = (int)($row['bonus_today'] ?? 0) === 1 ? max(0, (int)$row['daily_cap_bonus']) : 0;
        $freePass = (int)($row['free_pass_today'] ?? 0) === 1;
        $limit = points_cap_limit_for_bonus($bonus);
        $bounded = (int)($row['earned_today'] ?? 0);
        if ($freePass || $bounded < $limit) continue;
        $row['bounded'] = $bounded;
        $row['limit'] = $limit;
        $row['bonus'] = $bonus;
        $atLimit[] = $row;
    }

    if (!$atLimit) {
        echo "  Kein Konto hat heute die individuelle Grenze erreicht.\n";
        echo "\nHinweis: Der Stand gilt für den laufenden Tag; das Limit endet um Mitternacht.\n";
        exit(0);
    }

    $fmt = "  %-24s %-7s %14s %14s %10s\n";
    printf($fmt, 'Konto', 'ID', 'heute', 'Limit', 'Zusatz');
    foreach ($atLimit as $row) {
        printf(
            $fmt,
            '@' . $row['username'],
            (int)$row['id'],
            pc_nf($row['bounded']),
            pc_nf($row['limit']),
            '+' . pc_nf($row['bonus'])
        );
    }

    echo "\nheute   = Tagesfenster ab Mitternacht; ein alter Reset ist nur Anzeige\n";
    echo "Limit   = Basis " . pc_nf($cap) . " plus heutiger Zusatz\n";
    echo "Freipass-Konten haben heute kein Limit und werden nicht gelistet.\n";
    echo "\nDetailansicht: php scripts/points-cap.php <Benutzername|ID>\n";
    exit(0);
}

// ---------------------------------------------------------------- Detailmodus

// Benutzername zuerst: Auch reine Ziffern sind gültige Benutzernamen.
$user = db_row('SELECT id, username FROM users WHERE username = ?', [$arg]);
if (!$user && ctype_digit($arg)) {
    $user = db_row('SELECT id, username FROM users WHERE id = ?', [(int)$arg]);
}

if (!$user) {
    echo "\nKonto \"" . $arg . "\" wurde nicht gefunden.\n";
    exit(1);
}

$userId  = (int)$user['id'];
$stats   = db_row('SELECT * FROM user_stats WHERE user_id = ?', [$userId]) ?? [];
$capStatus = points_cap_state($userId);
$bounded = $capStatus['earned'];
$futureSum = (int)db_val(
    'SELECT COALESCE(SUM(delta), 0) FROM point_transactions
      WHERE user_id = ? AND delta > 0 AND created_at >= CURDATE() + INTERVAL 1 DAY',
    [$userId]
);
$futureCount = (int)db_val(
    'SELECT COUNT(*) FROM point_transactions
      WHERE user_id = ? AND delta > 0 AND created_at >= CURDATE() + INTERVAL 1 DAY',
    [$userId]
);
$resetAt = (string)($stats['daily_cap_reset_at'] ?? '');
$bonus = $capStatus['bonus'];
$freePass = $capStatus['free_pass'];
$limit = $capStatus['limit'];
$remaining = $capStatus['remaining'];

echo "\nKonto: @" . $user['username'] . ' (ID ' . $userId . ")\n";
echo 'Punkte gesamt: ' . pc_nf($stats['total_points'] ?? 0)
    . ' · ausgegeben: ' . pc_nf($stats['points_spent'] ?? 0)
    . ' · Guthaben: ' . pc_nf(max(0, (int)($stats['total_points'] ?? 0) - (int)($stats['points_spent'] ?? 0))) . "\n";
echo 'XP: ' . pc_nf($stats['total_xp'] ?? 0) . ' · Level ' . (int)($stats['level'] ?? 1) . "\n";

echo "\nHeute gezählt (Tagesfenster): " . pc_nf($bounded) . ' von ' . pc_nf($limit)
    . ($freePass ? ' · Freipass aktiv' : ' · Rest: ' . pc_nf($remaining)) . "\n";
echo 'Zusatz heute: +' . pc_nf($bonus) . ($freePass ? ' · Freipass bis Mitternacht' : '') . "\n";
echo 'Letzter alter Limit-Reset: ' . ($resetAt !== '' ? $resetAt . ' (nur Anzeige)' : '–') . "\n";
echo 'Buchungen mit Datum in der Zukunft: ' . pc_nf($futureCount)
    . ' · Summe ' . pc_nf($futureSum) . "\n";

$todayRows = dbq(
    'SELECT id, delta, reason, created_at FROM point_transactions
      WHERE user_id = ? AND delta > 0
        AND created_at >= CURDATE()
        AND created_at < CURDATE() + INTERVAL 1 DAY
      ORDER BY created_at DESC, id DESC
      LIMIT ' . PC_DETAIL_ROWS,
    [$userId]
)->fetchAll();

if ($todayRows) {
    echo "\nHeutige Buchungen (neueste zuerst, max. " . PC_DETAIL_ROWS . "):\n";
    foreach ($todayRows as $row) {
        echo '  #' . (int)$row['id'] . '  ' . $row['created_at'] . '  +' . pc_nf($row['delta'])
            . '  "' . mb_substr((string)$row['reason'], 0, 80, 'UTF-8') . "\"\n";
    }
}

// Die zuletzt gewerteten Runden zeigen, ob wirklich jede Runde nur den
// Mindestpunkt gebucht hat – unabhängig von der Buchungsliste oben.
$rounds = dbq(
    'SELECT gs.created_at, g.game_key, gs.difficulty, gs.score_value,
            gs.points_earned, gs.xp_earned, gs.won
       FROM game_scores gs
       JOIN games g ON g.id = gs.game_id
      WHERE gs.user_id = ?
      ORDER BY gs.id DESC
      LIMIT 8',
    [$userId]
)->fetchAll();

if ($rounds) {
    echo "\nLetzte gewertete Runden (neueste zuerst, max. 8):\n";
    foreach ($rounds as $row) {
        echo '  ' . $row['created_at'] . '  ' . str_pad((string)$row['game_key'], 14)
            . ' ' . str_pad((string)$row['difficulty'], 7)
            . '  Rohwert ' . str_pad(pc_nf($row['score_value']), 6, ' ', STR_PAD_LEFT)
            . '  +' . pc_nf($row['points_earned']) . ' Punkte  +' . pc_nf($row['xp_earned']) . ' XP'
            . '  ' . (!empty($row['won']) ? 'Sieg' : 'Niederlage') . "\n";
    }
}

if ($futureSum > 0) {
    echo "\nBuchungen mit Zukunftsdatum (zählen nicht ins Tagesfenster):\n";
    $futureRows = dbq(
        'SELECT id, delta, reason, created_at FROM point_transactions
          WHERE user_id = ? AND delta > 0 AND created_at >= CURDATE() + INTERVAL 1 DAY
          ORDER BY created_at ASC
          LIMIT ' . PC_DETAIL_ROWS,
        [$userId]
    )->fetchAll();
    foreach ($futureRows as $row) {
        echo '  #' . (int)$row['id'] . '  ' . $row['created_at'] . '  +' . pc_nf($row['delta'])
            . '  "' . mb_substr((string)$row['reason'], 0, 80, 'UTF-8') . "\"\n";
    }
    if ($futureCount > count($futureRows)) {
        echo '  … und ' . pc_nf($futureCount - count($futureRows)) . " weitere\n";
    }
}

// ---------------------------------------------------------------- Bewertung

echo "\nBewertung:\n";
if ($freePass) {
    echo "  Für heute ist ein Freipass aktiv. Bis Mitternacht zählt jede Runde\n";
    echo "  voll; danach gilt wieder das normale Limit.\n";
} elseif ($bounded >= $limit) {
    echo "  Das individuelle Tageslimit ist für heute ausgeschöpft. Bis Mitternacht bringt\n";
    echo "  jede Runde nur den Mindestpunkt (+1 Punkt, +1 XP); danach verdient\n";
    echo "  das Konto wieder normal. Das ist keine Kontosperre.\n";
    if ($futureSum > 0) {
        echo "  Zusätzlich liegen " . pc_nf($futureCount) . " Buchung(en) mit Zukunftsdatum vor\n";
        echo "  (Summe " . pc_nf($futureSum) . "); sie zählen nicht mit.\n";
    }
} elseif ($futureSum > 0) {
    echo "  Ursache gefunden: positive Buchungen mit einem Datum in der Zukunft\n";
    echo "  haben das Limit früher dauerhaft ausgeschöpft. Mit dieser Fassung\n";
    echo "  zählen sie nicht ins Tagesfenster – das Konto verdient dann wieder\n";
    echo "  normal, ohne dass Daten gelöscht werden müssen. Empfehlung: die\n";
    echo "  Buchungen prüfen (falsche Serveruhr oder manuelle Korrektur).\n";
} else {
    echo "  Kein Limitproblem: unter dem Tageslimit und keine Zukunftsbuchung.\n";
    echo "  Einzelne +1-Runden sind dann normal: 0 Punkte ergeben den Mindest-\n";
    echo "  punkt, und manche Spiele zahlen für ein schwaches Ergebnis regulär\n";
    echo "  nur 1 Punkt (Block Blast z. B. unter 50 Rohpunkten). Vergleiche die\n";
    echo "  Spalte \"Rohwert\" oben. Bringt dagegen jede Runde mit gutem Rohwert\n";
    echo "  nur +1, dann Runde und Antwort von /api/submit-score.php prüfen.\n";
}

exit(0);
