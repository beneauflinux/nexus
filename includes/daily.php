<?php
/**
 * Tägliche Challenge.
 * ============================================================================
 * Pro Tag und Spiel gibt es genau einen Seed, den alle Spieler gemeinsam
 * nutzen. Der Versuch wird beim Start in daily_attempts angelegt – damit ist
 * "ein Versuch pro Tag" durch den Primärschlüssel garantiert und ein
 * abgebrochener Versuch verbraucht den Tag.
 *
 * Blockfill und Kronendoku laufen über genau drei Level bzw. Rätsel; nach
 * dem letzten wird automatisch gewertet. Die Tagesrangliste sortiert nach der
 * serverseitig gemessenen Dauer (schnellste Zeit gewinnt), nicht nach Anzahl.
 *
 * Punkte: die normale, serverseitig geprüfte Bewertung des Spiels plus
 *   - Tagesbonus 20 % (höchstens 60 Punkte)
 *   - Serienbonus 10 Punkte je Folgetag (höchstens 50)
 * Die Serie (user_daily_streaks) ist global über alle Spiele: der erste
 * Abschluss eines Tages verlängert sie, weitere Spiele am selben Tag nicht.
 */

/**
 * Spiele mit Tages-Challenge (nur serverseitig erzeugte Runden).
 * Premium-Spiele bleiben sichtbar; ob der Spieler die Challenge starten darf,
 * prüfen daily_start() und die Start-APIs über die Spielfreischaltung.
 */
function daily_games(): array
{
    static $catalog = null;
    if ($catalog === null) {
        $catalog = [
        'blockfill' => [
            'label'        => 'Blockfill',
            'order'        => 'asc',
            'score_label'  => 'Zeit',
            'value_format' => 'time',
            'levels'       => 3,
        ],
        'meowdoku' => [
            'label'        => 'Kronendoku',
            'order'        => 'asc',
            'score_label'  => 'Zeit',
            'value_format' => 'time',
            'levels'       => 3,
            'note'         => 'gleiches Rätsel für alle',
            'rule'         => 'gleiches Rätsel für alle · schnellste Serverzeit gewinnt',
        ],
        'connect-tracks' => [
            'label'        => 'Gleiswerk',
            'order'        => 'asc',
            'score_label'  => 'Zeit',
            'value_format' => 'time',
            'levels'       => 3,
            'note'         => 'gleiches Rätsel für alle',
            'rule'         => 'gleiches Rätsel für alle · schnellste Serverzeit gewinnt',
        ],
        'flappy' => [
            'label'        => 'Flattervogel',
            'order'        => 'desc',
            'score_label'  => 'Röhren',
            'value_format' => 'number',
        ],
        'stack' => [
            'label'        => 'Stack Tower',
            'order'        => 'desc',
            'score_label'  => 'Blöcke',
            'value_format' => 'number',
        ],
        'snake' => [
            'label'        => 'Schlange',
            'order'        => 'desc',
            'score_label'  => 'Futter',
            'value_format' => 'number',
        ],
        'wordle' => [
            'label'        => 'Wörtle',
            'order'        => 'asc',
            'score_label'  => 'Versuche',
            'value_format' => 'number',
        ],
        'connect-four' => [
            'label'        => 'Vier gewinnt',
            'order'        => 'desc',
            'score_label'  => 'Ergebnis',
            'value_format' => 'result',
            'note'         => 'gleiche KI-Stufe für alle',
            'rule'         => 'gleiche KI-Stufe für alle · Sieg zählt, schnellster Sieg gewinnt',
        ],
        'pong' => [
            'label'        => 'Pong',
            'order'        => 'desc',
            'score_label'  => 'Ergebnis',
            'value_format' => 'result',
            'note'         => 'gleiche KI-Stufe für alle',
            'rule'         => 'gleiche KI-Stufe für alle · Sieg zählt, schnellster Sieg gewinnt',
        ],
        ];
    }

    // Vor der Migration/frischen Installation bleibt der statische Katalog
    // sichtbar; danach entscheidet ausschließlich die Datenbank.
    if (!db_table_exists('games')) {
        return $catalog;
    }
    $active = dbq(
        'SELECT game_key FROM games WHERE is_active = 1'
    )->fetchAll(PDO::FETCH_COLUMN);
    return array_intersect_key($catalog, array_flip($active));
}

function daily_config(string $gameKey): ?array
{
    return daily_games()[$gameKey] ?? null;
}

/**
 * Schwierigkeit einer Tages-Challenge: rotiert täglich zwischen Leicht,
 * Mittel und Schwer. Boss ist bewusst ausgenommen – die Tages-Challenge
 * bleibt eine faire Runde für alle.
 */
function daily_difficulty(string $date): string
{
    $levels = ['easy', 'medium', 'hard'];
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $index = $day ? (int)$day->format('z') : (int)date('z', strtotime($date));
    return $levels[$index % count($levels)];
}

/** Anzeige eines Daily-Werts (Zeit oder Zahl). */
function daily_value(string $gameKey, int $value): string
{
    $cfg = daily_config($gameKey);
    if (($cfg['value_format'] ?? '') === 'result') return 'Gewertet';
    return ($cfg['value_format'] ?? '') === 'time' ? format_time($value) : nf($value);
}

/** Spiele, deren Tageswertung nach Ergebnis und Siegzeit geht. */
function daily_result_games(): array
{
    return ['connect-four', 'pong'];
}

function daily_is_result_game(string $gameKey): bool
{
    return in_array($gameKey, daily_result_games(), true);
}

/**
 * Ergebnis eines Tagesversuchs aus dem serverseitigen Detail.
 *
 * Der Punktwert ist für die Rangliste nicht aussagekräftig: Dort zählen
 * Sieg/Niederlage und bei einem Sieg die benötigte Zeit. Die Zeit wird aus
 * Start und Abschluss des Tagesversuchs berechnet, damit sie auch für alte
 * Versuche ohne eigene Dauer im Detail-JSON verfügbar ist.
 *
 * @return array{outcome:string,won:bool,draw:bool,lost:bool,duration:?int,label:string}
 */
function daily_result(array $attempt): array
{
    $outcome = '';
    if (!empty($attempt['detail_json'])) {
        $detail = json_decode((string)$attempt['detail_json'], true);
        if (is_array($detail)) $outcome = (string)($detail['outcome'] ?? '');
    }
    if (!in_array($outcome, ['win', 'draw', 'loss'], true)) $outcome = 'unknown';

    $duration = null;
    if (!empty($attempt['started_at']) && !empty($attempt['finished_at'])) {
        $start = strtotime((string)$attempt['started_at']);
        $end = strtotime((string)$attempt['finished_at']);
        if ($start !== false && $end !== false && $end >= $start) {
            $duration = $end - $start;
        }
    }

    return [
        'outcome'  => $outcome,
        'won'      => $outcome === 'win',
        'draw'     => $outcome === 'draw',
        'lost'     => $outcome === 'loss',
        'duration' => $duration,
        'label'    => ['win' => 'Gewonnen', 'draw' => 'Unentschieden', 'loss' => 'Verloren'][$outcome] ?? 'Gewertet',
    ];
}

/** Kompatibilitäts-Wrapper für bestehende Vier-gewinnt-Aufrufer. */
function daily_connect_four_result(array $attempt): array
{
    return daily_result($attempt);
}

/** Siegzeit anzeigen; Niederlagen und Remis haben keine Wettkampfzeit. */
function daily_result_time(array $result): string
{
    if (empty($result['won']) || !isset($result['duration'])) return '–';
    return format_time((int)$result['duration']);
}

function daily_connect_four_time(array $result): string
{
    return daily_result_time($result);
}

/** Sortierschlüssel der Ergebnisse: Sieg vor Remis vor Niederlage. */
function daily_result_outcome_rank(string $outcome): int
{
    return ['win' => 0, 'draw' => 1, 'loss' => 2][$outcome] ?? 3;
}

function daily_connect_four_outcome_rank(string $outcome): int
{
    return daily_result_outcome_rank($outcome);
}

/** SQL-Ausdruck für den Ergebnis-Rang (MariaDB JSON-Funktionen). */
function daily_result_sql_outcome(string $alias = 'da'): string
{
    return "CASE COALESCE(JSON_UNQUOTE(JSON_EXTRACT({$alias}.detail_json, '$.outcome')), '') "
        . "WHEN 'win' THEN 0 WHEN 'draw' THEN 1 WHEN 'loss' THEN 2 ELSE 3 END";
}

function daily_connect_four_sql_outcome(string $alias = 'da'): string
{
    return daily_result_sql_outcome($alias);
}

/** SQL-Ausdruck für die benötigte Zeit eines Tagesversuchs. */
function daily_result_sql_duration(string $alias = 'da'): string
{
    return "GREATEST(0, TIMESTAMPDIFF(SECOND, {$alias}.started_at, {$alias}.finished_at))";
}

function daily_connect_four_sql_duration(string $alias = 'da'): string
{
    return daily_result_sql_duration($alias);
}

/** Heutiges Datum aus der Datenbank (eine Zeitquelle für alle Prüfungen). */
function daily_today(): string
{
    return (string)db_val('SELECT CURDATE()');
}

/** Sekunden bis Mitternacht (Serverzeit). */
function daily_ends_in(): int
{
    return max(0, (int)db_val('SELECT TIMESTAMPDIFF(SECOND, NOW(), CURDATE() + INTERVAL 1 DAY)'));
}

/** Tageszeile lesen, beim ersten Aufruf mit zufälligem Seed anlegen. */
function daily_challenge(string $gameKey): ?array
{
    $cfg = daily_config($gameKey);
    if (!$cfg) return null;

    $date = daily_today();
    $row = db_row('SELECT * FROM daily_challenges WHERE challenge_date = ? AND game_key = ?', [$date, $gameKey]);
    if ($row) return $row;

    try {
        dbq(
            'INSERT INTO daily_challenges (challenge_date, game_key, difficulty, seed, created_at)
             VALUES (?, ?, ?, ?, NOW())',
            [$date, $gameKey, daily_difficulty($date), random_int(0, 4294967295)]
        );
    } catch (PDOException $e) {
        // Paralleler Request hat die Zeile bereits angelegt – unten neu lesen.
    }
    return db_row('SELECT * FROM daily_challenges WHERE challenge_date = ? AND game_key = ?', [$date, $gameKey]);
}

/** Rundenkontext für ein Spiel (Seed + Tagesmarke). */
function daily_meta(string $gameKey, string $date, int $seed): array
{
    $meta = ['daily' => $date];
    if (in_array($gameKey, ['blockfill', 'meowdoku', 'connect-tracks', 'flappy', 'wordle', 'stack', 'snake', 'pong'], true)) {
        $meta['seed'] = $seed;
    }
    // Snake spielt die Tages-Challenge immer in der Original-Version,
    // damit alle dieselben Bedingungen haben.
    if ($gameKey === 'snake') {
        $meta['variant'] = 'original';
    }
    if ($gameKey === 'blockfill' || $gameKey === 'meowdoku' || $gameKey === 'connect-tracks') {
        $cfg = daily_config($gameKey);
        $meta['levels'] = [];
        $meta['daily_levels'] = max(1, (int)($cfg['levels'] ?? 3));
    }
    return $meta;
}

/** Tagesmarke einer Session (null = normale Runde). */
function daily_session_date(array $session): ?string
{
    if (!empty($session['state_json'])) {
        $state = json_decode((string)$session['state_json'], true);
        if (is_array($state) && !empty($state['daily']) && is_string($state['daily'])) {
            return $state['daily'];
        }
    }
    // Fallback für Spielzustände, die die Marke nicht mitführen: der Versuch
    // hängt eindeutig an der Session, also gilt dessen Tag.
    if (!empty($session['id'])) {
        $date = db_val('SELECT challenge_date FROM daily_attempts WHERE session_id = ?', [(int)$session['id']]);
        if ($date) return (string)$date;
    }
    return null;
}

/** Versuch eines Spielers für heute (optional anderes Spiel). */
function daily_attempt(int $userId, string $gameKey, ?string $date = null): ?array
{
    return db_row(
        'SELECT * FROM daily_attempts WHERE challenge_date = ? AND game_key = ? AND user_id = ?',
        [$date ?? daily_today(), $gameKey, $userId]
    );
}

/**
 * Versuchs-Status für die Anzeige. Ist die Session bereits abgerechnet, gilt
 * der Versuch als gewertet – auch wenn finished_at nie gesetzt wurde (Altfall
 * nach dem früheren Fehler mit verlorener Tagesmarke). Rein lesend: es wird
 * nichts gespeichert und nichts nachgewertet.
 */
function daily_attempt_view(array $attempt): array
{
    if ($attempt['finished_at'] !== null) return $attempt;

    $session = db_row(
        'SELECT id, status, finished_at, game_id, difficulty FROM game_sessions WHERE id = ?',
        [(int)$attempt['session_id']]
    );
    if (!$session || $session['status'] === 'active') return $attempt;

    $finishedAt = (string)($session['finished_at'] ?? '') !== ''
        ? (string)$session['finished_at']
        : (string)db_val('SELECT NOW()');
    $scored = db_row(
        'SELECT score_value, points_earned, assisted FROM game_scores
          WHERE user_id = ? AND game_id = ? AND difficulty = ?
            AND created_at BETWEEN DATE_SUB(?, INTERVAL 60 SECOND) AND DATE_ADD(?, INTERVAL 60 SECOND)
          ORDER BY id DESC LIMIT 1',
        [(int)$attempt['user_id'], (int)$session['game_id'], (string)$session['difficulty'], $finishedAt, $finishedAt]
    );

    $attempt['finished_at'] = $finishedAt;
    $attempt['score_value'] = (int)($scored['score_value'] ?? 0);
    $attempt['points'] = (int)($scored['points_earned'] ?? 0);
    $attempt['assisted'] = ((int)($attempt['assisted'] ?? 0) || (int)($scored['assisted'] ?? 0)) ? 1 : 0;
    $attempt['view_closed'] = true;
    return $attempt;
}

/**
 * SQL-Ausdruck für die aktuelle Tages-Serie eines Spielers.
 *
 * Eine Serie zählt nur, solange der letzte Abschluss heute oder gestern
 * liegt. Ältere oder fehlende Abschlüsse ergeben 0.
 */
function daily_streak_sql_current(string $alias = 'ds'): string
{
    return "CASE WHEN {$alias}.last_date >= DATE_SUB(CURDATE(), INTERVAL 1 DAY)"
        . " THEN {$alias}.current_streak ELSE 0 END";
}

/**
 * Serie eines Spielers (0/0, wenn noch keine).
 *
 * Eine verfallene Serie – letzter Abschluss vor gestern oder ohne Datum –
 * gilt als 0. Die längste Serie bleibt unabhängig davon erhalten.
 *
 * @return array{current:int,longest:int,last_date:?string}
 */
function daily_streak(int $userId): array
{
    $row = db_row(
        'SELECT ' . daily_streak_sql_current('user_daily_streaks') . ' AS current_streak, longest_streak, last_date
           FROM user_daily_streaks WHERE user_id = ?',
        [$userId]
    );
    if (!$row) {
        return ['current' => 0, 'longest' => 0, 'last_date' => null];
    }
    return [
        'current' => (int)$row['current_streak'],
        'longest' => (int)$row['longest_streak'],
        'last_date' => $row['last_date'],
    ];
}

/**
 * Hinweis, wenn eine bestehende Serie heute noch nicht gesichert ist.
 *
 * Die Serie lebt weiter, solange der letzte Abschluss gestern war (oder
 * heute). War der letzte Abschluss gestern und wurde heute noch keine
 * Tages-Challenge abgeschlossen, verfällt sie um Mitternacht. Liegt der
 * letzte Abschluss länger zurück, ist die Serie bereits verloren – dann
 * gibt es nichts mehr zu warnen. Ein laufender Versuch wird als Link zum
 * Fortsetzen angeboten, zählt aber erst nach seinem Abschluss.
 *
 * @return array{streak:int,ends_in:int,attempt_game:?string,attempt_label:?string,url:string,cta:string}|null
 */
function daily_streak_warning(int $userId): ?array
{
    if (!db_table_exists('user_daily_streaks') || !db_table_exists('daily_attempts')) return null;

    $row = db_row(
        'SELECT current_streak, (last_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY)) AS at_risk
           FROM user_daily_streaks WHERE user_id = ?',
        [$userId]
    );
    if (!$row || (int)$row['current_streak'] <= 0 || (int)($row['at_risk'] ?? 0) !== 1) {
        return null;
    }

    // Nur ein wirklich laufender Versuch lässt sich fortsetzen. Ist die
    // Session schon abgerechnet, gilt der Versuch wie in daily_attempt_view()
    // als gewertet und wird hier nicht als offener Versuch angeboten.
    $attemptGame = db_val(
        'SELECT da.game_key
           FROM daily_attempts da
           JOIN game_sessions gs ON gs.id = da.session_id
          WHERE da.user_id = ? AND da.challenge_date = CURDATE()
            AND da.finished_at IS NULL AND gs.status = "active"
          ORDER BY da.started_at DESC, da.game_key ASC
          LIMIT 1',
        [$userId]
    );
    $attemptGame = is_string($attemptGame) && $attemptGame !== '' ? $attemptGame : null;
    $cfg = $attemptGame !== null ? daily_config($attemptGame) : null;

    return [
        'streak'        => (int)$row['current_streak'],
        'ends_in'       => daily_ends_in(),
        'attempt_game'  => $cfg ? $attemptGame : null,
        'attempt_label' => $cfg ? (string)$cfg['label'] : null,
        'url'           => $cfg ? game_url((string)$attemptGame) . '?daily=1' : url('daily.php'),
        'cta'           => $cfg ? 'Versuch fortsetzen' : 'Serie retten',
    ];
}

/**
 * Tages-Challenge starten: Versuch anlegen und Session mit Tagesseed erzeugen.
 * Ein zweiter Start am selben Tag wird abgelehnt (auch nach Abbruch).
 */
function daily_start(string $gameKey): string
{
    $user = current_user();
    if (!$user) json_error('Nicht eingeloggt.', 401);
    if (!daily_config($gameKey)) json_error('Für dieses Spiel gibt es keine Tages-Challenge.', 400);

    // Auch Besitzer eines laufenden Versuchs brauchen die Freischaltung: Der
    // Versuch könnte aus der Zeit stammen, als das Spiel noch frei war.
    $dailyGame = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
    if ($dailyGame && !store_game_unlocked((int)$user['id'], $dailyGame)) {
        json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $challenge = daily_challenge($gameKey);
        if (!$challenge) {
            $pdo->rollBack();
            json_error('Tages-Challenge konnte nicht geladen werden.', 503);
        }
        $date = (string)$challenge['challenge_date'];

        // Laufenden Versuch fortsetzen: Der Spielstand liegt serverseitig in
        // der Session, ein zweiter Start würde den Versuch sonst zur Sackgasse
        // machen ("Versuch läuft", aber kein Weg zurück ins Spiel).
        $existing = daily_attempt((int)$user['id'], $gameKey, $date);
        if ($existing) {
            if ($existing['finished_at'] !== null) {
                $pdo->rollBack();
                json_error('Du hast die Tages-Challenge heute bereits gespielt – ein Versuch pro Tag.', 409);
            }
            $sessionId = (int)$existing['session_id'];
            $session = db_row('SELECT id, token, status, finished_at, game_id, difficulty FROM game_sessions WHERE id = ?', [$sessionId]);
            if ($session && $session['status'] === 'active') {
                $pdo->commit();
                return (string)$session['token'];
            }

            // Die Session ist abgerechnet (nur die Wertung setzt "finished"), der
            // Versuch steht aber noch offen – etwa nach dem früheren Fehler, bei
            // dem die Tagesmarke verloren ging. Dann den Versuch nur noch
            // schließen: Ein zweiter Lauf wäre eine zusätzliche Wertung und
            // würde die bereits vergebenen Punkte verändern.
            if ($session) {
                $finishedAt = (string)($session['finished_at'] ?? '') !== ''
                    ? (string)$session['finished_at']
                    : (string)db_val('SELECT NOW()');
                $scored = db_row(
                    'SELECT score_value, points_earned, assisted FROM game_scores
                      WHERE user_id = ? AND game_id = ? AND difficulty = ?
                        AND created_at BETWEEN DATE_SUB(?, INTERVAL 60 SECOND) AND DATE_ADD(?, INTERVAL 60 SECOND)
                      ORDER BY id DESC LIMIT 1',
                    [(int)$user['id'], (int)$session['game_id'], (string)$session['difficulty'], $finishedAt, $finishedAt]
                );
                $pdo->prepare(
                    'UPDATE daily_attempts
                        SET finished_at = ?, score_value = ?, points = ?, assisted = ?, detail_json = COALESCE(detail_json, ?)
                      WHERE challenge_date = ? AND game_key = ? AND user_id = ? AND finished_at IS NULL'
                )->execute([
                    $finishedAt,
                    (int)($scored['score_value'] ?? 0),
                    (int)($scored['points_earned'] ?? 0),
                    (int)($scored['assisted'] ?? 0) ? 1 : 0,
                    json_encode(['closed_on_resume' => true], JSON_UNESCAPED_UNICODE),
                    $date,
                    $gameKey,
                    (int)$user['id'],
                ]);
                $pdo->commit();
                json_error('Die Tages-Challenge wurde heute bereits gewertet – der Versuch ist abgeschlossen.', 409);
            }
            $pdo->rollBack();
            json_error('Der laufende Versuch konnte nicht geladen werden. Bitte lade die Seite neu.', 503);
        }

        $token = start_game_session(
            $gameKey,
            (string)$challenge['difficulty'],
            daily_meta($gameKey, $date, (int)$challenge['seed'])
        );
        $sessionId = (int)db_val('SELECT id FROM game_sessions WHERE token = ?', [$token]);

        try {
            $pdo->prepare(
                'INSERT INTO daily_attempts (challenge_date, game_key, user_id, session_id, started_at)
                 VALUES (?, ?, ?, ?, NOW())'
            )->execute([$date, $gameKey, (int)$user['id'], $sessionId]);
        } catch (PDOException $e) {
            $pdo->rollBack();
            json_error('Du hast die Tages-Challenge heute schon gestartet – ein Versuch pro Tag.', 409);
        }

        $pdo->commit();
        return $token;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] daily_start: ' . $e->getMessage());
        json_error('Tages-Challenge konnte nicht gestartet werden.', 500);
    }
}

/**
 * Versuch prüfen, Serie fortschreiben und Boni auf die Bewertung addieren.
 * Muss innerhalb der Transaktion von evaluate_and_award laufen.
 */
function daily_apply_bonus(PDO $pdo, array $session, array $eval): array
{
    $date = daily_session_date($session);
    if ($date === null) return $eval;

    if ($date !== daily_today()) {
        json_error('Die Tages-Challenge ist abgelaufen – der Versuch zählt nur am selben Tag.', 422);
    }

    $stmt = $pdo->prepare(
        'SELECT * FROM daily_attempts
          WHERE challenge_date = ? AND game_key = ? AND user_id = ? FOR UPDATE'
    );
    $stmt->execute([$date, $session['game_key'], (int)$session['user_id']]);
    $attempt = $stmt->fetch();
    if (!$attempt || (int)$attempt['session_id'] !== (int)$session['id']) {
        json_error('Tages-Challenge-Versuch nicht gefunden.', 409);
    }
    if ($attempt['finished_at'] !== null) {
        json_error('Die Tages-Challenge wurde bereits gewertet.', 409);
    }

    // Serie global: nur der erste Abschluss eines Tages zählt.
    $stmt = $pdo->prepare('SELECT * FROM user_daily_streaks WHERE user_id = ? FOR UPDATE');
    $stmt->execute([(int)$session['user_id']]);
    $streak = $stmt->fetch() ?: null;

    $today = daily_today();
    $yesterday = (string)db_val('SELECT DATE_SUB(?, INTERVAL 1 DAY)', [$today]);
    $firstToday = !$streak || (string)$streak['last_date'] !== $today;

    $current = $streak ? (int)$streak['current_streak'] : 0;
    if ($firstToday) {
        $current = ($streak && (string)$streak['last_date'] === $yesterday) ? $current + 1 : 1;
    }
    $longest = max($streak ? (int)$streak['longest_streak'] : 0, $current);
    $lastDate = $firstToday ? $today : (string)$streak['last_date'];

    if ($streak) {
        $pdo->prepare('UPDATE user_daily_streaks SET current_streak = ?, longest_streak = ?, last_date = ? WHERE user_id = ?')
            ->execute([$current, $longest, $lastDate, (int)$session['user_id']]);
    } else {
        $pdo->prepare('INSERT INTO user_daily_streaks (user_id, current_streak, longest_streak, last_date) VALUES (?, ?, ?, ?)')
            ->execute([(int)$session['user_id'], $current, $longest, $lastDate]);
    }

    // Bei Spielen mit Sofortgutschrift ist eval['points'] nur der Rest nach
    // der Vorauszahlung. Der Tagesbonus muss aber die gesamte Rundenleistung
    // würdigen, deshalb liefert die Spielwertung den Bonus-Grundwert mit.
    $bonusBase = max(0, (int)($eval['bonus_base'] ?? $eval['points']));
    $dailyBonus  = min(60, (int)floor($bonusBase * 0.2));
    $streakBonus = $firstToday ? min(50, 10 * max(0, $current - 1)) : 0;
    $bonus = $dailyBonus + $streakBonus;

    $eval['points'] += $bonus;
    $eval['xp'] += (int)ceil($bonus / 2);
    $eval['reason'] .= ' · Tages-Challenge +' . $bonus;
    $eval['detail']['daily'] = [
        'date' => $today,
        'streak' => $current,
        'bonus' => $bonus,
        'daily_bonus' => $dailyBonus,
        'streak_bonus' => $streakBonus,
    ];
    return $eval;
}

/**
 * Versuch nach der Bewertung abschließen (gleiche Transaktion).
 * Bei zeitbasierten Dailies zählt die serverseitige Dauer, nicht die
 * Levelzahl aus der normalen Spielwertung.
 *
 * @return array{score_value:int,value_format:string,score_label:string,points:int}|null
 */
function daily_finish(PDO $pdo, array $session, array $eval): ?array
{
    $date = daily_session_date($session);
    if ($date === null) return null;

    $cfg = daily_config((string)$session['game_key']);
    $isTime = ($cfg['value_format'] ?? '') === 'time';

    // assisted stammt aus der früheren Sudoku-Daily (bezahlte Tipps); alte
    // Versuche bleiben so markiert und von der Tagesrangliste ausgeschlossen.
    $assisted = (!empty($eval['assisted']) || (int)($eval['detail']['paid_hints'] ?? 0) > 0) ? 1 : 0;
    $scoreValue = (int)$eval['score_value'];
    if ($isTime) {
        $scoreValue = (int)($eval['detail']['duration'] ?? 0);
        if ($scoreValue <= 0) {
            $scoreValue = (int)db_val(
                'SELECT TIMESTAMPDIFF(SECOND, started_at, NOW()) FROM game_sessions WHERE id = ?',
                [(int)$session['id']]
            );
        }
        $scoreValue = max(0, $scoreValue);
    }

    // Der Daily-Versuch muss den tatsächlich gutgeschriebenen Gesamtbetrag
    // speichern, nicht nur den Rest nach einer Sofortgutschrift. Sonst
    // unterschätzen Rangliste und Daily-Ergebnis die Spielerleistung.
    $attemptPoints = max(0, (int)($eval['already_points'] ?? 0) + (int)($eval['points'] ?? 0));
    $pdo->prepare(
        'UPDATE daily_attempts
            SET finished_at = NOW(), score_value = ?, points = ?, assisted = ?, detail_json = ?
          WHERE challenge_date = ? AND game_key = ? AND user_id = ? AND finished_at IS NULL'
    )->execute([
        $scoreValue,
        $attemptPoints,
        $assisted,
        json_encode($eval['detail'], JSON_UNESCAPED_UNICODE),
        $date,
        $session['game_key'],
        (int)$session['user_id'],
    ]);

    return [
        'score_value'  => $scoreValue,
        'value_format' => $cfg['value_format'] ?? 'number',
        'score_label'  => $cfg['score_label'] ?? 'Wert',
        'points'       => $attemptPoints,
        'assisted'     => (bool)$assisted,
    ];
}

/** Beste abgeschlossene Versuche eines Tages. */
function daily_leaderboard(string $gameKey, string $date, int $limit = 10): array
{
    $cfg = daily_config($gameKey);
    $dir = ($cfg['order'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $limit = max(1, min(50, $limit));
    $isResult = daily_is_result_game($gameKey);
    $order = $isResult
        ? daily_result_sql_outcome('da') . ' ASC, '
            . daily_result_sql_duration('da') . ' ASC, da.finished_at ASC, da.user_id ASC'
        : 'da.score_value ' . $dir . ', da.finished_at ASC';

    return dbq(
        'SELECT da.user_id, u.username, u.avatar, da.score_value, da.points, da.started_at, da.finished_at,
                da.detail_json, ' . daily_result_sql_duration('da') . ' AS duration_seconds,
                COALESCE(ds.longest_streak, 0) AS longest_streak
           FROM daily_attempts da
           JOIN users u ON u.id = da.user_id
           LEFT JOIN user_daily_streaks ds ON ds.user_id = da.user_id
          WHERE da.challenge_date = ? AND da.game_key = ? AND da.finished_at IS NOT NULL
            AND da.assisted = 0
          ORDER BY ' . $order . '
          LIMIT ' . $limit,
        [$date, $gameKey]
    )->fetchAll();
}

/** Platz eines abgeschlossenen Versuchs in der Tageswertung. */
function daily_rank(string $gameKey, string $date, array $attempt): ?int
{
    if ($attempt['finished_at'] === null || !empty($attempt['assisted'])) return null;

    if (daily_is_result_game($gameKey)) {
        $result = daily_result($attempt);
        $outcomeRank = daily_result_outcome_rank($result['outcome']);
        $duration = $result['duration'] ?? 2147483647;
        $better = (int)db_val(
            'SELECT COUNT(*) FROM daily_attempts da
              WHERE da.challenge_date = ? AND da.game_key = ? AND da.finished_at IS NOT NULL
                AND da.assisted = 0
                AND (' . daily_result_sql_outcome('da') . ' < ?
                  OR (' . daily_result_sql_outcome('da') . ' = ? AND '
                        . daily_result_sql_duration('da') . ' < ?)
                  OR (' . daily_result_sql_outcome('da') . ' = ? AND '
                        . daily_result_sql_duration('da') . ' = ? AND da.finished_at < ?))',
            [$date, $gameKey, $outcomeRank, $outcomeRank, $duration, $outcomeRank, $duration, $attempt['finished_at']]
        );
        return $better + 1;
    }

    $cfg = daily_config($gameKey);
    $cmp = ($cfg['order'] ?? 'desc') === 'asc' ? '<' : '>';
    $better = (int)db_val(
        'SELECT COUNT(*) FROM daily_attempts
          WHERE challenge_date = ? AND game_key = ? AND finished_at IS NOT NULL
            AND assisted = 0
            AND (score_value ' . $cmp . ' ? OR (score_value = ? AND finished_at < ?))',
        [$date, $gameKey, (int)$attempt['score_value'], (int)$attempt['score_value'], $attempt['finished_at']]
    );
    return $better + 1;
}
