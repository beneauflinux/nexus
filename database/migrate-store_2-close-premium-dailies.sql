-- Flattervogel ist seit migrate-store_1-flappy-premium.sql Premium und nimmt
-- nicht mehr an der Tages-Challenge teil. Ein Tagesflug, der beim Deploy noch
-- offen war, kann nicht fortgesetzt werden und würde sonst als verwaister
-- Versuch zurückbleiben. Diese Migration schließt ihn sauber ab.
--
-- Das "_2-" im Dateinamen hält die Reihenfolge nach der Premium-Migration ein.
-- Wiederholbar: Bereits abgeschlossene Versuche und Sessions bleiben unberührt.
-- Für frische Installationen ist nichts zu tun, weil der Dump keine offenen
-- Tagesversuche enthält.

SET NAMES utf8mb4;

UPDATE daily_attempts da
  JOIN games g ON g.game_key = da.game_key
   SET da.finished_at = COALESCE(da.finished_at, NOW()),
       da.score_value = COALESCE(da.score_value, 0),
       da.points      = COALESCE(da.points, 0),
       da.detail_json = COALESCE(da.detail_json, JSON_OBJECT('closed', 'premium'))
 WHERE g.is_premium = 1
   AND da.finished_at IS NULL;

UPDATE game_sessions gs
  JOIN games g ON g.id = gs.game_id
   SET gs.status      = 'finished',
       gs.finished_at = COALESCE(gs.finished_at, NOW())
 WHERE g.is_premium = 1
   AND gs.status = 'active'
   AND JSON_EXTRACT(gs.state_json, '$.daily') IS NOT NULL;
