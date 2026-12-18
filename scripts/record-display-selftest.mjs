/**
 * NEXUS Arcade – Anzeige der Rekord-Belohnung
 * ============================================================================
 * Prüft rewardHtml() ohne DOM: persönliche Zeile, Allzeit-Zeile, Ersatz der
 * alten Rekordmeldung, Einheiten, de-DE-Formatierung, fehlenden Rekord sowie
 * die Tageslimit-Anzeige mit vollem und gekürztem Wert und Freipass.
 *
 * Aufruf:
 *   bun scripts/record-display-selftest.mjs
 */

import assert from 'node:assert/strict';

globalThis.window = {
  Platform: {
    isGuest: false,
    url: (path) => '/' + path,
  },
};

await import('../assets/js/game-result.js');

const rewardHtml = globalThis.window.GameResult.rewardHtml;
assert.equal(typeof rewardHtml, 'function');

const base = {
  points: 478,
  xp: 82,
  personal_best: true,
  record: {
    game_key: 'stack',
    difficulty: 'medium',
    difficulty_label: 'Mittel',
    unit_one: 'Block',
    unit_many: 'Blöcke',
    score: 24,
    previous_best: 12,
    ratio: 2,
    multiplier: 2,
    base_points: 164,
    personal: true,
    personal_bonus: 164,
    record_points: 328,
    world: true,
    world_previous_best: 21,
    world_bonus: 150,
    nominal_points: 478,
  },
};

assert.equal(
  rewardHtml(base),
  '<strong>+478 Punkte</strong> · +82 XP'
    + '<br>Rekord (Mittel): 24 Blöcke statt 12 · ×2,00 (328 statt 164 Punkte)'
    + '<br>Allzeit-Rekord (Mittel): +150 Punkte (bisher 21 Blöcke)'
);

assert.equal(
  rewardHtml({
    ...base,
    points: 328,
    record: { ...base.record, world: false, world_previous_best: 0, world_bonus: 0, nominal_points: 328 },
  }),
  '<strong>+328 Punkte</strong> · +82 XP'
    + '<br>Rekord (Mittel): 24 Blöcke statt 12 · ×2,00 (328 statt 164 Punkte)'
);

assert.equal(
  rewardHtml({
    ...base,
    points: 314,
    personal_best: false,
    record: {
      ...base.record,
      previous_best: 0,
      ratio: null,
      multiplier: 1,
      personal: false,
      personal_bonus: 0,
      record_points: 164,
      nominal_points: 314,
    },
  }),
  '<strong>+314 Punkte</strong> · +82 XP'
    + '<br>Allzeit-Rekord (Mittel): +150 Punkte (bisher 21 Blöcke)'
);

assert.equal(
  rewardHtml({
    ...base,
    points: 151,
    record: {
      ...base.record,
      game_key: 'g2048',
      difficulty: 'easy',
      difficulty_label: null,
      unit_one: 'Score',
      unit_many: 'Score',
      score: 21,
      previous_best: 20,
      ratio: null,
      multiplier: 1,
      base_points: 1,
      personal_bonus: 0,
      record_points: 1,
      world_previous_best: 20,
      world_bonus: 150,
      nominal_points: 151,
    },
  }),
  '<strong>+151 Punkte</strong> · +82 XP'
    + '<br>Neuer persönlicher Rekord!'
    + '<br>Allzeit-Rekord: +150 Punkte (bisher 20 Score)'
);

assert.equal(
  rewardHtml({
    ...base,
    points: 164,
    personal_best: true,
    record: null,
  }),
  '<strong>+164 Punkte</strong> · +82 XP<br>Neuer persönlicher Rekord!'
);

assert.equal(
  rewardHtml({ ...base, points: 80, xp: 40, personal_best: false, record: null }),
  '<strong>+80 Punkte</strong> · +40 XP'
);

assert.equal(rewardHtml({ ...base, points: 0 }), '', 'ohne Punkte keine Belohnung');

// Tageslimit: voller Wert und gekürzter Wert bleiben gemeinsam sichtbar.
assert.equal(
  rewardHtml({
    ...base,
    points: 20,
    xp: 10,
    personal_best: false,
    record: null,
    daily_cap: {
      reached: false,
      capped: true,
      limit: 5000,
      full_points: 60,
      credited_points: 20,
    },
  }),
  '<strong>+20 Punkte</strong> · +10 XP'
    + '<br>Tageslimit 5.000: 60 → 20 Punkte. Die Runde wurde auf den freien Rest gekürzt.'
);

assert.equal(
  rewardHtml({
    ...base,
    points: 1,
    xp: 1,
    personal_best: false,
    record: null,
    daily_cap: {
      reached: true,
      capped: true,
      limit: 5000,
      full_points: 60,
      credited_points: 1,
    },
  }),
  '<strong>+1 Punkte</strong> · +1 XP'
    + '<br>Tageslimit 5.000: 60 → 1 Punkt. Limit erreicht – ab morgen gibt es wieder volle Punkte.'
);

assert.equal(
  rewardHtml({
    ...base,
    points: 60,
    xp: 30,
    personal_best: false,
    record: null,
    daily_cap: {
      reached: false,
      capped: false,
      free_pass: true,
      limit: 5000,
      full_points: 60,
      credited_points: 60,
    },
  }),
  '<strong>+60 Punkte</strong> · +30 XP<br>Freipass aktiv – die volle Belohnung zählt heute.'
);

// 1v1-Awards nennen die gekürzten Werte, aber nicht das Limit des Gegners.
assert.equal(
  rewardHtml({
    ...base,
    points: 1,
    xp: 1,
    personal_best: false,
    record: null,
    daily_cap: {
      reached: true,
      capped: true,
      full_points: 30,
      credited_points: 1,
    },
  }),
  '<strong>+1 Punkte</strong> · +1 XP'
    + '<br>Tageslimit: 30 → 1 Punkt. Limit erreicht – ab morgen gibt es wieder volle Punkte.'
);

// Erfolge stehen als kompakte Liste im Belohnungsblock, damit der Hub im
// Querformat nicht an vielen Einzelzeilen wächst.
assert.equal(
  rewardHtml({
    ...base,
    points: 120,
    xp: 30,
    personal_best: false,
    record: null,
    achievements: [{ name: 'Erste Runde' }, { name: 'Zehn <Bissen>' }],
  }),
  '<strong>+120 Punkte</strong> · +30 XP'
    + '<div class="result-hub-achievements">'
    + '<span class="result-hub-achievement">Erfolg: <strong>Erste Runde</strong></span>'
    + '<span class="result-hub-achievement">Erfolg: <strong>Zehn &lt;Bissen&gt;</strong></span>'
    + '</div>'
);

console.log('Alle Rekord-, Tageslimit- und Erfolgs-Anzeige-Prüfungen bestanden.');
