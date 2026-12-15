-- Stack-Boss: die einmalige Erfolgsbelohnung auf 10/10 senken.
-- So bleibt der erste 25–26-Block-Sieg auch mit first_game und first_win
-- unter 1.000 Punkten. Der damalige Stack-Deckel von 200/100 wurde
-- später entfernt; die Erfolgsbelohnung bleibt 10/10.
-- Idempotent: setzt nur die Belohnung des Erfolgs, nicht den Besitz.

SET NAMES utf8mb4;

UPDATE achievements
   SET points_reward = 10, xp_reward = 10
 WHERE ach_key = 'boss_stack';
