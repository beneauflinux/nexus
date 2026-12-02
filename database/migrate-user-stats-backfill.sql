-- ============================================================================
--  Jeder Nutzer bekommt eine user_stats-Zeile
-- ============================================================================
--  Von Hand angelegte oder importierte Konten (typisch: der erste Admin)
--  hatten keine Zeile in `user_stats`. Der INNER JOIN beim Login hat solche
--  Konten wieder verworfen (Login-Schleife), und Punkte/XP aus Spielen, Quests
--  und Achievements liefen ins Leere.
--
--  Diese Migration füllt die Lücke einmalig auf. Neue Konten bekommen ihre
--  Zeile bei der Anlage (register.php → ensure_user_stats()), der Login zieht
--  sie zusätzlich nach. Idempotent: bereits vorhandene Zeilen bleiben
--  unangetastet.
-- ============================================================================

INSERT INTO user_stats (user_id)
SELECT u.id
  FROM users u
  LEFT JOIN user_stats s ON s.user_id = u.id
 WHERE s.user_id IS NULL;
