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
 * Erlaubte Eingaben: genau fünf Buchstaben a–z. Die Wortliste enthält bewusst
 * keine Umlaute, damit Tastatur und Vergleich eindeutig bleiben.
 */

const WORDLE_LEN = 5;
const WORDLE_MAX_GUESSES = 6;

/**
 * Lösungen (5 Buchstaben, a–z). Die Liste ist von Hand kuratiert: nur
 * geläufige deutsche Wörter, keine Eigennamen, keine Umlaute.
 */
function wordle_words(): array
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

/** Lösung zu einem Seed – deterministisch und für alle gleich. */
function wordle_answer(int $seed): string
{
    $words = wordle_words();
    return $words[($seed & 0x7FFFFFFF) % count($words)];
}

/** Erlaubte Vermutung: genau fünf Buchstaben a–z. */
function wordle_is_valid_guess(string $guess): bool
{
    return preg_match('/^[a-z]{' . WORDLE_LEN . '}$/', $guess) === 1;
}

/**
 * Muster einer Vermutung: g = richtige Stelle, y = im Wort, x = nicht enthalten.
 * Zweistufig wie im Original, damit doppelte Buchstaben korrekt zählen.
 */
function wordle_pattern(string $guess, string $answer): array
{
    $len = WORDLE_LEN;
    $out = array_fill(0, $len, 'x');
    $left = [];
    for ($i = 0; $i < $len; $i++) $left[$answer[$i]] = ($left[$answer[$i]] ?? 0) + 1;

    for ($i = 0; $i < $len; $i++) {
        if ($guess[$i] === $answer[$i]) {
            $out[$i] = 'g';
            $left[$answer[$i]]--;
        }
    }
    for ($i = 0; $i < $len; $i++) {
        if ($out[$i] === 'g') continue;
        $c = $guess[$i];
        if (($left[$c] ?? 0) > 0) {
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
    $answer = wordle_answer((int)($state['seed'] ?? 0));
    foreach ($guesses as $g) {
        if ($g === $answer) return 'won';
    }
    return count($guesses) >= WORDLE_MAX_GUESSES ? 'lost' : 'active';
}

/**
 * Zustand für den Client: alle Versuche mit Muster, Restversuche und – erst
 * wenn die Runde vorbei ist – die Lösung.
 */
function wordle_public_state(array $state): array
{
    $answer = wordle_answer((int)($state['seed'] ?? 0));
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
