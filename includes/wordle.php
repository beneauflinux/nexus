<?php
/**
 * Wörtle – Worträtsel im Wordle-Stil für die Plattform.
 * ============================================================================
 * Die Lösung kennt nur der Server: Sie wird deterministisch aus dem Seed der
 * Session abgeleitet (bei der Tages-Challenge aus dem Tagesseed, damit alle
 * dasselbe Wort haben). Der Client schickt nur Vermutungen und bekommt das
 * Muster (grün/gelb/grau) zurück – dadurch lässt sich das Wort nicht aus dem
 * Netzwerk ablesen.
 *
 * Erlaubte Eingaben: genau fünf Zeichen a–z plus ä/ö/ü. Die Wortliste liegt
 * in ``wordle_words`` und wird beim ersten Zugriff aus der Codeliste befüllt.
 * Umlaute zählen als ein Zeichen; Vergleiche laufen über mbstring.
 */

const WORDLE_LEN = 5;
const WORDLE_MAX_GUESSES = 6;

/**
 * Startbestand der Wörtle-Wörter (5 Zeichen). Die Liste ist von Hand
 * kuratiert: nur geläufige deutsche Wörter, keine Eigennamen. Sie füllt die
 * Tabelle einmalig; danach gilt die Admin-Liste.
 */
function wordle_builtin_words(): array
{
    static $words = [
        'abend', 'adler', 'akten', 'album', 'alter', 'ampel', 'anker', 'anzug',
        'apfel', 'armut', 'atlas', 'bauch', 'bauen', 'bauer', 'beere', 'beide',
        'besen', 'beton', 'birne', 'blatt', 'blick', 'blume', 'boden', 'bogen',
        'bohne', 'bombe', 'boten', 'braut', 'brett', 'brief', 'brust', 'chaos',
        'damen', 'dampf', 'danke', 'daten', 'deich', 'diene', 'diese', 'dinge',
        'druck', 'dunst', 'durch', 'ebene', 'eimer', 'einer', 'eisen', 'endet',
        'enkel', 'erbse', 'erden', 'essen', 'event', 'faden', 'fahne', 'fahrt',
        'farbe', 'feder', 'feier', 'ferne', 'feste', 'feuer', 'figur', 'filme',
        'fisch', 'fluss', 'folge', 'forst', 'frage', 'frost', 'gabel', 'gasse',
        'geben', 'gebet', 'gehen', 'geier', 'geist', 'genug', 'gleis',
        'greis', 'griff', 'gross', 'grube', 'grund', 'gramm', 'hafen', 'halde',
        'halle', 'halte', 'hebel', 'hecke', 'hefte', 'heide', 'heiss', 'herde',
        'heute', 'hitze', 'honig', 'horde', 'innen', 'insel', 'jagen', 'jahre',
        'jeder', 'junge', 'kabel', 'kamin', 'kampf', 'kanal', 'kanne', 'kante',
        'kappe', 'karte', 'katze', 'kegel', 'kelch', 'kette', 'kleid', 'klein',
        'knall', 'knopf', 'kohle', 'kraft', 'kranz', 'krebs', 'kreis', 'kreuz',
        'krieg', 'krone', 'krumm', 'kugel', 'kunst', 'kurve', 'lager', 'lampe',
        'lauch', 'laune', 'leben', 'leber', 'leere', 'lehre', 'leise', 'lesen',
        'leute', 'licht', 'linie', 'links', 'liste', 'lunge', 'macht', 'magen',
        'malen', 'marke', 'maske', 'mauer', 'meile', 'meise', 'messe', 'miete',
        'milch', 'minze', 'mitte', 'monat', 'motor', 'musik', 'mutig', 'nabel',
        'nacht', 'nagel', 'narbe', 'nebel', 'neffe', 'nicht', 'niere', 'notiz',
        'offen', 'onkel', 'orden', 'otter', 'panne', 'party', 'pause', 'perle',
        'pfeil', 'pferd', 'pfund', 'pille', 'platz', 'pokal', 'preis', 'prinz',
        'probe', 'profi', 'punkt', 'puppe', 'rasen', 'raten', 'ratte', 'rauch',
        'recht', 'reden', 'regel', 'regen', 'reihe', 'reise', 'riese', 'rinde',
        'rogen', 'rolle', 'roman', 'ruhig', 'runde', 'sache', 'sagen', 'samen',
        'sauer', 'schaf', 'schal', 'schuh', 'seele', 'segel', 'sehen', 'seide',
        'seife', 'seite', 'senke', 'skala', 'sonne', 'sorge', 'sorte', 'spass',
        'speer', 'spiel', 'sport', 'stadt', 'stall', 'stamm', 'stand', 'stark',
        'staub', 'steil', 'stein', 'stern', 'stock', 'stoff', 'stolz', 'stoss',
        'strom', 'stuhl', 'sturm', 'sumpf', 'suppe', 'tanne', 'taste', 'taube',
        'taufe', 'teich', 'tempo', 'teuer', 'thema', 'tiefe', 'tiere', 'tiger',
        'tinte', 'tisch', 'tonne', 'torte', 'traum', 'trieb', 'trost', 'trotz',
        'truhe', 'tulpe', 'unten', 'vater', 'vogel', 'vorne', 'wache', 'wagen',
        'walze', 'wange', 'wanne', 'weben', 'weide', 'weile', 'weise', 'weiss',
        'weite', 'wende', 'wenig', 'wesen', 'wette', 'wiese', 'witwe', 'woche',
        'wolke', 'wunde', 'wurst', 'zange', 'zebra', 'zeder', 'ziege', 'zitat',
        'zunge', 'zweck', 'zweig', 'zwerg', 'zucht',
    ];
    return $words;
}

/** Ist die Wortliste in der Datenbank vorhanden? */
function wordle_words_table_ready(): bool
{
    return db_table_exists('wordle_words');
}

/**
 * Ein Wort prüfen und normalisieren: fünf Zeichen, nur a–z plus ä ö ü.
 * Großbuchstaben werden klein; getrennte Umlaute führt NFC zusammen.
 */
function wordle_clean_word(string $word): ?string
{
    $word = trim($word);
    if ($word === '') return null;
    if (class_exists('Normalizer')) {
        $normalized = Normalizer::normalize($word, Normalizer::FORM_C);
        if (is_string($normalized)) $word = $normalized;
    } else {
        // Ohne intl die häufigen getrennten Umlaute zusammenziehen.
        $word = strtr($word, [
            "A\u{0308}" => 'Ä', "O\u{0308}" => 'Ö', "U\u{0308}" => 'Ü',
            "a\u{0308}" => 'ä', "o\u{0308}" => 'ö', "u\u{0308}" => 'ü',
        ]);
    }
    $word = mb_strtolower($word, 'UTF-8');
    if (mb_strlen($word, 'UTF-8') !== WORDLE_LEN) return null;
    return preg_match('/^[a-zäöü]{' . WORDLE_LEN . '}$/u', $word) === 1 ? $word : null;
}

/**
 * Aktuelle Wortliste: zuerst die Tabelle, ohne Tabelle die Codeliste.
 * Eine leere Tabelle wird einmalig mit dem Startbestand befüllt.
 */
function wordle_words(bool $refresh = false): array
{
    static $cache = null;
    if ($refresh) $cache = null;
    if (is_array($cache)) return $cache;
    if (!wordle_words_table_ready()) return $cache = wordle_builtin_words();

    if ((int)db_val('SELECT COUNT(*) FROM wordle_words') === 0) {
        wordle_seed_words();
    }

    $rows = dbq('SELECT word FROM wordle_words ORDER BY sort_order, id')->fetchAll(PDO::FETCH_COLUMN);
    $words = [];
    foreach ($rows as $row) {
        $clean = wordle_clean_word((string)$row);
        if ($clean !== null) $words[$clean] = true;
    }
    $words = array_keys($words);
    return $cache = ($words !== [] ? $words : wordle_builtin_words());
}

/** Den Startbestand einmalig in die Tabelle schreiben. */
function wordle_seed_words(): void
{
    if (!wordle_words_table_ready()) return;
    if ((int)db_val('SELECT COUNT(*) FROM wordle_words') > 0) return;

    try {
        $insert = db()->prepare(
            'INSERT IGNORE INTO wordle_words (word, sort_order, created_at) VALUES (?, ?, NOW())'
        );
        $order = 0;
        foreach (wordle_builtin_words() as $word) {
            $clean = wordle_clean_word($word);
            if ($clean === null) continue;
            $order++;
            $insert->execute([$clean, $order]);
        }
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Wörtle-Wörter initialisieren: ' . $e->getMessage());
    }
}

/** Lösung zu einem Seed aus der aktuellen Liste. */
function wordle_answer(int $seed): string
{
    $words = wordle_words();
    return $words[($seed & 0x7FFFFFFF) % count($words)];
}

/**
 * Feste Lösung einer Runde. Neue Runden speichern sie beim Start; alte
 * Zustände fallen auf die aktuelle Liste zurück.
 */
function wordle_state_answer(array $state): string
{
    $stored = wordle_clean_word((string)($state['answer'] ?? ''));
    return $stored ?? wordle_answer((int)($state['seed'] ?? 0));
}

/**
 * Tageswort für ein Datum festschreiben. So sehen alle Spieler desselben
 * Tages dasselbe Wort, auch wenn die Liste danach geändert wird.
 */
function wordle_daily_answer(string $date, int $seed): string
{
    $word = wordle_answer($seed);
    if (!db_table_exists('wordle_daily_words')) return $word;

    $row = db_row('SELECT word FROM wordle_daily_words WHERE challenge_date = ?', [$date]);
    if ($row) {
        $stored = wordle_clean_word((string)$row['word']);
        if ($stored !== null) return $stored;
    }

    try {
        dbq(
            'INSERT IGNORE INTO wordle_daily_words (challenge_date, word, created_at) VALUES (?, ?, NOW())',
            [$date, $word]
        );
    } catch (Throwable $e) {
        error_log('[GamingPlatform] Wörtle-Tageswort speichern: ' . $e->getMessage());
        return $word;
    }

    $row = db_row('SELECT word FROM wordle_daily_words WHERE challenge_date = ?', [$date]);
    return $row ? (wordle_clean_word((string)$row['word']) ?? $word) : $word;
}

/** Erlaubte Vermutung: genau fünf Zeichen, a–z plus ä ö ü. */
function wordle_is_valid_guess(string $guess): bool
{
    return mb_strlen($guess, 'UTF-8') === WORDLE_LEN
        && preg_match('/^[a-zäöü]{' . WORDLE_LEN . '}$/u', $guess) === 1;
}

/**
 * Muster einer Vermutung: g = richtige Stelle, y = im Wort, x = nicht enthalten.
 * Zweistufig wie im Original, damit doppelte Buchstaben korrekt zählen.
 */
function wordle_pattern(string $guess, string $answer): array
{
    // Zeichenweise statt Bytes: ä, ö und ü sind in UTF-8 zwei Bytes lang.
    $g = preg_split('//u', $guess, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $a = preg_split('//u', $answer, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $len = WORDLE_LEN;
    $out = array_fill(0, $len, 'x');
    $left = [];
    for ($i = 0; $i < $len; $i++) {
        $c = $a[$i] ?? '';
        $left[$c] = ($left[$c] ?? 0) + 1;
    }

    for ($i = 0; $i < $len; $i++) {
        $c = $g[$i] ?? '';
        if ($c !== '' && $c === ($a[$i] ?? '')) {
            $out[$i] = 'g';
            $left[$c]--;
        }
    }
    for ($i = 0; $i < $len; $i++) {
        if ($out[$i] === 'g') continue;
        $c = $g[$i] ?? '';
        if ($c !== '' && ($left[$c] ?? 0) > 0) {
            $out[$i] = 'y';
            $left[$c]--;
        }
    }
    return $out;
}

/** Vermutungen einer Session als Liste (robust gegen alten Zustand). */
function wordle_guesses(array $state): array
{
    $list = [];
    foreach ((array)($state['guesses'] ?? []) as $g) {
        if (is_string($g) && wordle_is_valid_guess($g)) $list[] = $g;
    }
    return $list;
}

/** 'active' | 'won' | 'lost' */
function wordle_status(array $state): string
{
    $guesses = wordle_guesses($state);
    $answer = wordle_state_answer($state);
    foreach ($guesses as $g) {
        if ($g === $answer) return 'won';
    }
    return count($guesses) >= WORDLE_MAX_GUESSES ? 'lost' : 'active';
}

/**
 * Kurzer Verlaufseintrag einer abgeschlossenen Runde – oder null, wenn die
 * Runde noch läuft oder der Zustand unbrauchbar ist. Quelle für den Verlauf
 * in api/wordle-history.php; eine Runde gilt als beendet, sobald der
 * Spielzustand nicht mehr „active“ ist, auch ohne gespeicherte Wertung.
 */
function wordle_history_round(array $state): ?array
{
    if (!isset($state['seed']) && wordle_clean_word((string)($state['answer'] ?? '')) === null) return null;

    $guesses = wordle_guesses($state);
    $status = wordle_status($state);
    if (!$guesses || $status === 'active') return null;

    return [
        'word'     => wordle_state_answer($state),
        'solved'   => $status === 'won',
        'attempts' => count($guesses),
        'daily'    => !empty($state['daily']),
    ];
}

/**
 * Zustand für den Client: alle Versuche mit Muster, Restversuche und – erst
 * wenn die Runde vorbei ist – die Lösung.
 */
function wordle_public_state(array $state): array
{
    $answer = wordle_state_answer($state);
    $status = wordle_status($state);
    $rows = [];
    foreach (wordle_guesses($state) as $g) {
        $rows[] = ['word' => $g, 'pattern' => wordle_pattern($g, $answer)];
    }
    return [
        'ok'         => true,
        'len'        => WORDLE_LEN,
        'max'        => WORDLE_MAX_GUESSES,
        'guesses'    => $rows,
        'status'     => $status,
        'solved'     => $status === 'won',
        'daily'      => !empty($state['daily']),
        'answer'     => $status === 'active' ? null : $answer,
    ];
}
