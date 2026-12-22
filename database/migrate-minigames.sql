-- ============================================================================
--  Migration: Blockfill, Labyrinth malen & Block Blast (v1.7.0)
--  Nur für eine BESTEHENDE Datenbank ausführen – neue Installationen nutzen
--  bereits database/database.sql.
--
--  Ausführen z. B.:
--    mysql -u USER -p DATENBANK < database/migrate-minigames.sql
--  oder im phpMyAdmin unter "SQL" einfügen.
--
--  Die Migration ist wiederholbar (idempotent): vorhandene Einträge werden
--  aktualisiert, nichts wird doppelt angelegt.
-- ============================================================================

-- 1) Spiele registrieren -------------------------------------------------------
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order) VALUES
('blockfill', 'Blockfill', 'Zeichne eine durchgehende Linie vom Start durch jedes graue Feld – ohne Kreuzung, bis zur Sackgasse. Jedes Level wird frisch erzeugt und ist garantiert lösbar.', 'Puzzle', 'blockfill', 'Gemeisterte Level', 'best', 'desc', 6),
('maze', 'Labyrinth malen', 'Eine Bewegung läuft immer bis zur nächsten Wand. Bemale jeden Boden des Labyrinths – übermalen ist erlaubt, jede Extrarunde kostet Sterne.', 'Logik & Denken', 'maze', 'Gemeisterte Labyrinthe', 'best', 'desc', 7),
('blockblast', 'Block Blast', 'Lege drei Blöcke pro Runde auf das 8×8-Feld und räume volle Reihen. Combos bringen extra Punkte – wie lange hältst du durch?', 'Arcade', 'blockblast', 'Höchster Score', 'best', 'desc', 8)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  category        = VALUES(category),
  cover_key       = VALUES(cover_key),
  score_label     = VALUES(score_label),
  score_mode      = VALUES(score_mode),
  score_direction = VALUES(score_direction),
  is_active       = 1,
  sort_order      = VALUES(sort_order);

-- 2) Achievements --------------------------------------------------------------
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('blockfill_first',  'Blockfüller',           'Spiele deine erste Runde Blockfill.',                       'bricks', 'gameplays:blockfill', 1,      30,  30, 29),
('blockfill_5',      'Blockfill-Tüftler',     'Fülle in einer Runde 5 Blockfill-Level.',                   'blocks', 'gamemaxscore:blockfill', 5,   80,  80, 30),
('blockfill_all',    'Alles voll',            'Meistere in einer Runde 10 Blockfill-Level.',                'checkered', 'flagcount:blockfill:1', 1,   150, 150, 31),
('blockfill_nohint', 'Ohne Hilfe',            'Meistere 10 Blockfill-Level in einer Runde ohne Hinweis.',   'bulb', 'flagcount:blockfill:2', 1,   100, 100, 32),
('maze_first',       'Pinsel in die Hand',    'Spiele deine erste Runde Labyrinth malen.',                 'palette', 'gameplays:maze', 1,           30,  30, 33),
('maze_5',           'Labyrinth-Maler',       'Meistere in einer Runde 5 Labyrinthe.',                     'brush', 'gamemaxscore:maze', 5,       80,  80, 34),
('maze_all',         'Labyrinth-Künstler',    'Bemale in einer Runde 15 Labyrinthe.',                      'trophy', 'flagcount:maze:4', 1,       150, 150, 35),
('maze_3stars',      'Perfekte Route',        'Hole in einem Labyrinth alle 3 Sterne.',                    'star', 'flagcount:maze:1', 1,        60,  60, 36),
('maze_perfect',     'Sternenmeister',        'Meistere 10 Labyrinthe in einer Runde mit je 3 Sternen.',   'star', 'flagcount:maze:2', 1,       200, 200, 37),
('blast_first',      'Block-Blast-Einsteiger','Spiele deine erste Runde Block Blast.',                     'burst', 'gameplays:blockblast', 1,     30,  30, 38),
('blast_double',     'Doppel-Blaster',        'Räume in Block Blast 2 Reihen gleichzeitig.',               'double', 'flagcount:blockblast:1', 1,   50,  50, 39),
('blast_triple',     'Triple-Threat',         'Räume in Block Blast 3 Reihen gleichzeitig.',               'flame', 'flagcount:blockblast:2', 1,   80,  80, 40),
('blast_quad',       'Vierfach-Blast',        'Räume in Block Blast 4 Reihen gleichzeitig.',               'bomb', 'flagcount:blockblast:4', 1,  120, 120, 41),
('blast_win',        'Blast-Veteran',         'Gewinne 10 Runden Block Blast (20+ Reihen).',               'medal', 'gamecount:blockblast', 10,   150, 150, 42)
ON DUPLICATE KEY UPDATE
  name            = VALUES(name),
  description     = VALUES(description),
  icon            = VALUES(icon),
  condition_type  = VALUES(condition_type),
  condition_value = VALUES(condition_value),
  points_reward   = VALUES(points_reward),
  xp_reward       = VALUES(xp_reward),
  sort_order      = VALUES(sort_order);
