-- Vier gewinnt: Spieleintrag in der Datenbank anlegen.
-- Idempotent: mehrfaches Ausführen aktualisiert nur den Eintrag.

INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order)
VALUES ('connect-four', 'Vier gewinnt', 'Wirf deine Steine in eine der sieben Spalten und verbinde vier in einer Reihe, Spalte oder Diagonale. Drei KI-Stufen – jede Runde wird serverseitig nachgespielt.', 'Strategie', 'connect-four', 'Punkte', 'sum', 'desc', 11)
ON DUPLICATE KEY UPDATE
  name = VALUES(name),
  description = VALUES(description),
  category = VALUES(category),
  cover_key = VALUES(cover_key),
  score_label = VALUES(score_label),
  score_mode = VALUES(score_mode),
  score_direction = VALUES(score_direction),
  sort_order = VALUES(sort_order),
  is_active = 1;
