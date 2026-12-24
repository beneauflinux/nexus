-- ============================================================================
--  NEXUS Arcade – Browsergaming-Plattform
--  Vollständige Datenbankstruktur + Seed-Daten
--  Import: phpMyAdmin → Datenbank auswählen → Reiter "Importieren" → Datei wählen
--  Kompatibel: MySQL 5.7+ / MariaDB 10.3+
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- --------------------------------------------------------------------------
-- Alte Tabellen entfernen (in FK-Abhängigkeits-Reihenfolge)
-- --------------------------------------------------------------------------
DROP TABLE IF EXISTS multiplayer_matches, game_participants, game_invitations,
  newsletter_campaign_recipients, newsletter_campaigns, newsletter_subscribers, game_rooms, leaderboard_cache, user_achievements, achievements, login_attempts, contact_requests, password_resets,
  remember_tokens, friendships, xp_transactions, point_transactions, game_sessions,
  user_trophy_showcase, user_profile_look_previous, user_profile_looks, user_showcase, user_consumables, user_cosmetic_equipment, user_entitlements, user_game_settings, store_catalog_overrides,
  wordle_daily_words, wordle_words,
  chess_rating_history, chess_ratings, game_saves, game_scores, games, user_stats, users,
  analytics_pageviews, analytics_daily, user_quest_claims, schema_migrations;

SET FOREIGN_KEY_CHECKS = 1;

-- --------------------------------------------------------------------------
-- Benutzerkonten
-- --------------------------------------------------------------------------
CREATE TABLE users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(24)  NOT NULL,
  email         VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  avatar        VARCHAR(4)   NOT NULL DEFAULT '',
  username_changes INT UNSIGNED NOT NULL DEFAULT 0,            -- kostenlose erste Änderung + bezahlte weitere
  birthdate     DATE         NULL DEFAULT NULL,               -- Pflicht bei Registrierung (18+)
  terms_accepted_at DATETIME NULL DEFAULT NULL,               -- Zustimmung zu Nutzungsbedingungen/Datenschutz
  analytics_consent TINYINT(1) NOT NULL DEFAULT 0,            -- freiwillige, widerrufbare Statistik-Einwilligung
  analytics_consent_at DATETIME NULL DEFAULT NULL,
  game_autostart TINYINT(1) NOT NULL DEFAULT 1,               -- 1 = Solo-Runden automatisch starten, 0 = Start-Gate
  game_quick_start TINYINT(1) NOT NULL DEFAULT 0,             -- 1 = Ergebnis-Hub überspringen, direkt nächste Runde
  game_reduce_motion TINYINT(1) NOT NULL DEFAULT 0,           -- 1 = Animationen und Wartezeiten kürzen
  calm_mode     TINYINT(1)   NOT NULL DEFAULT 0,             -- 1 = Ruhiger Modus: ohne Hintergrundbilder, stärkere Kontraste
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  blocked_reason VARCHAR(300) NULL DEFAULT NULL,              -- Grund der Sperre (nur nach Login prüfen)
  blocked_until DATETIME     NULL DEFAULT NULL,                -- optionales Sperrende; NULL = unbefristet
  role          ENUM('user','admin') NOT NULL DEFAULT 'user',  -- Rollen: "user" oder "admin"
  is_test       TINYINT(1)   NOT NULL DEFAULT 0,               -- Testkonto: nur diese Konten dürfen einen Freipass erhalten
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen     DATETIME     NULL DEFAULT NULL,
  inventory_visibility ENUM('all','friends') NOT NULL DEFAULT 'all', -- wer die Kosmetik-Liste sieht
  showcase_visibility ENUM('all','friends') NOT NULL DEFAULT 'all', -- wer Vitrine und Mini-Vitrine sieht
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_last_seen (last_seen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Spiel-Einstellungen pro Benutzer und Spiel (NULL = globaler Standard)
-- --------------------------------------------------------------------------
CREATE TABLE user_game_settings (
  user_id       INT UNSIGNED NOT NULL,
  game_key      VARCHAR(40)  NOT NULL,
  quick_start   TINYINT(1)   NULL DEFAULT NULL,
  reduce_motion TINYINT(1)   NULL DEFAULT NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, game_key),
  CONSTRAINT fk_user_game_settings_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Allgemeine Statistiken pro Benutzer
-- --------------------------------------------------------------------------
CREATE TABLE user_stats (
  user_id      INT UNSIGNED NOT NULL,
  total_points INT NOT NULL DEFAULT 0,
  points_spent INT NOT NULL DEFAULT 0,                 -- nur Shop-Ausgaben; total_points bleibt Lebenszeit
  total_xp     INT NOT NULL DEFAULT 0,
  level        INT NOT NULL DEFAULT 1,
  daily_cap_reset_at DATETIME NULL DEFAULT NULL,       -- Altbestand: nur Anzeige, ohne Wirkung
  daily_cap_bonus INT NOT NULL DEFAULT 0,              -- Zusatzpunkte für das Datum unten
  daily_cap_bonus_date DATE NULL DEFAULT NULL,
  daily_cap_free_pass_date DATE NULL DEFAULT NULL,     -- Frei-Pass für einen Tag; gilt nur bei users.is_test = 1
  games_played INT NOT NULL DEFAULT 0,
  wins         INT NOT NULL DEFAULT 0,
  losses       INT NOT NULL DEFAULT 0,
  draws        INT NOT NULL DEFAULT 0,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_stats_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  KEY idx_stats_points (total_points),
  KEY idx_stats_xp (total_xp)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Protokoll der Admin-Aktionen (Rollen, Sperren, Tageslimit-Aktionen)
-- --------------------------------------------------------------------------
CREATE TABLE admin_actions (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_id        INT UNSIGNED    NULL DEFAULT NULL,
  actor_username  VARCHAR(24)     NOT NULL,
  action          VARCHAR(32)     NOT NULL,
  target_id       INT UNSIGNED    NULL DEFAULT NULL,
  target_username VARCHAR(24)     NOT NULL,
  details         VARCHAR(500)    NULL DEFAULT NULL,
  note            VARCHAR(200)    NULL DEFAULT NULL, -- interne Notiz, nur für Admins; nach 180 Tagen geleert
  created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_admin_actions_created (created_at),
  KEY idx_admin_actions_actor (actor_id),
  KEY idx_admin_actions_target (target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Shop: dauerhafte Freischaltungen, ausgerüstete Kosmetik und Verbrauchsgüter
-- --------------------------------------------------------------------------
CREATE TABLE user_entitlements (
  user_id     INT UNSIGNED NOT NULL,
  item_key    VARCHAR(64)  NOT NULL,
  kind        ENUM('cosmetic','game','boss') NOT NULL,
  price_paid  INT UNSIGNED NOT NULL DEFAULT 0,
  acquired_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, item_key),
  KEY idx_entitlements_kind (user_id, kind),
  CONSTRAINT fk_entitlement_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_cosmetic_equipment (
  user_id   INT UNSIGNED NOT NULL,
  slot      VARCHAR(48) NOT NULL,
  item_key  VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, slot),
  KEY idx_equipment_item (user_id, item_key),
  CONSTRAINT fk_equipment_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_equipment_entitlement FOREIGN KEY (user_id, item_key)
    REFERENCES user_entitlements (user_id, item_key) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_consumables (
  user_id  INT UNSIGNED NOT NULL,
  item_key VARCHAR(32) NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, item_key),
  CONSTRAINT fk_consumable_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Admin-Einstellungen für den statischen Shop-Katalog. Fehlende Zeile oder
-- NULL bei price/min_level bedeutet: Standardwert aus includes/store.php.
CREATE TABLE store_catalog_overrides (
  item_key   VARCHAR(64)  NOT NULL,
  price      INT UNSIGNED NULL DEFAULT NULL,
  min_level  INT UNSIGNED NULL DEFAULT NULL,
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  updated_by INT UNSIGNED NULL DEFAULT NULL,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (item_key),
  CONSTRAINT fk_store_override_user FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Wörtle: Admin-gepflegte Wortliste und festes Tageswort
-- --------------------------------------------------------------------------
CREATE TABLE wordle_words (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  -- Binär vergleichen: apfel und äpfel sind verschiedene Wörter.
  word        VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL DEFAULT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wordle_word (word),
  KEY idx_wordle_sort (sort_order),
  CONSTRAINT fk_wordle_word_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wordle_daily_words (
  challenge_date DATE        NOT NULL,
  word           VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  created_at     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (challenge_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Schach-Elo (je Zeitkategorie) + Verlauf
-- --------------------------------------------------------------------------
CREATE TABLE chess_ratings (
  user_id      INT UNSIGNED NOT NULL,
  bullet       INT NOT NULL DEFAULT 1200,
  blitz        INT NOT NULL DEFAULT 1200,
  rapid        INT NOT NULL DEFAULT 1200,
  bullet_games INT NOT NULL DEFAULT 0,
  blitz_games  INT NOT NULL DEFAULT 0,
  rapid_games  INT NOT NULL DEFAULT 0,
  assessed_at  DATETIME NULL DEFAULT NULL,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_chess_rating_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE chess_rating_history (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id          INT UNSIGNED NOT NULL,
  category         VARCHAR(10) NOT NULL,
  rating_before    INT NOT NULL,
  rating_after     INT NOT NULL,
  delta            INT NOT NULL,
  opponent_rating  INT NOT NULL,
  opponent_user_id INT UNSIGNED NULL,
  match_id         BIGINT UNSIGNED NULL,
  result           ENUM('win','draw','loss') NOT NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_chess_hist_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_chess_hist_opponent FOREIGN KEY (opponent_user_id) REFERENCES users (id) ON DELETE SET NULL,
  KEY idx_chess_hist_user (user_id, created_at),
  KEY idx_chess_hist_match (match_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Spiele (zentrale Spielregistrierung - hier werden neue Spiele eingetragen)
-- --------------------------------------------------------------------------
CREATE TABLE games (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_key       VARCHAR(40)  NOT NULL,            -- interner Schlüssel, z.B. "sudoku"
  name           VARCHAR(80)  NOT NULL,
  description    TEXT         NULL,
  category       VARCHAR(60)  NOT NULL DEFAULT 'Arcade',
  cover_key      VARCHAR(40)  NOT NULL DEFAULT 'default',
  score_label    VARCHAR(60)  NOT NULL DEFAULT 'Bestleistung',
  score_mode     ENUM('best','sum')  NOT NULL DEFAULT 'best',
  score_direction ENUM('asc','desc') NOT NULL DEFAULT 'desc',
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,
  is_premium     TINYINT(1)   NOT NULL DEFAULT 0,            -- 0 = frei, 1 = einmalig freischalten
  unlock_price   INT UNSIGNED NOT NULL DEFAULT 0,
  unlock_min_level INT UNSIGNED NOT NULL DEFAULT 1,
  boss_enabled   TINYINT(1)   NOT NULL DEFAULT 0,
  boss_price     INT UNSIGNED NOT NULL DEFAULT 0,
  boss_min_level INT UNSIGNED NOT NULL DEFAULT 1,
  sort_order     INT          NOT NULL DEFAULT 0,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_games_key (game_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Lieblingsspiel-Pin: gewähltes Spiel fürs Profil und die Spiele-Übersicht
-- --------------------------------------------------------------------------
CREATE TABLE user_showcase (
  user_id    INT UNSIGNED NOT NULL,
  game_id    INT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_showcase_game (game_id),
  CONSTRAINT fk_showcase_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_showcase_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Gespeicherte Profil-Looks: drei feste Plätze pro Nutzer
-- --------------------------------------------------------------------------
CREATE TABLE user_profile_looks (
  user_id          INT UNSIGNED NOT NULL,
  look_key         ENUM('alltag','abend','event') NOT NULL,
  avatar           VARCHAR(4)   NOT NULL DEFAULT '',
  avatar_frame     VARCHAR(64)  NOT NULL DEFAULT '',
  profile_theme    VARCHAR(64)  NOT NULL DEFAULT '',
  profile_banner   VARCHAR(64)  NOT NULL DEFAULT '',
  profile_decor    VARCHAR(64)  NOT NULL DEFAULT '',
  title            VARCHAR(64)  NOT NULL DEFAULT '',
  name_effect      VARCHAR(64)  NOT NULL DEFAULT '',
  showcase         TINYINT(1)   NOT NULL DEFAULT 0,
  showcase_game_id INT UNSIGNED NULL DEFAULT NULL,
  saved_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, look_key),
  KEY idx_profile_look_game (showcase_game_id),
  CONSTRAINT fk_profile_look_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_profile_look_game FOREIGN KEY (showcase_game_id) REFERENCES games (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Vorheriger Profil-Look: ein letzter Stand je Nutzer für den Schnellwechsel
-- --------------------------------------------------------------------------
CREATE TABLE user_profile_look_previous (
  user_id          INT UNSIGNED NOT NULL,
  avatar           VARCHAR(4)   NOT NULL DEFAULT '',
  avatar_frame     VARCHAR(64)  NOT NULL DEFAULT '',
  profile_theme    VARCHAR(64)  NOT NULL DEFAULT '',
  profile_banner   VARCHAR(64)  NOT NULL DEFAULT '',
  profile_decor    VARCHAR(64)  NOT NULL DEFAULT '',
  title            VARCHAR(64)  NOT NULL DEFAULT '',
  name_effect      VARCHAR(64)  NOT NULL DEFAULT '',
  showcase         TINYINT(1)   NOT NULL DEFAULT 0,
  showcase_game_id INT UNSIGNED NULL DEFAULT NULL,
  saved_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_profile_look_prev_game (showcase_game_id),
  CONSTRAINT fk_profile_look_prev_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_profile_look_prev_game FOREIGN KEY (showcase_game_id) REFERENCES games (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Dashboard-Reihenfolge: eigene Kartenfolge auf dem eigenen Profil
-- --------------------------------------------------------------------------
CREATE TABLE user_dashboard_layout (
  user_id    INT UNSIGNED NOT NULL,
  card_order VARCHAR(64)  NOT NULL DEFAULT '',
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_dashboard_layout_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Spielergebnisse (jede abgeschlossene Runde wird hier protokolliert)
-- --------------------------------------------------------------------------
CREATE TABLE game_scores (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id       INT UNSIGNED    NOT NULL,
  game_id       INT UNSIGNED    NOT NULL,
  difficulty    ENUM('easy','medium','hard','boss','expert') NOT NULL DEFAULT 'easy',
  variant       VARCHAR(16)     NOT NULL DEFAULT 'original', -- Spielversion (Snake: original/extra)
  score_value   INT             NOT NULL DEFAULT 0,   -- Leaderboard-Wert (Zeit, Punkte, Score)
  aux_value     INT             NULL,                 -- Zusatzmetrik (z.B. höchste 2048-Kachel)
  won           TINYINT(1)      NOT NULL DEFAULT 0,
  assisted      TINYINT(1)      NOT NULL DEFAULT 0,   -- z. B. gekaufte Sudoku-Tipps
  points_earned INT             NOT NULL DEFAULT 0,
  xp_earned     INT             NOT NULL DEFAULT 0,
  detail        TEXT            NULL,                 -- rohes Spielresultat (JSON)
  created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_scores_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_scores_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE CASCADE,
  KEY idx_scores_user_game (user_id, game_id),
  KEY idx_scores_lb (game_id, difficulty, score_value),
  KEY idx_scores_lb_variant (game_id, variant, difficulty, score_value),
  KEY idx_scores_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Gespeicherte Spielstände (Slots: "auto", "manual", ...)
-- --------------------------------------------------------------------------
CREATE TABLE game_saves (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED    NOT NULL,
  game_id    INT UNSIGNED    NOT NULL,
  slot       VARCHAR(20)     NOT NULL DEFAULT 'auto',
  state      MEDIUMTEXT      NOT NULL,               -- Spielzustand als JSON
  updated_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_save_slot (user_id, game_id, slot),
  CONSTRAINT fk_saves_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_saves_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Spielsessions (Anti-Cheat: einmalige, serverseitige Spielrunden-Tokens)
-- --------------------------------------------------------------------------
CREATE TABLE game_sessions (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED    NOT NULL,
  game_id     INT UNSIGNED    NOT NULL,
  difficulty  ENUM('easy','medium','hard','boss','expert') NOT NULL DEFAULT 'easy',
  state_json  MEDIUMTEXT      NULL DEFAULT NULL,
  token       CHAR(64)        NOT NULL,
  status      ENUM('active','finished') NOT NULL DEFAULT 'active',
  started_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME        NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sessions_token (token),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_sessions_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE CASCADE,
  KEY idx_sessions_user_status (user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Tägliche Challenge: ein Seed pro Tag und Spiel, ein Versuch pro Spieler
-- --------------------------------------------------------------------------
CREATE TABLE daily_challenges (
  challenge_date DATE         NOT NULL,
  game_key       VARCHAR(40)  NOT NULL,
  difficulty     ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  seed           INT UNSIGNED NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (challenge_date, game_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE daily_attempts (
  challenge_date DATE            NOT NULL,
  game_key       VARCHAR(40)     NOT NULL,
  user_id        INT UNSIGNED    NOT NULL,
  session_id     BIGINT UNSIGNED NOT NULL,
  started_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at    DATETIME        NULL DEFAULT NULL,
  score_value    INT             NULL DEFAULT NULL,
  points         INT             NULL DEFAULT NULL,
  assisted       TINYINT(1)      NOT NULL DEFAULT 0,
  detail_json    JSON            NULL,
  PRIMARY KEY (challenge_date, game_key, user_id),
  UNIQUE KEY uq_daily_session (session_id),
  KEY idx_daily_rank (challenge_date, game_key, score_value),
  CONSTRAINT fk_daily_attempt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_daily_attempt_session FOREIGN KEY (session_id) REFERENCES game_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_daily_streaks (
  user_id        INT UNSIGNED NOT NULL,
  current_streak INT UNSIGNED NOT NULL DEFAULT 0,
  longest_streak INT UNSIGNED NOT NULL DEFAULT 0,
  last_date      DATE         NULL DEFAULT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_daily_streak_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Punkt- und XP-Historie (vollständige Nachvollziehbarkeit)
-- --------------------------------------------------------------------------
CREATE TABLE point_transactions (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED    NOT NULL,
  delta      INT             NOT NULL,
  reason     VARCHAR(190)    NOT NULL,
  game_id    INT UNSIGNED    NULL,
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_ptx_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_ptx_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE SET NULL,
  KEY idx_ptx_user (user_id, created_at),
  KEY idx_ptx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE xp_transactions (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED    NOT NULL,
  delta      INT             NOT NULL,
  reason     VARCHAR(190)    NOT NULL,
  game_id    INT UNSIGNED    NULL,
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_xtx_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_xtx_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE SET NULL,
  KEY idx_xtx_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Freundschaften (a = Anfrage-Sender, b = Empfänger)
-- --------------------------------------------------------------------------
CREATE TABLE friendships (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id_a    INT UNSIGNED NOT NULL,
  user_id_b    INT UNSIGNED NOT NULL,
  status       ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  responded_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_friendship (user_id_a, user_id_b),
  CONSTRAINT fk_fr_a FOREIGN KEY (user_id_a) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_fr_b FOREIGN KEY (user_id_b) REFERENCES users (id) ON DELETE CASCADE,
  KEY idx_fr_b_status (user_id_b, status),
  KEY idx_fr_a_status (user_id_a, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- "Angemeldet bleiben"-Tokens
-- --------------------------------------------------------------------------
CREATE TABLE remember_tokens (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  selector   CHAR(16)     NOT NULL,
  token_hash CHAR(64)     NOT NULL,
  expires_at DATETIME     NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_rt_selector (selector),
  CONSTRAINT fk_rt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  KEY idx_rt_user (user_id),
  KEY idx_rt_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Rate-Limiting für Logins
-- --------------------------------------------------------------------------
CREATE TABLE login_attempts (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip           VARCHAR(45)  NOT NULL,
  username     VARCHAR(190) NOT NULL DEFAULT '',
  attempted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_la_lookup (ip, username, attempted_at),
  KEY idx_la_time (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Kontaktanfragen über das öffentliche Kontaktformular
-- --------------------------------------------------------------------------
CREATE TABLE contact_requests (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED    NULL DEFAULT NULL,
  name        VARCHAR(120)    NOT NULL,
  email       VARCHAR(190)    NOT NULL,
  topic       VARCHAR(32)     NOT NULL DEFAULT 'general',
  subject     VARCHAR(160)    NOT NULL,
  message     TEXT            NOT NULL,
  status      ENUM('new','read','done') NOT NULL DEFAULT 'new',
  ip_hash     CHAR(64)        NOT NULL DEFAULT '',
  created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at     DATETIME        NULL DEFAULT NULL,
  handled_at  DATETIME        NULL DEFAULT NULL,
  handled_by  INT UNSIGNED    NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_contact_status (status, created_at),
  KEY idx_contact_ip (ip_hash, created_at),
  KEY idx_contact_email (email),
  KEY idx_contact_created (created_at),
  CONSTRAINT fk_contact_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_contact_handler
    FOREIGN KEY (handled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Anonyme Nutzungsstatistik (nur nach ausdrücklicher Einwilligung)
-- Rohdaten werden nach 90 Tagen zu analytics_daily verdichtet und gelöscht.
-- --------------------------------------------------------------------------
CREATE TABLE analytics_pageviews (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id       INT UNSIGNED    NOT NULL,
  visitor_hash  CHAR(32)        NOT NULL,             -- pseudonymer Session-Hash, keine IP
  path          VARCHAR(190)    NOT NULL,
  referrer_host VARCHAR(190)    NULL DEFAULT NULL,
  region        VARCHAR(64)     NOT NULL DEFAULT 'Unbekannt',
  language      VARCHAR(16)     NULL DEFAULT NULL,
  timezone      VARCHAR(64)     NULL DEFAULT NULL,
  device        VARCHAR(16)     NOT NULL DEFAULT 'Desktop',
  browser       VARCHAR(32)     NOT NULL DEFAULT 'Andere',
  os            VARCHAR(16)     NOT NULL DEFAULT 'Andere',
  screen_w      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  screen_h      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  CONSTRAINT fk_an_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  KEY idx_an_created (created_at),
  KEY idx_an_path (path),
  KEY idx_an_user (user_id, created_at),
  KEY idx_an_visitor (visitor_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE analytics_daily (
  day      DATE          NOT NULL,
  path     VARCHAR(190)  NOT NULL,
  region   VARCHAR(64)   NOT NULL DEFAULT 'Unbekannt',
  device   VARCHAR(16)   NOT NULL DEFAULT 'Desktop',
  browser  VARCHAR(32)   NOT NULL DEFAULT 'Andere',
  screen   VARCHAR(16)   NOT NULL DEFAULT '0x0',
  views    INT UNSIGNED  NOT NULL DEFAULT 0,
  PRIMARY KEY (day, path, region, device, browser, screen),
  KEY idx_an_daily_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Achievements
-- --------------------------------------------------------------------------
CREATE TABLE achievements (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ach_key         VARCHAR(40)  NOT NULL,
  name            VARCHAR(80)  NOT NULL,
  description     VARCHAR(190) NOT NULL,
  icon            VARCHAR(16)  NOT NULL DEFAULT 'trophy',
  condition_type  VARCHAR(40)  NOT NULL,             -- z.B. "stat:wins", "gamecount:sudoku"
  condition_value INT          NOT NULL DEFAULT 1,
  points_reward   INT          NOT NULL DEFAULT 0,
  xp_reward       INT          NOT NULL DEFAULT 0,
  sort_order      INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ach_key (ach_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_achievements (
  user_id        INT UNSIGNED NOT NULL,
  achievement_id INT UNSIGNED NOT NULL,
  unlocked_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, achievement_id),
  CONSTRAINT fk_ua_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_ua_ach  FOREIGN KEY (achievement_id) REFERENCES achievements (id) ON DELETE CASCADE,
  KEY idx_ua_ach (achievement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Trophäen-Vitrine: bis zu drei gewählte Erfolge im Profilkopf
-- --------------------------------------------------------------------------
CREATE TABLE user_trophy_showcase (
  user_id        INT UNSIGNED NOT NULL,
  achievement_id INT UNSIGNED NOT NULL,
  position       TINYINT UNSIGNED NOT NULL,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, position),
  UNIQUE KEY uq_trophy_achievement (user_id, achievement_id),
  KEY idx_trophy_achievement (achievement_id),
  CONSTRAINT fk_trophy_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_trophy_unlocked FOREIGN KEY (user_id, achievement_id)
    REFERENCES user_achievements (user_id, achievement_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Ranglisten-Cache (optional, für zukünftige periodische Boards)
-- --------------------------------------------------------------------------
CREATE TABLE leaderboard_cache (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  board_key    VARCHAR(80)  NOT NULL,
  period       ENUM('all','week','month') NOT NULL DEFAULT 'all',
  user_id      INT UNSIGNED NOT NULL,
  position     INT          NOT NULL,
  score_value  INT          NOT NULL DEFAULT 0,
  generated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_lb_board (board_key, period, position),
  CONSTRAINT fk_lb_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
--  VORBEREITUNG FÜR MULTIPLAYER (Phase 6 – Architektur bereits angelegt)
-- ============================================================================

-- Spielräume
CREATE TABLE game_rooms (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  game_id    INT UNSIGNED    NOT NULL,
  host_id    INT UNSIGNED    NOT NULL,
  join_code  CHAR(8)         NOT NULL,                -- Einladungscode zum Beitreten
  title      VARCHAR(80)     NOT NULL DEFAULT '',
  settings_json TEXT         NULL,                    -- z. B. Zeitkontrolle/Wertung (Schach)
  is_private TINYINT(1)      NOT NULL DEFAULT 1,
  max_players TINYINT UNSIGNED NOT NULL DEFAULT 2,
  status     ENUM('waiting','playing','finished','cancelled') NOT NULL DEFAULT 'waiting',
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_room_code (join_code),
  CONSTRAINT fk_room_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE CASCADE,
  CONSTRAINT fk_room_host FOREIGN KEY (host_id) REFERENCES users (id) ON DELETE CASCADE,
  KEY idx_room_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Spieleinladungen
CREATE TABLE game_invitations (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  room_id    BIGINT UNSIGNED NOT NULL,
  from_user  INT UNSIGNED    NOT NULL,
  to_user    INT UNSIGNED    NOT NULL,
  status     ENUM('pending','accepted','declined','expired') NOT NULL DEFAULT 'pending',
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  responded_at DATETIME      NULL DEFAULT NULL,
  PRIMARY KEY (id),
  CONSTRAINT fk_inv_room FOREIGN KEY (room_id) REFERENCES game_rooms (id) ON DELETE CASCADE,
  CONSTRAINT fk_inv_from FOREIGN KEY (from_user) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_inv_to FOREIGN KEY (to_user) REFERENCES users (id) ON DELETE CASCADE,
  KEY idx_inv_to (to_user, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Teilnehmer pro Spielraum
CREATE TABLE game_participants (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  room_id    BIGINT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED    NOT NULL,
  is_host    TINYINT(1)      NOT NULL DEFAULT 0,
  result     ENUM('pending','win','loss','draw') NOT NULL DEFAULT 'pending',
  joined_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_participant (room_id, user_id),
  CONSTRAINT fk_part_room FOREIGN KEY (room_id) REFERENCES game_rooms (id) ON DELETE CASCADE,
  CONSTRAINT fk_part_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Multiplayer-Partien (Ergebnisse pro Raum)
CREATE TABLE multiplayer_matches (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  room_id        BIGINT UNSIGNED NOT NULL,
  game_id        INT UNSIGNED    NOT NULL,
  status         ENUM('active','finished','aborted') NOT NULL DEFAULT 'active',
  state          MEDIUMTEXT      NULL,               -- geteilter Spielzustand (JSON)
  winner_user_id INT UNSIGNED    NULL,
  created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at    DATETIME        NULL DEFAULT NULL,
  PRIMARY KEY (id),
  CONSTRAINT fk_match_room FOREIGN KEY (room_id) REFERENCES game_rooms (id) ON DELETE CASCADE,
  CONSTRAINT fk_match_game FOREIGN KEY (game_id) REFERENCES games (id) ON DELETE CASCADE,
  CONSTRAINT fk_match_winner FOREIGN KEY (winner_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
--  SEED-DATEN
-- ============================================================================

-- Spiele
INSERT INTO games (game_key, name, description, category, cover_key, score_label, score_mode, score_direction, sort_order) VALUES
('sudoku', 'Sudoku', 'Klassisches 9x9-Zahlenrätsel mit eindeutiger Lösung. Drei Schwierigkeitsgrade, Notizen, Hinweise, Timer und automatisches Speichern.', 'Logik & Denken', 'sudoku', 'Bestzeit', 'best', 'asc', 1),
('tic-tac-toe', 'Tic-Tac-Toe', 'Drei gewinnt gegen die KI! Drei Schwierigkeitsgrade – vom Zufallsgegner bis zur perfekten Minimax-Strategie.', 'Strategie', 'tic-tac-toe', 'Punkte', 'sum', 'desc', 2),
('memory', 'Memory', 'Finde alle Kartenpaare so schnell und mit so wenigen Zügen wie möglich. Verschiedene Kartensets und Spielfeldgrößen.', 'Gedächtnis', 'memory', 'Bestleistung', 'best', 'desc', 3),
('g2048', '2048', 'Verschiebe Kacheln, kombiniere gleiche Zahlen und erreiche die begehrte 2048-Kachel. Mit Touch-Steuerung und Spielstand-Speicherung.', 'Puzzle', 'g2048', 'Höchster Score', 'best', 'desc', 4),
('chess', 'Schach', 'Klassisches Schach gegen Stockfish oder Freunde – mit Bullet-, Blitz- und Schnellschach-Elo, eigener Zeitkontrolle, Übungs- und Freundschaftsspielen.', 'Strategie', 'chess', 'Punkte', 'sum', 'desc', 5),
('blockfill', 'Blockfill', 'Zeichne eine durchgehende Linie vom Start durch jedes graue Feld – ohne Kreuzung, bis zur Sackgasse. Jedes Level wird frisch erzeugt und ist garantiert lösbar.', 'Puzzle', 'blockfill', 'Gemeisterte Level', 'best', 'desc', 6),
('maze', 'Labyrinth malen', 'Eine Bewegung läuft immer bis zur nächsten Wand. Bemale jeden Boden des Labyrinths – übermalen ist erlaubt, jede Extrarunde kostet Sterne.', 'Logik & Denken', 'maze', 'Gemeisterte Labyrinthe', 'best', 'desc', 7),
('blockblast', 'Block Blast', 'Lege drei Blöcke pro Runde auf das 8×8-Feld und räume volle Reihen. Combos bringen extra Punkte – wie lange hältst du durch?', 'Arcade', 'blockblast', 'Höchster Score', 'best', 'desc', 8),
('flappy', 'Flattervogel', 'Ein Flügelschlag, ein Tipp zu viel – fliege durch die Lücken zwischen den Röhren und sammle so viele wie möglich. Jede Runde wird serverseitig nachgespielt.', 'Arcade', 'flappy', 'Höchste Röhrenzahl', 'best', 'desc', 9),
('wordle', 'Wörtle', 'Sechs Versuche für ein Wort mit fünf Buchstaben. Grün heißt richtige Stelle, gelb heißt im Wort enthalten. Die Lösung bleibt auf dem Server – jede Runde wird dort geprüft.', 'Wortspiele', 'wordle', 'Beste Versuche', 'best', 'asc', 10),
('connect-four', 'Vier gewinnt', 'Wirf deine Steine in eine der sieben Spalten und verbinde vier in einer Reihe, Spalte oder Diagonale. Drei KI-Stufen – jede Runde wird serverseitig nachgespielt.', 'Strategie', 'connect-four', 'Punkte', 'sum', 'desc', 11),
('stack', 'Stack Tower', 'Ein Block schwebt über dem Turm, du tippst im richtigen Moment. Was übersteht, wird abgeschnitten – jeder perfekte Treffer hält die Breite. Jede Runde wird serverseitig nachgespielt.', 'Arcade', 'stack', 'Höchste Blockzahl', 'best', 'desc', 12),
('reversi', 'Reversi', 'Umdrehe gegnerische Steine, indem du sie zwischen deinen einschließt. Am Ende gewinnt, wer die meisten Steine auf dem Brett hat – drei KI-Stufen, jede Runde wird serverseitig nachgespielt.', 'Strategie', 'reversi', 'Punkte', 'sum', 'desc', 13),
('meowdoku', 'Kronendoku', 'Setze genau eine Krone in jede Reihe, jede Spalte und jede Farbregion – ohne dass sich zwei Kronen berühren, auch nicht diagonal. Drei Herzen pro Rätsel, frische Rätsel und eine tägliche Challenge.', 'Logik & Denken', 'meowdoku', 'Gelöste Rätsel', 'best', 'desc', 14),
('connect-tracks', 'Gleiswerk', 'Verbinde A und B mit einem einzigen Gleisweg – ohne Abzweigung, Kreuzung oder loses Ende. Die Zahlen am Rand zeigen, wie viele Gleisfelder jede Reihe und Spalte enthält. Drei Herzen pro Rätsel, sechs Gleisformen und eine tägliche Challenge.', 'Logik & Denken', 'connect-tracks', 'Gelöste Rätsel', 'best', 'desc', 15),
('snake', 'Schlange', 'Steuere die Schlange zu einem Futter nach dem anderen. Jeder Bissen macht sie länger – Wand, eigener Körper oder Hindernis beenden die Runde. Jede Runde wird serverseitig nachgespielt.', 'Arcade', 'snake', 'Futter', 'best', 'desc', 16),
('minesweeper', 'Minesweeper', 'Räume das Minenfeld, ohne eine Mine aufzudecken. Leicht, Mittel, Schwer und der Boss-Modus mit 30×16-Feld und 99 Minen. Jede Runde wird serverseitig geprüft.', 'Logik & Denken', 'minesweeper', 'Bestzeit', 'best', 'asc', 17),
('pong', 'Pong', 'Klassisches Pong gegen die KI: Bewege deinen Schläger, schlage den Ball zurück und spiele ihn am Gegner vorbei. Der Ball wird mit jedem Treffer schneller – vier Stufen inklusive Boss.', 'Arcade', 'pong', 'Punkte', 'sum', 'desc', 18);

-- Flattervogel ist das erste Premium-Spiel: ab Level 5 für 1.000 Punkte.
UPDATE games SET is_premium = 1, unlock_price = 1000, unlock_min_level = 5 WHERE game_key = 'flappy';

-- Boss-Modi: Sudoku, Flattervogel, Stack Tower, Snake und Minesweeper sind
-- vollständig spielbar. Der Preis ist eine Einmal-Freischaltung; die Admin-Seite
-- kann ihn ändern.
UPDATE games SET boss_enabled = 1, boss_price = 500, boss_min_level = 5
 WHERE game_key IN ('sudoku', 'flappy', 'stack', 'snake', 'minesweeper', 'pong');

-- Achievements
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('first_game',   'Erste Runde',        'Schließe dein erstes Spiel ab.',                       'gamepad', 'stat:games_played', 1,     20,  20,  1),
('games_10',     'Fleißiger Spieler',  'Spiele 10 Partien.',                                   'joystick', 'stat:games_played', 10,    50,  50,  2),
('games_100',    'Vollblut-Gamer',     'Spiele 100 Partien.',                                  'rosette', 'stat:games_played', 100,  200, 200,  3),
('first_win',    'Erster Sieg',        'Gewinne dein erstes Spiel.',                           'medal', 'stat:wins', 1,            25,  25,  4),
('wins_10',      'Gewinner',           'Erziele 10 Siege.',                                    'medal', 'stat:wins', 10,           60,  60,  5),
('wins_100',     'Serien-Sieger',      'Erziele 100 Siege.',                                   'crown', 'stat:wins', 100,         250, 250,  6),
('points_1000',  'Punktesammler',      'Sammle insgesamt 1.000 Punkte.',                       'diamond', 'stat:total_points', 1000,  50,  50,  7),
('points_10000', 'Punktemagnat',       'Sammle insgesamt 10.000 Punkte.',                      'diamond', 'stat:total_points', 10000, 150, 150,  8),
('level_10',     'Aufsteiger',         'Erreiche Level 10.',                                   'chart', 'stat:level', 10,          100, 100,  9),
('level_25',     'Veteran',            'Erreiche Level 25.',                                   'star', 'stat:level', 25,          300, 300, 10),
('sudoku_first', 'Sudoku-Einsteiger',  'Löse dein erstes Sudoku.',                             'abacus', 'gamecount:sudoku', 1,     30,  30, 11),
('sudoku_10',    'Sudoku-Fan',         'Löse 10 Sudokus.',                                     'puzzle', 'gamecount:sudoku', 10,    80,  80, 12),
('sudoku_hard',  'Sudoku-Meister',     'Löse ein Sudoku im Schwierigkeitsgrad "Schwer".',      'brain', 'gamecount_hard:sudoku', 1, 120, 120, 61),
('ttt_hard_win', 'KI-Besieger',        'Schlage die KI im Tic-Tac-Toe-Modus "Schwer".',        'robot', 'gamecount_hard:tic-tac-toe', 1, 100, 100, 65),
('memory_first', 'Gedächtnis-Training','Löse dein erstes Memory-Spiel.',                       'cards', 'gamecount:memory', 1,     30,  30, 15),
('memory_hard',  'Elefantengedächtnis','Löse ein Memory-Spiel im Schwierigkeitsgrad "Schwer".','cards', 'gamecount_hard:memory', 1,  120, 120, 68),
('t2048_reach',  'Die 2048-Kachel',    'Erreiche die 2048-Kachel in 2048.',                    'tiles', 'auxmax:g2048', 2048,      150, 150, 72),
('record_break', 'Rekordbrecher',      'Brich einen deiner persönlichen Bestwerte.',           'rocket', 'record_break', 1,         60,  60, 18),
('friends_first','Sozialisierung',     'Schließe deine erste Freundschaft.',                   'heart', 'stat:friends', 1,         30,  30, 19),
('friends_10',   'Community-Held',     'Habe 10 Freunde auf der Plattform.',                   'users', 'stat:friends', 10,        100, 100, 20),
('chess_first',  'Schach-Novize',      'Spiele deine erste Schachpartie.',                      'chess-pawn', 'gameplays:chess', 1,      30,  30, 21),
('chess_win',    'Erster Schach-Sieg', 'Gewinne deine erste Schachpartie.',                     'trophy', 'gamecount:chess', 1,      50,  50, 22),
('chess_wins_10','Schachstratege',     'Gewinne 10 Schachpartien.',                             'chess-rook', 'gamecount:chess', 10,     120, 120, 23),
('chess_hard',   'Stockfish-Bezwinger','Schlage den Bot im Schach-Modus "Schwer".',             'robot', 'gamecount_hard:chess', 1, 150, 150, 24),
('chess_ep',     'En passant',         'Schlage einen Bauern en passant.',                      'ghost', 'flagcount:chess:1', 1,    80,  80, 25),
('chess_castle', 'Rochade-Meister',    'Führe eine Rochade aus.',                               'castle', 'flagcount:chess:2', 1,    40,  40, 26),
('chess_promo',  'Beförderung',        'Wandle einen Bauern in eine Dame um.',                  'crown', 'flagcount:chess:4', 1,    50,  50, 27),
('chess_mate',   'Matt-Setzer',        'Gewinne eine Schachpartie durch Schachmatt.',           'swords', 'flagcount:chess:8', 1,   100, 100, 28),
('blockfill_first', 'Blockfüller',      'Spiele deine erste Runde Blockfill.',                    'bricks', 'gameplays:blockfill', 1,    30,  30, 29),
('blockfill_5',  'Blockfill-Tüftler',  'Fülle in einer Runde 5 Blockfill-Level.',                'blocks', 'gamemaxscore:blockfill', 5, 80,  80, 30),
('blockfill_all','Alles voll',         'Meistere in einer Runde 10 Blockfill-Level.',             'checkered', 'flagcount:blockfill:1', 1, 150, 150, 31),
('blockfill_nohint','Ohne Hilfe',      'Meistere 10 Blockfill-Level in einer Runde ohne Hinweis.', 'bulb', 'flagcount:blockfill:2', 1, 100, 100, 32),
('maze_first',   'Pinsel in die Hand', 'Spiele deine erste Runde Labyrinth malen.',              'palette', 'gameplays:maze', 1,         30,  30, 33),
('maze_5',       'Labyrinth-Maler',    'Meistere in einer Runde 5 Labyrinthe.',                  'brush', 'gamemaxscore:maze', 5,     80,  80, 34),
('maze_all',     'Labyrinth-Künstler', 'Bemale in einer Runde 15 Labyrinthe.',                   'trophy', 'flagcount:maze:4', 1,     150, 150, 35),
('maze_3stars',  'Perfekte Route',     'Hole in einem Labyrinth alle 3 Sterne.',                 'star', 'flagcount:maze:1', 1,      60,  60, 36),
('maze_perfect', 'Sternenmeister',     'Meistere 10 Labyrinthe in einer Runde mit je 3 Sternen.', 'star', 'flagcount:maze:2', 1,     200, 200, 37),
('blast_first',  'Block-Blast-Einsteiger','Spiele deine erste Runde Block Blast.',               'burst', 'gameplays:blockblast', 1,   30,  30, 38),
('blast_double', 'Doppel-Blaster',     'Räume in Block Blast 2 Reihen gleichzeitig.',            'double', 'flagcount:blockblast:1', 1, 50,  50, 39),
('blast_triple', 'Triple-Threat',      'Räume in Block Blast 3 Reihen gleichzeitig.',            'flame', 'flagcount:blockblast:2', 1, 80,  80, 40),
('blast_quad',   'Vierfach-Blast',     'Räume in Block Blast 4 Reihen gleichzeitig.',            'bomb', 'flagcount:blockblast:4', 1, 120, 120, 41),
('blast_win',    'Blast-Veteran',      'Gewinne 10 Runden Block Blast (20+ Reihen).',            'medal', 'gamecount:blockblast', 10, 150, 150, 42),
('daily_first',  'Daily-Einstieg',     'Schließe deine erste Tägliche Challenge ab.',            'calendar', 'daily:completed', 1,        30,  30, 43),
('daily_week',   'Wochenserie',        'Halte deine Daily-Serie 7 Tage lang.',                   'flame', 'daily:streak', 7,          100, 100, 44),
('daily_month',  'Monatsserie',        'Halte deine Daily-Serie 30 Tage lang.',                  'medal', 'daily:streak', 30,         250, 250, 45),
('daily_all',    'Daily-Allrounder',   'Schließe die Tägliche Challenge in allen Daily-Spielen ab.', 'puzzle', 'daily:all', 1,             80,  80, 46),
('flappy_first', 'Erster Flug',        'Spiele deine erste Runde Flattervogel.',                  'bird', 'gameplays:flappy', 1,     30,  30, 47),
('flappy_10',    'Röhrenflieger',      'Flog in einer Runde durch 10 Röhren.',                    'feather', 'gamemaxscore:flappy', 10, 70,  70, 48),
('flappy_25',    'Windläufer',         'Flog in einer Runde durch 25 Röhren.',                    'wind', 'gamemaxscore:flappy', 25, 120, 120, 49),
('flappy_50',    'Röhrenlegende',      'Flog in einer Runde durch 50 Röhren.',                    'trophy', 'flagcount:flappy:1', 1,  180, 180, 50),
('wordle_first', 'Erste Buchstaben',   'Spiele deine erste Runde Wörtle.',                        'letter', 'gameplays:wordle',  1,   30,  30, 51),
('wordle_win',   'Wort gefunden',      'Löse dein erstes Wörtle.',                                'note', 'gamecount:wordle',  1,   40,  40, 52),
('wordle_10',    'Wortschmied',        'Löse zehn Wörtle.',                                       'pen', 'gamecount:wordle', 10,  120, 120, 53),
('wordle_three', 'Kurz und bündig',    'Löse ein Wörtle in höchstens drei Versuchen.',            'bolt', 'flagcount:wordle:2', 1,   80,  80, 54),
('wordle_one',   'Direkttreffer',      'Löse ein Wörtle mit dem allerersten Versuch.',            'target', 'flagcount:wordle:4', 1,  150, 150, 55),
('stack_first',   'Erster Turm',       'Spiele deine erste Runde Stack Tower.',                    'crane', 'gameplays:stack',    1,  30,  30, 56),
('stack_10',      'Zehn Blocks',       'Baue in einer Runde einen Turm aus 10 Blöcken.',            'bricks', 'gamemaxscore:stack', 10, 70,  70, 57),
('stack_25',      'Wolkenkratzer',     'Baue in einer Runde einen Turm aus 25 Blöcken.',            'city', 'gamemaxscore:stack', 25, 120, 120, 58),
('stack_perfect', 'Perfekt gestapelt', 'Stapel drei Blöcke in einer Runde ohne Versatz.',           'sparkles', 'flagcount:stack:1',  1,  180, 180, 59),
('stack_grow',     'Plattform wächst', 'Lass die Plattform wachsen – drei perfekte Treffer in Folge.', 'sprout', 'flagcount:stack:8',  1,  70,  70, 60),
('stack_grow_3',   'Wachstumskur',     'Lass die Plattform in drei Runden wachsen.',                    'leaf', 'flagcount:stack:8',  3, 140, 140, 61),
('stack_streak5',  'Fünf in Serie',    'Fünf perfekte Treffer hintereinander in einer Runde.',          'flame', 'flagcount:stack:16', 1, 110, 110, 62),
('stack_streak9',  'Neun in Serie',    'Neun perfekte Treffer hintereinander in einer Runde.',          'sparkles', 'flagcount:stack:32', 1, 160, 160, 63),
('connect_four_first', 'Vier gewinnt: Einstieg', 'Spiele deine erste Runde Vier gewinnt.',                  'disc', 'gameplays:connect-four',     1,  30,  30, 56),
('connect_four_win',   'Vier in einer Reihe',   'Gewinne deine erste Partie Vier gewinnt.',                'trophy', 'gamecount:connect-four',     1,  40,  40, 57),
('connect_four_10',    'Reihenmeister',         'Gewinne zehn Partien Vier gewinnt.',                      'disc', 'gamecount:connect-four',    10, 120, 120, 58),
('connect_four_hard',  'KI-Besieger (Vier gewinnt)', 'Schlage die KI in Vier gewinnt auf "Schwer".',     'robot', 'gamecount_hard:connect-four', 1, 150, 150, 59),
('reversi_first', 'Reversi: Einstieg', 'Spiele deine erste Runde Reversi.',                    'reversi', 'gameplays:reversi',     1,  30,  30, 64),
('reversi_win',   'Umdreher',         'Gewinne deine erste Partie Reversi.',                   'reversi', 'gamecount:reversi',     1,  40,  40, 65),
('reversi_10',    'Brettbeherrscher', 'Gewinne zehn Partien Reversi.',                         'checkered', 'gamecount:reversi',    10, 120, 120, 66),
('reversi_hard',  'KI auf dem Brett', 'Schlage die KI in Reversi auf "Schwer".',              'robot', 'gamecount_hard:reversi', 1, 150, 150, 67),
('sudoku_25',    'Sudoku-Routinier',  'Spiele 25 Sudokus.',                                   'abacus', 'gameplays:sudoku', 25,           90,  90, 60),
('ttt_first',    'Drei gewinnt',      'Spiele deine erste Partie Tic-Tac-Toe.',               'ring', 'gameplays:tic-tac-toe', 1,       30,  30, 62),
('ttt_win',      'Erster Dreier',     'Gewinne deine erste Partie Tic-Tac-Toe.',              'cross', 'gamecount:tic-tac-toe', 1,       40,  40, 63),
('ttt_wins_10',  'Dreier-Serie',      'Gewinne 10 Partien Tic-Tac-Toe.',                       'rosette', 'gamecount:tic-tac-toe', 10,     120, 120, 64),
('memory_5',     'Paarfinder',        'Löse fünf Memory-Spiele.',                              'search', 'gamecount:memory', 5,            60,  60, 66),
('memory_10',    'Memory-Fan',        'Löse 10 Memory-Spiele.',                                'cards', 'gamecount:memory', 10,          100, 100, 67),
('t2048_256',    '256-Kachel',        'Erreiche die 256-Kachel in 2048.',                      'tiles', 'auxmax:g2048', 256,              40,  40, 69),
('t2048_512',    '512-Kachel',        'Erreiche die 512-Kachel in 2048.',                      'tiles', 'auxmax:g2048', 512,              80,  80, 70),
('t2048_1024',   '1024-Kachel',       'Erreiche die 1024-Kachel in 2048.',                     'tiles', 'auxmax:g2048', 1024,            120, 120, 71),
('meowdoku_first',   'Erste Krone',       'Spiele deine erste Runde Kronendoku.',                        'crown', 'gameplays:meowdoku',    1,  30,  30, 73),
('meowdoku_10',      'Kronensammler',     'Löse in einer Runde 10 Kronendoku-Rätsel.',                   'diamond', 'gamemaxscore:meowdoku', 10, 80,  80, 74),
('meowdoku_25',      'Königliche Logik',  'Löse in einer Runde 25 Kronendoku-Rätsel.',                   'castle', 'gamemaxscore:meowdoku', 25, 150, 150, 75),
('meowdoku_perfect', 'Makellos',          'Löse ein Kronendoku-Rätsel ohne einen einzigen Herzverlust.', 'sparkles', 'flagcount:meowdoku:1',  1,  100, 100, 76),
('connect_tracks_first',   'Erste Fahrt',       'Spiele deine erste Runde Gleiswerk.',                              'rails', 'gameplays:connect-tracks', 1,   30,  30, 77),
('connect_tracks_10',      'Gleisplaner',       'Löse in einer Runde 10 Gleiswerk-Rätsel.',                       'rails', 'gamemaxscore:connect-tracks', 10, 80,  80, 78),
('connect_tracks_25',      'Weichensteller',    'Löse in einer Runde 25 Gleiswerk-Rätsel.',                       'crane', 'gamemaxscore:connect-tracks', 25, 150, 150, 79),
('connect_tracks_perfect', 'Makellose Strecke', 'Beende eine Runde Gleiswerk ohne Fehler und ohne Reset.',         'sparkles', 'flagcount:connect-tracks:1', 1, 100, 100, 80);

-- Boss-Erfolge: Sudoku bleibt beim einmaligen Sieg. Flattervogel und Stack
-- Tower laufen endlos; 20 Röhren/Blöcke bezwingen den Boss, 100 die Meistermarke.
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('boss_sudoku', 'Boss: Sudoku',      'Bezwinge den Boss-Modus von Sudoku.',                    'mask', 'boss:sudoku', 1, 150, 150, 81),
('boss_flappy', 'Boss: Flattervogel','Erreiche im Boss-Modus von Flattervogel 20 Röhren.',     'mask', 'boss:flappy', 1, 150, 150, 82),
('boss_stack',  'Boss: Stack Tower', 'Baue im Boss-Modus von Stack Tower 20 Blöcke.',          'mask', 'boss:stack',  1,  10,  10, 83),
('boss100_flappy', 'Boss-Meister: Flattervogel', 'Fliege im Boss-Modus von Flattervogel 100 Röhren.', 'crown', 'bossmax:flappy', 100, 300, 300, 84),
('boss100_stack',  'Boss-Meister: Stack Tower',  'Baue im Boss-Modus von Stack Tower 100 Blöcke.',    'crown', 'bossmax:stack',  100, 300, 300, 85),
('boss_all', 'Boss-Bezwinger', 'Besiege Sudoku sowie 100 Röhren Flattervogel, 100 Blöcke Stack Tower und 100 Futter Schlange im Boss-Modus.', 'trophy', 'bossall', 1, 500, 500, 86),
('snake_first',      'Erste Schlange',      'Spiele deine erste Runde Schlange.',                       'snake', 'gameplays:snake',     1,  30,  30, 87),
('snake_10',         'Zehn Bissen',         'Sammle in einer Runde 10 Futter.',                      'apple', 'gamemaxscore:snake', 10,  70,  70, 88),
('snake_25',         'Lange Schlange',      'Sammle in einer Runde 25 Futter.',                      'apple', 'gamemaxscore:snake', 25, 120, 120, 89),
('boss_snake',       'Boss: Schlange',      'Erreiche im Boss-Modus von Schlange 20 Futter.',           'mask', 'boss:snake',          1, 150, 150, 90),
('boss100_snake',    'Boss-Meister: Schlange', 'Sammle im Boss-Modus von Schlange 100 Futter.',            'crown', 'bossmax:snake',     100, 300, 300, 91),
('snake_50',         'Fünfzig Bissen',      'Sammle in einer Runde 50 Futter.',                       'trophy', 'gamemaxscore:snake', 50, 200, 200, 92),
('snake_gold',       'Goldjäger',           'Sammle in der Extra-Version einen Goldapfel.',          'star', 'flagcount:snake:32',  1,  60,  60, 93),
('snake_rainbow',    'Regenbogen',          'Sammle in der Extra-Version eine Regenbogen-Frucht.',   'rainbow', 'flagcount:snake:64',  1, 100, 100, 94),
('snake_purist',     'Purist',              'Sammle 25 Futter in der Original-Version.',             'leaf', 'variantmax:snake:original', 25, 150, 150, 95),
('snake_extra25',    'Extra-Läufer',        'Sammle 25 Futter in der Extra-Version.',                'sparkles', 'variantmax:snake:extra', 25, 150, 150, 96),
('snake_food500',    'Futtersammler',       'Sammle insgesamt 500 Futter in Schlange.',                 'box', 'sumscore:snake',    500, 250, 250, 97),
('minesweeper_first', 'Minen-Einstieg', 'Spiele deine erste Runde Minesweeper.', 'bomb', 'gameplays:minesweeper', 1, 30, 30, 98),
('minesweeper_win', 'Erstes Feld geräumt', 'Gewinne deine erste Runde Minesweeper.', 'flag', 'gamecount:minesweeper', 1, 40, 40, 99),
('minesweeper_10', 'Minenräumer', 'Gewinne 10 Runden Minesweeper.', 'broom', 'gamecount:minesweeper', 10, 120, 120, 100),
('minesweeper_50', 'Feldveteran', 'Gewinne 50 Runden Minesweeper.', 'medal', 'gamecount:minesweeper', 50, 250, 250, 101),
('minesweeper_hard', 'Schwere Kost', 'Gewinne eine Runde Minesweeper auf Schwer.', 'brain', 'gamecount_hard:minesweeper', 1, 150, 150, 102),
('minesweeper_nofail', 'Ohne Fahnen', 'Räume ein Feld, ohne eine Fahne zu setzen.', 'ban', 'flagcount:minesweeper:1', 1, 100, 100, 103),
('minesweeper_flags', 'Alle Minen markiert', 'Markiere alle Minen eines Feldes und räume es.', 'flag', 'flagcount:minesweeper:2', 1, 80, 80, 104),
('minesweeper_speed', 'Blitzräumer', 'Räume ein leichtes Feld in unter 30 Sekunden.', 'bolt', 'flagcount:minesweeper:4', 1, 100, 100, 105),
('minesweeper_all', 'Alle Stufen', 'Gewinne auf Leicht, Mittel und Schwer.', 'trophy', 'difficultyall:minesweeper', 3, 200, 200, 106),
('boss_minesweeper', 'Boss: Minesweeper', 'Bezwinge den Boss-Modus von Minesweeper.', 'mask', 'boss:minesweeper', 1, 150, 150, 107),
('boss_minesweeper_elite', 'Boss-Meister: Minesweeper', 'Räume das Boss-Feld in unter 10 Minuten.', 'crown', 'flagcount:minesweeper:8', 1, 300, 300, 108)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description),
  icon = VALUES(icon), condition_type = VALUES(condition_type), condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward), xp_reward = VALUES(xp_reward), sort_order = VALUES(sort_order);

-- Pong-Erfolge (9).
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('pong_first', 'Erster Aufschlag', 'Spiele deine erste Runde Pong.', 'paddle', 'gameplays:pong', 1, 30, 30, 109),
('pong_win', 'Erster Satz', 'Gewinne deine erste Partie Pong.', 'target', 'gamecount:pong', 1, 40, 40, 110),
('pong_10', 'Ballkünstler', 'Gewinne 10 Partien Pong.', 'medal', 'gamecount:pong', 10, 120, 120, 111),
('pong_50', 'Pong-Veteran', 'Gewinne 50 Partien Pong.', 'trophy', 'gamecount:pong', 50, 250, 250, 112),
('pong_hard', 'Zu schnell', 'Gewinne eine Partie Pong auf Schwer.', 'brain', 'gamecount_hard:pong', 1, 150, 150, 113),
('pong_all', 'Alle Stufen', 'Gewinne auf Leicht, Mittel und Schwer.', 'trophy', 'difficultyall:pong', 3, 200, 200, 114),
('pong_rally', 'Lange Rallye', 'Schlage den Ball in einer Rallye 15-mal zurück.', 'bolt', 'flagcount:pong:1', 1, 100, 100, 115),
('boss_pong', 'Boss: Pong', 'Bezwinge den Boss-Modus von Pong.', 'mask', 'boss:pong', 1, 150, 150, 116),
('boss_pong_elite', 'Boss-Meister: Pong', 'Erreiche 100 Punkte im Boss-Modus mit höchstens 10 Gegentoren.', 'crown', 'flagcount:pong:2', 1, 300, 300, 117)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description),
  icon = VALUES(icon), condition_type = VALUES(condition_type), condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward), xp_reward = VALUES(xp_reward), sort_order = VALUES(sort_order);

-- Stack-Erweiterung (9): danach 134 Achievements.
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('stack_50',          'Fünfzig Stockwerke', 'Baue in einer Runde einen Turm aus 50 Blöcken.',                         'building', 'gamemaxscore:stack',     50,   180, 180, 118),
('stack_100',         'Hundertturm',        'Baue in einer Runde einen Turm aus 100 Blöcken.',                        'tower', 'gamemaxscore:stack',    100,   240, 240, 119),
('stack_wins_10',     'Turmveteran',        'Gewinne zehn Runden Stack Tower.',                                      'medal', 'gamecount:stack',        10,   120, 120, 120),
('stack_hard_10',     'Schwerbau',          'Gewinne zehn Runden Stack Tower auf Schwer.',                           'gear', 'gamecount_hard:stack',   10,   180, 180, 121),
('stack_grow_10',     'Dauerwachstum',      'Lass die Plattform in zehn Runden wachsen.',                            'tree', 'flagcount:stack:8',      10,   220, 220, 122),
('stack_streak12',    'Perfekte Zwölf',     'Erziele zwölf perfekte Treffer hintereinander in einer Runde.',          'target', 'flagcount:stack:64',      1,   220, 220, 123),
('stack_streak15',    'Perfekte Breite',    'Erziele fünfzehn perfekte Treffer hintereinander in einer Runde.',       'trophy', 'flagcount:stack:128',     1,   280, 280, 124),
('stack_expert_100',  'Experten-Einstieg',  'Baue in einer Expertenrunde 100 Blöcke.',                               'flask', 'flagcount:stack:256',     1,   180, 180, 125),
('stack_expert_1000', 'Tausend auf Experte', 'Baue in einer Expertenrunde 1.000 Blöcke.',                            'planet', 'flagcount:stack:512',     1,   350, 350, 126)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description),
  icon = VALUES(icon), condition_type = VALUES(condition_type), condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward), xp_reward = VALUES(xp_reward), sort_order = VALUES(sort_order);

-- Vitrine-Erfolge (3): insgesamt 137 Achievements.
INSERT INTO achievements (ach_key, name, description, icon, condition_type, condition_value, points_reward, xp_reward, sort_order) VALUES
('showcase_first',  'Erste Trophäe',  'Lege deinen ersten Erfolg in die Trophäen-Vitrine.',  'trophy',  'trophy_showcase', 1,  60,  60, 127),
('showcase_second', 'Zweite Trophäe', 'Stelle zwei Erfolge in deiner Trophäen-Vitrine aus.', 'medal',  'trophy_showcase', 2, 120, 120, 128),
('showcase_full',   'Volle Vitrine',  'Fülle alle drei Plätze deiner Trophäen-Vitrine.',     'museum', 'trophy_showcase', 3, 250, 250, 129)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description),
  icon = VALUES(icon), condition_type = VALUES(condition_type), condition_value = VALUES(condition_value),
  points_reward = VALUES(points_reward), xp_reward = VALUES(xp_reward), sort_order = VALUES(sort_order);

-- ---------------------------------------------------------------------------
-- Quests: abgeholte Belohnungen (Fortschritt wird berechnet, nicht gespeichert)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_quest_claims (
  user_id        INT UNSIGNED NOT NULL,
  quest_key      VARCHAR(40)  NOT NULL,
  period_start   DATE         NOT NULL,
  points_awarded INT          NOT NULL DEFAULT 0,
  xp_awarded     INT          NOT NULL DEFAULT 0,
  claimed_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, quest_key, period_start),
  CONSTRAINT fk_quest_claims_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Migrationsstand: welche Datei aus database/ ist bereits eingespielt?
-- Eine neue Installation enthält den kompletten Stand. Nach dem Import deshalb
-- einmal `php scripts/migrate.php --baseline` ausführen, damit die vorhandenen
-- Dateien registriert sind und nur echte Neuerungen nachlaufen.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
  migration  VARCHAR(190) NOT NULL,
  applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  source     ENUM('run','baseline') NOT NULL DEFAULT 'run',
  PRIMARY KEY (migration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Passwort-Reset: nur der SHA-256-Hash des Tokens, 60 Minuten gültig
-- --------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS password_resets (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  token_hash CHAR(64)     NOT NULL,
  created_at DATETIME     NOT NULL,
  expires_at DATETIME     NOT NULL,
  used_at    DATETIME     NULL DEFAULT NULL,
  request_ip VARBINARY(16) NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_pr_token (token_hash),
  KEY idx_pr_user (user_id),
  KEY idx_pr_expires (expires_at),
  CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------------------------
-- Newsletter: Double-Opt-in, Abmeldung und Versandprotokoll
-- --------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS newsletter_subscribers (
  user_id         INT UNSIGNED NOT NULL,
  email           VARCHAR(190) NOT NULL,
  status          ENUM('pending','active','unsubscribed') NOT NULL DEFAULT 'pending',
  token           CHAR(64)     NOT NULL,
  consent_at      DATETIME     NOT NULL,
  consent_ip      VARBINARY(16) NULL DEFAULT NULL,
  last_mail_at    DATETIME     NULL DEFAULT NULL,
  confirmed_at    DATETIME     NULL DEFAULT NULL,
  unsubscribed_at DATETIME     NULL DEFAULT NULL,
  welcome_status  ENUM('pending','sending','sent','failed') NULL DEFAULT NULL,
  welcome_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  welcome_last_error VARCHAR(255) NULL DEFAULT NULL,
  welcome_last_attempt_at DATETIME NULL DEFAULT NULL,
  welcome_next_attempt_at DATETIME NULL DEFAULT NULL,
  welcome_sent_at DATETIME     NULL DEFAULT NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_nl_token (token),
  KEY idx_nl_status (status),
  KEY idx_nl_welcome_due (welcome_status, welcome_next_attempt_at),
  CONSTRAINT fk_nl_subscriber_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_campaigns (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  subject           VARCHAR(190) NOT NULL,
  body_text         MEDIUMTEXT   NOT NULL,
  send_token        CHAR(64)     NULL DEFAULT NULL,
  created_by        INT UNSIGNED NULL DEFAULT NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at           DATETIME     NULL DEFAULT NULL,
  started_at        DATETIME     NULL DEFAULT NULL,
  finished_at       DATETIME     NULL DEFAULT NULL,
  heartbeat_at      DATETIME     NULL DEFAULT NULL,
  worker_token      CHAR(32)     NULL DEFAULT NULL,
  status            ENUM('queued','sending','sent','partial','failed','cancelled') NOT NULL DEFAULT 'queued',
  recipients_total  INT UNSIGNED NOT NULL DEFAULT 0,
  recipients_sent   INT UNSIGNED NOT NULL DEFAULT 0,
  recipients_failed INT UNSIGNED NOT NULL DEFAULT 0,
  recipients_skipped INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_nl_campaign_token (send_token),
  KEY idx_nl_campaign_sent (sent_at),
  CONSTRAINT fk_nl_campaign_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS newsletter_campaign_recipients (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  campaign_id INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NULL DEFAULT NULL,
  email       VARCHAR(190) NOT NULL,
  status      ENUM('pending','sending','sent','failed','skipped','uncertain') NOT NULL DEFAULT 'pending',
  attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error  VARCHAR(255) NULL DEFAULT NULL,
  locked_at   DATETIME NULL DEFAULT NULL,
  sent_at     DATETIME NULL DEFAULT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_nl_recipient (campaign_id, user_id),
  KEY idx_nl_recipient_queue (campaign_id, status, id),
  KEY idx_nl_recipient_status (status),
  CONSTRAINT fk_nl_recipient_campaign FOREIGN KEY (campaign_id) REFERENCES newsletter_campaigns (id) ON DELETE CASCADE,
  CONSTRAINT fk_nl_recipient_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
