<?php
/**
 * Schach: Zeitkontrollen, Spieluhren und Elo-Wertung.
 * ============================================================================
 * Wird von init.php geladen, damit alle Schach-Endpunkte dieselben Regeln
 * verwenden. Die Tabellen chess_ratings / chess_rating_history werden über
 * database/migrate-chess-elo.sql angelegt.
 */

declare(strict_types=1);

const CHESS_ELO_START = 1200;
const CHESS_ELO_MIN   = 100;
const CHESS_ELO_MAX   = 3500;

/** Grenzen der einmaligen Selbsteinschätzung vor der ersten gewerteten Partie. */
const CHESS_ELO_SELF_MIN = 100;
const CHESS_ELO_SELF_MAX = 2000;

/**
 * Gilt eine Rating-Zeile noch als „nicht eingeschätzt“?
 *
 * Ohne gewertete Partie zählt nur eine ausdrückliche Selbsteinschätzung
 * (Spalte assessed_at). Fehlt die Spalte noch, gelten die 1200er-Zeilen aus
 * database/migrate-chess-elo.sql als uneingeschätzt – so werden auch
 * Bestandskonten vor ihrer ersten gewerteten Partie gefragt.
 */
function chess_rating_row_provisional(array $row): bool
{
    $games = (int)($row['bullet_games'] ?? 0)
           + (int)($row['blitz_games'] ?? 0)
           + (int)($row['rapid_games'] ?? 0);
    if ($games > 0) return false;

    if (array_key_exists('assessed_at', $row)) return empty($row['assessed_at']);

    return (int)($row['bullet'] ?? CHESS_ELO_START) === CHESS_ELO_START
        && (int)($row['blitz'] ?? CHESS_ELO_START) === CHESS_ELO_START
        && (int)($row['rapid'] ?? CHESS_ELO_START) === CHESS_ELO_START;
}

/** Gibt es die Spalte assessed_at schon (Migration ausgeführt)? */
function chess_rating_has_assessed_column(): bool
{
    static $has = null;
    if ($has !== null) return $has;
    try {
        db_val('SELECT assessed_at FROM chess_ratings LIMIT 1');
        $has = true;
    } catch (Throwable $e) {
        $has = false;
    }
    return $has;
}

/** Hat der Spieler seine Spielstärke schon eingeschätzt (oder bereits gespielt)? */
function chess_rating_has_assessment(int $userId): bool
{
    try {
        $row = db_row('SELECT * FROM chess_ratings WHERE user_id = ?', [$userId]);
    } catch (Throwable $e) {
        return false;
    }
    return $row ? !chess_rating_row_provisional($row) : false;
}

/**
 * Start-Elo aus der Selbsteinschätzung setzen (100–2000).
 * Nur solange noch keine gewertete Partie gespielt wurde – danach ändert
 * sich das Rating ausschließlich über Partien.
 */
function chess_rating_set_initial(int $userId, int $rating): array
{
    if ($rating < CHESS_ELO_SELF_MIN || $rating > CHESS_ELO_SELF_MAX) {
        throw new InvalidArgumentException(
            'Die Selbsteinschätzung muss zwischen ' . CHESS_ELO_SELF_MIN . ' und ' . CHESS_ELO_SELF_MAX . ' Elo liegen.'
        );
    }

    $played = (int)db_val(
        'SELECT COALESCE(bullet_games, 0) + COALESCE(blitz_games, 0) + COALESCE(rapid_games, 0)
           FROM chess_ratings WHERE user_id = ?',
        [$userId]
    );
    if ($played > 0) {
        throw new RuntimeException('Deine Spielstärke ist bereits festgelegt – sie ändert sich ab jetzt nur über gewertete Partien.');
    }

    // assessed_at nur schreiben, wenn die Migration schon gelaufen ist.
    $assessed = chess_rating_has_assessed_column();
    $cols = $assessed ? ', assessed_at' : '';
    $vals = $assessed ? ', NOW()' : '';
    $upd  = $assessed
        ? ",\n               assessed_at = IF(bullet_games + blitz_games + rapid_games = 0, NOW(), assessed_at)"
        : '';

    dbq(
        "INSERT INTO chess_ratings (user_id, bullet, blitz, rapid{$cols})
         VALUES (?, ?, ?, ?{$vals})
         ON DUPLICATE KEY UPDATE
           bullet = IF(bullet_games + blitz_games + rapid_games = 0, VALUES(bullet), bullet),
           blitz  = IF(bullet_games + blitz_games + rapid_games = 0, VALUES(blitz),  blitz),
           rapid  = IF(bullet_games + blitz_games + rapid_games = 0, VALUES(rapid),  rapid){$upd}",
        [$userId, $rating, $rating, $rating]
    );

    return chess_ratings_public($userId);
}

/** Aktuelle Zeit in Millisekunden (Serveruhr). */
function chess_now_ms(): int
{
    return (int)round(microtime(true) * 1000);
}

// --------------------------------------------------------------- Zeitkontrolle

/**
 * Kategorie anhand der Grundbedenkzeit (wie auf den großen Schachportalen):
 * unter 3 Minuten Bullet, unter 10 Minuten Blitz, sonst Schnellschach.
 */
function chess_time_category(int $baseSeconds, int $incrementSeconds): string
{
    if ($baseSeconds < 180) return 'bullet';
    if ($baseSeconds < 600) return 'blitz';
    return 'rapid';
}

function chess_time_category_label(string $category): string
{
    return [
        'bullet' => 'Bullet',
        'blitz'  => 'Blitz',
        'rapid'  => 'Schnellschach',
    ][$category] ?? $category;
}

/** Anzeigeformat, z. B. "5+3". */
function chess_time_label(int $baseSeconds, int $incrementSeconds): string
{
    return intdiv($baseSeconds, 60) . '+' . $incrementSeconds;
}

/**
 * Zeitkontrolle prüfen und normalisieren.
 * baseSeconds: 60–3600 (volle Minuten), incrementSeconds: 0–60.
 * Wirft InvalidArgumentException bei ungültigen Werten.
 */
function chess_time_validate(int $baseSeconds, int $incrementSeconds): array
{
    if ($baseSeconds < 60 || $baseSeconds > 3600) {
        throw new InvalidArgumentException('Die Bedenkzeit muss zwischen 1 und 60 Minuten liegen.');
    }
    if ($baseSeconds % 60 !== 0) {
        throw new InvalidArgumentException('Die Bedenkzeit muss in vollen Minuten angegeben werden.');
    }
    if ($incrementSeconds < 0 || $incrementSeconds > 60) {
        throw new InvalidArgumentException('Das Inkrement muss zwischen 0 und 60 Sekunden liegen.');
    }

    $category = chess_time_category($baseSeconds, $incrementSeconds);
    return [
        'base_seconds'      => $baseSeconds,
        'increment_seconds' => $incrementSeconds,
        'category'          => $category,
        'category_label'    => chess_time_category_label($category),
        'label'             => chess_time_label($baseSeconds, $incrementSeconds),
        'estimated_seconds' => $baseSeconds + $incrementSeconds * 40,
    ];
}

/** Wie chess_time_validate(), beendet bei Fehlern aber mit JSON-Fehler. */
function chess_time_normalize(int $baseSeconds, int $incrementSeconds): array
{
    try {
        return chess_time_validate($baseSeconds, $incrementSeconds);
    } catch (InvalidArgumentException $e) {
        json_error($e->getMessage());
        return []; // wird wegen json_error() nie erreicht
    }
}

/** Zeitkontrolle aus einem JSON-/Formular-Array lesen (null = ungültig/fehlt). */
function chess_time_from_input($raw): ?array
{
    if (!is_array($raw)) return null;

    $base = $raw['base_seconds'] ?? null;
    if ($base === null && isset($raw['base_minutes'])) {
        $base = ((int)$raw['base_minutes']) * 60;
    }
    $inc = $raw['increment_seconds'] ?? $raw['increment'] ?? 0;

    if (!is_numeric($base) || !is_numeric($inc)) return null;
    try {
        return chess_time_validate((int)$base, (int)$inc);
    } catch (InvalidArgumentException $e) {
        return null;
    }
}

// ------------------------------------------------------------------------ Uhr

/** Neue Uhr für eine Partie. Läuft erst mit dem ersten Zug an. */
function chess_clock_new(array $timeControl): array
{
    $baseMs = (int)$timeControl['base_seconds'] * 1000;
    return [
        'base_ms'  => $baseMs,
        'inc_ms'   => (int)$timeControl['increment_seconds'] * 1000,
        'w_ms'     => $baseMs,
        'b_ms'     => $baseMs,
        'running'  => null,
        'last_ms'  => chess_now_ms(),
    ];
}

/**
 * Zeit des ziehenden Spielers abziehen und Inkrement gutschreiben.
 * Gibt die Farbe zurück, deren Zeit abgelaufen ist – oder null.
 */
function chess_clock_apply_move(array &$state, string $mover): ?string
{
    if (empty($state['clock']) || !is_array($state['clock'])) return null;
    $clock =& $state['clock'];
    $now = chess_now_ms();

    // Erster Zug: Uhr startet erst mit dem Wechsel zum Gegner. So verliert
    // niemand Zeit, während er die Partie noch gar nicht geöffnet hat.
    if (empty($clock['running'])) {
        $clock[$mover . '_ms'] = (int)($clock[$mover . '_ms'] ?? 0) + (int)($clock['inc_ms'] ?? 0);
        $clock['running'] = chess_other($mover);
        $clock['last_ms'] = $now;
        return null;
    }

    if (($clock['running'] ?? null) === $mover) {
        $elapsed = max(0, $now - (int)($clock['last_ms'] ?? $now));
        $key = $mover . '_ms';
        $clock[$key] = max(0, (int)($clock[$key] ?? 0) - $elapsed);
        if ($clock[$key] <= 0) {
            $clock[$key] = 0;
            $clock['last_ms'] = $now;
            return $mover;
        }
    }

    $clock[$mover . '_ms'] = (int)($clock[$mover . '_ms'] ?? 0) + (int)($clock['inc_ms'] ?? 0);
    $clock['running'] = chess_other($mover);
    $clock['last_ms'] = $now;
    return null;
}

/**
 * Prüfen, ob der laufenden Seite die Zeit abgelaufen ist.
 * Aktualisiert dabei die gespeicherten Restzeiten, ohne den Zug zu wechseln.
 */
function chess_clock_check(array &$state): ?string
{
    if (empty($state['clock']) || !is_array($state['clock'])) return null;
    $clock =& $state['clock'];
    $running = $clock['running'] ?? null;
    if ($running !== 'w' && $running !== 'b') return null;

    $now = chess_now_ms();
    $key = $running . '_ms';
    $elapsed = max(0, $now - (int)($clock['last_ms'] ?? $now));
    $clock[$key] = max(0, (int)($clock[$key] ?? 0) - $elapsed);
    $clock['last_ms'] = $now;

    if ($clock[$key] <= 0) {
        $clock[$key] = 0;
        return $running;
    }
    return null;
}

/** Restzeiten für das Frontend (ohne den Zustand zu verändern). */
function chess_clock_view(array $state): ?array
{
    if (empty($state['clock']) || !is_array($state['clock'])) return null;
    $clock = $state['clock'];
    $now = chess_now_ms();
    $w = (int)($clock['w_ms'] ?? 0);
    $b = (int)($clock['b_ms'] ?? 0);
    $running = $clock['running'] ?? null;
    $elapsed = max(0, $now - (int)($clock['last_ms'] ?? $now));
    if ($running === 'w') $w = max(0, $w - $elapsed);
    if ($running === 'b') $b = max(0, $b - $elapsed);

    return [
        'base_ms'  => (int)($clock['base_ms'] ?? 0),
        'inc_ms'   => (int)($clock['inc_ms'] ?? 0),
        'w_ms'     => $w,
        'b_ms'     => $b,
        'running'  => $running,
        'started'  => $running !== null,
    ];
}

// ----------------------------------------------------------------------- Elo

function chess_rating_default_row(): array
{
    return [
        'bullet'       => CHESS_ELO_START,
        'blitz'        => CHESS_ELO_START,
        'rapid'        => CHESS_ELO_START,
        'bullet_games' => 0,
        'blitz_games'  => 0,
        'rapid_games'  => 0,
    ];
}

/** Rating-Zeile laden; auf Wunsch anlegen. Fehlende Tabelle = Defaults. */
/** Rating-Zeile laden. Fehlende Zeile/Tabelle = Startwerte. */
function chess_rating_row(int $userId): array
{
    try {
        $row = db_row('SELECT * FROM chess_ratings WHERE user_id = ?', [$userId]);
        if ($row) return $row;
    } catch (Throwable $e) {
        error_log('[GamingPlatform] chess_rating_row: ' . $e->getMessage());
    }
    return array_merge(['user_id' => $userId], chess_rating_default_row());
}

/** Gesamt-Elo = Durchschnitt der drei Zeitmodi. */
function chess_rating_overall(array $row): int
{
    $sum = (int)($row['bullet'] ?? CHESS_ELO_START)
         + (int)($row['blitz'] ?? CHESS_ELO_START)
         + (int)($row['rapid'] ?? CHESS_ELO_START);
    return (int)round($sum / 3);
}

/** Öffentliche Darstellung einer Rating-Zeile (auch für fehlende Zeilen). */
function chess_rating_public_row(array $row): array
{
    return [
        'bullet'  => (int)($row['bullet'] ?? CHESS_ELO_START),
        'blitz'   => (int)($row['blitz'] ?? CHESS_ELO_START),
        'rapid'   => (int)($row['rapid'] ?? CHESS_ELO_START),
        'overall' => chess_rating_overall($row),
        'games'   => [
            'bullet' => (int)($row['bullet_games'] ?? 0),
            'blitz'  => (int)($row['blitz_games'] ?? 0),
            'rapid'  => (int)($row['rapid_games'] ?? 0),
        ],
        'provisional' => chess_rating_row_provisional($row),
    ];
}

/** Öffentliches Rating-Objekt für Frontend/Profile. */
function chess_ratings_public(int $userId): array
{
    return chess_rating_public_row(chess_rating_row($userId));
}

/**
 * Ratings für mehrere Nutzer in einer Query laden.
 * Fehlende Tabelle (Migration noch nicht ausgeführt) = Startwerte.
 *
 * @param int[] $userIds
 * @return array<int,array> user_id => öffentliches Rating-Objekt
 */
function chess_ratings_many(array $userIds): array
{
    $ids = [];
    foreach ($userIds as $id) {
        $id = (int)$id;
        if ($id > 0) $ids[$id] = $id;
    }
    if (!$ids) return [];

    $rows = [];
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (dbq("SELECT * FROM chess_ratings WHERE user_id IN ($in)", array_values($ids))->fetchAll() as $row) {
            $rows[(int)$row['user_id']] = $row;
        }
    } catch (Throwable $e) {
        error_log('[GamingPlatform] chess_ratings_many: ' . $e->getMessage());
    }

    $out = [];
    foreach ($ids as $id) {
        $row = $rows[$id] ?? array_merge(['user_id' => $id], chess_rating_default_row());
        $out[$id] = chess_rating_public_row($row);
    }
    return $out;
}

/** K-Faktor: neue Spieler bewegen sich schneller. */
function chess_elo_k(int $games): int
{
    if ($games < 10) return 40;
    if ($games < 30) return 32;
    return 24;
}

/**
 * Ein Elo-Ergebnis anwenden. Muss innerhalb einer Transaktion laufen.
 * @return array|null before/after/delta/category/result/ratings
 */
function chess_elo_apply(
    PDO $pdo,
    int $userId,
    string $category,
    int $opponentRating,
    float $score,
    ?int $opponentUserId = null,
    ?int $matchId = null,
    string $result = ''
): ?array {
    if (!in_array($category, ['bullet', 'blitz', 'rapid'], true)) return null;

    // Ohne Migration (Tabellen fehlen) bleibt das Spiel spielbar – nur ohne Elo.
    static $tablesAvailable = null;
    if ($tablesAvailable === null) {
        try {
            $pdo->query('SELECT 1 FROM chess_ratings LIMIT 1');
            $tablesAvailable = true;
        } catch (Throwable $e) {
            $tablesAvailable = false;
            error_log('[GamingPlatform] chess_ratings fehlt – Migration ausführen: ' . $e->getMessage());
        }
    }
    if (!$tablesAvailable) return null;

    // Ohne Selbsteinschätzung gibt es kein Elo: kein stiller Start bei 1200.
    $stmt = $pdo->prepare('SELECT * FROM chess_ratings WHERE user_id = ? FOR UPDATE');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) return null;

    $before = (int)$row[$category];
    $games = (int)$row[$category . '_games'];
    $k = chess_elo_k($games);
    $expected = 1 / (1 + pow(10, ($opponentRating - $before) / 400));
    $delta = (int)round($k * ($score - $expected));
    $after = max(CHESS_ELO_MIN, min(CHESS_ELO_MAX, $before + $delta));
    $delta = $after - $before;

    $col = $category;                         // Whitelist oben
    $gamesCol = $category . '_games';
    $pdo->prepare("UPDATE chess_ratings SET {$col} = ?, {$gamesCol} = ?, updated_at = NOW()
                    WHERE user_id = ?")
        ->execute([$after, $games + 1, $userId]);

    $pdo->prepare('INSERT INTO chess_rating_history
                      (user_id, category, rating_before, rating_after, delta,
                       opponent_rating, opponent_user_id, match_id, result, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute([
            $userId, $category, $before, $after, $delta,
            $opponentRating, $opponentUserId, $matchId, $result,
        ]);

    return [
        'category'      => $category,
        'category_label'=> chess_time_category_label($category),
        'before'        => $before,
        'after'         => $after,
        'delta'         => $delta,
        'result'        => $result,
        'ratings'       => chess_ratings_public($userId),
    ];
}

/**
 * Elo beider Spieler einer gewerteten 1v1-Partie aktualisieren.
 * @return array<int,array> Map user_id => Elo-Info
 */
function chess_apply_match_ratings(PDO $pdo, array $m, array $state, ?int $winnerUserId): array
{
    if (empty($state['rated']) || empty($state['time_control'])) return [];

    $tc = chess_time_from_input($state['time_control']);
    if (!$tc) return [];
    $category = $tc['category'];

    $ids = array_map(static function ($r) {
        return (int)$r['user_id'];
    }, dbq('SELECT user_id FROM game_participants WHERE room_id = ?', [(int)$m['room_id']])->fetchAll());
    if (count($ids) !== 2) return [];

    $hostId = (int)$m['host_id'];
    $pre = [];
    foreach ($ids as $uid) {
        $row = chess_rating_row($uid);
        $pre[$uid] = (int)($row[$category] ?? CHESS_ELO_START);
    }

    sort($ids);
    $out = [];
    foreach ($ids as $uid) {
        $other = $uid === $ids[0] ? $ids[1] : $ids[0];
        $score = $winnerUserId === null ? 0.5 : ($winnerUserId === $uid ? 1.0 : 0.0);
        $res = chess_elo_apply(
            $pdo,
            $uid,
            $category,
            $pre[$other] ?? CHESS_ELO_START,
            $score,
            $other,
            (int)$m['id'],
            $score === 1.0 ? 'win' : ($score === 0.5 ? 'draw' : 'loss')
        );
        if ($res) $out[$uid] = $res;
    }
    return $out;
}
