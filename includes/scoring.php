<?php
/**
 * Zentrales Punktesystem.
 *
 * Ablauf:
 *  1. Spielstart:  start_game_session() erzeugt ein einmaliges, in der DB
 *     gespeichertes Token (user + spiel + schwierigkeit + startzeit).
 *  2. Spielende:   evaluate_and_award() prüft das Token, validiert das
 *     Ergebnis SERVERSEITIG gegen Plausibilitätsregeln, berechnet Punkte/XP
 *     nach festen Regeln und schreibt alles atomar in die DB.
 *
 *  JavaScript kann niemals beliebige Punktzahlen übermitteln – es sendet
 *  nur Spielresultate; die Bewertung erfolgt ausschließlich im PHP-Code.
 */

require_once __DIR__ . '/game2048.php';
require_once __DIR__ . '/sudoku.php';
require_once __DIR__ . '/minesweeper.php';
require_once __DIR__ . '/memory.php';
require_once __DIR__ . '/chess.php';
require_once __DIR__ . '/connect_four.php';
require_once __DIR__ . '/reversi.php';
require_once __DIR__ . '/blockfill.php';
require_once __DIR__ . '/meowdoku.php';
require_once __DIR__ . '/connect_tracks.php';
require_once __DIR__ . '/maze.php';
require_once __DIR__ . '/wordle.php';
require_once __DIR__ . '/flappy.php';
require_once __DIR__ . '/stack.php';
require_once __DIR__ . '/snake.php';
require_once __DIR__ . '/pong.php';
require_once __DIR__ . '/daily.php';

// Zusatz-Tageslimit: pro Klick 500 Punkte, höchstens 5.000 pro Tag.
// Die Werte gelten nur für das Datum in user_stats.daily_cap_bonus_date.
if (!defined('POINTS_CAP_ALLOWANCE_STEP')) define('POINTS_CAP_ALLOWANCE_STEP', 500);
if (!defined('POINTS_CAP_ALLOWANCE_MAX')) define('POINTS_CAP_ALLOWANCE_MAX', 5000);

// ------------------------------------------------------------------ Session

/**
 * Neue Spielsession erzeugen (einmaliges Token). Gibt Token zurück.
 *
 * $state wird als serverseitiger Rundenkontext in state_json abgelegt, damit
 * die Bewertung später keine Client-Angaben mehr braucht (z. B. Bot-Elo und
 * Zeitkontrolle einer Schach-Partie).
 */
function start_game_session(string $gameKey, string $difficulty, array $state = []): string
{
    $user = current_user();
    if (!$user) json_error('Nicht eingeloggt.', 401);
    csrf_check();

    $game = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$gameKey]);
    if (!$game) json_error('Unbekanntes Spiel.');

    $userId = (int)$user['id'];
    $isBoss = $difficulty === 'boss';
    $isStackExpert = (string)$game['game_key'] === 'stack' && $difficulty === 'expert';
    if ($isBoss && !store_game_supports_boss($game)) {
        if (!store_game_unlocked($userId, $game)) {
            json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
        }
        json_error('Für dieses Spiel gibt es keinen Boss-Modus.');
    }
    if (!store_game_access_allowed($userId, $game, $isBoss ? 'boss' : 'normal')) {
        if (!store_game_unlocked($userId, $game)) {
            json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
        }
        if ($isBoss) json_error('Der Boss-Modus ist noch nicht freigeschaltet.', 403);
        json_error('Ungültiger Schwierigkeitsgrad.');
    }
    if ($isStackExpert) {
        if (!stack_difficulty_unlocked($userId, 'expert')) {
            json_error('Der Experten-Modus ist noch nicht freigeschaltet. Baue zuerst 500 Blöcke auf Schwer.', 403);
        }
    } elseif (!$isBoss && !valid_difficulty($difficulty)) {
        json_error('Ungültiger Schwierigkeitsgrad.');
    }

    $token = bin2hex(random_bytes(32));
    dbq(
        'INSERT INTO game_sessions (user_id, game_id, difficulty, token, state_json, started_at, status)
         VALUES (?, ?, ?, ?, ?, NOW(), "active")',
        [$user['id'], $game['id'], $difficulty, $token, $state ? json_encode($state, JSON_UNESCAPED_UNICODE) : null]
    );
    return $token;
}

// ------------------------------------------------------------------ Rekorde

/** Fester Allzeit-Bonus; wird nie mit dem Rekord-Multiplier multipliziert. */
if (!defined('WORLD_RECORD_BONUS')) define('WORLD_RECORD_BONUS', 150);

/**
 * Wendet Rekord-Multiplier und Allzeit-Bonus auf eine Normal-/Daily-Runde an.
 *
 * Einzige Quelle für P (persönlicher Bestwert), W (Allzeit-Bestwert) und
 * personal_best in den vier Scope-Spielen. Boss-Runden werden hier bewusst
 * nicht behandelt; dort bleibt der bisherige per-game Pfad aktiv.
 *
 * @param PDO   $pdo     aktive Transaktion (Session und Spiel sind gesperrt)
 * @param array $session Session inkl. game_id, game_key, difficulty,
 *                       score_mode und score_direction
 * @param array $eval    Ergebnis aus score_*
 * @return array         $eval mit personal_best, ggf. record sowie Punkten
 */
function apply_record_rewards(PDO $pdo, array $session, array $eval): array
{
    $gameKey = (string)($session['game_key'] ?? '');
    $difficulty = (string)($session['difficulty'] ?? '');
    $units = [
        'stack'      => ['Block', 'Blöcke'],
        'flappy'     => ['Röhre', 'Röhren'],
        'snake'      => ['Futter', 'Futter'],
        'g2048'      => ['Score', 'Score'],
        'blockblast' => ['Score', 'Score'],
    ];

    // Boss bleibt vollständig beim bisherigen per-game Rekordpfad.
    if (!isset($units[$gameKey]) || $difficulty === 'boss') return $eval;
    // Stack-Experte ist eine normale Stufe für Rekorde; andere Spiele bleiben
    // bei den drei Standardstufen.
    $difficultyValid = valid_difficulty($difficulty)
        || ($gameKey === 'stack' && stack_is_difficulty($difficulty));

    $gameId = (int)($session['game_id'] ?? 0);
    $userId = (int)($session['user_id'] ?? 0);
    if ($gameId <= 0 || $userId <= 0) return $eval;

    $score = (int)($eval['score_value'] ?? 0);
    $basePoints = (int)($eval['points'] ?? 0);
    $isBestDesc = ($session['score_mode'] ?? '') === 'best'
        && ($session['score_direction'] ?? '') === 'desc';
    if (!$isBestDesc || !$difficultyValid) return $eval;

    // Snake führt Original und Extra getrennt. Alle anderen Spiele haben
    // genau eine Version und behalten damit den bisherigen Pfad.
    $variant = $gameKey === 'snake'
        ? snake_variant((string)($eval['variant'] ?? 'original'))
        : 'original';

    // P zählt auch frühere Daily-Runden; die aktuelle Daily-Runde ist nur von
    // Multiplier und Allzeit-Bonus ausgeschlossen (E = false).
    $stmt = $pdo->prepare(
        'SELECT COALESCE(MAX(score_value), 0) FROM game_scores
          WHERE user_id = ? AND game_id = ? AND difficulty = ? AND variant = ? AND assisted = 0'
    );
    $stmt->execute([$userId, $gameId, $difficulty, $variant]);
    $previousBest = (int)$stmt->fetchColumn();

    $personal = $previousBest > 0 && $score > $previousBest;
    $eval['personal_best'] = $personal;

    $eligible = daily_session_date($session) === null
        && (int)($eval['assisted'] ?? 0) === 0;
    if (!$eligible) return $eval;

    $stmt = $pdo->prepare(
        'SELECT COALESCE(MAX(score_value), 0) AS world_best,
                COALESCE(MAX(CASE WHEN user_id <> ? THEN score_value END), 0) AS other_best
           FROM game_scores
          WHERE game_id = ? AND difficulty = ? AND variant = ? AND assisted = 0'
    );
    $stmt->execute([$userId, $gameId, $difficulty, $variant]);
    $worldRow = $stmt->fetch();
    $worldBest = (int)($worldRow['world_best'] ?? 0);
    $otherBest = (int)($worldRow['other_best'] ?? 0);

    $ratio = null;
    $multiplier = 1.0;
    $recordPoints = $basePoints;
    $personalBonus = 0;
    if ($personal) {
        $rawRatio = $score / $previousBest;
        $ratio = round($rawRatio, 4);
        $candidateMultiplier = min(2.0, max(1.0, round($rawRatio, 2)));
        $candidatePoints = min(600, (int)round($basePoints * $candidateMultiplier));
        if ($candidatePoints > $basePoints) {
            $recordPoints = $candidatePoints;
            $multiplier = $candidateMultiplier;
            $personalBonus = $recordPoints - $basePoints;
        } else {
            // Ein persönlicher Rekord ohne Punktzuwachs erhält keinen
            // strukturierten Rekord; personal_best bleibt trotzdem true.
            $ratio = null;
        }
    }

    // Nur ein anderer Spieler darf den Allzeit-Rekord auslösen; der eigene
    // Bestwert allein wäre sonst auf einem leeren Leaderboard farmbar.
    $world = $worldBest > 0 && $score > $worldBest && $otherBest === $worldBest;
    $worldBonus = $world ? WORLD_RECORD_BONUS : 0;
    $nominalPoints = $basePoints + $personalBonus + $worldBonus;

    $eval['points'] = $nominalPoints;
    $suffixes = [];
    if ($personalBonus > 0) {
        $suffixes[] = 'Rekord ×' . number_format($multiplier, 2, ',', '');
    }
    if ($world) {
        $suffixes[] = 'Allzeit-Rekord +' . $worldBonus;
    }
    if ($suffixes) {
        $eval['reason'] = (string)($eval['reason'] ?? '') . ' (' . implode(', ', $suffixes) . ')';
    }

    if ($personalBonus <= 0 && !$world) return $eval;

    $record = [
        'game_key'             => $gameKey,
        'difficulty'           => $difficulty,
        'difficulty_label'     => in_array($gameKey, ['g2048', 'blockblast'], true)
            ? null : difficulty_label($difficulty),
        'unit_one'             => $units[$gameKey][0],
        'unit_many'            => $units[$gameKey][1],
        'score'                => $score,
        'previous_best'        => $previousBest,
        'ratio'                => $personalBonus > 0 ? $ratio : null,
        'multiplier'           => $personalBonus > 0 ? $multiplier : 1.0,
        'base_points'          => $basePoints,
        'personal'             => $personal,
        'personal_bonus'       => $personalBonus,
        'record_points'        => $recordPoints,
        'world'                => $world,
        'world_previous_best'  => $world ? $worldBest : 0,
        'world_bonus'          => $worldBonus,
        'nominal_points'       => $nominalPoints,
    ];
    $eval['record'] = $record;
    $eval['detail']['record'] = $record;
    return $eval;
}

// ------------------------------------------------------------------ Bewertung

/**
 * Ergebnis bewerten und Belohnungen vergeben.
 * @param string $token  Session-Token aus start_game_session()
 * @param array  $result Spielresultat (je Spiel unterschiedliche Felder)
 * @return array awarded = [points, xp, level, level_up, old_level, achievements[], personal_best]
 */
function evaluate_and_award(string $token, array $result): array
{
    $user = current_user();
    if (!$user) json_error('Nicht eingeloggt.', 401);
    csrf_check();

    if (!preg_match('/^[a-f0-9]{64}$/', $token)) json_error('Ungültiges Spielsitzungs-Token.');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Immer in derselben Reihenfolge sperren: zuerst die Session, dann das
        // Spiel. So sehen P/W-Abfragen und personal_best denselben Stand.
        $stmt = $pdo->prepare('SELECT * FROM game_sessions WHERE token = ? FOR UPDATE');
        $stmt->execute([$token]);
        $session = $stmt->fetch();

        if (!$session || (int)$session['user_id'] !== (int)$user['id']) {
            $pdo->rollBack();
            json_error('Spielsitzung nicht gefunden.');
        }

        $stmt = $pdo->prepare('SELECT * FROM games WHERE id = ? FOR UPDATE');
        $stmt->execute([(int)$session['game_id']]);
        $game = $stmt->fetch();
        if (!$game) {
            $pdo->rollBack();
            json_error('Spiel nicht gefunden.');
        }
        $session['game_key'] = (string)$game['game_key'];
        $session['is_premium'] = (int)$game['is_premium'];
        $session['score_mode'] = (string)$game['score_mode'];
        $session['score_direction'] = (string)$game['score_direction'];

        if ($session['status'] !== 'active') {
            // Gleiswerk und Wörtle sind idempotent: Eine verlorene Antwort nach
            // dem Abschluss darf den Endstand nicht unerreichbar machen.
            if ((string)$session['game_key'] === 'connect-tracks') {
                $replay = connect_tracks_replay_award($session, $user);
                $pdo->rollBack();
                if ($replay !== null) return $replay;
            } elseif ((string)$session['game_key'] === 'wordle') {
                $replay = wordle_replay_award($session);
                $pdo->rollBack();
                if ($replay !== null) return $replay;
            } else {
                $pdo->rollBack();
            }
            json_error('Diese Spielsitzung wurde bereits abgerechnet.', 409);
        }
        if (!store_game_access_allowed((int)$user['id'], $game, (string)$session['difficulty'])) {
            $pdo->rollBack();
            json_error('Dieses Premium-Spiel ist noch nicht freigeschaltet.', 403);
        }

        $serverDuration = max(0, time() - strtotime($session['started_at']));
        // Gleiswerk hat kein globales 24h-Limit (stattdessen Zeitprüfung pro
        // Rätsel); andere Spiele behalten die Schutzgrenze gegen uralte,
        // unplausible Session-Tokens.
        if ($serverDuration > 86400 && $session['game_key'] !== 'connect-tracks') {
            $pdo->rollBack();
            json_error('Spielsitzung abgelaufen. Bitte starte das Spiel neu.');
        }

        // Kennzeichnet, ob ein persönlicher Rekord gebrochen wurde (für Achievement)
        $recordBroken = false;

        switch ($session['game_key']) {
            case 'sudoku':      $eval = score_sudoku($session, $result, $serverDuration);      break;
            case 'minesweeper': $eval = score_minesweeper($session, $result, $serverDuration); break;
            case 'tic-tac-toe': $eval = score_tictactoe($session, $result, $serverDuration);   break;
            case 'connect-four': $eval = score_connect_four($session, $result, $serverDuration); break;
            case 'reversi':     $eval = score_reversi($session, $result, $serverDuration); break;
            case 'memory':      $eval = score_memory($session, $result, $serverDuration);      break;
            case 'g2048':       $eval = score_2048($session, $result, $serverDuration); break;
            case 'chess':       $eval = score_chess($session, $result, $serverDuration);      break;
            case 'blockfill':   $eval = score_blockfill($session, $result, $serverDuration); break;
            case 'meowdoku':    $eval = score_meowdoku($session, $result, $serverDuration); break;
            case 'connect-tracks': $eval = score_connect_tracks($session, $result, $serverDuration); break;
            case 'maze':        $eval = score_maze($session, $result, $serverDuration); break;
            case 'flappy':      $eval = score_flappy($session, $result, $serverDuration); break;
            case 'stack':       $eval = score_stack($session, $result, $serverDuration); break;
            case 'snake':       $eval = score_snake($session, $result, $serverDuration); break;
            case 'pong':        $eval = score_pong($session, $result, $serverDuration); break;
            case 'wordle':      $eval = score_wordle($session, $result, $serverDuration); break;
            case 'blockblast':  $eval = score_blockblast($session, $result, $serverDuration); break;
            default:
                $pdo->rollBack();
                json_error('Unbekanntes Spiel.');
        }

        // Der Helper ist der einzige Eigentümer der Scope-Liste. Boss bleibt
        // vollständig außerhalb; andere Spiele werden unverändert zurückgegeben.
        if ($session['difficulty'] !== 'boss') {
            $eval = apply_record_rewards($pdo, $session, $eval);
        }
        if (!empty($eval['personal_best'])) {
            $recordBroken = true;
        }

        // Tägliche Challenge: Versuch prüfen, Serie fortschreiben, Boni addieren
        // (vor dem Tageslimit, damit die Boni mit hineinlaufen).
        $eval = daily_apply_bonus($pdo, $session, $eval);

        // Tageslimit gegen Punktes-Farming: heute bereits verdiente Punkte abziehen
        $eval = apply_daily_cap($user['id'], $eval);

        // Session als abgerechnet markieren (einmalig, atomar)
        $upd = $pdo->prepare('UPDATE game_sessions SET status = "finished", finished_at = NOW()
                               WHERE id = ? AND status = "active"');
        $upd->execute([$session['id']]);
        if ($upd->rowCount() === 0) {
            $pdo->rollBack();
            json_error('Spielsitzung wurde bereits abgerechnet.', 409);
        }

        // Ergebnis protokollieren. Bei Zwischenwertungen (z. B. Kronendoku)
        // enthält already_* die bereits vorab gutgeschriebenen Beträge; der
        // Score-Eintrag soll trotzdem die komplette Runde zeigen.
        $earnedPoints = (int)($eval['already_points'] ?? 0) + (int)$eval['points'];
        $earnedXp     = (int)($eval['already_xp'] ?? 0) + (int)$eval['xp'];
        $scoreVariant = $session['game_key'] === 'snake'
            ? snake_variant((string)($eval['variant'] ?? 'original'))
            : 'original';
        $pdo->prepare('INSERT INTO game_scores
                          (user_id, game_id, difficulty, variant, score_value, aux_value, won, assisted, points_earned, xp_earned, detail, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([
                $user['id'], $session['game_id'], $session['difficulty'], $scoreVariant,
                $eval['score_value'], $eval['aux_value'],
                $eval['won'] ? 1 : 0, $eval['assisted'] ?? 0, $earnedPoints, $earnedXp,
                json_encode($eval['detail'], JSON_UNESCAPED_UNICODE),
            ]);

        // Tages-Challenge-Versuch abschließen (gleiche Transaktion).
        $dailyResult = daily_finish($pdo, $session, $eval);

        // Punkte, XP und Level über den gemeinsamen Ledger-Helper buchen
        // (derselbe Pfad wie die Kronendoku-Sofortgutschrift).
        $credit = credit_reward(
            $pdo,
            (int)$user['id'],
            (int)$session['game_id'],
            (int)$eval['points'],
            (int)$eval['xp'],
            (string)$eval['reason']
        );
        $oldLevel = $credit['old_level'];

        // Spielezähler und Sieg/Niederlage/Remis getrennt fortschreiben.
        $pdo->prepare('UPDATE user_stats SET
                          games_played = games_played + 1,
                          wins         = wins + ?,
                          losses       = losses + ?,
                          draws        = draws + ?,
                          updated_at   = NOW()
                        WHERE user_id = ?')
            ->execute([
                $eval['won'] ? 1 : 0,
                ($eval['outcome'] ?? '') === 'loss' ? 1 : 0,
                ($eval['outcome'] ?? '') === 'draw' ? 1 : 0,
                $user['id'],
            ]);
        // Persönlicher Rekord gebrochen? (vor Achievement-Check, damit es zählt)
        if ($recordBroken) {
            unlock_achievement($pdo, $user['id'], 'record_break', $eval['reason']);
        }

        // Achievements prüfen & freischalten (innerhalb derselben Transaktion)
        $newAchievements = check_achievements($pdo, (int)$user['id']);

        // Saison-Looks prüfen (gleiche Transaktion). Läuft nach daily_finish,
        // damit ein heute gesicherter Serientag sofort zählt. Ein Fehler in
        // dieser Kosmetik-Nebenwirkung darf die Wertung nicht zurückrollen.
        try {
            $newSeasonUnlocks = game_season_award($pdo, (int)$user['id']);
        } catch (Throwable $e) {
            error_log('[GamingPlatform] season award: ' . $e->getMessage());
            $newSeasonUnlocks = [];
        }

        // Finale Werte (inkl. Achievement-Boni) für die Antwort laden
        $final = db_row('SELECT total_points, total_xp, level FROM user_stats WHERE user_id = ?', [$user['id']]);

        // Den tatsächlich abgerechneten Endstand erst jetzt ablegen:
        // Achievements und Level-Up gehören ebenfalls zur angezeigten Belohnung
        // und müssen bei einer Wiederholung ohne neue Gutschrift identisch sein.
        if ((string)$session['game_key'] === 'wordle') {
            $wordleState = json_decode((string)($session['state_json'] ?? ''), true);
            if (is_array($wordleState)) {
                $wordleState['settled_award'] = [
                    'won'           => (bool)($eval['won'] ?? false),
                    'assisted'      => (int)($eval['assisted'] ?? 0),
                    'score_value'   => (int)($eval['score_value'] ?? 0),
                    'points'        => (int)$eval['points'],
                    'xp'            => (int)$eval['xp'],
                    'run_points'    => $earnedPoints,
                    'run_xp'        => $earnedXp,
                    'level'         => (int)$final['level'],
                    'old_level'     => (int)$oldLevel,
                    'level_up'      => (int)$final['level'] > (int)$oldLevel,
                    'personal_best' => (bool)$recordBroken,
                    'achievements'  => array_values($newAchievements),
                    'season_unlocks' => array_values($newSeasonUnlocks),
                    'daily_result'  => $dailyResult,
                    'daily_cap'     => $eval['daily_cap'] ?? null,
                    'reason'        => (string)$eval['reason'],
                ];
                $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
                    ->execute([json_encode($wordleState, JSON_UNESCAPED_UNICODE), (int)$session['id']]);
            }
        } elseif ((string)$session['game_key'] === 'connect-tracks') {
            $settledState = connect_tracks_state($session['state_json'] ?? null);
            if ($settledState !== null) {
                $settledState['settled_award'] = [
                    'run_points'   => $earnedPoints,
                    'run_xp'       => $earnedXp,
                    'points'       => (int)$eval['points'],
                    'xp'           => (int)$eval['xp'],
                    'level'        => (int)$final['level'],
                    'old_level'    => (int)$oldLevel,
                    'level_up'     => (int)$final['level'] > (int)$oldLevel,
                    'personal_best'=> (bool)$recordBroken,
                    'achievements' => array_values($newAchievements),
                    'season_unlocks' => array_values($newSeasonUnlocks),
                    'elapsed'      => $serverDuration,
                    'daily_result' => $dailyResult,
                    'daily_cap'    => $eval['daily_cap'] ?? null,
                    'reason'       => (string)$eval['reason'],
                ];
                $pdo->prepare('UPDATE game_sessions SET state_json = ? WHERE id = ?')
                    ->execute([json_encode($settledState, JSON_UNESCAPED_UNICODE), (int)$session['id']]);
            }
        }

        $pdo->commit();

        $response = [
            'ok'           => true,
            'won'          => (bool)($eval['won'] ?? false),
            'assisted'     => (int)($eval['assisted'] ?? 0),
            'score_value'  => (int)($eval['score_value'] ?? 0),
            'points'       => $eval['points'],
            'xp'           => $eval['xp'],
            'run_points'   => (int)($eval['already_points'] ?? 0) + (int)$eval['points'],
            'run_xp'       => (int)($eval['already_xp'] ?? 0) + (int)$eval['xp'],
            'level'        => (int)$final['level'],
            'old_level'    => $oldLevel,
            'level_up'     => (int)$final['level'] > $oldLevel,
            'personal_best'=> $recordBroken,
            'achievements' => $newAchievements,
            'season_unlocks' => array_values($newSeasonUnlocks),
            'daily_result' => $dailyResult,
            'elo'          => $eval['elo'] ?? null,
            'ratings'      => $eval['ratings'] ?? null,
            'daily_cap'    => $eval['daily_cap'] ?? null,
        ];

        if (isset($eval['record'])) {
            $response['record'] = $eval['record'];
        }

        // Bestwerte nach dem Speichern frisch aus der Datenbank liefern, damit
        // auch ein auf einem anderen Gerät aufgestellter Rekord sofort ankommt.
        if ($session['game_key'] === 'connect-tracks') {
            $response['elapsed'] = $serverDuration;
        } elseif ($session['game_key'] === 'flappy') {
            $response['bests'] = flappy_personal_bests((int)$user['id']);
        } elseif ($session['game_key'] === 'stack') {
            $response['bests'] = stack_personal_bests((int)$user['id']);
        } elseif ($session['game_key'] === 'snake') {
            $response['bests'] = snake_personal_bests_all((int)$user['id']);
        } elseif ($session['game_key'] === 'pong') {
            $response['bests'] = pong_personal_bests((int)$user['id']);
            $response['flags'] = (int)($eval['aux_value'] ?? 0);
            $response['elapsed'] = $serverDuration;
        } elseif ($session['game_key'] === 'minesweeper') {
            $response['bests'] = minesweeper_personal_bests((int)$user['id']);
        } elseif ($session['game_key'] === 'g2048' || $session['game_key'] === 'blockblast') {
            $response['best'] = game_personal_best((int)$user['id'], (string)$session['game_key']);
        }

        return $response;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[GamingPlatform] evaluate_and_award: ' . $e->getMessage());
        json_error('Interner Fehler bei der Punktevergabe.', 500);
    }
}

// ------------------------------------------------------------------ Spielregeln

/**
 * Heute bereits verdiente Punkte für das Tageslimit.
 *
 * Das Fenster ist auf den aktuellen Kalendertag begrenzt – unten UND oben.
 * Eine positive Buchung mit einem Datum in der Zukunft (etwa nach einer falsch
 * gestellten Serveruhr oder einer manuellen Korrektur) erfüllt
 * `created_at >= CURDATE()` sonst für immer. Das Tageslimit wäre dann dauerhaft
 * "erreicht" und jede Runde brächte nur noch den Mindestpunkt (+1 Punkt,
 * +1 XP) – unabhängig vom Spiel, ohne dass sich am Konto etwas ändert.
 *
 * Ein früherer Admin-Reset (`daily_cap_reset_at`) ist nur noch ein Hinweis in
 * der Admin-Ansicht. Er verschiebt den unteren Rand nicht mehr; heute zählt
 * immer ab Mitternacht. Neue Zusatzpunkte nutzen eine höhere Obergrenze; die
 * Buchungshistorie bleibt dabei vollständig sichtbar.
 *
 * Für die Admin-Liste berechnet points_earned_today_map() denselben Wert für
 * viele Konten in einer Abfrage.
 */
function points_earned_today(int $userId): int
{
    return points_earned_today_map([$userId])[$userId] ?? 0;
}

/**
 * SQL-Bedingung für das Tagesfenster des Punkte-Limits.
 *
 * Erwartet den Alias `t` für point_transactions. Der Admin-Filter „Am Limit“
 * und der normale Punktezähler nutzen damit exakt dieselben Grenzen. Ein alter
 * `daily_cap_reset_at`-Zeitstempel wird absichtlich ignoriert: Er ist nur noch
 * eine Anzeige und darf das Limit nicht neu starten.
 */
function points_daily_window_sql(): string
{
    return 't.delta > 0
        AND t.created_at >= CURDATE()
        AND t.created_at < CURDATE() + INTERVAL 1 DAY';
}

/**
 * Heute bereits verdiente Punkte für mehrere Konten in einer Abfrage.
 *
 * Die Admin-Nutzerliste braucht den Stand für eine ganze Seite; die
 * Berechnung bleibt trotzdem an genau einer Stelle.
 *
 * @param list<int> $userIds
 * @return array<int,int> user_id => heute verdiente Punkte
 */
function points_earned_today_map(array $userIds): array
{
    $userIds = array_values(array_unique(array_filter(
        array_map('intval', $userIds),
        static fn(int $id): bool => $id > 0
    )));
    if (!$userIds) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    $rows = dbq(
        "SELECT t.user_id, SUM(t.delta) AS earned
           FROM point_transactions t
          WHERE t.user_id IN ($placeholders) AND " . points_daily_window_sql() . '
          GROUP BY t.user_id',
        $userIds
    )->fetchAll();

    $earned = array_fill_keys($userIds, 0);
    foreach ($rows as $row) {
        $earned[(int)$row['user_id']] = (int)$row['earned'];
    }
    return $earned;
}

/** Effektives Tageslimit aus Basis und heutigem Zusatz. */
function points_cap_limit_for_bonus(int $bonus): int
{
    return max(0, (int)POINTS_DAILY_CAP) + max(0, $bonus);
}

/**
 * Effektives Tageslimit als SQL-Ausdruck.
 *
 * Der Zusatz gilt nur am eingetragenen Datum. `points_cap_limit_sql()` wird von
 * der Admin-Liste und dem Filter genutzt, damit überall dieselbe Obergrenze
 * gilt wie in points_cap_limit_for_bonus().
 */
function points_cap_limit_sql(string $statsAlias = 's'): string
{
    return '(' . points_cap_limit_for_bonus(0) . ' + COALESCE(IF('
        . $statsAlias . '.daily_cap_bonus_date = CURDATE(), '
        . $statsAlias . '.daily_cap_bonus, 0), 0))';
}

/**
 * SQL-Bedingung: Für dieses Konto ist heute ein Freipass aktiv.
 *
 * Ein Freipass gilt nur für Testkonten. Das Datum allein reicht nicht: So
 * kann ein alter Eintrag oder ein manuell gesetzter Wert das Tageslimit
 * nicht für ein normales Konto aufheben.
 */
function points_cap_free_pass_sql(string $statsAlias = 's', string $userAlias = 'u'): string
{
    return 'COALESCE(' . $statsAlias . '.daily_cap_free_pass_date = CURDATE(), 0) = 1'
        . ' AND COALESCE(' . $userAlias . '.is_test, 0) = 1';
}

/** Ist das Konto als Testkonto markiert? Nur solche Konten dürfen einen Freipass erhalten. */
function points_cap_is_test_account(int $userId): bool
{
    return (int)(db_val('SELECT is_test FROM users WHERE id = ?', [$userId]) ?? 0) === 1;
}

/**
 * Heute verdiente Punkte als aktuelle, gesperrte Lesung.
 *
 * Unter REPEATABLE READ sieht eine normale SELECT-Summe den Snapshot vom
 * Transaktionsbeginn. Zwei gleichzeitige Runden würden dann beide denselben
 * Rest sehen und ihn beide gutschreiben. `FOR UPDATE` liest die Zeilen am
 * aktuellen Stand und hält sie bis zum Commit; der Aufrufer hält bereits die
 * user_stats-Zeile gesperrt. So kann die zweite Runde erst nach der ersten
 * Gutschrift rechnen.
 */
function points_earned_today_locked(int $userId): int
{
    $rows = dbq(
        'SELECT t.delta
           FROM point_transactions t
          WHERE t.user_id = ? AND ' . points_daily_window_sql() . '
          FOR UPDATE',
        [$userId]
    )->fetchAll(PDO::FETCH_COLUMN);
    $sum = 0;
    foreach ($rows as $delta) $sum += (int)$delta;
    return $sum;
}

/**
 * Statistikzeile für eine Limit-Entscheidung sperren und anlegen, falls nötig.
 *
 * Die Rückgabe enthält nur die für das Limit nötigen Spalten. Innerhalb einer
 * Transaktion bleibt die Sperre bis zum Commit bestehen und serialisiert alle
 * Limit-Entscheidungen desselben Kontos.
 *
 * @return array<string,mixed>
 */
function points_cap_stats_for_update(int $userId): array
{
    $select = 'SELECT s.daily_cap_bonus,
                      (s.daily_cap_bonus_date = CURDATE()) AS bonus_today,
                      (s.daily_cap_free_pass_date = CURDATE() AND COALESCE(u.is_test, 0) = 1) AS free_pass_today
                 FROM user_stats s
                 LEFT JOIN users u ON u.id = s.user_id
                WHERE s.user_id = ?';
    $row = db_row($select . ' FOR UPDATE', [$userId]);
    if (!$row) {
        dbq('INSERT IGNORE INTO user_stats (user_id) VALUES (?)', [$userId]);
        $row = db_row($select . ' FOR UPDATE', [$userId]);
    }
    if (!$row) {
        throw new RuntimeException('Statistikzeile konnte nicht gesperrt werden.');
    }
    return $row;
}

/**
 * Zusatz-Tageslimit für heute gewähren.
 *
 * Statt den Zähler zurückzusetzen, steigt nur die Obergrenze für den heutigen
 * Tag. Die Buchungen bleiben lückenlos in der Historie; ein neuer Tag setzt
 * den Zusatz automatisch zurück. Mehrfaches Klicken ist begrenzt und jede
 * Erhöhung wird vom Aufrufer auditiert.
 *
 * Muss innerhalb der Admin-Transaktion laufen, damit die Zeilensperre bis zur
 * Aktualisierung hält.
 *
 * @return array{ok:bool,added?:int,bonus?:int,error?:string}
 */
function points_cap_add_allowance(int $userId, int $step = POINTS_CAP_ALLOWANCE_STEP): array
{
    $step = max(1, $step);
    $max = max($step, (int)POINTS_CAP_ALLOWANCE_MAX);
    $row = points_cap_stats_for_update($userId);
    $current = (int)($row['bonus_today'] ?? 0) === 1 ? max(0, (int)($row['daily_cap_bonus'] ?? 0)) : 0;
    if ($current >= $max) {
        return ['ok' => false, 'error' => 'Der Tageszusatz ist bereits ausgeschöpft (maximal ' . nf($max) . ' Punkte).'];
    }

    $bonus = min($max, $current + $step);
    $added = $bonus - $current;
    dbq('UPDATE user_stats SET daily_cap_bonus = ?, daily_cap_bonus_date = CURDATE() WHERE user_id = ?', [$bonus, $userId]);
    return ['ok' => true, 'added' => $added, 'bonus' => $bonus];
}

/**
 * Freipass für heute setzen.
 *
 * Der Freipass hebt das Tageslimit nur für den aktuellen Kalendertag auf.
 * Er ist ausschließlich für Testkonten vorgesehen. Punkte und Historie bleiben
 * unverändert; ab morgen gilt wieder das normale Limit. Gibt false zurück,
 * wenn das Konto kein Testkonto ist oder heute bereits einer aktiv ist; der
 * Aufrufer protokolliert dann nichts. Die Zeilensperre verhindert doppelte
 * Einträge bei gleichzeitigen Klicks.
 */
function points_cap_free_pass(int $userId): bool
{
    if (!points_cap_is_test_account($userId)) return false;

    $row = points_cap_stats_for_update($userId);
    if ((int)($row['free_pass_today'] ?? 0) === 1) return false;

    dbq('UPDATE user_stats SET daily_cap_free_pass_date = CURDATE() WHERE user_id = ?', [$userId]);
    return true;
}

/**
 * Stand des Tageslimits ohne Anzeige-Restzeit.
 *
 * `lock` ist für Wertungen gedacht: Es sperrt die Statistikzeile und liest die
 * heutigen Buchungen aktuell, damit parallele Runden nicht denselben Rest
 * doppelt erhalten.
 *
 * @return array{earned:int,limit:int,remaining:int,percent:int,reached:bool,bonus:int,free_pass:bool}
 */
function points_cap_state(int $userId, bool $lock = false): array
{
    if ($lock) {
        $row = points_cap_stats_for_update($userId);
        $earned = max(0, points_earned_today_locked($userId));
    } else {
        $row = db_row(
            'SELECT s.daily_cap_bonus,
                    (s.daily_cap_bonus_date = CURDATE()) AS bonus_today,
                    (s.daily_cap_free_pass_date = CURDATE() AND COALESCE(u.is_test, 0) = 1) AS free_pass_today
               FROM user_stats s
               LEFT JOIN users u ON u.id = s.user_id
              WHERE s.user_id = ?',
            [$userId]
        ) ?? [];
        $earned = max(0, points_earned_today($userId));
    }

    $bonus = (int)($row['bonus_today'] ?? 0) === 1 ? max(0, (int)($row['daily_cap_bonus'] ?? 0)) : 0;
    $freePass = (bool)(int)($row['free_pass_today'] ?? 0);
    $limit = points_cap_limit_for_bonus($bonus);
    $remaining = max(0, $limit - $earned);

    return [
        'earned'    => $earned,
        'limit'     => $limit,
        'remaining' => $remaining,
        'percent'   => !$freePass && $limit > 0 ? min(100, (int)round($earned / $limit * 100)) : 0,
        'reached'   => !$freePass && $remaining === 0,
        'bonus'     => $bonus,
        'free_pass' => $freePass,
    ];
}

/**
 * Stand des Tageslimits für die Anzeige.
 *
 * Eine Quelle für Dashboard und Profil: heute gezählte Punkte, freie Punkte,
 * Füllstand und Sekunden bis Mitternacht (Serverzeit). Ein Zusatz oder
 * Freipass gilt nur für das gespeicherte Datum.
 *
 * @return array{earned:int,limit:int,remaining:int,percent:int,reached:bool,bonus:int,free_pass:bool,ends_in:int}
 */
function points_cap_status(int $userId): array
{
    $state = points_cap_state($userId);
    $state['ends_in'] = daily_ends_in();
    return $state;
}

/**
 * Karte „Tageslimit“ für Dashboard und eigenes Profil.
 *
 * Zeigt, wie viele Punkte heute zählen, wie viele noch frei sind und wann das
 * Limit zurückgesetzt wird. Die Restzeit zählt daily.js live herunter.
 */
function points_cap_card(int $userId): string
{
    $cap = points_cap_status($userId);
    $full = $cap['reached'];
    $countdown = '<strong data-countdown data-ends-in="' . (int)$cap['ends_in'] . '">'
        . e(format_remaining((int)$cap['ends_in'])) . '</strong>';
    $progressMax = max(1, (int)$cap['limit'], (int)$cap['earned']);

    ob_start();
    ?>
    <section class="cap-card card<?= $full ? ' is-full' : '' ?><?= $cap['free_pass'] ? ' is-free-pass' : '' ?>" aria-label="Tageslimit">
        <div class="cap-card-head">
            <span class="cap-card-title"><?= icon('coin', 15) ?> Tageslimit</span>
            <span class="cap-card-count"><strong><?= nf($cap['earned']) ?></strong> <?= $cap['free_pass'] ? 'Punkte heute gezählt · Freipass' : 'von ' . nf($cap['limit']) . ' Punkten heute gezählt' ?><?= $cap['bonus'] > 0 && !$cap['free_pass'] ? ' · +' . nf($cap['bonus']) . ' Zusatz heute' : '' ?></span>
        </div>
        <?php if (!$cap['free_pass']): ?>
        <div class="progress cap-progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?= $progressMax ?>" aria-valuenow="<?= (int)$cap['earned'] ?>" aria-label="Heute gezählte Punkte">
            <div class="bar" style="width:<?= (int)$cap['percent'] ?>%"></div>
        </div>
        <?php endif; ?>
        <div class="cap-card-foot">
            <span class="cap-card-left">
                <?= $cap['free_pass']
                    ? 'Heute zählt jede Runde voll – bis Mitternacht.'
                    : ($full
                        ? 'Limit erreicht – bis Mitternacht zählt jede Runde nur den Mindestpunkt.'
                        : nf($cap['remaining']) . ' Punkte noch frei.') ?>
            </span>
            <span class="cap-card-reset">Zurücksetzen um Mitternacht · in <?= $countdown ?></span>
        </div>
    </section>
    <?php
    return (string)ob_get_clean();
}

/**
 * Tageslimit auf eine Belohnung anwenden.
 *
 * Das Minimum ist explizit: normale Partien sichern mindestens einen Punkt,
 * eine Kronendoku-Runde, die bereits vollständig über Zwischenwertungen
 * bezahlt wurde, darf dagegen keinen zusätzlichen Punkt erhalten.
 *
 * Die Antwort nennt den vollen und den tatsächlich gutgeschriebenen Wert. So
 * kann die Oberfläche „+60“ anzeigen und daneben erklären, warum nur 20 Punkte
 * im Konto landen. Ein Freipass überspringt die Kürzung für heute.
 *
 * @return array{points:int,xp:int,reason:string,capped:bool,reached:bool,limit:int,bonus:int,free_pass:bool,full_points:int}
 */
function cap_reward(int $userId, int $points, int $xp, int $minimum, string $reason): array
{
    $minimum = max(0, $minimum);
    $points = max($minimum, $points);
    $xp = max($minimum, $xp);
    $fullPoints = $points;

    // Sperrt Statistik und heutige Buchungen bis zum Commit der Wertung.
    $status = points_cap_state($userId, true);
    $meta = [
        'limit'       => $status['limit'],
        'bonus'       => $status['bonus'],
        'free_pass'   => $status['free_pass'],
        'full_points' => $fullPoints,
    ];

    if ($status['free_pass'] || $points <= $status['remaining']) {
        return ['points' => $points, 'xp' => $xp, 'reason' => $reason, 'capped' => false, 'reached' => false] + $meta;
    }

    $remaining = $status['remaining'];
    $note = '';
    if ($remaining <= 0) {
        $points = $minimum;
        // Auch XP am Limit deckeln: Sonst ließen sich mit vielen sehr kurzen
        // Runden weiterhin große XP-Mengen farmen, obwohl keine Punkte mehr
        // gutgeschrieben werden.
        $xp = $minimum;
        $note = $minimum > 0
            ? '(Tageslimit: ' . nf($fullPoints) . ' → ' . nf($points) . ' – Mindestpunkt)'
            : '(Tageslimit: ' . nf($fullPoints) . ' → 0 – bereits vorab gutgeschrieben)';
    } else {
        $ratio = $remaining / $points;
        $xp = max($minimum, (int)ceil($xp * $ratio));
        $points = $remaining;
        $note = '(Tageslimit: ' . nf($fullPoints) . ' → ' . nf($points) . ')';
    }

    return [
        'points'   => $points,
        'xp'       => $xp,
        'reason'   => trim($reason) === '' ? $note : rtrim($reason) . ' ' . $note,
        'capped'   => true,
        'reached'  => $remaining <= 0,
    ] + $meta;
}

/**
 * Tageslimit für verdiente Punkte (POINTS_DAILY_CAP + heutiger Zusatz).
 * Überschreitet die Belohnung das Tageslimit, wird sie proportional gekürzt.
 */
function apply_daily_cap(int $userId, array $eval): array
{
    // Jede abgeschlossene Partie bringt mindestens einen Punkt – auch wenn das
    // Tageslimit ausgeschöpft ist oder die Formel eines Spiels 0 ergibt.
    // `minimum` = 0 nur für bereits vollständig vorab bezahlte Runden.
    $minimum = max(0, (int)($eval['minimum'] ?? 1));
    $capped = cap_reward(
        $userId,
        (int)$eval['points'],
        (int)$eval['xp'],
        $minimum,
        (string)($eval['reason'] ?? '')
    );
    $eval['points'] = $capped['points'];
    $eval['xp']     = $capped['xp'];
    $eval['reason'] = $capped['reason'];
    // Für die Oberfläche: voller Wert, gekürzter Wert und die Grenze, die die
    // Kürzung verursacht hat. `reached` bleibt nur beim echten Limit true.
    $eval['daily_cap'] = [
        'reached'        => (bool)$capped['reached'],
        'capped'         => (bool)$capped['capped'],
        'limit'          => (int)$capped['limit'],
        'bonus'          => (int)$capped['bonus'],
        'free_pass'      => (bool)$capped['free_pass'],
        'full_points'    => (int)$capped['full_points'],
        'credited_points' => (int)$capped['points'],
    ];
    return $eval;
}

/**
 * Begründung auf die Spaltenlänge kürzen, aber den Limit-Hinweis behalten.
 *
 * Der Hinweis steht am Ende („(Tageslimit: 700 → 500)“). Ein einfaches
 * Abschneiden würde bei langen Spielbegründungen genau die Erklärung
 * entfernen, die der Punkteverlauf zeigen soll. Deshalb bleibt der letzte
 * Limit-Hinweis vollständig erhalten; nur der Text davor wird gekürzt.
 */
function points_reason_for_storage(string $reason, int $max = 190): string
{
    $max = max(1, $max);
    if (mb_strlen($reason, 'UTF-8') <= $max) return $reason;

    $marker = ' (Tageslimit:';
    $pos = mb_strrpos($reason, $marker, 0, 'UTF-8');
    if ($pos === false) return mb_substr($reason, 0, $max, 'UTF-8');

    $suffix = mb_substr($reason, $pos, null, 'UTF-8');
    if (mb_strlen($suffix, 'UTF-8') >= $max) return mb_substr($suffix, 0, $max, 'UTF-8');

    $head = rtrim(mb_substr($reason, 0, $max - mb_strlen($suffix, 'UTF-8'), 'UTF-8'));
    return $head === '' ? ltrim($suffix) : $head . $suffix;
}

/**
 * Einzige Schreibstelle der Punkte-Historie.
 *
 * Gutschriften (credit_reward) und Abbuchungen (debit_points) laufen beide
 * hier durch, damit jede Punktebuchung dieselben Spalten nutzt und die
 * Begründung einheitlich auf die Spaltenlänge gekürzt wird.
 */
function record_point_transaction(PDO $pdo, int $userId, ?int $gameId, int $delta, string $reason): void
{
    $pdo->prepare('INSERT INTO point_transactions (user_id, delta, reason, game_id, created_at)
                    VALUES (?, ?, ?, ?, NOW())')
        ->execute([$userId, $delta, points_reason_for_storage($reason), $gameId]);
}

/**
 * Gemeinsame Ledger-Buchung für Punkte/XP und Level.
 *
 * Sperrt die Statistikzeile, aktualisiert Punkte, XP und Level und schreibt
 * nur positive Transaktionen. Wird von der Sofortgutschrift, der Endwertung,
 * dem 1v1, den Quests und den Achievements verwendet, damit überall exakt
 * dieselbe Buchhaltung gilt. game_id ist NULL, wenn die Belohnung an kein
 * einzelnes Spiel gebunden ist (Quests, Achievements).
 *
 * @return array{points:int,xp:int,old_level:int,new_level:int,level_up:bool}
 */
function credit_reward(PDO $pdo, int $userId, ?int $gameId, int $points, int $xp, string $reason): array
{
    $stats = db_row('SELECT * FROM user_stats WHERE user_id = ? FOR UPDATE', [$userId]);
    if (!$stats) {
        $pdo->prepare('INSERT IGNORE INTO user_stats (user_id) VALUES (?)')->execute([$userId]);
        $stats = db_row('SELECT * FROM user_stats WHERE user_id = ? FOR UPDATE', [$userId]);
    }

    $points = max(0, $points);
    $xp = max(0, $xp);
    $oldLevel = (int)($stats['level'] ?? 1);
    $newXp = (int)($stats['total_xp'] ?? 0) + $xp;
    [$newLevel] = level_from_xp($newXp);

    $pdo->prepare('UPDATE user_stats SET
                      total_points = total_points + ?,
                      total_xp     = total_xp + ?,
                      level        = ?,
                      updated_at   = NOW()
                    WHERE user_id = ?')
        ->execute([$points, $xp, $newLevel, $userId]);

    if ($points > 0) {
        record_point_transaction($pdo, $userId, $gameId, $points, $reason);
    }
    if ($xp > 0) {
        $pdo->prepare('INSERT INTO xp_transactions (user_id, delta, reason, game_id, created_at)
                        VALUES (?, ?, ?, ?, NOW())')
            ->execute([$userId, $xp, points_reason_for_storage($reason), $gameId]);
    }

    return [
        'points'     => $points,
        'xp'         => $xp,
        'old_level'  => $oldLevel,
        'new_level'  => (int)$newLevel,
        'level_up'   => (int)$newLevel > $oldLevel,
    ];
}

/**
 * Punkte abbuchen (Shop-Käufe, kostenpflichtige Benutzername-Änderung).
 *
 * Sperrt die Statistikzeile und prüft das verfügbare Guthaben. total_points
 * bleibt als Lebenszeit-Punktzahl unverändert; abgebucht wird ausschließlich
 * über points_spent, damit Rangliste, Level und Erfolge gleich bleiben. Die
 * negative Historie schreibt dieselbe Stelle wie credit_reward(), game_id ist
 * NULL, weil kein Kauf an ein einzelnes Spiel gebunden ist.
 *
 * @return array{ok:bool,balance?:int,error?:string}
 */
function debit_points(PDO $pdo, int $userId, ?int $gameId, int $amount, string $reason): array
{
    if ($amount <= 0) return ['ok' => false, 'error' => 'Ungültiger Preis.'];
    if (!db_table_has_column('user_stats', 'points_spent')) {
        return ['ok' => false, 'error' => 'Shop-Migration fehlt.'];
    }

    $stmt = $pdo->prepare('SELECT total_points, points_spent FROM user_stats WHERE user_id = ? FOR UPDATE');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) return ['ok' => false, 'error' => 'Spielerstatistik fehlt.'];

    $balance = (int)$row['total_points'] - (int)$row['points_spent'];
    if ($balance < $amount) {
        return ['ok' => false, 'error' => 'Nicht genug Punkte. Dir fehlen ' . nf($amount - max(0, $balance)) . '.'];
    }

    $pdo->prepare('UPDATE user_stats SET points_spent = points_spent + ?, updated_at = NOW() WHERE user_id = ?')
        ->execute([$amount, $userId]);

    record_point_transaction($pdo, $userId, $gameId, -$amount, $reason);

    return ['ok' => true, 'balance' => $balance - $amount];
}

/**
 * Kronendoku: Belohnung für den aktuellen Rundenstand sofort gutschreiben.
 *
 * Die Runde läuft nach dem Lösen eines Rätsels weiter. Ohne diese
 * Zwischenwertung gingen Punkte und XP verloren, wenn der Spieler statt
 * "Runde beenden" direkt das nächste Rätsel startet (oder die Seite schließt).
 * Die Endwertung zieht die bereits gutgeschriebenen Beträge wieder ab.
 *
 * Läuft innerhalb der Transaktion des Aufrufers und sperrt zuerst die
 * Session (durch den Aufrufer) und dann die Statistikzeile – dieselbe
 * Reihenfolge wie evaluate_and_award().
 *
 * @param array $session game_sessions-Zeile inkl. game_id
 * @param array $state   Session-State; awarded_points/awarded_xp werden erhöht
 * @return array|null null, wenn nichts (mehr) gutzuschreiben ist
 */
function meowdoku_award_progress(PDO $pdo, array $session, array &$state, int $userId): ?array
{
    // Die Tages-Challenge wird erst nach dem letzten Rätsel gewertet; eine
    // Zwischenwertung würde den einen Tagesversuch vorzeitig abrechnen.
    if (!empty($state['daily'])) return null;

    $summary = meowdoku_summary($state);
    $solved = (int)($summary['solved'] ?? 0);
    if ($solved < 1) return null;

    // Dieselbe Zeitprüfung wie score_meowdoku(): eine Runde dauert mindestens
    // MEOWDOKU_MIN_ROUND_SECONDS, jedes gelöste Rätsel mindestens
    // MEOWDOKU_MIN_LEVEL_SECONDS. Ohne diese Prüfung würde die
    // Sofortgutschrift die Endwertung umgehen.
    $sessionStartedAt = (int)strtotime((string)($session['started_at'] ?? ''));
    $now = time();
    $roundElapsed = $sessionStartedAt > 0 ? max(0, $now - $sessionStartedAt) : 0;
    if ($roundElapsed < MEOWDOKU_MIN_ROUND_SECONDS) return null;
    // Dieselbe Obergrenze wie evaluate_and_award(): abgelaufene Sessions
    // dürfen nicht über die Sofortgutschrift doch noch Punkte erhalten.
    if ($roundElapsed > 86400) return null;

    // Dieselbe per-Level-Prüfung wie score_meowdoku(): Ein zu schnelles
    // Rätsel bekommt keine Gutschrift, spätere normale Rätsel aber schon.
    $plausible = meowdoku_plausible_summary($state, $sessionStartedAt, $now);
    if ($plausible['timed']) {
        $eligibleSolved = (int)$plausible['solved'];
        $eligibleStars = (int)$plausible['stars'];
        $eligiblePerfect = !empty($plausible['perfect']);
    } else {
        // Alte Spielstände ohne Zeitstempel: bisherige Rundendauer-Prüfung.
        if ($roundElapsed < $solved * MEOWDOKU_MIN_LEVEL_SECONDS) return null;
        $eligibleSolved = $solved;
        $eligibleStars = (int)$summary['stars'];
        $eligiblePerfect = !empty($summary['perfect']);
    }
    if ($eligibleSolved < 1) return null;

    $eligibleSummary = [
        'solved'  => $eligibleSolved,
        'stars'   => $eligibleStars,
        'perfect' => $eligiblePerfect,
        'resets'  => (int)($summary['resets'] ?? 0),
    ];
    $targetPoints = meowdoku_round_points($eligibleSummary);
    $targetXp = (int)ceil($targetPoints / 2);
    $paidPoints = max(0, (int)($state['awarded_points'] ?? 0));
    $paidXp = max(0, (int)($state['awarded_xp'] ?? 0));

    $points = $targetPoints - $paidPoints;
    $xp = max(0, $targetXp - $paidXp);
    if ($points <= 0) return null;

    // Dasselbe Tageslimit wie bei der Endwertung, aber mit Minimum 0: Wenn
    // heute schon genug verdient wurde, wird diese Zwischenstufe übersprungen.
    $reason = 'Kronendoku: ' . $eligibleSolved . ' Rätsel (Zwischenwertung)';
    $capped = cap_reward($userId, $points, $xp, 0, $reason);
    $points = $capped['points'];
    $xp = $capped['xp'];
    $reason = $capped['reason'];
    if ($points <= 0) return null;

    $credit = credit_reward(
        $pdo,
        $userId,
        (int)$session['game_id'],
        $points,
        $xp,
        $reason
    );

    $state['awarded_points'] = $paidPoints + $credit['points'];
    $state['awarded_xp'] = $paidXp + $credit['xp'];

    return [
        'points'       => $credit['points'],
        'xp'           => $credit['xp'],
        'level'        => $credit['new_level'],
        'level_up'     => $credit['level_up'],
        'total_points' => (int)$state['awarded_points'],
        'total_xp'     => (int)$state['awarded_xp'],
    ];
}

/**
 * Gleiswerk: Belohnung für den aktuellen Rundenstand sofort gutschreiben.
 *
 * Die normale Runde läuft weiter; der Rest wird beim Abschluss verrechnet.
 * Tages-Challenges werden wie bei Kronendoku erst nach dem letzten Rätsel
 * gewertet: Sonst wären bei einem unplausiblen Rätsel schon Punkte gebucht,
 * bevor die Daily abgelehnt wird.
 */
function connect_tracks_award_progress(PDO $pdo, array $session, array &$state, int $userId): ?array
{
    if (!empty($state['daily'])) return null;

    $summary = connect_tracks_summary($state);
    $solved = (int)($summary['solved'] ?? 0);
    if ($solved < 1) return null;

    $targetPoints = connect_tracks_round_points((int)($summary['points'] ?? 0));
    $targetXp = (int)ceil($targetPoints / 2);
    $paidPoints = max(0, (int)($state['awarded_points'] ?? 0));
    $paidXp = max(0, (int)($state['awarded_xp'] ?? 0));

    $points = $targetPoints - $paidPoints;
    $xp = max(0, $targetXp - $paidXp);
    if ($points <= 0) return null;

    $reason = 'Gleiswerk: ' . $solved . ' Rätsel (Zwischenwertung)';
    $capped = cap_reward($userId, $points, $xp, 0, $reason);
    $points = (int)$capped['points'];
    $xp = (int)$capped['xp'];
    if ($points <= 0) return null;

    $credit = credit_reward(
        $pdo,
        $userId,
        (int)$session['game_id'],
        $points,
        $xp,
        (string)$capped['reason']
    );

    $state['awarded_points'] = $paidPoints + (int)$credit['points'];
    $state['awarded_xp'] = $paidXp + (int)$credit['xp'];

    return [
        'points'       => (int)$credit['points'],
        'xp'           => (int)$credit['xp'],
        'level'        => (int)$credit['new_level'],
        'level_up'     => (bool)$credit['level_up'],
        'total_points' => (int)$state['awarded_points'],
        'total_xp'     => (int)$state['awarded_xp'],
    ];
}

/** Int-Validierung mit Range */
function validate_int($v, int $min, int $max, string $field): int
{
    if (!is_numeric($v)) json_error("Ungültiger Wert für {$field}.");
    $v = (int)$v;
    if ($v < $min || $v > $max) json_error("Wert für {$field} außerhalb des gültigen Bereichs.");
    return $v;
}

/** Sudoku-Ergebnis bewerten */
/**
 * Sudoku: Das Rätsel kommt vom Server (state_json: Vorgaben + Lösung).
 * Geprüft wird das eingereichte Lösungsgitter (Regeln + Vorgaben), die Zeit
 * stammt aus der Session. Client-Angaben zu Fehlern/Hinweisen werden nicht
 * übernommen, weil sie nicht überprüfbar sind.
 */
function score_sudoku(array $session, array $result, int $serverDuration): array
{
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['puzzle'])) $state = $decoded;
    }
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gespielt. Bitte starte ein neues Rätsel.', 409);
    }

    $grid = $result['grid'] ?? null;
    if (!is_array($grid) || count($grid) !== 81) json_error('Lösungsgitter fehlt.');

    $cells = [];
    foreach ($grid as $v) {
        if (!is_numeric($v)) json_error('Ungültiges Lösungsgitter.');
        $n = (int)$v;
        if ($n < 1 || $n > 9) json_error('Ungültiges Lösungsgitter.');
        $cells[] = $n;
    }
    if (!sudoku_grid_is_valid($cells, array_map('intval', $state['puzzle']))) {
        json_error('Die Lösung ist nicht korrekt.', 422);
    }

    // Session muss mindestens 20 Sekunden existieren (verhindert Rapid-Fire-Farming)
    if ($serverDuration < 20) json_error('Ergebnis zu schnell eingereicht.');

    $diff   = $session['difficulty'];
    $base   = ['easy' => 80, 'medium' => 150, 'hard' => 260, 'boss' => 260][$diff] ?? 80;
    $target = ['easy' => 300, 'medium' => 900, 'hard' => 1800, 'boss' => 1800][$diff] ?? 900;

    $points = $base;
    if ($serverDuration <= $target) $points += 20;
    $paidHints = max(0, (int)($state['paid_hints'] ?? 0));

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $serverDuration,   // Leaderboard: schnellste Zeit (Serverzeit)
        'aux_value'   => null,
        'won'         => true,
        'assisted'    => $paidHints > 0 ? 1 : 0,
        'reason'      => 'Sudoku gelöst (' . difficulty_label($diff) . ')',
        'detail'      => [
            'time' => $serverDuration,
            'duration' => $serverDuration,
            'givens' => (int)($state['givens'] ?? 0),
            'paid_hints' => $paidHints,
            'verified' => 'server',
        ],
        'outcome'     => 'win',
    ];
}

/**
 * Minesweeper: Aufdeckungen und Fahnen werden gegen das Serverboard geprüft.
 * Die Zeit stammt aus der Session; der Client kann keine Punkte vorgeben.
 */
function score_minesweeper(array $session, array $result, int $serverDuration): array
{
    $stateJson = isset($session['state_json']) ? (string)$session['state_json'] : null;
    $fullState = minesweeper_full_state($stateJson);
    $board = $fullState['board'] ?? null;
    if ($board === null) {
        json_error('Diese Runde wurde nicht serverseitig gespielt. Bitte starte ein neues Feld.', 409);
    }
    $paidHints = max(0, (int)($fullState['paid_hints'] ?? 0));

    $revealed = $result['revealed'] ?? null;
    $flags = $result['flags'] ?? [];
    if (!is_array($revealed)) json_error('Aufdeckungen fehlen.', 422);
    if (!is_array($flags)) json_error('Fahnen sind ungültig.', 422);

    $validation = minesweeper_replay_validate($board, $revealed, $flags);
    if (empty($validation['ok'])) {
        json_error((string)($validation['error'] ?? 'Ergebnis nicht nachvollziehbar.'), 422);
    }

    $diff = (string)$session['difficulty'];
    $cfg = minesweeper_config($diff);
    if ($cfg === null) json_error('Ungültiger Schwierigkeitsgrad.');

    $safeTotal = (int)($validation['safe_total'] ?? 0);
    $won = !empty($validation['won']);
    // Siege behalten die allgemeine Mindestdauer; Niederlagen erhalten
    // Trostpunkte erst ab der höheren Stufen-Schwelle.
    $durationOk = $won
        ? minesweeper_duration_allowed($diff, $serverDuration)
        : minesweeper_loss_duration_allowed($diff, $serverDuration);
    if (!$durationOk) {
        json_error('Ergebnis zu schnell eingereicht.', 422);
    }

    $base = (int)$cfg['base_points'];
    $target = max(1, (int)$cfg['target_time']);
    if ($won) {
        $points = $base;
        if ($serverDuration <= $target) $points += 20;
        if ($serverDuration <= intdiv($target, 2)) $points += 20;
    } else {
        // Trostpunkte: Die Stufe und die vor der Mine geräumten sicheren Felder
        // zählen mit, damit eine Niederlage nicht leer ausgeht. Der Zusatz ist
        // je Stufe gedeckelt (Leicht 5–15, Mittel 8–20, Schwer 10–25, Boss 10–25).
        $lossBase = max(0, (int)($cfg['loss_points'] ?? 0));
        $lossProgressMax = max(0, (int)($cfg['loss_progress_max'] ?? 0));
        $safeRevealed = min($safeTotal, max(0, (int)($validation['safe_revealed'] ?? 0)));
        $progressBonus = $safeTotal > 0
            ? min($lossProgressMax, intdiv($safeRevealed * $lossProgressMax, $safeTotal))
            : 0;
        $points = $lossBase + $progressBonus;
    }

    $aux = 0;
    if ($won && !empty($validation['no_flags'])) $aux |= 1;
    if ($won && !empty($validation['all_flags_correct'])) $aux |= 2;
    if ($won && $diff === 'easy' && $serverDuration <= 30) $aux |= 4;
    if ($won && $diff === 'boss' && $serverDuration <= 600) $aux |= 8;

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $serverDuration,
        'aux_value'   => $aux,
        'won'         => $won,
        'assisted'    => $paidHints > 0 ? 1 : 0,
        'reason'      => 'Minesweeper: ' . ($won ? 'Feld geräumt' : 'Mine getroffen')
                          . ' (' . difficulty_label($diff) . ')',
        'detail'      => [
            'difficulty'    => $diff,
            'rows'          => (int)$board['rows'],
            'cols'          => (int)$board['cols'],
            'mines'         => (int)$board['mines'],
            'time'          => $serverDuration,
            'revealed'      => (int)$validation['revealed'],
            'safe_revealed' => (int)($validation['safe_revealed'] ?? 0),
            'safe_total'    => $safeTotal,
            'flags'         => (int)$validation['flags'],
            'correct_flags' => (int)$validation['correct_flags'],
            'mine_hit'      => !empty($validation['mine_hit']),
            'boss'          => $diff === 'boss',
            'paid_hints'    => $paidHints,
            'verified'      => 'server',
        ],
        'outcome'     => $won ? 'win' : 'loss',
    ];
}

/**
 * Tic-Tac-Toe-Ergebnis bewerten.
 *
 * Der Client kann kein Ergebnis mehr melden: Ausgewertet wird ausschließlich
 * der serverseitige Zustand aus game_sessions.state_json (Brett, Symbol,
 * Gewinner), den api/ttt-move.php führt. Ein direktes Submit ohne gespielte
 * Runde wird abgelehnt.
 */
function score_tictactoe(array $session, array $result, int $serverDuration): array
{
    $diff = (string)$session['difficulty'];

    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded)) $state = $decoded;
    }

    if (!$state || ($state['status'] ?? '') !== 'finished' || empty($state['winner'])) {
        json_error('Diese Runde wurde nicht serverseitig gespielt. Bitte starte eine neue Runde.', 409);
    }

    if ($serverDuration < 3) json_error('Runde zu kurz – Ergebnis ungültig.');

    $winner = (string)$state['winner'];
    $player = (string)($state['player'] ?? 'X');
    $outcome = $winner === 'draw' ? 'draw' : ($winner === $player ? 'win' : 'loss');

    // Plausibler Verlauf: Sieg ab 5 Zügen, Remis genau 9 Zügen.
    $moves = (int)($state['moves'] ?? 0);
    if ($moves < 5 || $moves > 9) json_error('Spielverlauf unplausibel.');
    if ($outcome === 'draw' && $moves !== 9) json_error('Spielverlauf unplausibel.');

    $map = [
        'win'  => ['easy' => 15, 'medium' => 30, 'hard' => 50],
        'draw' => ['easy' => 5,  'medium' => 10, 'hard' => 20],
        'loss' => ['easy' => 2,  'medium' => 3,  'hard' => 5],
    ];
    $points = $map[$outcome][$diff] ?? 0;

    return [
        'points'      => $points,
        'xp'          => $points,
        'score_value' => $points,
        'aux_value'   => null,
        'won'         => $outcome === 'win',
        'reason'      => 'Tic-Tac-Toe: ' . ['win' => 'Sieg', 'draw' => 'Unentschieden', 'loss' => 'Niederlage'][$outcome]
                          . ' (' . difficulty_label($diff) . ')',
        'detail'      => ['outcome' => $outcome, 'moves' => $moves, 'verified' => 'server'],
        'outcome'     => $outcome,
    ];
}

/** Vier-gewinnt-Ergebnis bewerten (nur aus dem Serverzustand). */
function score_connect_four(array $session, array $result, int $serverDuration): array
{
    $diff = (string)$session['difficulty'];

    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded)) $state = $decoded;
    }

    if (!$state || ($state['status'] ?? '') !== 'finished' || empty($state['winner'])) {
        json_error('Diese Runde wurde nicht serverseitig gespielt. Bitte starte eine neue Runde.', 409);
    }

    if ($serverDuration < 3) json_error('Runde zu kurz – Ergebnis ungültig.');

    $winner = (string)$state['winner'];
    $player = (string)($state['player'] ?? 'X');
    $outcome = $winner === 'draw' ? 'draw' : ($winner === $player ? 'win' : 'loss');

    $board = is_array($state['board'] ?? null) ? $state['board'] : [];
    if (count($board) !== CF_CELLS) json_error('Spielverlauf unplausibel.');

    // Steine im Brett müssen zur Zugzahl passen und der Sieger zur Gewinnlinie.
    $stones = 0;
    foreach ($board as $cell) if ($cell !== '' && $cell !== null) $stones++;
    $moves = (int)($state['moves'] ?? 0);
    if ($moves !== $stones) json_error('Spielverlauf unplausibel.');

    // Kürzester Sieg: 4 eigene + 3 gegnerische Steine = 7 Züge; Remis = 42.
    if ($moves < 7 || $moves > CF_CELLS) json_error('Spielverlauf unplausibel.');
    if ($outcome === 'draw' && $moves !== CF_CELLS) json_error('Spielverlauf unplausibel.');

    if ($outcome !== 'draw') {
        $win = cf_winning_line($board);
        if ($win === null || $win['symbol'] !== $winner) json_error('Spielverlauf unplausibel.');
    }

    $map = [
        'win'  => ['easy' => 20, 'medium' => 40, 'hard' => 70],
        'draw' => ['easy' => 5,  'medium' => 10, 'hard' => 15],
        'loss' => ['easy' => 2,  'medium' => 3,  'hard' => 5],
    ];
    $points = $map[$outcome][$diff] ?? 0;

    return [
        'points'      => $points,
        'xp'          => $points,
        'score_value' => $points,
        'aux_value'   => null,
        'won'         => $outcome === 'win',
        'reason'      => 'Vier gewinnt: ' . ['win' => 'Sieg', 'draw' => 'Unentschieden', 'loss' => 'Niederlage'][$outcome]
                          . ' (' . difficulty_label($diff) . ')',
        'detail'      => ['outcome' => $outcome, 'moves' => $moves, 'verified' => 'server'],
        'outcome'     => $outcome,
    ];
}

/**
 * Reversi-Ergebnis bewerten (nur aus dem Serverzustand).
 *
 * Geprüft wird, dass die Partie wirklich beendet ist, die Steinzahl zur
 * Zugzahl passt und der gemeldete Sieger zur Endstellung gehört. Punkte
 * richten sich nach Ergebnis und Schwierigkeitsgrad.
 */
function score_reversi(array $session, array $result, int $serverDuration): array
{
    $diff = (string)$session['difficulty'];

    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['board'])) $state = $decoded;
    }

    if (!$state || ($state['status'] ?? '') !== 'finished' || empty($state['winner'])) {
        json_error('Diese Runde wurde nicht serverseitig gespielt. Bitte starte eine neue Runde.', 409);
    }

    if ($serverDuration < 5) json_error('Runde zu kurz – Ergebnis ungültig.');

    $board = is_array($state['board'] ?? null) ? $state['board'] : [];
    if (count($board) !== RV_CELLS) json_error('Spielverlauf unplausibel.');

    // Jeder Zug setzt genau einen Stein, Umdrehen ändert die Zahl nicht:
    // Steine = 4 (Startstellung) + Züge.
    $stones = 0;
    foreach ($board as $cell) if ($cell === 'X' || $cell === 'O') $stones++;
    $moves = (int)($state['moves'] ?? 0);
    if ($moves < 6 || $stones !== 4 + $moves) json_error('Spielverlauf unplausibel.');

    // Beendet heißt: keine Seite kann mehr ziehen.
    if (rv_legal_moves($board, 'X') || rv_legal_moves($board, 'O')) {
        json_error('Partie ist noch nicht beendet.');
    }

    $counts = rv_counts($board);
    $expected = rv_winner($board);
    $winner = (string)$state['winner'];
    if ($winner !== $expected) json_error('Spielverlauf unplausibel.');

    $player = (string)($state['player'] ?? 'X');
    $outcome = $winner === 'draw' ? 'draw' : ($winner === $player ? 'win' : 'loss');

    $map = [
        'win'  => ['easy' => 25, 'medium' => 50, 'hard' => 90],
        'draw' => ['easy' => 8,  'medium' => 15, 'hard' => 25],
        'loss' => ['easy' => 2,  'medium' => 4,  'hard' => 7],
    ];
    $points = $map[$outcome][$diff] ?? 0;

    $mine  = $counts[$player];
    $theirs = $counts[rv_opponent($player)];

    return [
        'points'      => $points,
        'xp'          => $points,
        'score_value' => $points,
        'aux_value'   => null,
        'won'         => $outcome === 'win',
        'reason'      => 'Reversi: ' . ['win' => 'Sieg', 'draw' => 'Unentschieden', 'loss' => 'Niederlage'][$outcome]
                          . ' (' . difficulty_label($diff) . ')',
        'detail'      => [
            'outcome'  => $outcome,
            'moves'    => $moves,
            'stones'   => $stones,
            'counts'   => $counts,
            'margin'   => abs($mine - $theirs),
            'verified' => 'server',
        ],
        'outcome'     => $outcome,
    ];
}

/** Memory-Ergebnis bewerten */
/**
 * Memory: Seed + Aufdeck-Log werden serverseitig nachgespielt. Züge und
 * gefundene Paare stammen aus dem Replay, die Zeit aus der Session.
 */
function score_memory(array $session, array $result, int $serverDuration): array
{
    $diff  = $session['difficulty'];
    $pairs = memory_pairs($diff);

    $set = (string)($result['set'] ?? '');
    if (!isset(memory_sets()[$set])) json_error('Unbekanntes Kartenset.');
    if (!isset($result['seed'])) json_error('Seed fehlt – Ergebnis nicht prüfbar.');
    $seed = validate_int($result['seed'], 0, 4294967295, 'Seed');

    $reveals = $result['reveals'] ?? null;
    if (!is_array($reveals)) {
        json_error('Zugfolge fehlt – Ergebnis nicht prüfbar.');
    }
    $log = [];
    foreach ($reveals as $v) {
        if (!is_numeric($v)) json_error('Ungültige Zugfolge.');
        $log[] = (int)$v;
    }

    if ($serverDuration < 3) json_error('Runde zu kurz – Ergebnis ungültig.');

    $replay = memory_replay($set, $pairs, $seed, $log);
    if (!$replay['ok']) {
        json_error('Ergebnis nicht nachvollziehbar: ' . $replay['error'] . '.', 422);
    }

    $moves = (int)$replay['moves'];
    $time  = $serverDuration; // >= 3 s, siehe Prüfung oben

    $base = ['easy' => 60, 'medium' => 110, 'hard' => 180][$diff] ?? 60;
    $eff  = $pairs / max($pairs, $moves);              // 1.0 = perfekte Effizienz
    $tf   = min(1.15, ($pairs * 10) / $time);          // Zeitbonus
    $tf   = max(0.35, $tf);
    $points = (int)round($base * $eff * $tf);

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $points,    // Leaderboard: beste Punkte (Zeit+Züge kombiniert)
        'aux_value'   => null,
        'won'         => true,
        'reason'      => 'Memory gelöst (' . difficulty_label($diff) . ')',
        'detail'      => [
            'moves' => $moves, 'time' => $time, 'pairs' => $pairs,
            'set' => $set, 'verified' => 'server',
        ],
        'outcome'     => 'win',
    ];
}

/**
 * 2048-Ergebnis bewerten – per Seed-Replay.
 *
 * Der Client sendet Seed + Zugfolge; der Server spielt die Partie nach und
 * berechnet Score und höchste Kachel selbst. Weicht der gemeldete Score vom
 * nachgespielten ab, wird das Ergebnis abgelehnt.
 */
function score_2048(array $session, array $result, int $serverDuration): array
{
    $claimedScore = validate_int($result['score'] ?? null, 0, 2000000, 'Score');
    $duration     = validate_int($result['duration_seconds'] ?? null, 0, 86400, 'Spieldauer');

    // Kurze Mindestdauer gegen Rapid-Fire-Farming; die eigentliche Prüfung
    // ist das Replay, deshalb bewusst niedrig (ehrliche kurze Partien zählen).
    // Die gemeldete Spieldauer wird nicht geprüft: beim Fortsetzen zählt sie
    // kumuliert aus dem Spielstand, die Session ist aber neu.
    if ($serverDuration < 5) json_error('Ergebnis zu schnell eingereicht.');

    if (!isset($result['seed'])) {
        json_error('Seed fehlt – Ergebnis nicht prüfbar.');
    }
    $rawMoves = $result['moves'] ?? null;
    if (!is_array($rawMoves) || count($rawMoves) < 1) {
        json_error('Zugfolge fehlt – Ergebnis nicht prüfbar.');
    }
    $seed = validate_int($result['seed'], 0, 4294967295, 'Seed');
    if (count($rawMoves) > 100000) json_error('Zugfolge zu lang.');

    $moves = [];
    foreach ($rawMoves as $m) {
        if (!is_numeric($m)) json_error('Ungültige Zugfolge.');
        $dir = (int)$m;
        if ($dir < 0 || $dir > 3) json_error('Ungültige Zugfolge.');
        $moves[] = $dir;
    }

    [$score, $maxTile] = replay2048($seed, $moves);

    if ($score !== $claimedScore) {
        json_error('Ergebnis nicht nachvollziehbar: Der nachgespielte Score (' . nf($score) . ') weicht von der Meldung ab.', 422);
    }

    $points = min(150, intdiv($score, 20));
    if ($maxTile >= 2048) $points += 80;

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2) + 5,
        'score_value' => $score,     // Leaderboard: höchster Score
        'aux_value'   => $maxTile,   // Achievement: 2048-Kachel erreicht
        'won'         => $maxTile >= 2048,
        'reason'      => '2048 gespielt (' . nf($score) . ' Punkte)',
        'detail'      => ['score' => $score, 'max_tile' => $maxTile],
        'outcome'     => $maxTile >= 2048 ? 'win' : 'loss',
    ];
}

// ------------------------------------------------------------------ Schach

/**
 * Schach gegen den Bot bewerten – per Server-Replay.
 *
 * Der Client sendet nur die vollständige Zugliste ({from, to, promo} in
 * Feldnamen). Der Server spielt sie mit der Engine aus includes/chess.php
 * nach und leitet Ausgang, Matt-Art und Sonderzüge selbst daraus ab.
 *
 * Bot-Stärke und Zeitkontrolle stehen in game_sessions.state_json und werden
 * beim Spielstart festgeschrieben; Angaben im Submit werden ignoriert.
 *
 * Elo gibt es für Bot-Partien nicht: Die Spielstärke des Browser-Bots ist
 * serverseitig nicht überprüfbar, ein Spieler könnte die Partie selbst
 * durchspielen. Elo wird nur im servergeprüften 1v1 vergeben.
 */
function score_chess(array $session, array $result, int $serverDuration): array
{
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['bot_elo'])) $state = $decoded;
    }
    if ($state === null) {
        json_error('Diese Partie wurde nicht serverseitig gestartet. Bitte starte eine neue.', 409);
    }

    $elo = validate_int($state['bot_elo'] ?? null, 500, 2800, 'Bot-Elo');

    $rawMoves = $result['moves'] ?? null;
    if (!is_array($rawMoves)) {
        json_error('Zugliste fehlt – Ergebnis nicht prüfbar.');
    }
    if (count($rawMoves) > 600) json_error('Zugliste zu lang.');

    // Partie ab dem Startstellung nachspielen. Weiß ist immer der Spieler.
    $pos = chess_parse_fen(chess_start_fen());
    $keys = [chess_position_key($pos)];
    $flags = 0;
    $plies = 0;
    $status = ['over' => false];

    foreach ($rawMoves as $item) {
        if (!is_array($item)) json_error('Ungültige Zugliste.');
        $from = chess_square_index((string)($item['from'] ?? ''));
        $to   = chess_square_index((string)($item['to'] ?? ''));
        // chess_find_move() normalisiert die Umwandlungsfigur selbst und
        // lehnt unbekannte Buchstaben als nicht regelkonform ab.
        $promo = is_string($item['promo'] ?? null) ? $item['promo'] : null;

        $move = chess_find_move($pos, $from, $to, $promo);
        if (!$move) {
            json_error('Zug ' . ($plies + 1) . ' ist nicht regelkonform.', 422);
        }
        // Sonderzug-Erfolge gelten nur für eigene Züge – die Zugliste enthält
        // auch die Bot-Züge, sonst würde z. B. eine Rochade des Bots zählen.
        // Weiß (gerade Halbzüge) ist immer der Spieler.
        if ($plies % 2 === 0) {
            if (!empty($move['ep'])) $flags |= 1;
            if (!empty($move['castle'])) $flags |= 2;
            // Der Erfolg lautet ausdrücklich "in eine Dame umwandeln".
            if (!empty($move['promotion']) && strtoupper((string)($move['promo'] ?? '')) === 'Q') $flags |= 4;
        }

        $pos = chess_apply($pos, $move);
        $keys[] = chess_position_key($pos);
        $plies++;
        $status = chess_status($pos, $keys);
        if ($status['over']) break;
    }

    if ($plies !== count($rawMoves)) {
        json_error('Zugliste enthält Züge nach dem Partieende.', 422);
    }

    $claimed = (string)($result['reason'] ?? '');

    if ($status['over']) {
        // Ausgang kommt ausschließlich aus der nachgespielten Stellung.
        $reason = $status['reason'];
        $winner = $status['winner'];
    } else {
        // Nur Abbrüche, die das Brett nicht hergibt, darf der Client melden.
        if ($claimed === 'resign' || $claimed === 'timeout') {
            $reason = $claimed;
            $winner = 'b';
        } elseif ($claimed === 'draw') {
            if ($plies < 2) json_error('Remis ohne Züge ist nicht wertbar.', 422);
            $reason = 'draw';
            $winner = null;
        } else {
            json_error('Die Zugliste endet ohne Partieende.', 422);
        }
    }

    $outcome = $winner === null ? 'draw' : ($winner === 'w' ? 'win' : 'loss');
    if ($outcome === 'win' && $reason === 'checkmate') {
        if ($plies < 3) json_error('Matt in weniger als drei Halbzügen ist unmöglich.', 422);
        $flags |= 8;
    }

    if ($serverDuration < 5) json_error('Partie zu kurz – Ergebnis ungültig.');
    if ($serverDuration + 15 < (int)ceil($plies * 0.3)) json_error('Spieldauer unplausibel.');

    // Grundwert aus der Bot-Stärke ableiten (Elo/22 ≈ 36 … 127 Punkte)
    $winPoints  = max(12, min(140, (int)round($elo / 22)));
    $drawPoints = max(4, (int)round($winPoints / 3));
    $lossPoints = max(2, (int)round($winPoints / 12));

    $points = $outcome === 'win' ? $winPoints : ($outcome === 'draw' ? $drawPoints : $lossPoints);

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2) + ($outcome === 'win' ? 5 : 0),
        'score_value' => $points,
        'aux_value'   => $flags,     // Achievement: Sonderzüge (en passant, Rochade, …)
        'won'         => $outcome === 'win',
        'reason'      => 'Schach gegen Bot (' . $elo . ' Elo): '
                          . ['win' => 'Sieg', 'draw' => 'Remis', 'loss' => 'Niederlage'][$outcome],
        'detail'      => [
            'outcome' => $outcome, 'moves' => $plies, 'bot_elo' => $elo,
            'flags' => $flags, 'reason' => $reason, 'verified' => 'server',
        ],
        'outcome'     => $outcome,
    ];
}

// ------------------------------------------------------------------ Kleine Spiele

/**
 * Endlos-Level: Es gibt keine feste Obergrenze mehr. Die Werte hier sind
 * reine Plausibilitätsgrenzen für eine einzelne Runde (Fortsetzen über
 * Autosave ist erlaubt, deshalb bewusst großzügig).
 */
if (!defined('MAZE_MAX_LEVELS')) define('MAZE_MAX_LEVELS', 250);
/** Ab dieser Leistung gilt eine Runde als "gewonnen" (Achievements/Flags). */
if (!defined('BLOCKFILL_CLEAR_LEVELS')) define('BLOCKFILL_CLEAR_LEVELS', 10);
if (!defined('MAZE_CLEAR_LEVELS'))      define('MAZE_CLEAR_LEVELS', 10);

/**
 * Blockfill: Ein-Linien-Puzzle mit serverseitig erzeugten Leveln.
 *
 * Der Client sendet je Level die gezeichnete Linie. Der Server prüft jede
 * Linie gegen die gespeicherten Level und zählt Level und Züge selbst; die
 * Zeit stammt aus der Session, die Hinweise aus api/blockfill-hint.php.
 * Sterne (3 ohne Hinweis, 2 bei höchstens zwei, 1 sonst) und der No-Hint-Bonus
 * hängen damit ausschließlich an serverseitigen Werten. Client-Angaben wie
 * "Sterne", "Fehlversuche" oder "Hinweise" im Submit werden ignoriert.
 *
 * Flags (aux_value):
 *  1 = mindestens 10 Level in einer Runde
 *  2 = mindestens 10 Level ohne Hinweis
 *  4 = mindestens 15 Level in unter 15 Minuten
 */
function score_blockfill(array $session, array $result, int $serverDuration): array
{
    $state = blockfill_state($session['state_json'] ?? null);
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $entries = $result['levels'] ?? null;
    if (!is_array($entries)) json_error('Level-Liste fehlt – Ergebnis nicht prüfbar.');

    $replay = blockfill_replay($state['levels'], $entries);
    if (!$replay['ok']) {
        json_error('Ergebnis nicht nachvollziehbar: ' . $replay['error'] . '.', 422);
    }

    $levels = (int)$replay['levels'];

    // Tägliche Challenge: feste Levelzahl, danach wird automatisch gewertet.
    $isDaily = daily_session_date($session) !== null;
    $dailyLevels = max(1, (int)($state['daily_levels'] ?? 3));
    if ($isDaily && $levels !== $dailyLevels) {
        json_error('Die Tages-Challenge umfasst genau ' . $dailyLevels . ' Level.', 422);
    }

    // Sterne aus den serverseitig gezählten Hinweisen je Level.
    $hintsByLevel = is_array($state['hints'] ?? null) ? $state['hints'] : [];
    $stars = 0;
    $perfect = 0;
    $hintsTotal = 0;
    for ($i = 1; $i <= $levels; $i++) {
        $h = max(0, (int)($hintsByLevel[$i] ?? 0));
        $hintsTotal += $h;
        $s = blockfill_stars($h);
        $stars += $s;
        if ($s === 3) $perfect++;
    }

    if ($serverDuration < 10) json_error('Ergebnis zu schnell eingereicht.');
    // Jedes Level braucht mindestens 3 Sekunden Serverzeit.
    if ($serverDuration < $levels * 3) json_error('Spieldauer unplausibel.');

    $cleared = $levels >= BLOCKFILL_CLEAR_LEVELS;
    $noHints = $cleared && $hintsTotal === 0;
    $fast    = $levels >= 15 && $serverDuration <= 900;
    // Ein abgeschlossenes Daily ist ein Sieg – unabhängig von der normalen
    // 10-Level-Grenze.
    $won     = $isDaily || $cleared;

    $points = $levels * 14 + $stars * 2;
    if ($cleared) $points += 40;
    if ($noHints) $points += 25;
    if ($fast) $points += 25;
    $points = max(0, min(420, $points));

    $flags = 0;
    if ($cleared) $flags |= 1;
    if ($noHints) $flags |= 2;
    if ($fast) $flags |= 4;

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $levels,                     // Leaderboard: meiste Level
        'aux_value'   => $flags,
        'won'         => $won,
        'reason'      => 'Blockfill: ' . $levels . ' Level, ' . $stars . ' Sterne' . ($isDaily ? ' (Daily)' : ''),
        'detail'      => [
            'levels' => $levels, 'stars' => $stars, 'perfect' => $perfect,
            'hints' => $hintsTotal, 'duration' => $serverDuration, 'moves' => (int)$replay['moves'],
            'cleared' => $cleared, 'no_hints' => $noHints, 'fast' => $fast,
            'daily' => $isDaily, 'daily_levels' => $isDaily ? $dailyLevels : null,
            'verified' => 'server',
        ],
        'outcome'     => $won ? 'win' : 'loss',
    ];
}

/**
 * Kronendoku: Star-Battle-Rätsel mit serverseitig erzeugten Leveln.
 *
 * Der Client sendet kein Ergebnis – alle Zahlen stehen bereits im
 * Session-State: gelöste Rätsel, Sterne je Rätsel, Fehler und Resets.
 * Die Dauer stammt aus der Session. Damit sind Herzen, Level und Sterne
 * nicht fälschbar; der Client kann höchstens zu früh abbrechen.
 *
 * Flags (aux_value):
 *  1 = mindestens ein Rätsel mit drei Sternen (kein Herzverlust)
 *  2 = mindestens 10 Rätsel in einer Runde
 *  4 = mindestens 10 Rätsel ohne einen einzigen Reset
 */
function score_meowdoku(array $session, array $result, int $serverDuration): array
{
    $state = meowdoku_state($session['state_json'] ?? null);
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $summary = meowdoku_summary($state);
    $solved  = (int)$summary['solved'];
    if ($solved < 1) {
        json_error('Es wurde noch kein Rätsel gelöst.', 422);
    }

    $isDaily = daily_session_date($session) !== null;
    $dailyLevels = max(1, (int)($state['daily_levels'] ?? 3));
    if ($isDaily && $solved !== $dailyLevels) {
        json_error('Die Tages-Challenge umfasst genau ' . $dailyLevels . ' Rätsel.', 422);
    }

    if ($serverDuration < MEOWDOKU_MIN_ROUND_SECONDS) json_error('Ergebnis zu schnell eingereicht.');

    // Dieselbe Plausibilitätsprüfung pro Level wie die Sofortgutschrift:
    // Ein zu schnelles Rätsel wird nicht bezahlt, blockiert aber auch keine
    // späteren normalen Rätsel. Alte Spielstände ohne Zeitstempel fallen auf
    // die bisherige Rundendauer-Prüfung zurück.
    $sessionStartedAt = (int)strtotime((string)($session['started_at'] ?? ''));
    $plausible = meowdoku_plausible_summary($state, $sessionStartedAt, time());
    if (!$plausible['timed']) {
        if ($serverDuration < $solved * MEOWDOKU_MIN_LEVEL_SECONDS) json_error('Spieldauer unplausibel.');
        $eligibleSolved = $solved;
        $eligibleStars = (int)$summary['stars'];
        $eligiblePerfect = !empty($summary['perfect']);
    } else {
        $eligibleSolved = (int)$plausible['solved'];
        $eligibleStars = (int)$plausible['stars'];
        $eligiblePerfect = !empty($plausible['perfect']);
        if ($eligibleSolved < 1) json_error('Spieldauer unplausibel.');
        if ($isDaily && $eligibleSolved < $dailyLevels) {
            json_error('Die Tages-Challenge enthält ein unplausibles Rätsel.', 422);
        }
    }

    $eligibleSummary = [
        'solved'  => $eligibleSolved,
        'stars'   => $eligibleStars,
        'perfect' => $eligiblePerfect,
        'resets'  => (int)$summary['resets'],
    ];
    $cleared = $eligibleSolved >= MEOWDOKU_CLEAR_LEVELS;
    $perfect = $eligiblePerfect;
    $flags = 0;
    if ($perfect) $flags |= 1;
    if ($cleared) $flags |= 2;
    if ($cleared && (int)$summary['resets'] === 0) $flags |= 4;

    // Punkte für die plausiblen Rätsel. Bereits nach einzelnen Rätseln
    // gutgeschriebene Beträge werden nur noch abgezogen, nicht erneut gezahlt.
    $targetPoints = meowdoku_round_points($eligibleSummary);
    $targetXp = (int)ceil($targetPoints / 2);
    $paidPoints = max(0, (int)($state['awarded_points'] ?? 0));
    $paidXp = max(0, (int)($state['awarded_xp'] ?? 0));
    $points = max(0, $targetPoints - $paidPoints);
    $xp = max(0, $targetXp - $paidXp);

    $won = $isDaily || $cleared;
    $starsTotal = $eligibleStars;

    return [
        'points'      => $points,
        'xp'          => $xp,
        'already_points' => $paidPoints,
        'already_xp'  => $paidXp,
        'minimum'     => $paidPoints > 0 ? 0 : 1,
        'score_value' => $solved,
        'aux_value'   => $flags,
        'won'         => $won,
        'reason'      => 'Kronendoku: ' . $solved . ' Rätsel, ' . $starsTotal . ($starsTotal === 1 ? ' Stern' : ' Sterne') . ($isDaily ? ' (Daily)' : ''),
        'detail'      => [
            'levels'  => $solved,
            'eligible_levels' => $eligibleSolved,
            'stars'   => $eligibleStars,
            'perfect' => $perfect,
            'resets'  => (int)$summary['resets'],
            'duration'=> $serverDuration,
            'awarded_points' => $paidPoints,
            'awarded_xp' => $paidXp,
            'daily'   => $isDaily,
            'daily_levels' => $isDaily ? $dailyLevels : null,
            'verified'=> 'server',
        ],
        'outcome'     => $won ? 'win' : 'loss',
    ];
}

/**
 * Bereits abgerechnete Gleiswerk-Runde erneut beantworten.
 *
 * Geht nur die Antwort auf den ersten Abschluss verloren, darf ein Reload
 * nicht in einem 409 enden: Der Client bekommt den gespeicherten Endstand
 * ohne eine zweite Gutschrift. Andere Spiele behalten ihr bisheriges
 * Verhalten.
 */
function connect_tracks_replay_award(array $session, array $user): ?array
{
    $state = connect_tracks_state($session['state_json'] ?? null);
    if ($state === null) return null;
    $settled = is_array($state['settled_award'] ?? null) ? $state['settled_award'] : null;
    if ($settled !== null) {
        $stats = db_row('SELECT level FROM user_stats WHERE user_id = ?', [(int)$user['id']]);
        $level = max(1, (int)($settled['level'] ?? $stats['level'] ?? 1));
        $oldLevel = max(1, (int)($settled['old_level'] ?? $level));
        $achievements = is_array($settled['achievements'] ?? null)
            ? array_values(array_filter($settled['achievements'], 'is_array'))
            : [];
        $seasonUnlocks = is_array($settled['season_unlocks'] ?? null)
            ? array_values(array_filter($settled['season_unlocks'], 'is_array'))
            : [];
        return [
            'ok'             => true,
            'duplicate'      => true,
            'points'         => 0,
            'xp'             => 0,
            'run_points'     => max(0, (int)($settled['run_points'] ?? 0)),
            'run_xp'         => max(0, (int)($settled['run_xp'] ?? 0)),
            'elapsed'        => max(0, (int)($settled['elapsed'] ?? 0)),
            'already_points' => max(0, (int)($state['awarded_points'] ?? 0)),
            'already_xp'     => max(0, (int)($state['awarded_xp'] ?? 0)),
            'level'          => $level,
            'old_level'      => $oldLevel,
            'level_up'       => (bool)($settled['level_up'] ?? false),
            'personal_best'  => (bool)($settled['personal_best'] ?? false),
            'achievements'   => $achievements,
            'season_unlocks' => $seasonUnlocks,
            'daily_result'   => $settled['daily_result'] ?? null,
            'daily_cap'      => is_array($settled['daily_cap'] ?? null) ? $settled['daily_cap'] : null,
            'reason'         => (string)($settled['reason'] ?? ''),
        ];
    }

    // Alte Sessions vor Einführung von settled_award: den tatsächlich
    // gebuchten game_scores-Eintrag lesen, niemals eine zweite Formel
    // anwenden. Der Eintrag wird über den Abschlusszeitpunkt, Schwierigkeit
    // und Rätselzahl an genau diese Session gebunden; ein späterer Lauf darf
    // nicht als "eigene" Belohnung erscheinen. Bei fehlendem eindeutigen
    // Treffer bleibt es beim sicheren 409 statt einer falschen Anzeige.
    $finishedAt = trim((string)($session['finished_at'] ?? ''));
    $solvedCount = count($state['solved'] ?? []);
    if ($finishedAt === '' || $solvedCount < 1) return null;
    // Neue Einträge speichern die Zahl plausibler Rätsel als score_value,
    // alte Einträge die Zahl aller gelösten Rätsel; beide werden gefunden.
    $plausibleCount = 0;
    foreach ((array)($state['solved'] ?? []) as $entry) {
        if (!empty($entry['plausible'])) $plausibleCount++;
    }
    $score = db_row(
        'SELECT points_earned, xp_earned, detail, created_at
           FROM game_scores
          WHERE user_id = ? AND game_id = ? AND difficulty = ? AND score_value IN (?, ?)
            AND created_at BETWEEN DATE_SUB(?, INTERVAL 5 SECOND)
                               AND DATE_ADD(?, INTERVAL 5 SECOND)
          ORDER BY ABS(TIMESTAMPDIFF(SECOND, created_at, ?)) ASC, id DESC LIMIT 1',
        [
            (int)$user['id'], (int)($session['game_id'] ?? 0),
            (string)($session['difficulty'] ?? ''), $solvedCount, $plausibleCount,
            $finishedAt, $finishedAt, $finishedAt,
        ]
    );
    if ($score === null) return null;
    $detail = json_decode((string)($score['detail'] ?? ''), true);
    $stats = db_row('SELECT level FROM user_stats WHERE user_id = ?', [(int)$user['id']]);
    $level = max(1, (int)($stats['level'] ?? 1));
    $daily = null;
    if (!empty($session['id'])) {
        $attempt = db_row(
            'SELECT score_value, points, assisted FROM daily_attempts WHERE session_id = ?',
            [(int)$session['id']]
        );
        if ($attempt !== null) {
            $cfg = daily_config('connect-tracks') ?: [];
            $daily = [
                'score_value'  => (int)($attempt['score_value'] ?? 0),
                'value_format' => $cfg['value_format'] ?? 'time',
                'score_label'  => $cfg['score_label'] ?? 'Zeit',
                'points'       => (int)($attempt['points'] ?? 0),
                'assisted'     => (bool)($attempt['assisted'] ?? false),
            ];
        }
    }
    return [
        'ok'             => true,
        'duplicate'      => true,
        'points'         => 0,
        'xp'             => 0,
        'run_points'     => max(0, (int)($score['points_earned'] ?? 0)),
        'run_xp'         => max(0, (int)($score['xp_earned'] ?? 0)),
        'elapsed'        => max(0, (int)($detail['duration'] ?? 0)),
        'already_points' => max(0, (int)($state['awarded_points'] ?? 0)),
        'already_xp'     => max(0, (int)($state['awarded_xp'] ?? 0)),
        'level'          => $level,
        'old_level'      => $level,
        'level_up'       => false,
        'personal_best'  => false,
        'achievements'   => [],
        'season_unlocks' => [],
        'daily_result'   => $daily,
        'reason'         => 'Gleiswerk: gespeicherter Legacy-Spieleintrag',
    ];
}

/**
 * Gleiswerk: serverseitig geprüfte Runde.
 *
 * Der Client sendet kein Ergebnis; Brett, Herzen, Fehler, Resets und gelöste
 * Rätsel stehen im Session-State. Die Lösung wird ausschließlich serverseitig
 * gegen die Zugfolge geprüft.
 *
 * Tages-Challenges müssen wie bei Kronendoku vollständig plausibel sein und
 * werden erst nach dem letzten Rätsel bezahlt.
 *
 * Flags (aux_value):
 *  1 = perfekte Runde (alle Rätsel plausibel, kein Fehler und kein Reset)
 *  2 = mindestens 10 Rätsel in einer Runde
 */
function score_connect_tracks(array $session, array $result, int $serverDuration): array
{
    $state = connect_tracks_state($session['state_json'] ?? null);
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $summary = connect_tracks_summary($state);
    $solved = (int)($summary['solved'] ?? 0);
    if ($solved < 1) json_error('Es wurde noch kein Rätsel gelöst.', 422);

    $plausible = (int)($summary['plausible'] ?? 0);
    $isDaily = daily_session_date($session) !== null;
    $dailyLevels = max(1, (int)($state['daily_levels'] ?? 3));
    if ($isDaily && $solved !== $dailyLevels) {
        json_error('Die Tages-Challenge umfasst genau ' . $dailyLevels . ' Rätsel.', 422);
    }
    // Wie bei Kronendoku muss der ganze Tageslauf plausibel sein: Ein zu
    // schnelles Rätsel würde sonst mit Bonus und Ranglistenplatz durchgehen.
    if ($isDaily && $plausible < $dailyLevels) {
        json_error('Die Tages-Challenge enthält ein unplausibles Rätsel.', 422);
    }

    // Rundenpunkte werden zentral auf CONNECT_TRACKS_MAX_POINTS (450)
    // begrenzt; Sofortgutschrift und Endwertung ziehen nur noch die bereits
    // gezahlten Beträge ab. Tages-Challenges zahlen erst hier am Ende.
    $targetPoints = connect_tracks_round_points((int)$summary['points']);
    $targetXp = (int)ceil($targetPoints / 2);
    $paidPoints = max(0, (int)($state['awarded_points'] ?? 0));
    $paidXp = max(0, (int)($state['awarded_xp'] ?? 0));
    $points = max(0, $targetPoints - $paidPoints);
    $xp = max(0, $targetXp - $paidXp);

    $perfect = !empty($summary['perfect']);
    $cleared = $plausible >= CONNECT_TRACKS_CLEAR_LEVELS;
    // In normalen Runden zählen zu schnelle Rätsel nicht als gelöst, perfekt,
    // gewonnen oder bonusfähig. Eine Daily mit einem zu schnellen Rätsel ist
    // bereits oben abgelehnt.
    $won = $isDaily ? $plausible > 0 : $cleared;
    $flags = 0;
    if ($perfect) $flags |= 1;
    if ($cleared) $flags |= 2;

    return [
        'points'         => $points,
        'xp'             => $xp,
        'already_points' => $paidPoints,
        'already_xp'     => $paidXp,
        // Zu schnelle Rätsel haben keine Punkte verdient; dann darf auch das
        // Tageslimit-Minimum keinen Punkt schenken.
        'minimum'        => ($targetPoints > 0 && $paidPoints === 0) ? 1 : 0,
        'score_value'    => $plausible,
        'aux_value'      => $flags,
        'won'            => $won,
        'reason'         => 'Gleiswerk: ' . $solved . ' Rätsel, ' . $plausible . ' plausibel'
            . ($isDaily ? ' (Daily)' : ''),
        'bonus_base'     => $targetPoints,
        'detail'         => [
            'levels'         => $solved,
            'plausible'      => $plausible,
            'points'         => $targetPoints,
            'perfect'        => $perfect,
            'mistakes'       => (int)$summary['mistakes'],
            'resets'         => (int)$summary['resets'],
            'duration'       => $serverDuration,
            'awarded_points' => $paidPoints,
            'awarded_xp'     => $paidXp,
            'daily'          => $isDaily,
            'daily_levels'   => $isDaily ? $dailyLevels : null,
            'verified'       => 'server',
        ],
        'outcome'        => $won ? 'win' : 'loss',
    ];
}

/**
 * Labyrinth malen: Slide-Paint-Labyrinthe, serverseitig erzeugt und geprüft.
 *
 * Flags (aux_value):
 *  1 = mindestens ein Level mit 3 Sternen
 *  2 = mindestens 10 Level mit je 3 Sternen (wie im Achievement-Text)
 *  4 = mindestens 15 Labyrinthe in einer Runde
 */
function score_maze(array $session, array $result, int $serverDuration): array
{
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['levels'])) $state = $decoded;
    }
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $routes = $result['routes'] ?? null;
    if (!is_array($routes)) json_error('Zugfolge fehlt.');

    // Level, Züge und Sterne entstehen ausschließlich aus dem Replay der
    // gespeicherten Serverlevel. Client-Angaben dazu werden ignoriert.
    $replay = maze_replay_routes((array)$state['levels'], $routes);
    if (($replay['ok'] ?? false) !== true) {
        json_error((string)($replay['error'] ?? 'Ungültige Labyrinth-Runde.'), 422);
    }

    $levels  = (int)$replay['levels'];
    $moves   = (int)$replay['moves'];
    $stars   = (int)$replay['stars'];
    $perfect = (int)$replay['perfect'];

    if ($levels < 1 || $levels > MAZE_MAX_LEVELS) json_error('Level unplausibel.');
    // Eine echte Runde braucht Zeit. Der Replay beweist die Lösung, die
    // Serverdauer verhindert extrem kurze Klick-/Skript-Runden zusätzlich.
    if ($serverDuration < max(5, $levels * 2)) {
        json_error('Ergebnis zu schnell eingereicht.');
    }

    $cleared = $levels >= MAZE_CLEAR_LEVELS;
    $points = $levels * 16 + $stars * 3;
    if ($cleared) $points += 45;
    $points = max(0, min(450, $points));

    $flags = 0;
    if ($perfect > 0) $flags |= 1;                          // mindestens ein 3-Sterne-Level
    if ($levels >= 10 && $perfect >= 10) $flags |= 2;       // 10 Level mit je 3 Sternen
    if ($levels >= 15) $flags |= 4;                         // 15 Labyrinthe in einer Runde

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $levels,                     // Leaderboard: meiste Labyrinthe
        'aux_value'   => $flags,
        'won'         => $cleared,
        'reason'      => 'Labyrinth malen: ' . $levels . ' Labyrinthe, ' . $stars . ' Sterne',
        'detail'      => [
            'levels' => $levels, 'moves' => $moves, 'stars' => $stars,
            'perfect_levels' => $perfect, 'duration' => $serverDuration,
            'cleared' => $cleared, 'verified' => 'server',
            'level_details' => $replay['details'] ?? [],
        ],
        'outcome'     => $cleared ? 'win' : 'loss',
    ];
}

/**
 * Frames, an denen der Client eine Extra-Chance genutzt hat.
 *
 * Höchstens zwei Marken (bei 25 und 60 erreichten Einheiten). Ob eine Marke
 * greift, entscheidet das Replay: nur an einem echten Todes-Frame und nur,
 * wenn die Stufe erreicht ist. Nicht genutzte Marken sind wirkungslos.
 *
 * @param mixed $raw       Rohwert aus dem Ergebnis
 * @param int   $maxFrames Harte Obergrenze des Replays
 * @return int[]
 */
function revive_frames($raw, int $maxFrames): array
{
    if ($raw === null) return [];
    if (!is_array($raw)) json_error('Ungültige Extra-Chancen.');
    if (count($raw) > 2) json_error('Zu viele Extra-Chancen.');

    $list = [];
    $prev = -1;
    foreach ($raw as $v) {
        if (!is_numeric($v)) json_error('Ungültige Extra-Chance.');
        $frame = (int)$v;
        if ($frame < 0 || $frame >= $maxFrames) {
            json_error('Extra-Chance liegt außerhalb der Runde.');
        }
        if ($frame <= $prev) json_error('Extra-Chancen sind nicht aufsteigend.');
        $list[] = $frame;
        $prev = $frame;
    }
    return $list;
}

/**
 * Flattervogel: Endlos-Flug durch Röhren, vollständig serverseitig geprüft.
 *
 * Der Client sendet nur die Frames seiner Flügelschläge. Röhren, Kollision,
 * Röhrenzahl und Dauer entstehen ausschließlich aus dem Replay in
 * includes/flappy.php (Seed aus game_sessions.state_json).
 *
 * Flags (aux_value):
 *  1 = mindestens 50 Röhren in einer Runde
 */
function score_flappy(array $session, array $result, int $serverDuration): array
{
    // Seed-Replay: Der Client sendet nur Flügelschläge, der Server spielt nach.
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['seed'])) $state = $decoded;
    }
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }
    $seed = validate_int($state['seed'] ?? null, 0, 4294967295, 'Seed');
    // Boss ist eine eigene, serverseitig konfigurierte Stufe. Unbekannte oder
    // manipulierte Werte fallen weiterhin auf Mittel zurück.
    $difficulty = (string)($session['difficulty'] ?? 'medium');
    if ($difficulty !== 'boss' && !valid_difficulty($difficulty)) $difficulty = 'medium';
    $cfg = flappy_config($difficulty);

    $flaps = $result['flaps'] ?? null;
    if (!is_array($flaps)) json_error('Flügelschläge fehlen – Ergebnis nicht prüfbar.');
    // Endlose Boss-Runden dürfen bis zum Frame-Limit laufen; ein Schlag pro
    // Frame ist die technische Obergrenze. Der Puffer begrenzt die Replay-
    // Arbeit, ohne legitime lange Flüge abzulehnen.
    $maxFlaps = max(1200, intdiv((int)$cfg['max_frames'], 8));
    if (count($flaps) > $maxFlaps) json_error('Zu viele Flügelschläge.');

    $list = [];
    $prev = -1;
    foreach ($flaps as $v) {
        if (!is_numeric($v)) json_error('Ungültige Flügelschläge.');
        $frame = (int)$v;
        if ($frame <= $prev) json_error('Flügelschläge sind nicht aufsteigend.');
        $list[] = $frame;
        $prev = $frame;
    }

    if ($serverDuration < 3) json_error('Ergebnis zu schnell eingereicht.');

    // Extra-Chancen: höchstens zwei, nur im Boss-Modus. Die Tages-Challenge
    // bleibt bei einem Versuch und wertet deshalb ohne Extra-Chancen.
    $revives = revive_frames($result['revives'] ?? null, (int)$cfg['max_frames']);
    if ($difficulty !== 'boss' || daily_session_date($session) !== null) $revives = [];

    $replay = flappy_replay($seed, $list, $difficulty, $revives);
    if (!$replay['ok']) {
        json_error('Ergebnis nicht nachvollziehbar: ' . $replay['error'] . '.', 422);
    }
    // Läuft die Runde bis zur harten Obergrenze (max_frames), wird sie mit
    // dieser Dauer gewertet – ein extrem langer Flug ist kein Betrug.
    $frames  = (int)$replay['frames'];
    $pipes   = (int)$replay['pipes'];
    $seconds = (int)ceil($frames / max(1, (int)$cfg['fps']));

    // Das Replay kann nicht länger gedauert haben als die Serverzeit
    // (plus Toleranz für Laden und Rundenstart).
    if ($frames > ($serverDuration + 5) * (int)$cfg['fps']) {
        json_error('Spieldauer unplausibel.', 422);
    }

    $isBoss = $difficulty === 'boss';
    $bossTarget = $isBoss ? max(1, (int)($cfg['boss_target'] ?? 1)) : 0;
    $bossElite = $isBoss ? max(0, (int)($cfg['boss_elite'] ?? 0)) : 0;
    // Die Boss-Runde endet erst mit dem Absturz. Die Siegmarke entscheidet
    // nur über Sieg/Erfolg; Punkte und Bestwert zählen darüber hinaus weiter.
    $won    = $isBoss ? ($pipes >= $bossTarget) : ($pipes >= 10);
    // Leicht bringt 75 %, Schwer 125 %, Boss 150 % – sonst wäre eine leichtere
    // Stufe für Punkte immer die bessere Wahl.
    $points = (int)round(($pipes * 4 + ($pipes >= 20 ? 30 : 0)) * flappy_points_factor($difficulty));
    $points = max(0, min(300, $points));

    $flags = 0;
    if ($pipes >= 50) $flags |= 1;

    // Boss behält den bisherigen Medium-Fallback und den per-game Vergleich;
    // Normal-/Daily-Runden werden ausschließlich vom zentralen Helper bewertet.
    $personalBest = false;
    if ($isBoss) {
        // Punkte und Vergleich nutzen den Medium-Fallback; gespeichert wird
        // die Zeile weiterhin mit difficulty='boss'.
        $prevBest = (int)db_val(
            'SELECT COALESCE(MAX(gs.score_value), 0) FROM game_scores gs
               JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = "flappy" AND gs.difficulty = ?',
            [(int)$session['user_id'], 'medium']
        );
        $personalBest = $prevBest > 0 && $pipes > $prevBest;
    }

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $pipes,                     // Leaderboard: meiste Röhren
        'aux_value'   => $flags,
        'won'         => $won,
        'reason'      => 'Flattervogel: ' . $pipes . ' Röhren' . ($isBoss ? ' (Boss)' : ''),
        'detail'      => [
            'pipes' => $pipes, 'frames' => $frames, 'duration' => $seconds,
            'flaps' => count($list), 'revives' => count($revives), 'seed' => $seed, 'difficulty' => $difficulty,
            'boss' => $isBoss, 'boss_target' => $bossTarget, 'boss_elite' => $bossElite,
            'daily' => daily_session_date($session) !== null, 'verified' => 'server',
        ],
        'outcome'     => $won ? 'win' : 'loss',
        'personal_best' => $personalBest,
    ];
}

/**
 * Stack Tower: Turm aus Blöcken, vollständig serverseitig geprüft.
 *
 * Der Client sendet nur die Frames seiner Tipps. Bewegung, Überlappung,
 * abgeschnittene Kanten, perfekte Treffer und das Rundenende entstehen
 * ausschließlich aus dem Replay in includes/stack.php (Seed aus
 * game_sessions.state_json).
 *
 * Flags (aux_value):
 *  1 = mindestens drei perfekte Stapel in einer Runde
 *  2 = mindestens 20 Blöcke
 *  4 = mindestens 40 Blöcke
 *  8 = Plattform in der Runde gewachsen
 *  16 = mindestens fünf perfekte Treffer in Folge
 *  32 = mindestens neun perfekte Treffer in Folge
 *  64 = mindestens 12 perfekte Treffer in Folge
 *  128 = mindestens 15 perfekte Treffer in Folge
 *  256 = mindestens 100 Blöcke auf Experte
 *  512 = mindestens 1.000 Blöcke auf Experte
 */
function score_stack(array $session, array $result, int $serverDuration): array
{
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['seed'])) $state = $decoded;
    }
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $seed = validate_int($state['seed'] ?? null, 0, 4294967295, 'Seed');
    // Boss und Experte sind eigene, serverseitig konfigurierte Stufen.
    // Unbekannte oder manipulierte Werte fallen weiterhin auf Mittel zurück.
    $difficulty = (string)($session['difficulty'] ?? 'medium');
    if (!stack_is_difficulty($difficulty)) $difficulty = 'medium';
    $cfg = stack_config($difficulty);

    if (daily_session_date($session) !== null) {
        $challenge = daily_challenge('stack');
        if (!$challenge || (int)$challenge['seed'] !== $seed) {
            json_error('Der Seed gehört nicht zur Tages-Challenge.', 422);
        }
    }

    $rawDrops = $result['drops'] ?? null;
    if (!is_array($rawDrops)) json_error('Tipps fehlen – Ergebnis nicht prüfbar.');
    // Normale Stufen behalten die großzügige 2.000er-Grenze; Experte braucht
    // Platz für 10.000 Tipps plus Reserve.
    $maxDrops = max(2000, (int)$cfg['max_blocks'] + 50);
    if (count($rawDrops) > $maxDrops) json_error('Zu viele Tipps.');

    $drops = [];
    $prev = -1;
    foreach ($rawDrops as $v) {
        if (!is_numeric($v)) json_error('Ungültige Tipps.');
        $frame = (int)$v;
        if ($frame <= $prev) json_error('Tipps sind nicht aufsteigend.');
        // Ein sehr schmaler Turm braucht nur wenige Frames bis zum nächsten
        // Treffer – alles darunter ist technisch nicht spielbar.
        if ($prev >= 0 && $frame - $prev < 4) json_error('Tipps liegen zu dicht beieinander.');
        $drops[] = $frame;
        $prev = $frame;
    }

    if ($serverDuration < 3) json_error('Ergebnis zu schnell eingereicht.');

    // Extra-Chancen: höchstens zwei, nur im Boss-Modus. Die Tages-Challenge
    // bleibt bei einem Versuch und wertet deshalb ohne Extra-Chancen.
    $revives = revive_frames($result['revives'] ?? null, (int)$cfg['max_frames']);
    if ($difficulty !== 'boss' || daily_session_date($session) !== null) $revives = [];

    $replay = stack_replay($seed, $drops, $difficulty, $revives);
    if (!$replay['ok']) {
        json_error('Ergebnis nicht nachvollziehbar: ' . $replay['error'] . '.', 422);
    }

    // Das Replay kann nicht länger gedauert haben als die Serverzeit
    // (plus Toleranz für Laden und Rundenstart).
    $frames = (int)$replay['frames'];
    if ($frames > ($serverDuration + 5) * (int)$cfg['fps']) {
        json_error('Spieldauer unplausibel.', 422);
    }

    $blocks  = (int)$replay['blocks'];
    $perfect = (int)$replay['perfect'];
    $isBoss = $difficulty === 'boss';
    $bossTarget = $isBoss ? max(1, (int)($cfg['boss_target'] ?? 1)) : 0;
    $bossElite = $isBoss ? max(0, (int)($cfg['boss_elite'] ?? 0)) : 0;
    // Die Boss-Runde endet erst mit Fehlwurf oder zu schmalem Turm. Die
    // Siegmarke entscheidet nur über Sieg/Erfolg; der Turm darf weiterwachsen.
    $won     = $isBoss ? ($blocks >= $bossTarget) : ($blocks >= 10);

    // Leicht bringt 80 %, Schwer 125 %, Boss 150 % – sonst wäre eine leichtere
    // Stufe für Punkte immer die schlechtere Wahl. Die Basis wird auf
    // STACK_MAX_POINTS (300) begrenzt; Rekord- und Daily-Boni kommen wie bei
    // den anderen Spielen obendrauf. Der Boss erreicht den Deckel durch
    // seinen Faktor am schnellsten.
    $points = (int)round(($blocks * 6 + $perfect * 4) * stack_points_factor($difficulty));
    $points = max(0, min(STACK_MAX_POINTS, $points));

    $grows     = (int)($replay['grows'] ?? 0);
    $maxStreak = (int)($replay['max_streak'] ?? 0);

    $flags = 0;
    if ($perfect >= 3) $flags |= 1;
    if ($blocks >= 20) $flags |= 2;
    if ($blocks >= 40) $flags |= 4;
    if ($grows >= 1) $flags |= 8;          // Plattform in dieser Runde gewachsen
    if ($maxStreak >= 5) $flags |= 16;     // fünf perfekte Treffer in Folge
    if ($maxStreak >= 9) $flags |= 32;     // neun perfekte Treffer in Folge
    if ($maxStreak >= 12) $flags |= 64;    // zwölf perfekte Treffer in Folge
    if ($maxStreak >= 15) $flags |= 128;   // fünfzehn perfekte Treffer in Folge
    if ($difficulty === 'expert' && $blocks >= 100) $flags |= 256;
    if ($difficulty === 'expert' && $blocks >= 1000) $flags |= 512;

    // Boss behält den bisherigen Medium-Fallback und den per-game Vergleich;
    // Normal-/Daily-Runden werden ausschließlich vom zentralen Helper bewertet.
    $personalBest = false;
    if ($isBoss) {
        // Punkte und Vergleich nutzen den Medium-Fallback; gespeichert wird
        // die Zeile weiterhin mit difficulty='boss'.
        $prevBest = (int)db_val(
            'SELECT COALESCE(MAX(gs.score_value), 0) FROM game_scores gs
               JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = "stack" AND gs.difficulty = ?',
            [(int)$session['user_id'], 'medium']
        );
        $personalBest = $prevBest > 0 && $blocks > $prevBest;
    }

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $blocks,                    // Leaderboard: meiste Blöcke
        'aux_value'   => $flags,
        'won'         => $won,
        'reason'      => 'Stack Tower: ' . $blocks . ' Blöcke'
            . ($isBoss ? ' (Boss)' : ($difficulty === 'expert' ? ' (Experte)' : '')),
        'detail'      => [
            'blocks' => $blocks, 'perfect' => $perfect,
            'width' => (int)$replay['width'], 'frames' => $frames,
            'grows' => $grows, 'max_streak' => $maxStreak,
            'duration' => (int)ceil($frames / max(1, (int)$cfg['fps'])),
            'died' => (bool)$replay['died'], 'narrow' => (bool)$replay['narrow'],
            'revives' => count($revives),
            'boss' => $isBoss, 'boss_target' => $bossTarget, 'boss_elite' => $bossElite,
            'seed' => $seed, 'difficulty' => $difficulty,
            'daily' => daily_session_date($session) !== null, 'verified' => 'server',
        ],
        'outcome'     => $won ? 'win' : 'loss',
        'personal_best' => $personalBest,
    ];
}

/**
 * Snake: Schlange, Futter und Kollisionen werden vollständig nachgespielt.
 *
 * Der Client sendet nur die Tick-Nummern seiner Richtungswechsel. Futter,
 * Wachstum, Wand-/Selbst-/Hinderniskollisionen entstehen ausschließlich in
 * snake_replay() aus dem Seed der Session.
 *
 * Flags (aux_value):
 *  1 = mindestens 10 Futter
 *  2 = mindestens 20 Futter
 *  4 = mindestens 50 Futter
 *  8 = Feld vollständig gefüllt
 * 16 = Boss besiegt
 * 32 = Goldapfel gegessen (Extra)
 * 64 = Regenbogen-Frucht gegessen (Extra)
 */
function score_snake(array $session, array $result, int $serverDuration): array
{
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['seed'])) $state = $decoded;
    }
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $seed = validate_int($state['seed'] ?? null, 0, 4294967295, 'Seed');
    $difficulty = (string)($session['difficulty'] ?? 'medium');
    if ($difficulty !== 'boss' && !valid_difficulty($difficulty)) $difficulty = 'medium';
    $variant = snake_variant((string)($state['variant'] ?? 'original'));
    $isDaily = daily_session_date($session) !== null;
    if ($isDaily) $variant = 'original';
    $cfg = snake_config($difficulty, $variant);

    if ($isDaily) {
        $challenge = daily_challenge('snake');
        if (!$challenge || (int)$challenge['seed'] !== $seed) {
            json_error('Der Seed gehört nicht zur Tages-Challenge.', 422);
        }
    }

    $rawMoves = $result['moves'] ?? null;
    if (!is_array($rawMoves)) json_error('Richtungswechsel fehlen – Ergebnis nicht prüfbar.');
    if (count($rawMoves) > (int)$cfg['max_moves']) json_error('Zu viele Richtungswechsel.');

    $moves = [];
    $prev = 0;
    foreach ($rawMoves as $raw) {
        if (!is_array($raw)) json_error('Ungültige Richtungswechsel.');
        if (!isset($raw['tick']) || !is_numeric($raw['tick'])) json_error('Tick fehlt.');
        $tick = (int)$raw['tick'];
        $dir = (string)($raw['dir'] ?? '');
        if ($tick < 1 || $tick > (int)$cfg['max_ticks']) json_error('Richtungswechsel liegt außerhalb der Runde.');
        if ($tick <= $prev) json_error('Richtungswechsel sind nicht aufsteigend.');
        if (!in_array($dir, ['up', 'down', 'left', 'right'], true)) json_error('Unbekannte Richtung.');
        $moves[] = ['tick' => $tick, 'dir' => $dir];
        $prev = $tick;
    }

    if ($serverDuration < 3) json_error('Ergebnis zu schnell eingereicht.');

    $replay = snake_replay($seed, $moves, $difficulty, $variant);
    if (!$replay['ok']) {
        json_error('Ergebnis nicht nachvollziehbar: ' . $replay['error'] . '.', 422);
    }

    $ticks = (int)$replay['ticks'];
    if ($ticks > ($serverDuration + 5) * max(1, (int)$cfg['tps'])) {
        json_error('Spieldauer unplausibel.', 422);
    }

    $food = (int)$replay['food'];
    $isBoss = $difficulty === 'boss';
    $bossTarget = $isBoss ? max(1, (int)($cfg['boss_target'] ?? 1)) : 0;
    $bossElite = $isBoss ? max(0, (int)($cfg['boss_elite'] ?? 0)) : 0;
    $won = $isBoss ? ($food >= $bossTarget) : ($food >= 10);

    // 10 Punkte je Futter, ab 20 Futter zusätzlich 20; die Stufe skaliert.
    // Extra-Gegenstände bringen einen kleinen Bonus obendrauf.
    $bonus = (int)($replay['bonus'] ?? 0);
    $points = snake_points($food, $bonus, $difficulty);

    $flags = 0;
    if ($food >= 10) $flags |= 1;
    if ($food >= 20) $flags |= 2;
    if ($food >= 50) $flags |= 4;
    if (!empty($replay['filled'])) $flags |= 8;
    if ($won && $isBoss) $flags |= 16;
    if ((int)($replay['gold'] ?? 0) > 0) $flags |= 32;
    if ((int)($replay['rainbow'] ?? 0) > 0) $flags |= 64;

    // Boss behält den bisherigen Medium-Fallback und den per-game Vergleich;
    // Normal-/Daily-Runden werden ausschließlich vom zentralen Helper bewertet.
    $personalBest = false;
    if ($isBoss) {
        $prevBest = (int)db_val(
            'SELECT COALESCE(MAX(gs.score_value), 0) FROM game_scores gs
               JOIN games g ON g.id = gs.game_id
              WHERE gs.user_id = ? AND g.game_key = "snake" AND gs.difficulty = ? AND gs.variant = ?',
            [(int)$session['user_id'], 'medium', $variant]
        );
        $personalBest = $prevBest > 0 && $food > $prevBest;
    }

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $food,
        'aux_value'   => $flags,
        'won'         => $won,
        'reason'      => 'Schlange: ' . $food . ' Futter' . ($variant === 'extra' ? ' (Extra)' : '') . ($isBoss ? ' (Boss)' : ''),
        'detail'      => [
            'food' => $food, 'length' => (int)$replay['length'],
            'ticks' => $ticks, 'duration' => (int)ceil($ticks / max(1, (int)$cfg['tps'])),
            'died' => (bool)$replay['died'], 'filled' => (bool)$replay['filled'],
            'limit' => (bool)($replay['limit'] ?? false),
            'seed' => $seed, 'difficulty' => $difficulty,
            'variant' => $variant, 'bonus' => $bonus,
            'gold' => (int)($replay['gold'] ?? 0),
            'rainbow' => (int)($replay['rainbow'] ?? 0),
            'boss' => $isBoss, 'boss_target' => $bossTarget, 'boss_elite' => $bossElite,
            'daily' => $isDaily, 'verified' => 'server',
        ],
        'outcome'     => $won ? 'win' : 'loss',
        'personal_best' => $personalBest,
        'variant'     => $variant,
    ];
}

/**
 * Pong: Ball, Schläger, KI und Punkte werden vollständig nachgespielt.
 *
 * Der Client sendet nur seine Schlägerziele {tick, y}. Der Server prüft
 * Seed (inklusive Daily-Seed), Eingaben, Dauer und Matchende über
 * pong_replay() und vergibt feste Punkte je Stufe und Ausgang.
 *
 * Flags (aux_value):
 *  1 = mindestens 15 Schlägertreffer in einer Rallye
 *  2 = Boss-Meister (100 eigene Punkte mit höchstens 10 Gegentoren)
 */
function score_pong(array $session, array $result, int $serverDuration): array
{
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['seed'])) $state = $decoded;
    }
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte eine neue Runde.', 409);
    }

    $seed = validate_int($state['seed'] ?? null, 0, 4294967295, 'Seed');
    $difficulty = (string)($session['difficulty'] ?? 'medium');
    if ($difficulty !== 'boss' && !valid_difficulty($difficulty)) $difficulty = 'medium';
    $mode = (string)($state['mode'] ?? 'ai');
    if ($mode !== 'ai') {
        json_error('Diese Wertung gilt nur für Einzelspieler-Runden gegen die KI.', 409);
    }
    $isDaily = daily_session_date($session) !== null;
    $cfg = pong_config($difficulty, 'ai', $isDaily);

    if ($isDaily) {
        $challenge = daily_challenge('pong');
        if (!$challenge || (int)$challenge['seed'] !== $seed) {
            json_error('Der Seed gehört nicht zur Tages-Challenge.', 422);
        }
    }

    $endTick = pong_int_value($result['end_tick'] ?? null);
    if ($endTick === null || $endTick < 1 || $endTick > (int)$cfg['max_ticks']) {
        json_error('Rundenende fehlt oder liegt außerhalb der Runde.', 422);
    }

    if (array_key_exists('inputs', $result) && $result['inputs'] !== null) {
        $rawInputs = $result['inputs'];
    } elseif (array_key_exists('inputs_pack', $result)) {
        $unpacked = pong_unpack_inputs($result['inputs_pack'], (int)$cfg['max_inputs']);
        if (!$unpacked['ok']) json_error($unpacked['error'], 422);
        $rawInputs = $unpacked['inputs'];
    } else {
        $rawInputs = null;
    }
    $check = pong_validate_inputs($rawInputs, $cfg);
    if (!$check['ok']) {
        json_error($check['error'], 422);
    }
    if ($serverDuration < 3) {
        json_error('Ergebnis zu schnell eingereicht.', 422);
    }

    $replay = pong_replay($seed, $check['inputs'], $difficulty, 'ai', [], $endTick, $isDaily);
    if (empty($replay['ok'])) {
        json_error('Ergebnis nicht nachvollziehbar: ' . (string)($replay['error'] ?? 'Replay fehlgeschlagen') . '.', 422);
    }

    $ticks = (int)$replay['ticks'];
    if ($ticks < 3 * PONG_TICK_RATE) {
        json_error('Ergebnis zu schnell eingereicht.', 422);
    }
    if ($ticks > ($serverDuration + 5) * PONG_TICK_RATE) {
        json_error('Spieldauer unplausibel.', 422);
    }

    $won = !empty($replay['won']);
    $scoreLeft = (int)$replay['score_left'];
    $scoreRight = (int)$replay['score_right'];
    $isBoss = $difficulty === 'boss';
    $bossTarget = $isBoss ? max(1, (int)($cfg['boss_target'] ?? 1)) : 0;
    $bossMaxAgainst = $isBoss ? max(0, (int)($cfg['boss_max_against'] ?? 0)) : 0;
    $bossElite = $isBoss ? max(0, (int)($cfg['boss_elite'] ?? 0)) : 0;
    $bossEliteMaxAgainst = $isBoss ? max(0, (int)($cfg['boss_elite_max_against'] ?? 0)) : 0;
    $points = pong_points($difficulty, $won);
    $flags = (int)$replay['flags'];

    return [
        'points'      => $points,
        'xp'          => $points,
        'score_value' => $scoreLeft,
        'aux_value'   => $flags,
        'won'         => $won,
        'reason'      => 'Pong: ' . ($won ? 'Sieg' : 'Niederlage') . ' '
                          . $scoreLeft . ':' . $scoreRight
                          . ' (' . difficulty_label($difficulty) . ')' . ($isBoss ? ' (Boss)' : ''),
        'detail'      => [
            'outcome' => $won ? 'win' : 'loss',
            'score_left' => $scoreLeft,
            'score_right' => $scoreRight,
            'max_rally' => (int)$replay['max_rally'],
            'hits' => (int)$replay['hits'],
            'ticks' => $ticks,
            'end_tick' => $ticks,
            'duration' => (int)$replay['duration'],
            'seed' => $seed,
            'difficulty' => $difficulty,
            'mode' => 'ai',
            'boss' => $isBoss,
            'boss_target' => $bossTarget,
            'boss_max_against' => $bossMaxAgainst,
            'boss_elite' => $bossElite,
            'boss_elite_max_against' => $bossEliteMaxAgainst,
            'win_achieved' => !empty($replay['win_achieved']),
            'elite_achieved' => !empty($replay['elite_achieved']),
            'daily' => $isDaily,
            'flags' => $flags,
            'verified' => 'server',
        ],
        'outcome'     => $won ? 'win' : 'loss',
        'personal_best' => false,
    ];
}

/**
 * Bereits abgerechnete Wörtle-Runde erneut beantworten.
 *
 * Geht nur die Antwort auf den ersten Abschluss verloren, bekommt der Client
 * beim erneuten Senden den gespeicherten Endstand, ohne eine zweite Gutschrift
 * oder weitere Erfolge. Ohne gespeicherten Endstand bleibt es beim 409.
 */
function wordle_replay_award(array $session): ?array
{
    $state = json_decode((string)($session['state_json'] ?? ''), true);
    if (!is_array($state) || !is_array($state['settled_award'] ?? null)) return null;
    $settled = $state['settled_award'];
    $achievements = is_array($settled['achievements'] ?? null)
        ? array_values(array_filter($settled['achievements'], 'is_array'))
        : [];
    $seasonUnlocks = is_array($settled['season_unlocks'] ?? null)
        ? array_values(array_filter($settled['season_unlocks'], 'is_array'))
        : [];
    return [
        'ok'             => true,
        'duplicate'      => true,
        'won'            => (bool)($settled['won'] ?? false),
        'assisted'       => (int)($settled['assisted'] ?? 0),
        'score_value'    => (int)($settled['score_value'] ?? 0),
        'points'         => (int)($settled['points'] ?? 0),
        'xp'             => (int)($settled['xp'] ?? 0),
        'run_points'     => (int)($settled['run_points'] ?? 0),
        'run_xp'         => (int)($settled['run_xp'] ?? 0),
        'level'          => (int)($settled['level'] ?? 1),
        'old_level'      => (int)($settled['old_level'] ?? 1),
        'level_up'       => (bool)($settled['level_up'] ?? false),
        'personal_best'  => (bool)($settled['personal_best'] ?? false),
        'achievements'   => $achievements,
        'season_unlocks' => $seasonUnlocks,
        'daily_result'   => $settled['daily_result'] ?? null,
        'daily_cap'      => is_array($settled['daily_cap'] ?? null) ? $settled['daily_cap'] : null,
        'reason'         => (string)($settled['reason'] ?? ''),
    ];
}

/**
 * Wörtle: Worträtsel mit sechs Versuchen.
 *
 * Die Versuche stehen ausschließlich im serverseitigen Zustand
 * (game_sessions.state_json, geführt von api/wordle-guess.php). Der Client
 * schickt nur "fertig", Lösung und Muster werden hier nachgerechnet.
 *
 * Punkte: gelöst in 1–6 Versuchen 120/100/84/68/52/40, nicht gelöst 10.
 * XP: die Hälfte der Punkte (aufgerundet), also 60/50/42/34/26/20 bzw. 5.
 * score_value = Versuche (aufsteigend sortiert, nicht gelöst = 7).
 */
function score_wordle(array $session, array $result, int $serverDuration): array
{
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['seed'])) $state = $decoded;
    }
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gestartet. Bitte starte neu.', 409);
    }

    $guesses = wordle_guesses($state);
    if (!$guesses) {
        json_error('Ohne Versuch lässt sich die Runde nicht werten.', 409);
    }
    // Keine Mindestdauer: Lösung und Versuche führt der Server, jede Vermutung
    // wird dort geprüft. Ein Treffer im ersten Versuch nach wenigen Sekunden
    // (etwa „apfel“ direkt nach dem Schnellstart) ist ein gültiger Glückstreffer
    // und darf nicht an einer Anti-Cheat-Grenze scheitern.

    if (!empty($state['daily'])) {
        $challenge = daily_challenge('wordle');
        if (!$challenge || (int)$challenge['seed'] !== (int)$state['seed']) {
            json_error('Der Seed gehört nicht zur Tages-Challenge.', 422);
        }
    }

    $solved   = wordle_status($state) === 'won';
    $attempts = count($guesses);
    $table    = [120, 100, 84, 68, 52, 40];
    $points   = $solved ? ($table[min($attempts, WORDLE_MAX_GUESSES) - 1] ?? 40) : 10;

    // Bitmaske für Erfolge: 1 = gelöst, 2 = in höchstens drei Versuchen,
    // 4 = mit dem ersten Versuch.
    $flags = 0;
    if ($solved) {
        $flags |= 1;
        if ($attempts <= 3) $flags |= 2;
        if ($attempts === 1) $flags |= 4;
    }

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $solved ? $attempts : WORDLE_MAX_GUESSES + 1,
        'aux_value'   => $flags,
        'won'         => $solved,
        'reason'      => 'Wörtle: ' . ($solved ? 'gelöst in ' . $attempts . ' Versuchen' : 'nicht gelöst'),
        'detail'      => [
            'attempts' => $attempts, 'solved' => $solved,
            'answer' => wordle_state_answer($state),
            'daily' => !empty($state['daily']), 'verified' => 'server',
        ],
        'outcome'     => $solved ? 'win' : 'loss',
    ];
}

/**
 * Block Blast: Endlos-Blockpuzzle mit Reihen räumen und Combos.
 * Sieg = mindestens 20 geräumte Reihen in einer Runde.
 *
 * Score, Reihen und maximale Räumung stammen ausschließlich aus dem
 * serverseitigen Zustand (game_sessions.state_json, geführt von
 * api/blockblast-move.php). Angaben des Clients werden ignoriert.
 */
function score_blockblast(array $session, array $result, int $serverDuration): array
{
    $state = null;
    if (!empty($session['state_json'])) {
        $decoded = json_decode((string)$session['state_json'], true);
        if (is_array($decoded) && isset($decoded['board'], $decoded['score'])) {
            $state = $decoded;
        }
    }
    if ($state === null) {
        json_error('Diese Runde wurde nicht serverseitig gespielt. Bitte starte eine neue Runde.', 409);
    }

    $score    = (int)$state['score'];
    $lines    = (int)$state['lines'];
    $pieces   = (int)$state['pieces'];
    $maxClear = (int)$state['max_clear'];

    if ($pieces < 1) json_error('Noch kein Block gesetzt – Runde nicht wertbar.', 409);
    if ($serverDuration < 1) json_error('Runde zu kurz – Ergebnis ungültig.');

    $win = $lines >= 20;
    $points = min(220, intdiv($score, 25));
    if ($maxClear >= 2) $points += 10;
    if ($maxClear >= 4) $points += 20;
    if ($win) $points += 40;
    $points = max(0, min(300, $points));

    $flags = 0;
    if ($maxClear >= 2) $flags |= 1;
    if ($maxClear >= 3) $flags |= 2;
    if ($maxClear >= 4) $flags |= 4;
    if ($win) $flags |= 8;

    return [
        'points'      => $points,
        'xp'          => (int)ceil($points / 2),
        'score_value' => $score,                      // Leaderboard: höchster Score
        'aux_value'   => $flags,
        'won'         => $win,
        'reason'      => 'Block Blast: ' . nf($score) . ' Punkte, ' . $lines . ' Reihen',
        'detail'      => [
            'score' => $score, 'lines' => $lines, 'pieces' => $pieces,
            'max_clear' => $maxClear, 'duration' => $serverDuration, 'win' => $win,
            'verified' => 'server',
        ],
        'outcome'     => $win ? 'win' : 'loss',
    ];
}

// ------------------------------------------------------------------ Multiplayer (1v1)

/**
 * Ergebnis einer 1v1-Partie abwickeln (SIEG/REMIS für alle Teilnehmer).
 * Muss INNERHALB einer laufenden Transaktion aufgerufen werden.
 *
 * @param PDO      $pdo        aktive Transaktion
 * @param int      $gameId     games.id
 * @param string   $gameKey    games.game_key (für den Begründungstext)
 * @param string   $gameName   Anzeigename (z. B. "Tic-Tac-Toe")
 * @param int[]    $playerIds  alle Teilnehmer (wer tropfenweise gesperrt)
 * @param int|null $winnerId   Sieger-User-ID oder NULL = Unentschieden
 * @param array    $meta       optional: record (bool), difficulty, aux_value, detail
 * @return array awards = [user_id => ['points' => int, 'xp' => int, 'daily_cap' => array]]
 */
function award_multiplayer_result(PDO $pdo, int $gameId, string $gameKey, string $gameName, array $playerIds, ?int $winnerId, array $meta = []): array
{
    // Feste Sperr-Reihenfolge (aufsteigende User-IDs) gegen Deadlocks
    $playerIds = array_values(array_unique(array_map('intval', $playerIds)));
    sort($playerIds);

    // Punkte je Ausgang (gleiche Größenordnung wie die KI-Modi von Tic-Tac-Toe)
    $map = ['win' => 30, 'draw' => 10, 'loss' => 3];
    $outcomeWord = ['win' => 'Sieg', 'draw' => 'Unentschieden', 'loss' => 'Niederlage'];

    $awards = [];
    foreach ($playerIds as $uid) {
        $outcome = $winnerId === null ? 'draw' : ($winnerId === $uid ? 'win' : 'loss');
        $eval = apply_daily_cap($uid, [
            'points'  => $map[$outcome],
            'xp'      => $map[$outcome],
            'reason'  => $gameName . ' 1v1: ' . $outcomeWord[$outcome],
            'outcome' => $outcome,
        ]);

        // Punkte, XP und Level über denselben Ledger-Helper wie Einzel- und
        // Kronendoku-Runden buchen; nur die 1v1-Zähler bleiben hier.
        $credit = credit_reward(
            $pdo,
            $uid,
            $gameId,
            (int)$eval['points'],
            (int)$eval['xp'],
            (string)$eval['reason']
        );
        $pdo->prepare('UPDATE user_stats SET
                          games_played = games_played + 1,
                          wins         = wins + ?,
                          losses       = losses + ?,
                          draws        = draws + ?,
                          updated_at   = NOW()
                        WHERE user_id = ?')
            ->execute([
                $outcome === 'win' ? 1 : 0,
                $outcome === 'loss' ? 1 : 0,
                $outcome === 'draw' ? 1 : 0,
                $uid,
            ]);

        // Optional: 1v1-Partie auch in game_scores protokollieren
        // (Leaderboard, "Spiele gespielt"- und Schach-Achievements).
        if (!empty($meta['record'])) {
            $aux = isset($meta['aux_by_user'][$uid])
                ? (int)$meta['aux_by_user'][$uid]
                : (isset($meta['aux_value']) ? (int)$meta['aux_value'] : null);
            $pdo->prepare('INSERT INTO game_scores
                              (user_id, game_id, difficulty, score_value, aux_value, won, points_earned, xp_earned, detail, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                ->execute([
                    $uid, $gameId, (string)($meta['difficulty'] ?? 'medium'),
                    (int)$credit['points'],
                    $aux,
                    $outcome === 'win' ? 1 : 0,
                    $credit['points'], $credit['xp'],
                    json_encode([
                        'mode'     => '1v1',
                        'outcome'  => $outcome,
                    ] + (is_array($meta['detail'] ?? null) ? $meta['detail'] : []), JSON_UNESCAPED_UNICODE),
                ]);
        }

        // Achievements für beide Spieler prüfen (in derselben Transaktion)
        check_achievements($pdo, $uid);

        // Saison-Looks auch nach 1v1-Partien prüfen; ein Fehler darf die
        // Wertung der Partie nicht zurückrollen.
        try {
            $seasonUnlocks = game_season_award($pdo, $uid);
        } catch (Throwable $e) {
            error_log('[GamingPlatform] season award (1v1): ' . $e->getMessage());
            $seasonUnlocks = [];
        }

        // Volle und gutgeschriebene Punkte sowie die Grenze erklären eine
        // Kürzung auch im 1v1-Ergebnis. Die Awards stehen im Match-State; die
        // Punkte des Gegners sind dort ohnehin schon sichtbar.
        $awards[$uid] = [
            'points'    => (int)$credit['points'],
            'xp'        => (int)$credit['xp'],
            'season_unlocks' => array_values($seasonUnlocks),
            'daily_cap' => [
                'reached'         => (bool)($eval['daily_cap']['reached'] ?? false),
                'capped'          => (bool)($eval['daily_cap']['capped'] ?? false),
                'limit'           => (int)($eval['daily_cap']['limit'] ?? 0),
                'bonus'           => (int)($eval['daily_cap']['bonus'] ?? 0),
                'free_pass'       => (bool)($eval['daily_cap']['free_pass'] ?? false),
                'full_points'     => (int)($eval['daily_cap']['full_points'] ?? 0),
                'credited_points' => (int)($eval['daily_cap']['credited_points'] ?? 0),
            ],
        ];
    }

    return $awards;
}
