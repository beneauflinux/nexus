<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/versus_picker.php';
require_once __DIR__ . '/includes/leaderboard_week.php';

$me = current_user();
$param = trim($_GET['u'] ?? '');
$inventoryVisibilityReady = store_inventory_visibility_ready();
$showcaseVisibilityReady = showcase_visibility_ready();

// ---- Wen zeigen wir? ----
if ($param !== '') {
    $visibilitySelect = $inventoryVisibilityReady ? 'u.inventory_visibility' : '"all" AS inventory_visibility';
    $showcaseVisibilitySelect = $showcaseVisibilityReady ? 'u.showcase_visibility' : '"all" AS showcase_visibility';
    $profile = db_row(
        // LEFT JOIN: Konten ohne user_stats-Zeile (z. B. von Hand angelegte) sind
        // trotzdem vorhanden und werden mit Startwerten angezeigt.
        'SELECT u.id, u.username, u.avatar, u.created_at, u.last_seen, ' . $visibilitySelect . ', ' . $showcaseVisibilitySelect . ',
                COALESCE(s.total_points, 0) AS total_points,
                COALESCE(s.points_spent, 0) AS points_spent,
                COALESCE(s.total_xp, 0)     AS total_xp,
                COALESCE(s.level, 1)        AS level,
                COALESCE(s.games_played, 0) AS games_played,
                COALESCE(s.wins, 0)         AS wins,
                COALESCE(s.losses, 0)       AS losses,
                COALESCE(s.draws, 0)        AS draws
           FROM users u LEFT JOIN user_stats s ON s.user_id = u.id
          WHERE u.username = ? AND u.is_active = 1',
        [$param]
    );
    if (!$profile) {
        page_header(['title' => 'Profil nicht gefunden – ' . APP_NAME]);
        echo '<main><div class="container section"><div class="empty-state"><h1>Profil nicht gefunden</h1>
              <p>Der Spieler "' . e($param) . '" existiert nicht.</p>
              <a class="btn btn-primary" href="' . url('leaderboard.php') . '">Zum Leaderboard</a></div></div></main>';
        page_footer();
        exit;
    }
} elseif ($me) {
    $profile = $me;
} else {
    redirect('login.php?redirect=' . urlencode('profile.php'));
}

$isOwn = $me && (int)$me['id'] === (int)$profile['id'];
$profile['cosmetics'] = store_equipped((int)$profile['id']);

// Alte Erfolgs-Sprungziele auf die eigene Erfolgsseite umleiten.
$rawErfolg = $_GET['erfolg'] ?? null;
$targetAchievementId = is_scalar($rawErfolg) ? max(0, (int)$rawErfolg) : 0;
if ($targetAchievementId > 0 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $targetQuery = $isOwn
        ? '?erfolg=' . $targetAchievementId
        : '?u=' . rawurlencode((string)$profile['username']) . '&erfolg=' . $targetAchievementId;
    redirect('achievements.php' . $targetQuery . '#erfolg-' . $targetAchievementId);
}

// Admin-Meldungen erscheinen in der Inventar-Karte, nicht oben auf der Seite.
$inventoryFlash = $_SESSION['inventory_flash'] ?? null;
if (is_array($inventoryFlash)) unset($_SESSION['inventory_flash']);
$adminCanManage = $me !== null && !$isOwn && is_admin();

// ---- Eigene Bearbeitung: Kosmetik ----
$notice = $error = '';
$editOpen = $isOwn && (($_GET['edit'] ?? '') === '1');
// Reiter im Profil-Editor: eine Quelle für Links, POST-Weißliste und Skript.
$editorTabs = [
    'look'    => ['label' => 'Look', 'icon' => 'spark'],
    'vitrine' => ['label' => 'Vitrine', 'icon' => 'trophy'],
    'konto'   => ['label' => 'Konto', 'icon' => 'settings'],
];

// Meldung nach dem Ausrüsten: Der Redirect hält den Editor offen und zeigt
// das Ergebnis dort an.
$flashContext = '';
$flashCard = $flashDir = '';
$flash = $_SESSION['profile_flash'] ?? null;
if (is_array($flash)) {
    unset($_SESSION['profile_flash']);
    if (($flash['type'] ?? '') === 'success') $notice = (string)($flash['message'] ?? '');
    else $error = (string)($flash['message'] ?? '');
    $flashContext = (string)($flash['context'] ?? '');
    $flashCard = (string)($flash['card'] ?? '');
    $flashDir = (string)($flash['dir'] ?? '');
}

// Admin-Inventar: nur auf fremden Profilen und nur mit Admin-Rechten.
if ($adminCanManage && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    // Die aktive Suche bleibt über den Redirect erhalten und wird im Feld
    // wieder eingesetzt; das Skript filtert die Auswahl beim Laden erneut.
    $inventorySearchReturn = trim((string)($_POST['inventory_q'] ?? ''));
    if ($inventorySearchReturn !== '') $inventorySearchReturn = mb_substr($inventorySearchReturn, 0, 100);
    $inventoryRedirect = 'profile.php?u=' . urlencode((string)$profile['username']);
    if ($inventorySearchReturn !== '') $inventoryRedirect .= '&inventory_q=' . urlencode($inventorySearchReturn);
    $inventoryRedirect .= '#kosmetik';
    if (in_array($action, ['admin_inventory_add', 'admin_inventory_remove', 'admin_inventory_restore'], true)) {
        $itemKey = trim((string)($_POST['item'] ?? ''));
        $undoLogId = 0;
        try {
            if ($action === 'admin_inventory_add') {
                $message = store_inventory_admin_add($me, $profile, $itemKey);
            } elseif ($action === 'admin_inventory_remove') {
                $message = store_inventory_admin_remove($me, $profile, $itemKey, $undoLogId);
            } else {
                $message = store_inventory_admin_restore($me, $profile, (int)($_POST['log'] ?? 0));
            }
            $_SESSION['inventory_flash'] = ['type' => 'success', 'message' => $message];
            if ($undoLogId > 0) $_SESSION['inventory_flash']['undo_log'] = $undoLogId;
        } catch (DomainException $e) {
            $_SESSION['inventory_flash'] = ['type' => 'error', 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            error_log('[GamingPlatform] Admin-Inventar: ' . $e->getMessage());
            $_SESSION['inventory_flash'] = [
                'type' => 'error',
                'message' => 'Aktion nicht gespeichert. Bitte das Admin-Protokoll und die Datenbank prüfen.',
            ];
        }
        redirect($inventoryRedirect);
    }
    $_SESSION['inventory_flash'] = ['type' => 'error', 'message' => 'Unbekannte Aktion.'];
    redirect($inventoryRedirect);
}

if ($isOwn && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $notice = $error = '';
    $redirectAfterPost = 'profile.php?edit=1';
    $trophyBuySlot = 0;
    // Formulare im Reiter „Vitrine“ (z. B. Vitrinen-Stil) führen dorthin zurück.
    $postedEditorTab = is_scalar($_POST['editor_tab'] ?? null) ? (string)$_POST['editor_tab'] : '';
    if ($postedEditorTab !== '' && isset($editorTabs[$postedEditorTab])) {
        $redirectAfterPost = 'profile.php?edit=1&tab=' . $postedEditorTab;
    }

    if ($action === 'avatar') {
        $preset = (string)($_POST['preset'] ?? '');
        if (store_avatar_allowed((int)$me['id'], $preset)) {
            $avatarItem = store_avatar_item_for_value($preset);
            $saved = true;
            if ($avatarItem !== null) {
                $equipResult = store_equip_cosmetic($me, (string)$avatarItem['key']);
                $saved = !empty($equipResult['ok']);
                if (!$saved) $error = (string)($equipResult['error'] ?? 'Profilbild konnte nicht gespeichert werden.');
            } else {
                dbq('UPDATE users SET avatar = ? WHERE id = ?', [$preset, $me['id']]);
                dbq('DELETE FROM user_cosmetic_equipment WHERE user_id = ? AND slot = "avatar_color"', [$me['id']]);
            }
            if ($saved) $notice = 'Avatarfarbe aktualisiert.';
        } else {
            $error = 'Diese Profilbild-Farbe besitzt du noch nicht.';
        }
    } elseif ($action === 'showcase') {
        $result = store_set_showcase_game((int)$me['id'], (int)($_POST['game_id'] ?? 0));
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Lieblingsspiel gespeichert.');
        else $error = (string)($result['error'] ?? 'Lieblingsspiel konnte nicht gespeichert werden.');
    } elseif ($action === 'trophy_showcase') {
        $redirectAfterPost = 'profile.php?edit=1&tab=vitrine';
        $trophyBuySlot = is_scalar($_POST['trophy_buy_slot'] ?? null) ? (int)$_POST['trophy_buy_slot'] : 0;
        if ($trophyBuySlot > 0) {
            // Direktkauf einer gesperrten Kachel: Zuerst die mitgesendete Auswahl
            // speichern, damit ungespeicherte Änderungen beim Kauf nicht verloren gehen.
            $slotSave = trophy_showcase_save((int)$me['id'], (array)($_POST['trophies'] ?? []));
            if (empty($slotSave['ok'])) {
                $result = $slotSave;
            } else {
                $buyKey = TROPHY_SHOWCASE_SLOT_ITEMS[$trophyBuySlot] ?? '';
                if ($buyKey === '') {
                    $result = ['ok' => false, 'error' => 'Diesen Vitrinen-Platz gibt es nicht.'];
                } else {
                    $result = store_buy_entitlement($me, $buyKey);
                    // Erfolge aus der vorher gespeicherten Auswahl bleiben in der Meldung.
                    if (!empty($slotSave['unlocked'])) $result['unlocked'] = $slotSave['unlocked'];
                }
            }
            $redirectAfterPost = 'profile.php?edit=1&tab=vitrine#trophy-vitrine';
        } else {
            $trophyAction = trim((string)($_POST['trophy_action'] ?? ''));
            if ($trophyAction !== '') {
                // Ohne JavaScript: Platz-Knopf sendet seine Aktion mit und speichert sofort.
                $applied = trophy_showcase_apply_action(
                    trophy_showcase_slots((int)$me['id']),
                    $trophyAction,
                    trophy_showcase_owned_slots((int)$me['id'])
                );
                $result = !empty($applied['ok'])
                    ? trophy_showcase_save((int)$me['id'], $applied['slots'])
                    : ['ok' => false, 'error' => (string)($applied['error'] ?? 'Ungültige Aktion für die Trophäen-Vitrine.')];
            } else {
                $result = trophy_showcase_save((int)$me['id'], (array)($_POST['trophies'] ?? []));
            }
        }
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Trophäen-Vitrine gespeichert.');
        else $error = (string)($result['error'] ?? 'Trophäen-Vitrine konnte nicht gespeichert werden.');
    } elseif ($action === 'trophy_pick') {
        $pickAchId = is_scalar($_POST['achievement_id'] ?? null) ? (int)$_POST['achievement_id'] : 0;
        $result = trophy_showcase_pick((int)$me['id'], $pickAchId, (string)($_POST['op'] ?? ''));
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Trophäen-Vitrine gespeichert.');
        else $error = (string)($result['error'] ?? 'Trophäen-Vitrine konnte nicht gespeichert werden.');
        // Erfolg führt zurück zur Erfolgskarte auf der Erfolgsseite, Fehler zur sichtbaren Meldung oben im Erfolgsbereich.
        $redirectAfterPost = 'achievements.php'
            . ($pickAchId > 0 && $error === '' ? '?erfolg=' . $pickAchId . '#erfolg-' . $pickAchId : '#achievements');
    } elseif ($action === 'cosmetic_equip') {
        $result = store_equip_cosmetic($me, (string)($_POST['item'] ?? ''));
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Ausgerüstet.');
        else $error = (string)($result['error'] ?? 'Ausrüsten fehlgeschlagen.');
    } elseif ($action === 'cosmetic_unequip') {
        $result = store_unequip_cosmetic($me, (string)($_POST['slot'] ?? ''));
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Entfernt.');
        else $error = (string)($result['error'] ?? 'Entfernen fehlgeschlagen.');
    } elseif (in_array($action, ['profile_look_save', 'profile_look_apply'], true)) {
        $lookKey = is_scalar($_POST['look'] ?? null) ? (string)$_POST['look'] : '';
        $redirectAfterPost = 'profile.php?edit=1&tab=look';
        $result = $action === 'profile_look_save'
            ? store_profile_look_save((int)$me['id'], $lookKey)
            : store_profile_look_apply((int)$me['id'], $lookKey);
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Look gespeichert.');
        else $error = (string)($result['error'] ?? 'Look konnte nicht gespeichert werden.');
    } elseif ($action === 'profile_look_random') {
        $redirectAfterPost = 'profile.php?edit=1&tab=look';
        $result = store_profile_look_random((int)$me['id']);
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Zufalls-Look angewendet.');
        else $error = (string)($result['error'] ?? 'Zufalls-Look konnte nicht angewendet werden.');
    } elseif ($action === 'profile_look_quick_apply') {
        $lookKey = is_scalar($_POST['look'] ?? null) ? (string)$_POST['look'] : '';
        $redirectAfterPost = 'profile.php';
        $result = store_profile_look_apply((int)$me['id'], $lookKey);
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Look angewendet.');
        else $error = (string)($result['error'] ?? 'Look konnte nicht angewendet werden.');
    } elseif ($action === 'profile_look_previous') {
        $redirectAfterPost = 'profile.php';
        $result = store_profile_look_restore_previous((int)$me['id']);
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Vorheriger Look wiederhergestellt.');
        else $error = (string)($result['error'] ?? 'Vorheriger Look konnte nicht wiederhergestellt werden.');
    } elseif ($action === 'dashboard_order') {
        $dashboardMoveCard = is_scalar($_POST['card'] ?? null) ? (string)$_POST['card'] : '';
        $dashboardMoveDir = is_scalar($_POST['dir'] ?? null) ? (string)$_POST['dir'] : '';
        $result = dashboard_layout_move((int)$me['id'], $dashboardMoveCard, $dashboardMoveDir);
        if (!empty($result['ok'])) $notice = (string)($result['message'] ?? 'Dashboard-Reihenfolge gespeichert.');
        else $error = (string)($result['error'] ?? 'Dashboard-Reihenfolge konnte nicht gespeichert werden.');
        $redirectAfterPost = 'profile.php?anordnen=1#dashboard-order';
    } elseif (in_array($action, ['username', 'password', 'email', 'delete_account', 'analytics', 'newsletter'], true)) {
        // Die Kontoeinstellungen sind auf eine eigene Seite umgezogen.
        $error = 'Diese Einstellung findest du jetzt unter Einstellungen.';
    } else {
        $error = 'Unbekannte Aktion.';
    }

    // Neue Erfolge aus der Vitrine nennt die Meldung zusätzlich; schlägt ein
    // Direktkauf danach fehl, bleiben sie in der Fehlermeldung sichtbar.
    if (isset($result) && is_array($result['unlocked'] ?? null) && $result['unlocked'] !== []) {
        $unlockedNotice = achievement_unlocked_notice($result['unlocked']);
        if ($unlockedNotice !== '') {
            if ($error === '') $notice .= $unlockedNotice;
            else $error .= $unlockedNotice;
        }
    }

    $_SESSION['profile_flash'] = [
        'type'    => $error === '' ? 'success' : 'error',
        'message' => $error === '' ? $notice : $error,
    ];
    if ($action === 'trophy_pick') $_SESSION['profile_flash']['context'] = 'achievements';
    if ($trophyBuySlot > 0) $_SESSION['profile_flash']['context'] = 'trophy';
    if ($action === 'dashboard_order') {
        $_SESSION['profile_flash']['context'] = 'dashboard';
        $_SESSION['profile_flash']['card'] = $dashboardMoveCard ?? '';
        $_SESSION['profile_flash']['dir'] = $dashboardMoveDir ?? '';
    }
    redirect($redirectAfterPost);
}

// ---- Daten für das Profil ----
// Bestehende Vitrinen erhalten ihre Vitrine-Erfolge beim Öffnen des eigenen
// Profils, ohne erneutes Speichern oder Spielen.
// Nur wenn etwas nachgetragen wurde, laden wir Punkte/XP neu – samt Kopfzeile.
if ($isOwn && trophy_showcase_sync_achievements((int)$me['id'])) {
    $freshMe = current_user(true);
    if ($freshMe) {
        $me = $freshMe;
        $profile = array_merge($profile, array_intersect_key($me, array_flip([
            'total_points', 'points_spent', 'total_xp', 'level', 'games_played', 'wins', 'losses', 'draws',
        ])));
    }
}
[$lvl, $xpIn, $xpNeed, $xpPct] = level_from_xp((int)$profile['total_xp']);
$rank = 1 + (int)db_val('SELECT COUNT(*) FROM user_stats WHERE total_points > ?', [(int)$profile['total_points']]);
// Rang und Punkte der letzten sieben Tage – dieselbe Wertung wie die
// Wochenrangliste, auch für neue Spieler ohne große Lebenszeit-Punktzahl.
$weekRank = lb_week_own((int)$profile['id']);

// ---- Eigene Übersicht: Tages-Challenges, Quests und Spielstände ----
// Das Profil ist für angemeldete Spieler zugleich die Übersicht; die frühere
// dashboard.php leitet hierher um. Quest-Formulare posten weiterhin auf
// dashboard.php, damit alte Links und die Buchung gleich bleiben.
$quests = null;
$questFlash = null;
$questError = null;
$dailyStreak = ['current' => 0, 'longest' => 0, 'last_date' => null];
$dailyEndsIn = 0;
$dailyItems = [];
$saves = [];
$showWelcome = $isOwn && isset($_GET['welcome']);
if ($isOwn) {
    if (isset($_GET['qdone'])) {
        $doneDef = quest_definition((string)$_GET['qdone']);
        if ($doneDef) {
            $claimed = db_row(
                'SELECT points_awarded, xp_awarded FROM user_quest_claims
                  WHERE user_id = ? AND quest_key = ? AND period_start = ?',
                [(int)$profile['id'], $doneDef['key'], quest_period_start($doneDef['scope'])]
            );
            if ($claimed) {
                $questFlash = [
                    'title'  => $doneDef['title'],
                    'points' => (int)$claimed['points_awarded'],
                    'xp'     => (int)$claimed['xp_awarded'],
                ];
            }
        }
    }
    if (isset($_GET['qerr'])) {
        $questError = quest_claim_error_message((string)$_GET['qerr']);
    }

    $quests = quest_overview((int)$profile['id']);

    $dailyStreak = daily_streak((int)$profile['id']);
    $dailyEndsIn = daily_ends_in();
    foreach (daily_games() as $key => $cfg) {
        $challenge = daily_challenge($key);
        if (!$challenge) continue;
        $attempt  = daily_attempt((int)$profile['id'], $key, (string)$challenge['challenge_date']);
        if ($attempt) $attempt = daily_attempt_view($attempt);
        $finished = $attempt && $attempt['finished_at'] !== null;
        $dailyGame = db_row('SELECT * FROM games WHERE game_key = ? AND is_active = 1', [$key]);
        $locked = $dailyGame !== null && !store_game_unlocked((int)$profile['id'], $dailyGame);
        $resultText = null;
        if ($finished && $key === 'connect-four') {
            $cfResult = daily_connect_four_result($attempt);
            $resultText = $cfResult['label'] . ($cfResult['won'] ? ' · ' . daily_connect_four_time($cfResult) : '');
        }
        $dailyItems[] = [
            'key'        => $key,
            'label'      => $cfg['label'],
            'icon'       => game_icon($key),
            'cover_key'  => $key,
            'difficulty' => (string)$challenge['difficulty'],
            'locked'     => $locked,
            'unlock_price' => $locked ? (int)($dailyGame['unlock_price'] ?? 0) : 0,
            'started'    => (bool)$attempt,
            'finished'   => $finished,
            'score'      => $finished ? (int)$attempt['score_value'] : null,
            'score_text' => $finished ? daily_value($key, (int)$attempt['score_value']) : null,
            'score_label'=> (string)$cfg['score_label'],
            'result_text'=> $resultText,
            'levels'     => (int)($cfg['levels'] ?? 0),
            'points'     => $finished ? (int)$attempt['points'] : null,
            'rank'       => $finished
                ? daily_rank($key, (string)$challenge['challenge_date'], $attempt)
                : null,
            'assisted'   => $finished && !empty($attempt['assisted']),
            'url'        => game_url($key),
        ];
    }

    // Gespeicherte Premium-Spielstände erst nach der Freischaltung anbieten:
    // Sonst führt "Fortsetzen" nur zur Paywall.
    $saves = dbq(
        'SELECT g.id, g.game_key, g.name, g.is_premium, sav.updated_at
           FROM game_saves sav JOIN games g ON g.id = sav.game_id
          WHERE sav.user_id = ?
          ORDER BY sav.updated_at DESC',
        [(int)$profile['id']]
    )->fetchAll();
    $saves = array_values(array_filter(
        $saves,
        fn(array $s): bool => store_game_unlocked((int)$profile['id'], $s)
    ));
}

// Bestwerte pro Spiel
$games = dbq('SELECT * FROM games WHERE is_active = 1 ORDER BY sort_order')->fetchAll();

// Lieblingsspiel-Pin: eigene Auswahl, sonst automatisch das meistgespielte Spiel.
$showcaseEquipped = ($profile['cosmetics']['showcase'] ?? '') === 'showcase_pin';
$showcaseGame = null;
$showcaseGameId = 0;
if ($showcaseEquipped) {
    $showcaseGame = store_showcase_game((int)$profile['id']);
    if ($isOwn) $showcaseGameId = store_showcase_game_id((int)$profile['id']);
}

// Dashboard-Karten (nur eigenes Profil): Reihenfolge und Inhalte der neuen Karten.
$dashboardOrderReady = $isOwn && dashboard_layout_ready();
$dashboardOrder = $isOwn ? dashboard_layout((int)$profile['id']) : [];
$dashboardOrderOpen = $isOwn && ((($_GET['anordnen'] ?? '') === '1') || $flashContext === 'dashboard');
$dashboardFavorites = $isOwn ? dashboard_favorite_games((int)$profile['id'], 4, $profile['cosmetics']) : [];
$dashboardFriends = $isOwn ? dashboard_friends_overview((int)$profile['id'], 6) : ['friends' => [], 'total' => 0, 'incoming' => 0];
if ($isOwn && !empty($dashboardFriends['friends'])) {
    store_attach_name_cosmetics($dashboardFriends['friends']);
}

// Trophäen-Vitrine: gekaufte Plätze (0 = nicht gekauft), feste Platznummern.
$achOverview = achievement_overview((int)$profile['id']);
$rarityStats = achievement_rarity_stats();
$achSummary = achievement_user_summary((int)$profile['id'], $achOverview, $rarityStats, 3);
$trophyShowcaseAvailable = trophy_showcase_owned_slots((int)$profile['id']);
$trophyShowcaseOwned = $trophyShowcaseAvailable > 0;
$trophyShowcaseSlots = trophy_showcase_slots((int)$profile['id']);
$trophyShowcase = trophy_showcase_items((int)$profile['id'], $games, $rarityStats);
$trophyShowcaseIds = array_values(array_filter($trophyShowcaseSlots));
$trophyShowcaseMap = [];
foreach ($trophyShowcase as $trophyShowcaseEntry) {
    $trophyShowcaseMap[(int)$trophyShowcaseEntry['id']] = (int)$trophyShowcaseEntry['position'];
}
$trophyShowcaseFull = $trophyShowcaseOwned && count($trophyShowcaseIds) >= $trophyShowcaseAvailable;
$trophyFullTitle = trophy_showcase_full_message($trophyShowcaseAvailable);
$trophyEditorSlot = 0;
if ($isOwn && $editOpen && $trophyShowcaseOwned) {
    // Ohne JavaScript öffnet der Platz-Link die Erfolgsliste direkt über die URL.
    $rawTrophySlot = $_GET['trophy_slot'] ?? null;
    $candidateTrophySlot = is_scalar($rawTrophySlot) ? (int)$rawTrophySlot : 0;
    if ($candidateTrophySlot >= 1 && $candidateTrophySlot <= $trophyShowcaseAvailable) {
        $trophyEditorSlot = $candidateTrophySlot;
    }
}

$hintAssistKeys = store_hint_assisted_game_keys();
$bests = [];
foreach ($games as $g) {
    $assistFilter = in_array($g['game_key'], $hintAssistKeys, true) ? ' AND assisted = 0' : '';
    $winFilter = $g['game_key'] === 'minesweeper' ? ' AND won = 1' : '';
    // Snake führt Original und Extra getrennt. Beide Versionen bekommen eine
    // eigene Zeile, damit Extra-Runden nicht aus dem Profil verschwinden.
    if ($g['game_key'] === 'snake') {
        $rows = dbq(
            'SELECT variant, MAX(score_value) AS best, COUNT(*) AS rounds
               FROM game_scores WHERE user_id = ? AND game_id = ?
              GROUP BY variant',
            [$profile['id'], $g['id']]
        )->fetchAll();
        $variantOrder = array_flip(array_keys(snake_variants()));
        usort($rows, static function (array $a, array $b) use ($variantOrder): int {
            $va = $variantOrder[snake_variant((string)($a['variant'] ?? 'original'))] ?? 99;
            $vb = $variantOrder[snake_variant((string)($b['variant'] ?? 'original'))] ?? 99;
            return $va <=> $vb;
        });
        foreach ($rows as $row) {
            $rowVariant = snake_variant((string)($row['variant'] ?? 'original'));
            $bests[$g['id'] . ':' . $rowVariant] = [
                'game' => $g,
                'label' => $g['name'] . ' · ' . snake_variant_label($rowVariant),
                'variant' => $rowVariant,
                'value' => nf((int)($row['best'] ?? 0)),
                'rounds' => (int)($row['rounds'] ?? 0),
            ];
        }
        continue;
    }
    if ($g['score_mode'] === 'sum') {
        $val = db_val('SELECT COALESCE(SUM(points_earned), 0) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter, [$profile['id'], $g['id']]);
        if ((int)$val <= 0) continue;
    } elseif ($g['score_direction'] === 'asc') {
        $val = db_val('SELECT MIN(score_value) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter . $winFilter, [$profile['id'], $g['id']]);
    } else {
        $val = db_val('SELECT MAX(score_value) FROM game_scores WHERE user_id = ? AND game_id = ?' . $assistFilter, [$profile['id'], $g['id']]);
    }
    if ($val !== null) {
        $bests[$g['id']] = [
            'game' => $g,
            'value' => in_array($g['game_key'], $hintAssistKeys, true) ? format_time((int)$val) : nf($val),
            'rounds' => (int)db_val('SELECT COUNT(*) FROM game_scores WHERE user_id = ? AND game_id = ?', [$profile['id'], $g['id']]),
        ];
    }
}

// Achievements
$allAch = dbq('SELECT * FROM achievements ORDER BY sort_order, id')->fetchAll();
$unlockedMap = [];
$rows = dbq('SELECT achievement_id, unlocked_at FROM user_achievements WHERE user_id = ?', [$profile['id']])->fetchAll();
foreach ($rows as $r) $unlockedMap[(int)$r['achievement_id']] = $r['unlocked_at'];

// Letzte Partien
$recentGames = dbq(
    'SELECT g.name, g.game_key, g.cover_key, gs.difficulty, gs.score_value, gs.won, gs.assisted, gs.created_at, g.score_label, g.score_direction
       FROM game_scores gs JOIN games g ON g.id = gs.game_id
      WHERE gs.user_id = ?
      ORDER BY gs.created_at DESC
      LIMIT 10',
    [$profile['id']]
)->fetchAll();

// Spielzeit aus abgeschlossenen Server-Runden (keine neue Datenerhebung).
$playtime = playtime_stats((int)$profile['id']);

// Freundschaftsstatus (für Profil anderer Spieler)
$relation = 'none';
$friendRelId = (int)$profile['id'];
if ($me && !$isOwn) {
    $rel = db_row(
        'SELECT user_id_a, user_id_b, status FROM friendships
          WHERE (user_id_a = ? AND user_id_b = ?) OR (user_id_a = ? AND user_id_b = ?)',
        [$me['id'], $friendRelId, $friendRelId, $me['id']]
    );
    if ($rel) {
        if ($rel['status'] === 'accepted') $relation = 'friends';
        elseif ($rel['status'] === 'pending') $relation = ((int)$rel['user_id_a'] === (int)$me['id']) ? 'outgoing' : 'incoming';
    }
}

// Vitrine-Sichtbarkeit: all = alle, friends = nur bestätigte Freunde.
// Besitzer und Admins sehen die Vitrine immer.
$showcaseVisibility = showcase_visibility($profile);
$showcaseVisible = showcase_visibility_allows(
    $showcaseVisibility,
    $isOwn,
    $me !== null && $relation === 'friends',
    $adminCanManage
);
if (!$showcaseVisible) {
    $trophyShowcase = [];
    $trophyShowcaseIds = [];
    $trophyShowcaseMap = [];
}

// 1v1-Herausforderung: Die Spielwahl teilt sich das Profil mit der
// Freundesliste (includes/versus_picker.php + assets/js/versus-picker.js).
$canChallenge = $me && !$isOwn && $relation === 'friends';

// Inventar-Sichtbarkeit: all = alle, friends = nur bestätigte Freunde.
// Admins sehen das Inventar immer, damit sie es verwalten können.
$inventoryVisibility = store_inventory_visibility($profile);
$inventoryVisible = $isOwn
    || $inventoryVisibility === 'all'
    || ($me !== null && $relation === 'friends')
    || $adminCanManage;
$inventorySnapshot = null;
if ($inventoryVisible) {
    $inventorySnapshot = store_inventory_snapshot((int)$profile['id']);
}

$inventoryAdminSearch = '';
if ($adminCanManage) {
    $inventoryAdminSearch = trim((string)($_GET['inventory_q'] ?? ''));
    if ($inventoryAdminSearch !== '') $inventoryAdminSearch = mb_substr($inventoryAdminSearch, 0, 100);
}

$inventoryAdminGroups = [];
if ($adminCanManage && $inventorySnapshot !== null) {
    $ownedKeys = [];
    foreach ($inventorySnapshot['groups'] as $group) {
        foreach ($group['items'] as $entry) $ownedKeys[(string)$entry['key']] = true;
    }
    $inventoryAdminGroups = store_inventory_admin_add_groups($ownedKeys);
}

// Kosmetik einmal bestimmen: Das Profil-Theme gilt für die ganze Seite.
$themeClass = store_cosmetic_class((string)($profile['cosmetics']['profile_theme'] ?? ''));
$nameEffect = store_cosmetic_class((string)($profile['cosmetics']['name_effect'] ?? ''));
$decorClass = store_cosmetic_class((string)($profile['cosmetics']['profile_decor'] ?? ''));
$bannerItemKey = (string)($profile['cosmetics']['profile_banner'] ?? '');
$bannerClass = store_cosmetic_class($bannerItemKey);
$bannerItem = $bannerClass !== '' ? store_static_item($bannerItemKey) : null;
$bannerName = (string)($bannerItem['name'] ?? 'Profil-Banner');
$trophyStyleClass = store_cosmetic_class((string)($profile['cosmetics']['trophy_style'] ?? ''));
$profileTitle = store_title_text((string)($profile['cosmetics']['title'] ?? ''));

$profileClasses = trim('profile-view ' . ($themeClass !== '' ? 'has-theme ' . $themeClass . ' ' : '') . ($bannerClass !== '' ? 'has-banner ' : '') . ($decorClass !== '' ? 'has-decor' : ''));

// Schnellwechsel im eigenen Profil: gespeicherte Looks und vorheriger Look.
$profileQuickReady = $isOwn && store_profile_looks_ready();
$profileQuickSlots = $profileQuickReady ? store_profile_look_slots() : [];
$profileQuickLooks = $profileQuickReady ? store_profile_looks((int)$profile['id']) : [];
$profileQuickActive = '';
$profileQuickPreviousAvailable = false;
if ($profileQuickReady) {
    $quickCurrent = store_profile_look_snapshot((int)$profile['id']);
    foreach ($profileQuickLooks as $quickKey => $quickSaved) {
        if (store_profile_look_same($quickCurrent, store_profile_look_resolve((int)$profile['id'], $quickSaved))) {
            $profileQuickActive = (string)$quickKey;
            break;
        }
    }
    $profileQuickPreviousAvailable = store_profile_look_previous_get((int)$profile['id']) !== null;
}

// Editor-Meldungen erscheinen im offenen Editor, sonst oben auf der Seite.
$alerts = '';
$profileEditModal = '';
if ($notice) $alerts .= '<div class="alert alert-success" role="status">' . icon('check', 15) . ' ' . e($notice) . '</div>';
if ($error) $alerts .= '<div class="alert alert-error" role="alert">' . icon('alert', 15) . ' ' . e($error) . '</div>';

page_header([
    'title' => e($profile['username']) . ' – Profil | ' . APP_NAME,
    'css'   => ['assets/css/cosmetics.css'],
    'nav'   => 'profile',
    'js'    => array_values(array_filter([
        'assets/js/versus-picker.js',
        'assets/js/daily.js',
        ($isOwn ? 'assets/js/profile-preview.js' : null),
        ($isOwn ? 'assets/js/trophy-picker.js' : null),
        ($isOwn ? 'assets/js/profile-editor-tabs.js' : null),
        ($adminCanManage && $inventoryAdminGroups) ? 'assets/js/inventory-admin.js' : null,
    ])),
]);
?>

<main class="<?= e($profileClasses) ?>">
    <div class="container section">

        <?php if ($alerts !== '' && !$editOpen && $flashContext !== 'achievements' && !($flashContext === 'dashboard' && $dashboardOrderReady)): ?><?= $alerts ?><?php endif; ?>

        <?php if ($bannerClass !== ''): ?>
        <!-- Profil-Banner: eigener Bildstreifen über der Karte, getrennt vom Theme. -->
        <div class="profile-banner <?= e($bannerClass) ?>" role="img" aria-label="Profil-Banner: <?= e($bannerName) ?>">
            <span class="pb-art" aria-hidden="true"></span>
        </div>
        <?php endif; ?>

        <!-- Profil-Kopf -->
        <div class="card profile-card mb-3">
            <?php if ($decorClass !== ''): ?>
            <div class="profile-decor <?= e($decorClass) ?>" aria-hidden="true">
                <span class="pd-layer pd-scrim"></span>
                <span class="pd-layer pd-mid"></span>
                <span class="pd-layer pd-front"></span>
            </div>
            <?php endif; ?>
            <div class="profile-head">
                <?= avatar_html($profile, 88) ?>
                <div class="ph-info">
                    <span class="profile-kicker"><?= $isOwn ? 'Dein Profil' : 'Spielerprofil' ?></span>
                    <h1 class="flex items-center gap-1">
                        <span class="<?= e($nameEffect) ?>"><?= e($profile['username']) ?></span>
                        <?php if (!$isOwn): ?>
                        <span class="online-dot <?= is_online($profile['last_seen']) ? '' : 'offline' ?>" title="<?= is_online($profile['last_seen']) ? 'Online' : 'Offline · ' . time_ago($profile['last_seen']) ?>"></span>
                        <?php endif; ?>
                    </h1>
                    <?php if ($profileTitle !== ''): ?>
                    <span class="profile-title"><?= e($profileTitle) ?></span>
                    <?php endif; ?>
                    <?php if ($showcaseEquipped): ?>
                    <div class="profile-pin-row">
                        <a class="profile-pin" href="<?= e($showcaseGame ? game_url((string)$showcaseGame['game_key']) : url('games.php')) ?>">
                            <?= icon('target', 13) ?> <?= e($showcaseGame['name'] ?? 'Lieblingsspiel') ?>
                        </a>
                    </div>
                    <?php endif; ?>
                    <p class="ph-meta">
                        Level <?= (int)$lvl ?> ·
                        Rang <strong class="is-score">#<?= nf($rank) ?></strong> ·
                        Mitglied seit <?= date('d.m.Y', strtotime($profile['created_at'])) ?>
                        <?php if (!$isOwn): ?> · <?= is_online($profile['last_seen']) ? 'online' : 'zuletzt online ' . time_ago($profile['last_seen']) ?><?php endif; ?>
                        · <?= nf($profile['wins']) ?> S / <?= nf($profile['losses']) ?> N / <?= nf($profile['draws']) ?> U
                    </p>
                    <div class="progress mt-1" style="max-width:420px;">
                        <div class="bar" style="width:<?= $xpPct ?>%"></div>
                    </div>
                    <div class="text-muted mt-1" style="font-size:.83rem;"><?= nf($xpIn) ?> / <?= nf($xpNeed) ?> XP bis Level <?= $lvl + 1 ?></div>
                </div>
                <?php if ($isOwn): ?>
                <div class="profile-head-actions">
                    <a class="btn btn-primary" id="profile-edit-open" href="<?= url('profile.php?edit=1') ?>" aria-haspopup="dialog" aria-controls="profile-edit"><?= icon('pencil', 15) ?> Profil bearbeiten</a>
                    <a class="btn btn-ghost" href="<?= url('settings.php') ?>"><?= icon('settings', 15) ?> Einstellungen</a>
                </div>
                <?php endif; ?>
                <?php if (!$isOwn && $me): ?>
                <div id="friend-action-box">
                    <?php if ($relation === 'friends'): ?>
                        <button class="btn btn-success" disabled><?= icon('check', 15) ?> Freunde</button>
                        <button class="btn btn-primary" id="btn-challenge" data-versus-pick="<?= (int)$profile['id'] ?>" data-versus-name="<?= e($profile['username']) ?>" aria-haspopup="dialog" aria-controls="vs-picker"><?= icon('users', 15) ?> 1v1</button>
                    <?php elseif ($relation === 'outgoing'): ?>
                        <button class="btn btn-ghost" disabled>Anfrage gesendet</button>
                    <?php elseif ($relation === 'incoming'): ?>
                        <a class="btn btn-secondary" href="<?= url('friends.php') ?>">Anfrage beantworten <?= icon('arrow-right', 14) ?></a>
                    <?php else: ?>
                        <button class="btn btn-primary" id="btn-add-friend" data-uid="<?= (int)$profile['id'] ?>">+ Freund hinzufügen</button>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if ($trophyShowcase): ?>
                <section class="profile-trophies<?= $trophyStyleClass !== '' ? ' ' . e($trophyStyleClass) : '' ?>" aria-label="Trophäen-Vitrine">
                    <span class="profile-trophies-kicker"><?= icon('trophy', 12) ?> Trophäen-Vitrine</span>
                    <ol class="trophy-vitrine">
                        <?php foreach ($trophyShowcase as $trophy):
                            $trophyId = (int)$trophy['id'];
                            $trophyIcon = trim((string)($trophy['icon'] ?? ''));
                            $trophyUnlockedTs = strtotime((string)$trophy['unlocked_at']);
                            $trophyDate = $trophyUnlockedTs ? date('d.m.Y', $trophyUnlockedTs) : '';
                            $trophyRarityText = (string)($trophy['rarity_text'] ?? '');
                            $trophyMeta = (string)$trophy['description']
                                . ($trophyDate !== '' ? ' · Freigeschaltet am ' . $trophyDate : '')
                                . ($trophyRarityText !== '' ? ' · ' . $trophyRarityText : '');
                            $trophyLine = (string)$trophy['game_name']
                                . ($trophyDate !== '' ? ' · ' . $trophyDate : '');
                            $trophyHref = ($isOwn
                                ? url('achievements.php?erfolg=' . $trophyId)
                                : url('achievements.php?u=' . rawurlencode((string)$profile['username']) . '&erfolg=' . $trophyId))
                                . '#erfolg-' . $trophyId;
                        ?>
                        <li class="trophy-tile">
                            <a class="trophy-tile-link" href="<?= e($trophyHref) ?>" title="<?= e($trophyMeta) ?>">
                                <span class="trophy-emblem" aria-hidden="true"><?= achievement_icon($trophyIcon, 28) ?></span>
                                <span class="trophy-text">
                                    <strong class="trophy-name"><?= e((string)$trophy['name']) ?></strong>
                                    <span class="trophy-game"><?= e($trophyLine) ?></span>
                                    <?php if (!empty($trophy['rare'])): ?><span class="trophy-rare">Selten</span><?php endif; ?>
                                    <span class="sr-only"><?= e((string)$trophy['description']) ?></span>
                                    <?php if ($trophyRarityText !== ''): ?><span class="sr-only"><?= e($trophyRarityText . ' haben diesen Erfolg.') ?></span><?php endif; ?>
                                </span>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                </section>
                <?php endif; ?>
            </div>
            <?php if ($isOwn && $profileQuickReady): ?>
            <div class="profile-looks-bar" id="profile-looks" role="group" aria-label="Schnellwechsel der Looks">
                <span class="profile-looks-label"><?= icon('refresh', 12) ?> Schnellwechsel</span>
                <div class="profile-looks-group" role="group" aria-label="Gespeicherte Looks">
                    <?php foreach ($profileQuickSlots as $quickKey => $quickDef):
                        $quickSaved = $profileQuickLooks[$quickKey] ?? null;
                        $quickIsActive = $quickSaved !== null && $profileQuickActive === $quickKey;
                        $quickLabel = (string)$quickDef['label'];
                    ?>
                    <?php if ($quickSaved !== null): ?>
                    <form method="post" action="<?= url('profile.php') ?>" class="profile-looks-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="profile_look_quick_apply">
                        <input type="hidden" name="look" value="<?= e($quickKey) ?>">
                        <button type="submit" class="btn btn-sm <?= $quickIsActive ? 'btn-primary' : 'btn-secondary' ?> profile-quick-look" data-quick-look="<?= e($quickKey) ?>" aria-pressed="<?= $quickIsActive ? 'true' : 'false' ?>" title="<?= e($quickIsActive ? $quickLabel . ' ist aktuell aktiv' : $quickLabel . ' anwenden') ?>"><?= icon((string)$quickDef['icon'], 13) ?> <?= e($quickLabel) ?></button>
                    </form>
                    <?php else: ?>
                    <button type="button" class="btn btn-sm btn-ghost profile-quick-look" data-quick-look="<?= e($quickKey) ?>" aria-pressed="false" disabled aria-label="<?= e($quickLabel . ': noch nicht gespeichert') ?>" title="Noch nicht gespeichert"><?= icon((string)$quickDef['icon'], 13) ?> <?= e($quickLabel) ?></button>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <form method="post" action="<?= url('profile.php') ?>" class="profile-looks-form profile-looks-undo">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="profile_look_previous">
                    <button type="submit" class="btn btn-sm btn-ghost" data-quick-look="previous"<?= $profileQuickPreviousAvailable ? '' : ' disabled' ?> title="<?= $profileQuickPreviousAvailable ? 'Zum vorherigen Look zurückwechseln' : 'Noch kein vorheriger Look vorhanden' ?>"><?= icon('arrow-left', 13) ?> Vorheriger Look</button>
                </form>
                <?php if ($profileQuickLooks === []): ?>
                <a class="profile-looks-save-link" href="<?= e(url('profile.php?edit=1&tab=look#look-slots')) ?>">Looks im Editor speichern</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($isOwn): ?>
        <?php $dashboardCardDefs = dashboard_card_definitions(); ?>
        <div class="dashboard-board" id="dashboard">
            <?php if ($dashboardOrderReady): ?>
            <details class="dashboard-order" id="dashboard-order"<?= $dashboardOrderOpen ? ' open' : '' ?>>
                <summary class="dashboard-order-summary">
                    <span class="dashboard-order-title"><?= icon('grid', 14) ?> Dein Dashboard</span>
                    <span class="dashboard-order-toggle">
                        <span class="dashboard-order-toggle-open">Karten anordnen</span>
                        <span class="dashboard-order-toggle-close">Fertig</span>
                        <?= icon('chevron-down', 15, 'dashboard-order-caret') ?>
                    </span>
                </summary>
                <div class="dashboard-order-body">
                    <p class="dashboard-order-hint">Lege fest, welche Karte oben steht. Die Reihenfolge gilt nur für dein Profil.</p>
                    <?php if ($flashContext === 'dashboard' && $alerts !== ''): ?><div class="dashboard-order-alert"><?= $alerts ?></div><?php endif; ?>
                    <ol class="dashboard-order-list">
                        <?php foreach ($dashboardOrder as $position => $cardKey):
                            $cardDef = $dashboardCardDefs[$cardKey] ?? ['label' => $cardKey, 'icon' => 'grid'];
                            $isFirst = $position === 0;
                            $isLast = $position === count($dashboardOrder) - 1;
                            $rowFocus = $flashContext === 'dashboard' && $flashCard === $cardKey;
                            $focusChoice = '';
                            if ($rowFocus) {
                                if ($flashDir === 'up' && !$isFirst) $focusChoice = 'up';
                                elseif ($flashDir === 'down' && !$isLast) $focusChoice = 'down';
                                elseif (!$isFirst) $focusChoice = 'up';
                                elseif (!$isLast) $focusChoice = 'down';
                            }
                        ?>
                        <li class="dashboard-order-row" data-card="<?= e($cardKey) ?>">
                            <span class="dashboard-order-icon" aria-hidden="true"><?= icon((string)$cardDef['icon'], 14) ?></span>
                            <span class="dashboard-order-name"><?= e((string)$cardDef['label']) ?></span>
                            <span class="dashboard-order-pos" aria-hidden="true"><?= $position + 1 ?>/<?= count($dashboardOrder) ?></span>
                            <?php foreach ([['dir' => 'up', 'title' => 'Nach oben', 'aria' => 'nach oben'], ['dir' => 'down', 'title' => 'Nach unten', 'aria' => 'nach unten']] as $move):
                                $moveDir = $move['dir'];
                                $moveDisabled = ($moveDir === 'up' && $isFirst) || ($moveDir === 'down' && $isLast);
                            ?>
                            <form method="post" action="<?= url('profile.php') ?>" class="dashboard-order-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="dashboard_order">
                                <input type="hidden" name="card" value="<?= e($cardKey) ?>">
                                <input type="hidden" name="dir" value="<?= e($moveDir) ?>">
                                <button type="submit" class="btn btn-ghost btn-sm dashboard-order-btn" aria-label="<?= e((string)$cardDef['label'] . ' ' . $move['aria']) ?>" title="<?= e($move['title']) ?>"<?= $moveDisabled ? ' disabled' : '' ?><?= $focusChoice === $moveDir ? ' autofocus' : '' ?>><?= icon('arrow-right', 14, 'dashboard-order-arrow is-' . $moveDir) ?></button>
                            </form>
                            <?php endforeach; ?>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                </div>
            </details>
            <?php endif; ?>
            <div class="dashboard-cards">
                <?php foreach ($dashboardOrder as $cardKey): ?>
                <?php if ($cardKey === 'daily' && $dailyItems): ?>
                <section class="card daily-card mb-3" id="dashboard-daily">
                    <div class="card-head">
                        <div>
                            <h2>Tägliche Challenges</h2>
                            <p class="card-sub">Ein Versuch pro Tag, Wertung nach dem letzten Level.</p>
                        </div>
                        <div class="daily-meta">
                            <span class="daily-chip"><?= icon('flame', 13) ?> <strong><?= nf($dailyStreak['current']) ?></strong> Tage Serie</span>
                            <span class="daily-chip"><?= icon('clock', 13) ?> Endet in <strong data-countdown data-ends-in="<?= $dailyEndsIn ?>"><?= e(format_remaining((int)$dailyEndsIn)) ?></strong></span>
                        </div>
                    </div>
                    <div class="daily-list">
                        <?php foreach ($dailyItems as $d): ?>
                        <div class="daily-item">
                            <span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$d['cover_key']) ?></span>
                            <div class="daily-info">
                                <strong><?= e($d['label']) ?> <span class="badge badge-<?= e($d['difficulty']) ?>"><?= e(difficulty_label($d['difficulty'])) ?></span></strong>
                                <span>
                                    <?php if ($d['finished']): ?>
                                        Gewertet<?= $d['rank'] ? ' · Rang #' . nf($d['rank']) : '' ?><?= $d['assisted'] ? ' · Tipp-Hilfe' : '' ?>
                                        <?php if ($d['result_text'] !== null): ?>
                                            · <?= e($d['result_text']) ?>
                                        <?php else: ?>
                                            · <?= e($d['score_text']) ?> <?= e($d['score_label']) ?> · <?= nf($d['points']) ?> Punkte
                                        <?php endif; ?>
                                    <?php elseif ($d['locked']): ?>
                                        Premium-Spiel – zum Spielen freischalten
                                    <?php elseif ($d['started']): ?>
                                        Versuch läuft – heute nicht neu startbar
                                    <?php else: ?>
                                        Noch offen – <?= $d['levels'] > 0 ? (int)$d['levels'] . ' Level, Wertung automatisch' : 'jetzt deinen Versuch starten' ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="daily-result">
                                <?php if ($d['locked']): ?>
                                    <span class="badge badge-ach"><?= icon('lock', 11) ?> Premium<?= $d['unlock_price'] > 0 ? ' · ' . nf($d['unlock_price']) . ' Punkte' : '' ?></span>
                                    <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Freischalten</a>
                                <?php elseif ($d['finished']): ?>
                                    <span class="daily-score"><?= e($d['result_text'] ?? $d['score_text']) ?></span>
                                    <a class="btn btn-ghost btn-sm" href="<?= url('daily.php?game=' . urlencode($d['key'])) ?>">Rangliste</a>
                                <?php elseif ($d['started']): ?>
                                    <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Fortsetzen <?= icon('play', 12) ?></a>
                                <?php else: ?>
                                    <a class="btn btn-primary btn-sm" href="<?= e($d['url']) ?>?daily=1">Spielen <?= icon('play', 12) ?></a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <a class="daily-more" href="<?= url('daily.php') ?>">Zur Tagesrangliste <?= icon('arrow-right', 13) ?></a>
                </section>
                <?php elseif ($cardKey === 'quests' && $quests): ?>
                <section class="card quest-card mb-3" id="quests">
                    <?php if ($questFlash): ?>
                    <div class="alert alert-success"><?= icon('check', 15) ?> Quest „<?= e($questFlash['title']) ?>“ abgeholt: +<?= nf($questFlash['points']) ?> Punkte, +<?= nf($questFlash['xp']) ?> XP.</div>
                    <?php endif; ?>
                    <?php if ($questError): ?>
                    <div class="alert alert-danger"><?= e($questError) ?></div>
                    <?php endif; ?>
                    <div class="card-head">
                        <div>
                            <h2>Quests</h2>
                            <p class="card-sub">Dein Login-Geschenk plus drei wechselnde Ziele am Tag, vier wechselnde Ziele in der Woche.</p>
                        </div>
                        <div class="quest-meta">
                            <span class="daily-chip"><?= icon('check', 12) ?> <strong><?= $quests['daily_done'] ?>/<?= count($quests['daily']) ?></strong> heute</span>
                            <span class="daily-chip"><?= icon('calendar', 12) ?> <strong><?= $quests['weekly_done'] ?>/<?= count($quests['weekly']) ?></strong> diese Woche</span>
                        </div>
                    </div>

                    <?php foreach ([['Heute', $quests['daily'], $quests['day_ends_in']], ['Diese Woche', $quests['weekly'], $quests['week_ends_in']]] as [$questGroup, $questItems, $questEndsIn]): ?>
                    <h3 class="quest-group"><?= e($questGroup) ?> <span>· endet in <?= e(format_remaining((int)$questEndsIn)) ?></span></h3>
                    <?php foreach ($questItems as $q): ?>
                    <?php $isLoginGift = $q['key'] === 'd_login'; ?>
                    <div class="quest-item<?= $q['done'] ? ' is-done' : '' ?><?= $isLoginGift ? ' is-gift' : '' ?>">
                        <span class="quest-icon"><?= icon($isLoginGift ? 'coin' : 'target', 15) ?></span>
                        <div class="quest-info">
                            <strong><?= e($q['title']) ?></strong>
                            <span><?= e($q['desc']) ?></span>
                            <?php if (!$isLoginGift): ?>
                                <div class="progress quest-bar"><div class="bar" style="width:<?= (int)$q['pct'] ?>%"></div></div>
                            <?php endif; ?>
                        </div>
                        <div class="quest-side">
                            <?php if ($isLoginGift): ?>
                                <?php if ($q['claimed']): ?>
                                    <span class="quest-done"><?= icon('check', 12) ?> Abgeholt</span>
                                <?php else: ?>
                                    <form method="post" action="<?= url('dashboard.php') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="claim_quest">
                                        <input type="hidden" name="quest" value="<?= e($q['key']) ?>">
                                        <button type="submit" class="btn btn-primary btn-sm">Abholen</button>
                                    </form>
                                    <span class="quest-reward">+<?= nf($q['xp']) ?> XP · +<?= nf($q['points']) ?> P</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="quest-count"><?= nf($q['progress']) ?> / <?= nf($q['target']) ?></span>
                                <?php if ($q['claimed']): ?>
                                    <span class="quest-done"><?= icon('check', 12) ?> Abgeholt</span>
                                <?php elseif ($q['done']): ?>
                                    <form method="post" action="<?= url('dashboard.php') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="claim_quest">
                                        <input type="hidden" name="quest" value="<?= e($q['key']) ?>">
                                        <button type="submit" class="btn btn-primary btn-sm">Abholen</button>
                                    </form>
                                <?php else: ?>
                                    <span class="quest-reward">+<?= nf($q['xp']) ?> XP · +<?= nf($q['points']) ?> P</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endforeach; ?>
                </section>
                <?php elseif ($cardKey === 'favorites'): ?>
                <section class="card dashboard-favorites mb-3" id="dashboard-favorites" aria-labelledby="dashboard-favorites-title">
                    <div class="card-head">
                        <div>
                            <h2 id="dashboard-favorites-title">Lieblingsspiele</h2>
                            <p class="card-sub">Deine meistgespielten Spiele. Mit ausgerüstetem Pin steht dein Lieblingsspiel oben.</p>
                        </div>
                        <a class="card-link" href="<?= url('games.php') ?>">Zur Spiele-Bibliothek <?= icon('arrow-right', 13) ?></a>
                    </div>
                    <?php if ($dashboardFavorites): ?>
                    <div class="dashboard-favorites-list">
                        <?php foreach ($dashboardFavorites as $favGame): ?>
                        <div class="dashboard-favorite<?= !empty($favGame['favorite']) ? ' is-favorite' : '' ?>">
                            <span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$favGame['cover_key']) ?></span>
                            <div class="dashboard-favorite-main">
                                <div class="dashboard-favorite-title">
                                    <a href="<?= e(game_url((string)$favGame['game_key'])) ?>"><strong><?= e((string)$favGame['name']) ?></strong></a>
                                    <?php if (!empty($favGame['favorite'])): ?><span class="badge badge-ach"><?= icon('star', 11) ?> Lieblingsspiel</span><?php endif; ?>
                                </div>
                                <span class="dashboard-favorite-meta"><?= (int)$favGame['rounds'] === 1 ? '1 Runde' : nf((int)$favGame['rounds']) . ' Runden' ?> gespielt</span>
                            </div>
                            <a class="btn btn-secondary btn-sm" href="<?= e(game_url((string)$favGame['game_key'])) ?>">Spielen <?= icon('play', 12) ?></a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Lieblingsspiele. Starte eine Runde – danach erscheint das Spiel hier.</p>
                    <?php endif; ?>
                </section>
                <?php elseif ($cardKey === 'friends'): ?>
                <section class="card dashboard-friends mb-3" id="dashboard-friends" aria-labelledby="dashboard-friends-title">
                    <div class="card-head">
                        <div>
                            <h2 id="dashboard-friends-title">Freunde</h2>
                            <p class="card-sub"><?= $dashboardFriends['total'] > 0 ? nf($dashboardFriends['total']) . ' ' . ($dashboardFriends['total'] === 1 ? 'Freund' : 'Freunde') . ' · Online zuerst' : 'Deine bestätigten Freunde auf einen Blick.' ?></p>
                        </div>
                        <a class="card-link" href="<?= url('friends.php') ?>">Freunde verwalten <?= icon('arrow-right', 13) ?></a>
                    </div>
                    <?php if ($dashboardFriends['incoming'] > 0): ?>
                    <p class="dashboard-friends-inbox"><?= icon('mail', 14) ?> <strong><?= nf($dashboardFriends['incoming']) ?></strong> <?= $dashboardFriends['incoming'] === 1 ? 'offene Anfrage' : 'offene Anfragen' ?> – <a href="<?= url('friends.php') ?>">jetzt beantworten</a></p>
                    <?php endif; ?>
                    <?php if ($dashboardFriends['friends']): ?>
                    <ul class="dashboard-friends-list">
                        <?php foreach ($dashboardFriends['friends'] as $friend):
                            $friendOnline = is_online($friend['last_seen'] ?? null);
                            $friendHref = url('profile.php?u=' . rawurlencode((string)$friend['username']));
                            $friendStatus = $friendOnline ? 'online' : 'zuletzt ' . time_ago($friend['last_seen'] ?? null);
                        ?>
                        <li class="dashboard-friend">
                            <span class="online-dot<?= $friendOnline ? '' : ' offline' ?>" title="<?= $friendOnline ? 'Online' : 'Offline' ?>"></span>
                            <a class="dashboard-friend-avatar" href="<?= e($friendHref) ?>" aria-label="Profil von @<?= e((string)$friend['username']) ?>"><?= avatar_html($friend, 34) ?></a>
                            <span class="dashboard-friend-main">
                                <span class="dashboard-friend-name-line">
                                    <a class="dashboard-friend-name" href="<?= e($friendHref) ?>"><?= store_user_name_html($friend) ?></a>
                                    <?= store_user_title_html($friend) ?>
                                </span>
                                <span class="dashboard-friend-meta">Lv. <?= (int)$friend['level'] ?> · <?= nf((int)$friend['total_points']) ?> Punkte · <?= e($friendStatus) ?></span>
                            </span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Freunde. <a href="<?= url('friends.php') ?>">Spieler suchen und anfragen</a>.</p>
                    <?php endif; ?>
                </section>
                <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <section class="scoreline profile-scoreline" aria-label="Profilstatistiken">
            <div class="scoreline-item">
                <span class="scoreline-value"><?= nf($profile['total_points']) ?></span>
                <span class="scoreline-label">Punkte</span>
            </div>
            <div class="scoreline-item">
                <span class="scoreline-value"><?= nf(max(0, (int)$profile['total_points'] - (int)$profile['points_spent'])) ?></span>
                <span class="scoreline-label">Verfügbar</span>
            </div>
            <div class="scoreline-item">
                <span class="scoreline-value"><?= nf($profile['games_played']) ?></span>
                <span class="scoreline-label">Partien</span>
            </div>
            <div class="scoreline-item">
                <span class="scoreline-value"><?= nf($profile['wins']) ?></span>
                <span class="scoreline-label">Siege</span>
            </div>
            <div class="scoreline-item">
                <span class="scoreline-value"><?= count($unlockedMap) ?><span class="scoreline-sep">/</span><?= count($allAch) ?></span>
                <span class="scoreline-label">Erfolge</span>
            </div>
        </section>

        <div class="profile-week">
            <div class="profile-week-info">
                <span class="profile-week-kicker"><?= icon('calendar', 12) ?> 7-Tage-Rangliste</span>
                <span class="profile-week-line">
                    <?php if ($weekRank !== null): ?>
                    <strong class="profile-week-rank">#<?= nf($weekRank['rank']) ?></strong>
                    <span class="profile-week-points"><?= nf($weekRank['points']) ?> Punkte in den letzten 7 Tagen</span>
                    <?php else: ?>
                    <strong class="profile-week-rank">–</strong>
                    <span class="profile-week-points">Noch keine Punkte in den letzten 7 Tagen</span>
                    <?php endif; ?>
                </span>
            </div>
            <a class="btn btn-ghost btn-sm" href="<?= url('leaderboard.php?board=week') ?>">Zur 7-Tage-Rangliste <?= icon('arrow-right', 13) ?></a>
        </div>

        <?php if ($isOwn): ?>
        <p style="text-align:right; margin:-.4rem 0 1rem;">
            <a class="text-muted" style="font-size:.78rem;" href="<?= url('points.php') ?>">Punkteverlauf ansehen →</a>
        </p>
        <?= points_cap_card((int)$profile['id']) ?>
        <?php endif; ?>

        <?php if ($isOwn && $inventorySnapshot !== null): ?>
        <details class="card profile-inventory profile-inventory-own mb-3" id="mein-inventar">
            <summary class="profile-inventory-summary">
                <span class="inventory-group-icon profile-inventory-summary-icon" aria-hidden="true"><?= icon('spark', 15) ?></span>
                <h2 id="mein-inventar-title">Mein Inventar</h2>
                <span class="profile-inventory-meta">
                    <span class="badge badge-cat"><?= nf((int)$inventorySnapshot['count']) ?> Artikel</span>
                    <span class="badge badge-<?= $inventoryVisibility === 'all' ? 'easy' : 'hard' ?>">
                        <?= icon($inventoryVisibility === 'all' ? 'users' : 'lock', 12) ?>
                        Sichtbar für: <?= $inventoryVisibility === 'all' ? 'Alle' : 'Nur Freunde' ?>
                    </span>
                    <span class="profile-inventory-toggle" aria-hidden="true">
                        <span class="profile-inventory-toggle-open">Anzeigen</span>
                        <span class="profile-inventory-toggle-close">Ausblenden</span>
                        <?= icon('chevron-down', 15, 'profile-inventory-caret') ?>
                    </span>
                </span>
            </summary>
            <div class="profile-inventory-body">
                <p class="card-sub profile-inventory-intro">Deine gesammelten Artikel im Überblick. Ausrüsten kannst du sie im Profil-Editor.</p>
                <div class="inventory-visibility-row">
                    <span class="inventory-visibility-label">Sichtbarkeit für andere Profile</span>
                    <a class="card-link" href="<?= url('settings.php#inventar-sichtbarkeit') ?>">Sichtbarkeit ändern <?= icon('arrow-right', 13) ?></a>
                </div>
                <?php if ($inventorySnapshot['groups']): ?>
                <div class="inventory-own-groups">
                    <?php foreach ($inventorySnapshot['groups'] as $group): ?>
                    <div class="inventory-own-group">
                        <h3 class="inventory-own-title">
                            <span class="inventory-group-icon" aria-hidden="true"><?= $group['game_key'] !== '' ? game_art((string)$group['cover_key']) : icon('spark', 15) ?></span>
                            <span><?= e((string)$group['title']) ?></span>
                            <span class="inventory-count"><?= count($group['items']) ?></span>
                        </h3>
                        <ul class="inventory-own-list">
                            <?php foreach ($group['items'] as $entry): ?>
                            <li class="inventory-own-item">
                                <span class="inventory-own-name"><?= e((string)$entry['name']) ?></span>
                                <span class="inventory-context"><?= e((string)$entry['context']) ?></span>
                                <?php if (!empty($entry['equipped'])): ?><span class="pe-state"><?= icon('check', 11) ?> Ausgerüstet</span><?php endif; ?>
                                <?php if (!empty($entry['earned'])): ?><span class="badge badge-ach">Verdient</span><?php endif; ?>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <p class="text-muted mb-0">Noch keine Kosmetik im Inventar. Im Shop und über Erfolge kommen neue Artikel dazu.</p>
                <?php endif; ?>
            </div>
        </details>
        <?php endif; ?>

        <?php if ($showWelcome): ?>
        <div class="alert alert-success"><?= icon('check', 15) ?> Willkommen bei <?= e(APP_NAME) ?>, <?= e($profile['username']) ?>. Starte dein erstes Spiel und sammle Punkte.</div>
        <?php endif; ?>

        <?php $playtimeHasData = (int)($playtime['rounds'] ?? 0) > 0; ?>
        <?php if ($playtimeHasData || $isOwn): ?>
        <section class="card playtime-card mb-3" aria-labelledby="playtime-title">
            <div class="card-head">
                <div>
                    <h2 id="playtime-title">Spielzeit</h2>
                    <p class="card-sub">Von Rundenstart bis Wertung; abgebrochene Runden zählen nicht. Pro Runde höchstens vier Stunden.</p>
                </div>
            </div>

            <?php if (!$playtimeHasData): ?>
            <p class="playtime-empty">Noch keine gewertete Runde. Starte ein Spiel – danach erscheint hier deine Spielzeit.</p>
            <?php else: ?>
            <div class="playtime-metrics">
                <div class="playtime-metric">
                    <span class="playtime-value"><?= e(format_playtime((int)$playtime['seconds'])) ?></span>
                    <span class="playtime-label">Gesamtzeit</span>
                </div>
                <div class="playtime-metric">
                    <span class="playtime-value"><?= nf((int)$playtime['rounds']) ?></span>
                    <span class="playtime-label">Gewertete Runden</span>
                </div>
                <div class="playtime-metric">
                    <span class="playtime-value"><?= e(format_time((int)$playtime['avg_seconds'])) ?></span>
                    <span class="playtime-label" title="Minuten und Sekunden">Ø Runde</span>
                </div>
                <div class="playtime-metric">
                    <span class="playtime-value"><?= e(format_points_per_minute($playtime['points_per_minute'])) ?></span>
                    <span class="playtime-label">Punkte/Minute</span>
                </div>
            </div>

            <?php if (!empty($playtime['games'])): ?>
            <h3 class="playtime-games-title">Meiste Zeit</h3>
            <div class="table-scroll">
                <table class="lb-table playtime-table">
                    <caption class="sr-only">Meiste Zeit pro Spiel</caption>
                    <thead>
                        <tr>
                            <th scope="col">Spiel</th>
                            <th scope="col" class="cell-num">Zeit</th>
                            <th scope="col" class="cell-num">Runden</th>
                            <th scope="col" class="cell-num"><abbr title="Punkte pro Minute">Punkte/Min.</abbr></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($playtime['games'] as $played): ?>
                        <tr>
                            <td>
                                <span class="playtime-game">
                                    <span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$played['cover_key']) ?></span>
                                    <span class="playtime-game-copy">
                                        <strong><?= e((string)$played['name']) ?></strong>
                                        <span class="playtime-game-sub"><?= nf((int)$played['rounds']) ?> <?= (int)$played['rounds'] === 1 ? 'Runde' : 'Runden' ?></span>
                                    </span>
                                </span>
                            </td>
                            <td class="cell-num"><?= e(format_playtime((int)$played['seconds'])) ?></td>
                            <td class="cell-num"><?= nf((int)$played['rounds']) ?></td>
                            <td class="cell-num"><?= e(format_points_per_minute($played['points_per_minute'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if ($isOwn && $saves): ?>
        <section class="card mb-3">
            <div class="card-head">
                <h2>Spielstände</h2>
            </div>
            <?php foreach ($saves as $s): ?>
            <div class="rail-save">
                <span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$s['game_key']) ?></span>
                <div>
                    <strong><?= e($s['name']) ?></strong>
                    <span><?= time_ago($s['updated_at']) ?></span>
                </div>
                <a class="btn btn-secondary btn-sm" href="<?= game_url($s['game_key']) ?>">Fortsetzen</a>
            </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <!-- Schach-Elo -->
        <?php $chessElo = chess_ratings_public((int)$profile['id']); ?>
        <div class="card mb-3">
            <div class="card-head">
                <div><h2>Schach-Elo</h2><p class="card-sub">Bullet · Blitz · Schnellschach</p></div>
                <a class="card-link" href="<?= url('games/chess/') ?>">Zum Schach <?= icon('arrow-right', 13) ?></a>
            </div>
            <div class="chess-elo-row">
                <?php foreach ([['bullet', 'Bullet'], ['blitz', 'Blitz'], ['rapid', 'Schnellschach']] as [$eloKey, $eloLabel]): ?>
                <div class="chess-elo-item">
                    <span><?= e($eloLabel) ?></span>
                    <strong><?= $chessElo['provisional'] ? '–' : (int)$chessElo[$eloKey] ?></strong>
                    <small><?= (int)$chessElo['games'][$eloKey] === 1 ? '1 Partie' : (int)$chessElo['games'][$eloKey] . ' Partien' ?></small>
                </div>
                <?php endforeach; ?>
                <div class="chess-elo-item total">
                    <span>Gesamt</span>
                    <strong><?= $chessElo['provisional'] ? '–' : (int)$chessElo['overall'] ?></strong>
                    <small>Durchschnitt</small>
                </div>
            </div>
        </div>

        <?php if (!$isOwn): ?>
        <?php if ($inventoryVisible && $inventorySnapshot !== null): ?>
        <section class="card profile-inventory mb-3" id="kosmetik">
            <div class="card-head">
                <div>
                    <h2>Kosmetik &amp; Inventar</h2>
                    <p class="card-sub">Was <?= e($profile['username']) ?> gerade trägt und was im Inventar liegt.</p>
                </div>
                <div class="profile-inventory-meta">
                    <span class="badge badge-cat"><?= nf((int)$inventorySnapshot['count']) ?> Artikel</span>
                    <?php if ($adminCanManage): ?>
                    <span class="badge badge-<?= $inventoryVisibility === 'all' ? 'easy' : 'hard' ?>">
                        <?= $inventoryVisibility === 'all' ? 'Sichtbar für alle' : 'Nur Freunde' ?>
                    </span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (is_array($inventoryFlash)): ?>
            <div class="alert alert-<?= ($inventoryFlash['type'] ?? '') === 'success' ? 'success' : 'error' ?>">
                <?= icon(($inventoryFlash['type'] ?? '') === 'success' ? 'check' : 'alert', 15) ?>
                <?= e((string)($inventoryFlash['message'] ?? '')) ?>
                <?php if (($inventoryFlash['type'] ?? '') === 'success' && !empty($inventoryFlash['undo_log'])): ?>
                <form method="post" action="<?= url('profile.php?u=' . urlencode((string)$profile['username'])) ?>" style="display:inline-flex; margin-left:8px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="admin_inventory_restore">
                    <input type="hidden" name="log" value="<?= (int)$inventoryFlash['undo_log'] ?>">
                    <input type="hidden" name="inventory_q" value="<?= e($inventoryAdminSearch) ?>">
                    <button type="submit" class="btn btn-ghost btn-sm"><?= icon('refresh', 12) ?> Rückgängig</button>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($adminCanManage): ?>
            <details class="inventory-admin"<?= is_array($inventoryFlash) ? ' open' : '' ?>>
                <summary><?= icon('settings', 14) ?> Admin: Inventar verwalten</summary>
                <p class="text-muted inventory-admin-note">
                    Hinzufügen schaltet den Artikel frei, ohne ihn auszurüsten. Entfernen nimmt ihn aus dem Inventar
                    und legt ihn ab. Jede Änderung steht im
                    <a href="<?= url('admin/users.php#admin-actions') ?>">Admin-Protokoll</a>.
                </p>
                <?php if ($inventoryAdminGroups): ?>
                <form method="post" action="<?= url('profile.php?u=' . urlencode((string)$profile['username'])) ?>" class="inventory-admin-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="admin_inventory_add">
                    <input type="hidden" name="inventory_q" id="inventory-add-query" value="<?= e($inventoryAdminSearch) ?>">
                    <div class="inventory-admin-field">
                        <label for="inventory-add-search">Artikel suchen</label>
                        <input class="input" type="search" id="inventory-add-search" value="<?= e($inventoryAdminSearch) ?>" placeholder="Name oder Bereich …"
                               autocomplete="off" aria-controls="inventory-add-item">
                    </div>
                    <div class="inventory-admin-field">
                        <label for="inventory-add-item">Artikel hinzufügen</label>
                        <select class="input" id="inventory-add-item" name="item" required>
                            <option value="">Bitte wählen …</option>
                            <?php foreach ($inventoryAdminGroups as $group): ?>
                            <optgroup label="<?= e((string)$group['title']) ?>">
                                <?php foreach ($group['items'] as $catalogKey => $optionLabel): ?>
                                <option value="<?= e((string)$catalogKey) ?>"><?= e((string)$optionLabel) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Hinzufügen</button>
                </form>
                <p class="text-muted inventory-admin-empty" id="inventory-admin-empty" role="status" aria-live="polite"></p>
                <?php else: ?>
                <p class="text-muted">Alle Kosmetik-Artikel sind bereits im Inventar.</p>
                <?php endif; ?>
            </details>
            <?php endif; ?>

            <h3 class="inventory-subtitle">Aktuell ausgerüstet</h3>
            <?php if ($inventorySnapshot['equipped_items']): ?>
            <div class="pe-grid inventory-equipped">
                <?php foreach ($inventorySnapshot['equipped_items'] as $entry):
                    $equippedTs = !empty($entry['acquired_at']) ? strtotime((string)$entry['acquired_at']) : false;
                    $equippedDate = $equippedTs !== false ? date('d.m.Y', $equippedTs) : '';
                ?>
                <div class="pe-tile is-active">
                    <span class="pe-preview"><?= $entry['item'] !== null ? store_cosmetic_preview($entry['item']) : icon('spark', 26) ?></span>
                    <span class="pe-name"><?= e((string)$entry['name']) ?></span>
                    <span class="inventory-context"><?= e((string)$entry['context']) ?></span>
                    <?php if ($equippedDate !== ''): ?><span class="inventory-date">Seit <?= e($equippedDate) ?></span><?php endif; ?>
                    <span class="pe-state"><?= icon('check', 11) ?> Ausgerüstet</span>
                    <?php if ($adminCanManage): ?>
                    <form method="post" action="<?= url('profile.php?u=' . urlencode((string)$profile['username'])) ?>" class="inventory-remove-form" data-confirm="<?= e('Artikel „' . (string)$entry['name'] . '“ wirklich aus dem Inventar entfernen?') ?>" onsubmit="return confirm(this.dataset.confirm);">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="admin_inventory_remove">
                        <input type="hidden" name="item" value="<?= e((string)$entry['key']) ?>">
                        <input type="hidden" name="inventory_q" value="<?= e($inventoryAdminSearch) ?>">
                        <button type="submit" class="btn btn-ghost btn-sm" aria-label="<?= e((string)$entry['name']) ?> entfernen (Aktuell ausgerüstet)">Entfernen</button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <p class="text-muted">Keine Kosmetik ausgerüstet – Standard-Look.</p>
            <?php endif; ?>

            <h3 class="inventory-subtitle">Inventar <span class="inventory-count"><?= nf((int)$inventorySnapshot['count']) ?></span></h3>
            <?php if ($inventorySnapshot['groups']): ?>
            <div class="inventory-groups">
                <?php foreach ($inventorySnapshot['groups'] as $group): ?>
                <details class="inventory-group">
                    <summary>
                        <span class="inventory-group-icon" aria-hidden="true"><?= $group['game_key'] !== '' ? game_art((string)$group['cover_key']) : icon('spark', 16) ?></span>
                        <span class="inventory-group-name"><?= e((string)$group['title']) ?></span>
                        <span class="inventory-group-count"><?= count($group['items']) ?></span>
                        <span class="inventory-group-caret" aria-hidden="true">▾</span>
                    </summary>
                    <div class="pe-grid inventory-grid">
                        <?php foreach ($group['items'] as $entry):
                            $acquiredTs = !empty($entry['acquired_at']) ? strtotime((string)$entry['acquired_at']) : false;
                            $acquiredLabel = $acquiredTs !== false ? date('d.m.Y', $acquiredTs) : '';
                        ?>
                        <div class="pe-tile<?= !empty($entry['equipped']) ? ' is-active' : '' ?>" title="<?= e($acquiredLabel !== '' ? 'Im Inventar seit ' . $acquiredLabel : 'Im Inventar') ?>">
                            <span class="pe-preview"><?= $entry['item'] !== null ? store_cosmetic_preview($entry['item']) : icon('spark', 26) ?></span>
                            <span class="pe-name"><?= e((string)$entry['name']) ?></span>
                            <span class="inventory-context"><?= e((string)$entry['context']) ?></span>
                            <?php if ($acquiredLabel !== ''): ?><span class="inventory-date">Seit <?= e($acquiredLabel) ?></span><?php endif; ?>
                            <span class="inventory-badges">
                                <?php if (!empty($entry['equipped'])): ?><span class="pe-state"><?= icon('check', 11) ?> Ausgerüstet</span><?php endif; ?>
                                <?php if (!empty($entry['earned'])): ?><span class="badge badge-ach">Verdient</span><?php elseif ((int)$entry['price_paid'] > 0): ?><span class="badge badge-cat">Gekauft</span><?php endif; ?>
                            </span>
                            <?php if ($adminCanManage): ?>
                            <form method="post" action="<?= url('profile.php?u=' . urlencode((string)$profile['username'])) ?>" class="inventory-remove-form" data-confirm="<?= e('Artikel „' . (string)$entry['name'] . '“ wirklich aus dem Inventar entfernen?') ?>" onsubmit="return confirm(this.dataset.confirm);">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="admin_inventory_remove">
                                <input type="hidden" name="item" value="<?= e((string)$entry['key']) ?>">
                                <input type="hidden" name="inventory_q" value="<?= e($inventoryAdminSearch) ?>">
                                <button type="submit" class="btn btn-ghost btn-sm" aria-label="<?= e((string)$entry['name']) ?> entfernen (Inventarliste)">Entfernen</button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <p class="text-muted">Noch keine Kosmetik im Inventar.</p>
            <?php endif; ?>
        </section>
        <?php elseif (!$inventoryVisible): ?>
        <section class="card profile-inventory profile-inventory-hidden mb-3" id="kosmetik">
            <p class="text-muted mb-0"><?= icon('lock', 14) ?> <strong><?= e($profile['username']) ?></strong> zeigt das Kosmetik-Inventar nur Freunden.</p>
        </section>
        <?php endif; ?>
        <?php endif; ?>

        <div class="profile-grid">
            <div class="profile-main">
                <!-- Bestleistungen -->
                <div class="card mb-3">
                    <div class="card-head"><h2>Persönliche Bestleistungen</h2></div>
                    <?php if ($bests): ?>
                    <div class="table-scroll">
                    <table class="lb-table">
                        <tbody>
                        <?php foreach ($bests as $b):
                            $bestHref = game_url($b['game']['game_key']);
                            if (!empty($b['variant'])) $bestHref .= '?variant=' . rawurlencode((string)$b['variant']);
                        ?>
                            <tr>
                                <td class="cell-mark"><span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$b['game']['cover_key']) ?></span></td>
                                <td><a href="<?= e($bestHref) ?>"><strong><?= e($b['label'] ?? $b['game']['name']) ?></strong></a><br>
                                    <span class="text-muted cell-label"><?= (int)$b['rounds'] ?> Partien · <?= e($b['game']['score_label']) ?></span></td>
                                <td class="cell-num"><strong><?= $b['value'] ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Partien gespielt.</p>
                    <?php endif; ?>
                </div>

                <!-- Letzte Partien -->
                <div class="card">
                    <div class="card-head"><h2>Letzte Partien</h2></div>
                    <?php if ($recentGames): ?>
                    <div class="table-scroll">
                    <table class="lb-table">
                        <tbody>
                        <?php foreach ($recentGames as $g): ?>
                            <tr>
                                <td class="cell-mark"><span class="dash-game-mark" aria-hidden="true"><?= game_art((string)$g['cover_key']) ?></span></td>
                                <td>
                                    <strong><?= e($g['name']) ?></strong>
                                    <span class="badge badge-<?= e($g['difficulty']) ?>" style="margin-left:6px;"><?= e(difficulty_label($g['difficulty'])) ?></span><br>
                                    <?php if (!empty($g['assisted'])): ?><span class="badge badge-ach" title="Mit gekauften Tipps gespielt">Tipp-Hilfe</span><br><?php endif; ?>
                                    <span class="text-muted cell-label"><?= time_ago($g['created_at']) ?></span>
                                </td>
                                <td class="cell-num">
                                    <strong><?= in_array($g['game_key'], $hintAssistKeys, true) ? format_time((int)$g['score_value']) : nf($g['score_value']) ?></strong><br>
                                    <span class="text-success cell-label"><?= $g['won'] ? 'gewonnen' : '' ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <?php else: ?>
                    <p class="text-muted mb-0">Noch keine Partien gespielt.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <!-- Achievements: kompakte Übersicht, die vollständige Liste steht auf achievements.php -->
                <?php $achPageParams = $isOwn ? [] : ['u' => (string)$profile['username']]; ?>
                <div class="card mb-3 ach-profile-card" id="achievements">
                    <div class="card-head">
                        <div>
                            <h2>Erfolge</h2>
                            <p class="card-sub"><?= (int)$achSummary['unlocked'] ?> von <?= (int)$achSummary['total'] ?> freigeschaltet · <?= (int)$achSummary['percent'] ?> %</p>
                        </div>
                        <div class="ach-profile-actions">
                            <?php if ($isOwn && $trophyShowcaseOwned && (int)$achSummary['unlocked'] > 0): ?>
                            <a class="btn btn-ghost btn-sm" href="<?= url('profile.php?edit=1&tab=vitrine') ?>#trophy-vitrine"><?= icon('trophy', 13) ?> Vitrine bearbeiten</a>
                            <?php endif; ?>
                            <a class="btn btn-secondary btn-sm" href="<?= url('achievements.php' . ($achPageParams ? '?' . http_build_query($achPageParams) : '')) ?>"><?= icon('trophy', 13) ?> <?= $isOwn ? 'Erfolgsseite öffnen' : 'Alle Erfolge ansehen' ?></a>
                        </div>
                    </div>
                    <div class="progress ach-profile-progress" role="progressbar" aria-label="Erfolgsfortschritt" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int)$achSummary['percent'] ?>">
                        <div class="bar" style="width:<?= (int)$achSummary['percent'] ?>%"></div>
                    </div>
                    <div class="ach-profile-stats">
                        <span><strong><?= (int)$achSummary['unlocked'] ?></strong> freigeschaltet</span>
                        <span><strong><?= (int)$achSummary['near_count'] ?></strong> fast geschafft</span>
                        <span><strong><?= (int)$achSummary['rare_count'] ?></strong> selten</span>
                    </div>
                    <?php if ($achSummary['rarest']): ?>
                    <div class="ach-profile-rarest">
                        <h3>Seltenste Erfolge</h3>
                        <ul class="ach-rarest-list ach-profile-rarest-list">
                            <?php foreach ($achSummary['rarest'] as $rarest):
                                $rarestPct = max(0, min(100, (int)$rarest['percent']));
                                $rarestLine = (string)$rarest['rarity_text'] !== '' ? (string)$rarest['rarity_text'] : 'Noch keine Spielerzahlen';
                            ?>
                            <li class="ach-rarest-item">
                                <span class="ach-icon" aria-hidden="true"><?= achievement_icon((string)$rarest['icon'], 16) ?></span>
                                <span class="ach-rarest-body">
                                    <span class="ach-rarest-name"><?= e((string)$rarest['name']) ?></span>
                                    <span class="ach-rarest-meta"><?= e((string)$rarest['game_name']) ?> · <?= e($rarestLine) ?></span>
                                    <span class="ach-progress-bar" aria-hidden="true"><span style="width:<?= $rarestPct ?>%"></span></span>
                                </span>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php else: ?>
                    <p class="text-muted ach-profile-empty">Noch keine Erfolge freigeschaltet. Schließe ein Spiel ab, um deinen ersten Erfolg zu sammeln.</p>
                    <?php endif; ?>
                </div>

        <?php if ($isOwn):
            // Nur eigene, tatsächlich gekaufte Kosmetik anbieten. Die freien
            // Avatarfarben kommen zusätzlich aus store_available_avatars().
            $ownedKeys = store_owned((int)$me['id']);
            $ownedBySlot = [];
            foreach (store_all_catalog() as $catalogItem) {
                if (($catalogItem['kind'] ?? '') !== 'cosmetic') continue;
                if (!isset($ownedKeys[(string)$catalogItem['key']])) continue;
                $ownedBySlot[(string)($catalogItem['slot'] ?? '')][] = $catalogItem;
            }
            $avatarNames = [];
            foreach (store_free_avatar_presets() as $presetIndex => $presetKey) {
                $avatarNames[$presetKey] = 'Standard ' . ($presetIndex + 1);
            }
            foreach ($ownedBySlot['avatar_color'] ?? [] as $avatarItem) {
                $avatarNames[(string)($avatarItem['avatar_value'] ?? '')] = (string)$avatarItem['name'];
            }
            $slotDefs = store_profile_slots();
            // Schnellwechsel und Editor teilen sich die bereits geladenen Looks.
            $profileLookSlots = $profileQuickSlots;
            $profileLooksReady = $profileQuickReady;
            $profileLooks = $profileQuickLooks;
            $peSections = [];
            foreach ($slotDefs as $peSlot => $peDef) {
                if (empty($peDef['editor'])) continue;
                $peSections[$peSlot] = [
                    'title' => (string)$peDef['label'],
                    'icon'  => (string)$peDef['icon'],
                    'empty' => (string)$peDef['empty'],
                ];
            }
            $ownsShowcase = isset($ownedKeys['showcase_pin']);
            $hasOwnedExtras = $ownsShowcase || $showcaseEquipped || $ownedBySlot !== [];
            $trophyOptions = [];
            foreach ($achOverview['groups'] as $trophyGroup) {
                $trophyGroupItems = [];
                foreach ($trophyGroup['items'] as $trophyItem) {
                    if (!empty($trophyItem['unlocked'])) $trophyGroupItems[] = $trophyItem;
                }
                if ($trophyGroupItems) {
                    $trophyOptions[] = ['name' => (string)$trophyGroup['name'], 'items' => $trophyGroupItems];
                }
            }
            $trophyUpgradeItems = [];
            foreach (TROPHY_SHOWCASE_SLOT_ITEMS as $trophySlotNum => $trophySlotKey) {
                $trophyUpgradeItems[$trophySlotNum] = store_item($trophySlotKey);
            }
            $trophyBuyLevel = store_user_level_by_id((int)$me['id']);
            $trophyBuyBalance = user_points_balance((int)$me['id']);
            $trophyShowcaseById = [];
            foreach ($trophyShowcase as $trophyShowcaseItem) {
                $trophyShowcaseById[(int)$trophyShowcaseItem['id']] = $trophyShowcaseItem;
            }
            // Vorschau des Profilkopfs: Startwerte für das Skript, das die Vorschau
            // beim Auswählen sofort aktualisiert (assets/js/profile-preview.js).
            $previewAvatarPreset = avatar_resolved_preset($profile);
            $previewAvatarLetter = mb_strtoupper(mb_substr((string)$profile['username'], 0, 1, 'UTF-8'), 'UTF-8');
            $previewFrameClass = store_cosmetic_class((string)($profile['cosmetics']['avatar_frame'] ?? ''));
            $previewPinGame = $showcaseGame !== null ? $showcaseGame : store_showcase_game((int)$me['id']);
            $previewAutoGame = ($showcaseGameId === 0 && $showcaseGame !== null)
                ? $showcaseGame
                : store_showcase_auto_game((int)$me['id']);
            $previewAutoGameName = (string)($previewAutoGame['name'] ?? 'Lieblingsspiel');
            $previewPinName = (string)($previewPinGame['name'] ?? $previewAutoGameName);
            // Startansicht ist „Look“; Vitrine-Aktionen und Meldungen aus der
            // Vitrine öffnen direkt den Reiter „Vitrine“.
            $rawEditorTab = $_GET['tab'] ?? '';
            $editorTab = is_scalar($rawEditorTab) ? strtolower(trim((string)$rawEditorTab)) : '';
            if (!isset($editorTabs[$editorTab])) $editorTab = 'look';
            if ($trophyEditorSlot > 0 || $flashContext === 'trophy') $editorTab = 'vitrine';

            // Kosmetik-Abschnitte einmal rendern und je Reiter einsetzen.
            $peSlotHtml = [];
            foreach ($peSections as $slot => $section) {
                $items = $ownedBySlot[$slot] ?? [];
                if (!$items) continue;
                $current = (string)($profile['cosmetics'][$slot] ?? '');
                $slotTabField = $slot === 'trophy_style' ? '<input type="hidden" name="editor_tab" value="vitrine">' : '';
                ob_start(); ?>
            <section class="pe-section">
              <h4><?= icon($section['icon'], 14) ?> <?= e($section['title']) ?></h4>
              <div class="pe-grid">
                <?php foreach ($items as $item): $key = (string)$item['key']; $active = $current === $key; ?>
                  <?php if ($active): ?>
                  <div class="pe-tile is-active" aria-current="true">
                    <span class="pe-preview"><?= store_cosmetic_preview($item) ?></span>
                    <span class="pe-name"><?= e((string)$item['name']) ?></span>
                    <span class="pe-state"><?= icon('check', 11) ?> Aktiv</span>
                  </div>
                  <?php else:
                      $previewAttrs = ' data-preview-equip="' . e($slot) . '"';
                      if ($slot === 'title') {
                          $previewAttrs .= ' data-preview-title="' . e(store_title_text($key)) . '"';
                      } else {
                          $previewAttrs .= ' data-preview-class="' . e((string)($item['css_class'] ?? '')) . '"';
                      }
                  ?>
                  <form method="post" action="<?= url('profile.php') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cosmetic_equip">
                    <input type="hidden" name="item" value="<?= e($key) ?>">
                    <?= $slotTabField ?>
                    <button type="submit" class="pe-tile"<?= $previewAttrs ?>>
                      <span class="pe-preview"><?= store_cosmetic_preview($item) ?></span>
                      <span class="pe-name"><?= e((string)$item['name']) ?></span>
                    </button>
                  </form>
                  <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($current === ''): ?>
                <div class="pe-tile pe-tile-none is-active" aria-current="true">
                  <span class="pe-preview">–</span>
                  <span class="pe-name"><?= e($section['empty']) ?></span>
                  <span class="pe-state"><?= icon('check', 11) ?> Aktiv</span>
                </div>
                <?php else: ?>
                <form method="post" action="<?= url('profile.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="cosmetic_unequip">
                  <input type="hidden" name="slot" value="<?= e($slot) ?>">
                  <?= $slotTabField ?>
                  <button type="submit" class="pe-tile pe-tile-none" data-preview-clear="<?= e($slot) ?>">
                    <span class="pe-preview">–</span>
                    <span class="pe-name"><?= e($section['empty']) ?></span>
                  </button>
                </form>
                <?php endif; ?>
              </div>
            </section>
                <?php $peSlotHtml[$slot] = (string)ob_get_clean();
            }
        // Der Editor liegt außerhalb von <main class="profile-view">, damit die
        // Theme-Klassen der Vorschau nicht von der Profilseite überlagert werden.
        ob_start();
        ?>
        <div class="modal-backdrop profile-edit-backdrop<?= $editOpen ? ' open' : '' ?>" id="profile-edit" role="dialog" aria-modal="true" aria-labelledby="profile-edit-title"<?= $editOpen ? '' : ' aria-hidden="true" inert' ?>>
          <div class="modal-box profile-edit-box">
            <div class="profile-edit-head">
              <div>
                <h3 id="profile-edit-title">Profil bearbeiten</h3>
                <p class="text-muted" style="margin:4px 0 0; font-size:.88rem;">Wähle Kosmetik für dein Profil und deine Erfolge für die Trophäen-Vitrine.</p>
              </div>
              <a class="btn btn-ghost btn-sm" href="<?= url('profile.php') ?>" data-profile-edit-close aria-label="Schließen"><?= icon('close', 15) ?></a>
            </div>

            <?php if ($flashContext !== 'achievements' && $flashContext !== 'trophy'): ?><?= $alerts ?><?php endif; ?>

            <div class="pe-tabs" role="tablist" aria-label="Profil-Editor" data-pe-tab-keys="<?= e(implode(',', array_keys($editorTabs))) ?>" data-pe-tabs>
              <?php foreach ($editorTabs as $tabKey => $tabDef): $tabActive = $editorTab === $tabKey; ?>
              <a class="pe-tab<?= $tabActive ? ' is-active' : '' ?>" id="pe-tab-<?= e($tabKey) ?>" role="tab" href="<?= e(url('profile.php?edit=1&tab=' . $tabKey)) ?>" data-pe-tab="<?= e($tabKey) ?>" aria-controls="pe-panel-<?= e($tabKey) ?>" aria-selected="<?= $tabActive ? 'true' : 'false' ?>" tabindex="<?= $tabActive ? '0' : '-1' ?>"><?= icon($tabDef['icon'], 15) ?> <span><?= e($tabDef['label']) ?></span></a>
              <?php endforeach; ?>
            </div>

            <section class="pe-preview-profile" id="profile-preview" data-profile-preview aria-label="Vorschau des Profilkopfs"
              data-preview-avatar="<?= e($previewAvatarPreset) ?>" data-preview-frame="<?= e($previewFrameClass) ?>"
              data-preview-pin-name="<?= e($previewPinName) ?>" data-preview-auto-game="<?= e($previewAutoGameName) ?>">
              <div class="pe-preview-caption">
                <span class="pe-preview-caption-title"><?= icon('spark', 13) ?> Vorschau</span>
                <span class="pe-preview-caption-hint">So sehen andere deinen Profilkopf</span>
              </div>
              <?php if ($showcaseVisibility === 'friends'): ?>
              <p class="pe-preview-visibility-note" role="note" data-preview-visibility-note><?= icon('lock', 13) ?> <span><strong>Vitrine nur für Freunde:</strong> Gäste und Nicht-Freunde sehen deine Trophäen-Vitrine nicht.</span></p>
              <?php endif; ?>
              <div class="profile-view pe-preview-view<?= $themeClass !== '' ? ' has-theme ' . e($themeClass) : '' ?><?= $bannerClass !== '' ? ' has-banner' : '' ?><?= $decorClass !== '' ? ' has-decor' : '' ?>" data-preview-view aria-hidden="true">
                <div class="profile-banner pe-pv-banner<?= $bannerClass !== '' ? ' ' . e($bannerClass) : '' ?><?= $bannerClass === '' ? ' pe-pv-banner-empty' : '' ?>" data-preview-banner<?= $bannerClass === '' ? ' hidden' : '' ?>>
                  <span class="pb-art"></span>
                </div>
                <div class="card profile-card pe-preview-card">
                  <div class="profile-decor <?= e($decorClass) ?>" aria-hidden="true" data-preview-decor<?= $decorClass === '' ? ' hidden' : '' ?>>
                    <span class="pd-layer pd-scrim"></span>
                    <span class="pd-layer pd-mid"></span>
                    <span class="pd-layer pd-front"></span>
                  </div>
                  <div class="pe-pv-head">
                    <span class="avatar <?= e($previewAvatarPreset) ?><?= $previewFrameClass !== '' ? ' ' . e($previewFrameClass) : '' ?> pe-pv-avatar" data-preview-avatar-el><?= e($previewAvatarLetter) ?></span>
                    <div class="pe-pv-info">
                      <span class="profile-kicker">Spielerprofil</span>
                      <span class="pe-pv-name-row"><span class="<?= $nameEffect !== '' ? e($nameEffect) . ' ' : '' ?>pe-pv-name" data-preview-name><?= e((string)$profile['username']) ?></span></span>
                      <span class="profile-title pe-pv-title" data-preview-title<?= $profileTitle === '' ? ' hidden' : '' ?>><?= e($profileTitle) ?></span>
                      <div class="profile-pin-row pe-pv-pin-row" data-preview-pin-row<?= $showcaseEquipped ? '' : ' hidden' ?>>
                        <span class="profile-pin pe-pv-pin"><?= icon('target', 12) ?> <span data-preview-pin-text><?= e($previewPinName) ?></span></span>
                      </div>
                      <p class="ph-meta pe-pv-meta">Level <?= (int)$lvl ?> · Rang <strong class="is-score">#<?= nf($rank) ?></strong> · Mitglied seit <?= date('d.m.Y', strtotime($profile['created_at'])) ?> · <?= nf($profile['wins']) ?> S / <?= nf($profile['losses']) ?> N / <?= nf($profile['draws']) ?> U</p>
                      <div class="progress pe-pv-progress"><div class="bar" style="width:<?= $xpPct ?>%"></div></div>
                      <div class="pe-pv-xp"><?= nf($xpIn) ?> / <?= nf($xpNeed) ?> XP bis Level <?= $lvl + 1 ?></div>
                    </div>
                  </div>
                  <div class="profile-trophies pe-pv-trophies<?= $trophyStyleClass !== '' ? ' ' . e($trophyStyleClass) : '' ?>" data-preview-trophies<?= $trophyShowcase ? '' : ' hidden' ?>>
                    <span class="profile-trophies-kicker"><?= icon('trophy', 11) ?> Trophäen-Vitrine</span>
                    <ol class="pe-pv-trophy-list" data-preview-trophy-list>
                      <?php foreach ($trophyShowcase as $trophy):
                          $pvIcon = trim((string)($trophy['icon'] ?? ''));
                          $pvTs = strtotime((string)$trophy['unlocked_at']);
                          $pvDate = $pvTs ? date('d.m.Y', $pvTs) : '';
                          $pvLine = (string)$trophy['game_name'] . ($pvDate !== '' ? ' · ' . $pvDate : '');
                      ?>
                      <li class="pe-pv-trophy">
                        <span class="pe-pv-trophy-inner">
                          <span class="trophy-emblem pe-pv-emblem" aria-hidden="true"><?= achievement_icon($pvIcon, 18) ?></span>
                          <span class="pe-pv-trophy-text">
                            <strong class="pe-pv-trophy-name"><?= e((string)$trophy['name']) ?></strong>
                            <span class="pe-pv-trophy-game"><?= e($pvLine) ?></span>
                            <?php if (!empty($trophy['rare'])): ?><span class="trophy-rare pe-pv-rare">Selten</span><?php endif; ?>
                          </span>
                        </span>
                      </li>
                      <?php endforeach; ?>
                    </ol>
                  </div>
                </div>
              </div>
            </section>

            <div class="pe-panel" id="pe-panel-look" role="tabpanel" aria-labelledby="pe-tab-look" data-pe-panel="look" tabindex="0"<?= $editorTab === 'look' ? '' : ' hidden' ?>>
            <section class="pe-section">
              <h4>Avatarfarbe</h4>
              <form method="post" action="<?= url('profile.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="avatar">
                <div class="pe-grid">
                  <?php foreach (store_available_avatars((int)$me['id']) as $preset):
                      $pv = $profile;
                      $pv['avatar'] = $preset;
                      $active = $profile['avatar'] === $preset;
                  ?>
                  <button type="submit" name="preset" value="<?= e($preset) ?>" data-preview-avatar="<?= e($preset) ?>" class="pe-tile pe-avatar<?= $active ? ' is-active' : '' ?>" aria-pressed="<?= $active ? 'true' : 'false' ?>">
                    <?= avatar_html($pv, 46) ?>
                    <span class="pe-name"><?= e($avatarNames[$preset] ?? $preset) ?></span>
                    <?php if ($active): ?><span class="pe-state"><?= icon('check', 11) ?> Aktiv</span><?php endif; ?>
                  </button>
                  <?php endforeach; ?>
                </div>
              </form>
            </section>

            <section class="pe-section pe-looks" id="look-slots" aria-labelledby="pe-looks-title">
              <div class="pe-looks-head">
                <div>
                  <h4 id="pe-looks-title"><?= icon('spark', 14) ?> Meine Looks</h4>
                  <p class="text-muted pe-looks-hint">Speichere deinen aktuellen Look in einen Platz und wende ihn später wieder an.</p>
                </div>
                <?php if ($profileLooksReady): ?>
                <form method="post" action="<?= url('profile.php') ?>" class="pe-looks-random-form">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="profile_look_random">
                  <input type="hidden" name="editor_tab" value="look">
                  <button type="submit" class="btn btn-secondary btn-sm"><?= icon('refresh', 13) ?> Zufalls-Look</button>
                </form>
                <?php endif; ?>
              </div>
              <?php if (!$profileLooksReady): ?>
              <p class="text-muted pe-looks-hint">Die Look-Plätze sind noch nicht eingerichtet. Bitte den Administrator informieren.</p>
              <?php else: ?>
              <div class="pe-look-grid">
                <?php foreach ($profileLookSlots as $lookKey => $lookDef):
                    $savedLook = $profileLooks[$lookKey] ?? null;
                    $savedResolved = $savedLook !== null ? store_profile_look_resolve((int)$me['id'], $savedLook) : null;
                    $savedParts = [];
                    if ($savedResolved !== null) {
                        foreach (store_profile_look_cosmetic_slots() as $partSlot) {
                            $partKey = (string)$savedResolved[$partSlot];
                            if ($partKey === '') continue;
                            $partItem = store_static_item($partKey);
                            if ($partItem === null) continue;
                            $savedParts[] = [
                                'icon' => (string)($partItem['icon'] ?? '•'),
                                'name' => (string)($partItem['name'] ?? $partKey),
                            ];
                        }
                        if ($savedResolved['showcase']) {
                            $savedPinGameId = (int)$savedResolved['showcase_game_id'];
                            $savedPinName = 'Automatisch';
                            if ($savedPinGameId > 0) {
                                foreach ($games as $pickGame) {
                                    if ((int)$pickGame['id'] === $savedPinGameId) {
                                        $savedPinName = (string)$pickGame['name'];
                                        break;
                                    }
                                }
                            }
                            $savedParts[] = ['icon' => '📌', 'name' => 'Lieblingsspiel: ' . $savedPinName];
                        }
                    }
                    $savedAvatarPreset = $savedResolved !== null ? (string)$savedResolved['avatar'] : '';
                    $savedAvatarName = $avatarNames[$savedAvatarPreset] ?? 'Standard';
                    $savedAvatarProfile = [
                        'username' => (string)$me['username'],
                        'avatar' => $savedAvatarPreset,
                        'cosmetics' => ['avatar_frame' => $savedResolved !== null ? (string)$savedResolved['avatar_frame'] : ''],
                    ];
                ?>
                <article class="pe-look-card<?= $savedLook !== null ? ' is-filled' : '' ?>" data-look-card="<?= e($lookKey) ?>">
                  <div class="pe-look-card-head">
                    <span class="pe-look-icon" aria-hidden="true"><?= icon((string)$lookDef['icon'], 16) ?></span>
                    <div>
                      <h5 class="pe-look-title"><?= e((string)$lookDef['label']) ?></h5>
                      <span class="pe-look-state"><?= $savedLook !== null ? 'Gespeichert' : 'Noch leer' ?></span>
                    </div>
                  </div>
                  <?php if ($savedLook !== null && $savedResolved !== null): ?>
                  <div class="pe-look-summary">
                    <div class="pe-look-avatar-row">
                      <?= avatar_html($savedAvatarProfile, 34, 'pe-look-avatar') ?>
                      <span class="pe-look-avatar-name"><?= e($savedAvatarName) ?></span>
                    </div>
                    <?php if ($savedParts !== []): ?>
                    <ul class="pe-look-parts" aria-label="Gespeicherte Teile">
                      <?php foreach ($savedParts as $savedPart): ?>
                      <li class="pe-look-part"><span class="pe-look-part-icon" aria-hidden="true"><?= e((string)$savedPart['icon']) ?></span><?= e((string)$savedPart['name']) ?></li>
                      <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                  </div>
                  <div class="pe-look-actions">
                    <form method="post" action="<?= url('profile.php') ?>">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="profile_look_apply">
                      <input type="hidden" name="look" value="<?= e($lookKey) ?>">
                      <input type="hidden" name="editor_tab" value="look">
                      <button type="submit" class="btn btn-primary btn-sm" aria-label="<?= e((string)$lookDef['label']) ?> anwenden"><?= icon('check', 12) ?> Anwenden</button>
                    </form>
                    <form method="post" action="<?= url('profile.php') ?>">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="profile_look_save">
                      <input type="hidden" name="look" value="<?= e($lookKey) ?>">
                      <input type="hidden" name="editor_tab" value="look">
                      <button type="submit" class="btn btn-ghost btn-sm" aria-label="<?= e((string)$lookDef['label']) ?> mit aktuellem Look überschreiben" title="Überschreibt den gespeicherten Look"><?= icon('save', 12) ?> Überschreiben</button>
                    </form>
                  </div>
                  <?php else: ?>
                  <p class="pe-look-empty">Speichere deinen aktuellen Look und wende ihn später mit einem Klick wieder an.</p>
                  <form method="post" action="<?= url('profile.php') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="profile_look_save">
                    <input type="hidden" name="look" value="<?= e($lookKey) ?>">
                    <input type="hidden" name="editor_tab" value="look">
                    <button type="submit" class="btn btn-secondary btn-sm" aria-label="Aktuellen Look in <?= e((string)$lookDef['label']) ?> speichern"><?= icon('save', 12) ?> Speichern</button>
                  </form>
                  <?php endif; ?>
                </article>
                <?php endforeach; ?>
              </div>
              <p class="pe-looks-note">Gespeichert werden Avatarfarbe, Rahmen, Theme, Banner, Deko, Titel, Namenseffekt und Lieblingsspiel-Pin. Der Zufalls-Look nutzt nur freie und gekaufte Teile aus deinem Besitz.</p>
              <?php endif; ?>
            </section>

            <?php foreach ($peSections as $slot => $section):
                if ($slot === 'trophy_style') continue;
                echo $peSlotHtml[$slot] ?? '';
            endforeach; ?>

            <?php if ($ownsShowcase || $showcaseEquipped): ?>
            <section class="pe-section">
              <h4>Lieblingsspiel</h4>
              <?php if ($showcaseEquipped): ?>
              <form method="post" action="<?= url('profile.php') ?>" class="pe-showcase-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="showcase">
                <select class="input" id="showcase-game" name="game_id" data-preview-pin-select aria-label="Lieblingsspiel wählen">
                  <option value="0" <?= $showcaseGameId === 0 ? 'selected' : '' ?>>Automatisch: meistgespielt</option>
                  <?php foreach ($games as $pickGame): ?>
                  <option value="<?= (int)$pickGame['id'] ?>" <?= $showcaseGameId === (int)$pickGame['id'] ? 'selected' : '' ?>><?= e($pickGame['name']) ?></option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-secondary btn-sm">Speichern</button>
              </form>
              <form method="post" action="<?= url('profile.php') ?>" class="mt-1">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cosmetic_unequip">
                <input type="hidden" name="slot" value="showcase">
                <button type="submit" class="btn btn-ghost btn-sm" data-preview-pin="off">Pin entfernen</button>
              </form>
              <?php else: ?>
              <form method="post" action="<?= url('profile.php') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cosmetic_equip">
                <input type="hidden" name="item" value="showcase_pin">
                <button type="submit" class="btn btn-secondary btn-sm" data-preview-pin="on"><?= icon('target', 13) ?> Pin anzeigen</button>
              </form>
              <?php endif; ?>
            </section>
            <?php endif; ?>

            <?php if (!$hasOwnedExtras): ?>
            <p class="text-muted" style="font-size:.85rem; margin:16px 0 0;">
              Noch keine freigeschalteten Extras – Rahmen, Themes, Titel und Namenseffekte findest du im
              <a href="<?= url('shop.php?tab=style') ?>">Punkte-Shop</a> oder als Erfolgsbelohnung.
            </p>
            <?php endif; ?>
            </div>

            <div class="pe-panel" id="pe-panel-vitrine" role="tabpanel" aria-labelledby="pe-tab-vitrine" data-pe-panel="vitrine" tabindex="0"<?= $editorTab === 'vitrine' ? '' : ' hidden' ?>>
            <section class="pe-section" id="trophy-vitrine"<?= ($trophyShowcaseOwned && (int)$achOverview['unlocked'] > 0) ? ' data-trophy-vitrine data-trophy-max-slots="' . (int)$trophyShowcaseAvailable . '" data-trophy-active-slot="' . (int)$trophyEditorSlot . '"' : '' ?>>
              <h4><?= icon('trophy', 14) ?> Trophäen-Vitrine</h4>
              <?php if ($showcaseVisibilityReady): ?>
              <div class="inventory-visibility-row pe-trophy-visibility">
                <span class="inventory-visibility-label">Sichtbarkeit für andere Profile:
                  <strong><?= $showcaseVisibility === 'all' ? 'Alle' : 'Nur Freunde' ?></strong></span>
                <a class="card-link" href="<?= url('settings.php#vitrine-sichtbarkeit') ?>">Sichtbarkeit ändern <?= icon('arrow-right', 13) ?></a>
              </div>
              <?php if ($showcaseVisibility === 'friends'): ?>
              <p class="text-muted pe-trophy-visibility-hint" style="font-size:.8rem; margin:.35rem 0 0;">Bei „Nur Freunde“ sehen Gäste und Nicht-Freunde deine Trophäen-Vitrine und die Mini-Vitrine nicht. Deine Erfolgsliste bleibt für alle sichtbar.</p>
              <?php endif; ?>
              <?php endif; ?>
              <?php if ($alerts !== '' && $flashContext === 'trophy'): ?><?= $alerts ?><?php endif; ?>
              <?php if (!trophy_showcase_ready()): ?>
              <p class="text-muted pe-trophy-hint">Die Trophäen-Vitrine ist noch nicht eingerichtet. Bitte den Administrator informieren.</p>
              <?php elseif (!$trophyShowcaseOwned): ?>
              <div class="pe-trophy-locked">
                <p class="text-muted pe-trophy-hint">Zeige deine Erfolge groß in deinem Profil. Die Trophäen-Vitrine kaufst du im Shop – Platz 1 ist dabei. Platz 2 und 3 schaltest du mit höherem Level frei.</p>
                <a class="btn btn-secondary btn-sm" href="<?= url('shop.php?tab=style') ?>#item-<?= e(TROPHY_SHOWCASE_ITEM_KEY) ?>"><?= icon('store', 13) ?> Im Shop ansehen</a>
              </div>
              <?php elseif ($trophyShowcaseOwned): ?>
              <?php
              $trophyHasUnlocked = (int)$achOverview['unlocked'] > 0;
              $trophyEmptyChoice = $trophyShowcaseAvailable <= 1
                  ? 'einen Erfolg'
                  : ($trophyShowcaseAvailable === 2 ? 'bis zu zwei Erfolge' : 'bis zu drei Erfolge');
              ?>
              <p class="text-muted pe-trophy-hint">
                <?php if ($trophyHasUnlocked): ?>Tippe auf einen Platz und wähle dann einen Erfolg. Mit „Vitrine speichern“ übernimmst du deine Änderungen.<?php else: ?>Schließe zuerst ein Spiel ab, um Erfolge zu erhalten. Danach kannst du hier <?= $trophyEmptyChoice ?> für deine Vitrine auswählen. <a href="<?= url('games.php') ?>">Zu den Spielen</a><?php endif; ?>
              </p>
              <form method="post" action="<?= url('profile.php') ?>" class="pe-trophy-form" id="trophy-vitrine-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="trophy_showcase">
                <input type="hidden" name="trophies[]" value="<?= (int)($trophyShowcaseSlots[1] ?? 0) ?>" data-trophy-hidden>
                <input type="hidden" name="trophies[]" value="<?= (int)($trophyShowcaseSlots[2] ?? 0) ?>" data-trophy-hidden>
                <input type="hidden" name="trophies[]" value="<?= (int)($trophyShowcaseSlots[3] ?? 0) ?>" data-trophy-hidden>
                <div class="pe-trophy-slots-wrap">
                  <div class="pe-trophy-slots-head">
                    <span class="pe-trophy-slots-title">Deine Vitrine</span>
                    <span class="pe-trophy-count" id="trophy-vitrine-count"><?= count($trophyShowcaseIds) ?> von <?= $trophyShowcaseAvailable ?> Plätzen belegt</span>
                  </div>
                  <ol class="pe-trophy-slots" id="trophy-vitrine-slots">
                    <?php for ($trophySlotIndex = 1; $trophySlotIndex <= TROPHY_SHOWCASE_LIMIT; $trophySlotIndex++):
                        $slotId = (int)($trophyShowcaseSlots[$trophySlotIndex] ?? 0);
                        $slotItem = $slotId > 0 ? ($trophyShowcaseById[$slotId] ?? null) : null;
                        if ($trophySlotIndex > $trophyShowcaseAvailable):
                            $lockItem = $trophyUpgradeItems[$trophySlotIndex] ?? null;
                            $lockPrice = $lockItem !== null ? (int)($lockItem['price'] ?? 0) : 0;
                            $lockMinLevel = $lockItem !== null ? (int)($lockItem['min_level'] ?? 1) : 0;
                            $lockLevelMissing = $lockItem !== null ? max(0, $lockMinLevel - $trophyBuyLevel) : 0;
                            $lockPointsMissing = $lockItem !== null ? max(0, $lockPrice - $trophyBuyBalance) : 0;
                            $lockRequiresKey = trim((string)($lockItem['requires'] ?? ''));
                            $lockRequiredItem = $lockRequiresKey !== '' ? store_item($lockRequiresKey) : null;
                            $lockRequiredName = $lockRequiredItem !== null ? (string)($lockRequiredItem['name'] ?? $lockRequiresKey) : $lockRequiresKey;
                            $lockRequiresMissing = $lockRequiresKey !== '' && !isset($ownedKeys[$lockRequiresKey]);
                            $lockMissingParts = [];
                            if ($lockLevelMissing > 0) $lockMissingParts[] = $lockLevelMissing . ' Level';
                            if ($lockPointsMissing > 0) $lockMissingParts[] = nf($lockPointsMissing) . ($lockPointsMissing === 1 ? ' Punkt' : ' Punkte');
                            $lockMissingText = $lockMissingParts !== [] ? 'Noch ' . implode(' · noch ', $lockMissingParts) : '';
                            if ($lockLevelMissing > 0) $lockBuyLabel = 'Gesperrt';
                            elseif ($lockRequiresMissing) $lockBuyLabel = 'Braucht ' . $lockRequiredName;
                            elseif ($lockPointsMissing > 0) $lockBuyLabel = 'Zu wenig Punkte';
                            else $lockBuyLabel = 'Kaufen';
                            $lockCanBuy = $lockItem !== null && $lockLevelMissing === 0 && !$lockRequiresMissing && $lockPointsMissing === 0;
                    ?>
                    <li class="pe-trophy-slot is-locked" data-slot="<?= $trophySlotIndex ?>">
                      <div class="pe-trophy-slot-locked">
                        <span class="pe-trophy-slot-lock" aria-hidden="true"><?= icon('lock', 15) ?></span>
                        <span class="pe-trophy-slot-locked-text">
                          <strong>Platz <?= $trophySlotIndex ?></strong>
                          <?php if ($lockItem !== null): ?><span>ab Level <?= (int)$lockItem['min_level'] ?> · <?= nf((int)$lockItem['price']) ?> P.</span><?php else: ?><span>nicht freigeschaltet</span><?php endif; ?>
                          <?php if ($lockRequiresMissing && $lockBuyLabel !== 'Braucht ' . $lockRequiredName): ?><span class="pe-trophy-slot-missing">Braucht zuerst: <?= e($lockRequiredName) ?></span><?php endif; ?>
                          <?php if ($lockMissingText !== ''): ?><span class="pe-trophy-slot-missing"><?= e($lockMissingText) ?></span><?php endif; ?>
                        </span>
                        <?php if ($lockItem !== null): ?>
                        <button type="submit" name="trophy_buy_slot" value="<?= $trophySlotIndex ?>" class="btn btn-primary btn-sm pe-trophy-slot-buy"<?= $lockCanBuy ? '' : ' disabled' ?> aria-label="<?= e((string)$lockItem['name'] . ' – ' . $lockBuyLabel) ?>"><?= e($lockBuyLabel) ?></button>
                        <?php endif; ?>
                      </div>
                    </li>
                    <?php else:
                        $slotName = $slotItem ? (string)$slotItem['name'] : '';
                        $slotIcon = $slotItem ? trim((string)($slotItem['icon'] ?? '')) : '';
                        $slotDateTs = $slotItem ? strtotime((string)$slotItem['unlocked_at']) : false;
                        $slotDate = $slotDateTs ? date('d.m.Y', $slotDateTs) : '';
                        $slotLine = $slotItem ? (string)$slotItem['game_name'] . ($slotDate !== '' ? ' · ' . $slotDate : '') : '';
                        $slotActive = $trophyEditorSlot === $trophySlotIndex;
                    ?>
                    <li class="pe-trophy-slot" data-slot="<?= $trophySlotIndex ?>">
                      <?php if ($trophyHasUnlocked): ?>
                      <a class="pe-trophy-slot-btn<?= $slotItem ? ' is-filled' : '' ?><?= $slotActive ? ' is-active' : '' ?>" href="<?= url('profile.php?edit=1&trophy_slot=' . $trophySlotIndex) ?>#trophy-vitrine" data-trophy-slot-open="<?= $trophySlotIndex ?>" aria-expanded="<?= $slotActive ? 'true' : 'false' ?>" aria-controls="trophy-picker" aria-label="Platz <?= $trophySlotIndex ?>: <?= $slotItem ? e($slotName) . ' – Erfolg wählen' : 'Erfolg wählen' ?>">
                        <span class="pe-trophy-slot-num">Platz <?= $trophySlotIndex ?></span>
                        <?php if ($slotItem): ?>
                        <span class="pe-trophy-slot-main">
                          <span class="trophy-emblem" aria-hidden="true"><?= achievement_icon($slotIcon, 20) ?></span>
                          <span class="trophy-text">
                            <strong class="trophy-name"><?= e($slotName) ?></strong>
                            <span class="trophy-game"><?= e($slotLine) ?></span>
                            <?php if (!empty($slotItem['rare'])): ?><span class="trophy-rare">Selten</span><?php endif; ?>
                          </span>
                        </span>
                        <?php else: ?>
                        <span class="pe-trophy-slot-empty"><span class="pe-trophy-slot-plus" aria-hidden="true">+</span> Erfolg wählen</span>
                        <?php endif; ?>
                      </a>
                      <?php else: ?>
                      <div class="pe-trophy-slot-btn is-static">
                        <span class="pe-trophy-slot-num">Platz <?= $trophySlotIndex ?></span>
                        <span class="pe-trophy-slot-empty">Noch keine Erfolge</span>
                      </div>
                      <?php endif; ?>
                    </li>
                    <?php endif; endfor; ?>
                  </ol>
                </div>
              </form>
              <?php if ($trophyHasUnlocked): ?>
              <p class="pe-trophy-status" id="trophy-vitrine-status" role="status" aria-live="polite"></p>
              <div class="pe-trophy-picker-wrap" id="trophy-picker" data-trophy-picker<?= $trophyEditorSlot > 0 ? '' : ' hidden' ?>>
                <div class="pe-trophy-picker-head">
                  <h5 id="trophy-picker-title" tabindex="-1"><?= $trophyEditorSlot > 0 ? 'Erfolg für Platz ' . $trophyEditorSlot . ' wählen' : 'Erfolg wählen' ?></h5>
                  <div class="pe-trophy-picker-tools">
                    <input type="search" class="input pe-trophy-search" id="trophy-picker-search" placeholder="Erfolg suchen …" aria-label="Erfolge durchsuchen" aria-controls="trophy-picker-groups" data-trophy-search>
                    <a class="btn btn-ghost btn-sm" href="<?= url('profile.php?edit=1&tab=vitrine') ?>#trophy-vitrine" data-trophy-picker-close>Schließen</a>
                  </div>
                </div>
                <div class="pe-trophy-picker-groups" id="trophy-picker-groups">
                  <div class="pe-trophy-filters">
                    <div class="pe-trophy-chips" role="group" aria-label="Erfolge filtern">
                      <button type="button" class="pe-trophy-chip is-active" data-trophy-filter="all" aria-pressed="true">Alle</button>
                      <button type="button" class="pe-trophy-chip" data-trophy-filter="rare" aria-pressed="false" title="Nur seltene Erfolge">Selten</button>
                      <button type="button" class="pe-trophy-chip" data-trophy-filter="recent" aria-pressed="false" title="In den letzten 30 Tagen freigeschaltet">Neueste (30 Tage)</button>
                    </div>
                    <div class="pe-trophy-selects">
                      <label class="pe-trophy-field">
                        <span>Spiel</span>
                        <select class="input pe-trophy-select" data-trophy-game aria-label="Nach Spiel filtern">
                          <option value="">Alle Spiele</option>
                          <?php foreach ($trophyOptions as $trophyOptionGroup): ?>
                          <option value="<?= e((string)$trophyOptionGroup['name']) ?>"><?= e((string)$trophyOptionGroup['name']) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </label>
                      <label class="pe-trophy-field">
                        <span>Sortierung</span>
                        <select class="input pe-trophy-select" data-trophy-sort aria-label="Erfolge sortieren">
                          <option value="default">Standard</option>
                          <option value="rarest">Seltenste zuerst</option>
                          <option value="newest">Neueste zuerst</option>
                          <option value="oldest">Älteste zuerst</option>
                          <option value="name">Name A–Z</option>
                        </select>
                      </label>
                    </div>
                  </div>
                  <?php foreach ($trophyOptions as $trophyOptionGroup): ?>
                  <div class="pe-trophy-pickgroup" data-trophy-group data-game="<?= e((string)$trophyOptionGroup['name']) ?>">
                    <h6 class="pe-trophy-pickgroup-name"><?= e($trophyOptionGroup['name']) ?> <span class="pe-trophy-pickgroup-count" data-trophy-group-count>(<?= count($trophyOptionGroup['items']) ?>)</span></h6>
                    <div class="ach-grid pe-trophy-grid">
                      <?php foreach ($trophyOptionGroup['items'] as $trophyOption):
                          $optionId = (int)$trophyOption['id'];
                          $optionPos = (int)($trophyShowcaseMap[$optionId] ?? 0);
                          $optionIcon = trim((string)($trophyOption['icon'] ?? ''));
                          $optionIconKey = achievement_icon_name($optionIcon);
                          $optionUnlockedTs = isset($unlockedMap[$optionId]) ? strtotime((string)$unlockedMap[$optionId]) : false;
                          $optionDate = $optionUnlockedTs ? date('d.m.Y', $optionUnlockedTs) : '';
                          $optionRecent = $optionUnlockedTs !== false && $optionUnlockedTs >= time() - 30 * 86400;
                          $optionLine = (string)$trophyOptionGroup['name'] . ($optionDate !== '' ? ' · ' . $optionDate : '');
                          $optionRarity = achievement_rarity($optionId, $rarityStats);
                          $optionSearch = mb_strtolower((string)$trophyOption['name'] . ' ' . (string)$trophyOption['description'] . ' ' . (string)$trophyOptionGroup['name']);
                          // Ohne JavaScript gilt der serverseitig geöffnete Platz; mit Skript
                          // aktualisiert trophy-picker.js Knopf, Text und Wert je Platz.
                          $cardBtnHidden = $trophyEditorSlot <= 0;
                          $cardBtnDisabled = false;
                          $cardBtnValue = '';
                          $cardBtnText = 'In Platz legen';
                          $cardBtnLabel = '';
                          if ($trophyEditorSlot > 0) {
                              if ($optionPos === $trophyEditorSlot) {
                                  $cardBtnValue = 'remove:' . $trophyEditorSlot;
                                  $cardBtnText = 'Entfernen';
                                  $cardBtnLabel = (string)$trophyOption['name'] . ' aus Platz ' . $trophyEditorSlot . ' entfernen';
                              } else {
                                  $cardBtnValue = 'pick:' . $trophyEditorSlot . ':' . $optionId;
                                  if ($optionPos > 0) {
                                      $cardBtnDisabled = true;
                                      $cardBtnText = 'Belegt Platz ' . $optionPos;
                                      $cardBtnLabel = (string)$trophyOption['name'] . ' steht bereits auf Platz ' . $optionPos . ' in deiner Vitrine';
                                  } else {
                                      $cardBtnText = 'In Platz ' . $trophyEditorSlot . ' legen';
                                      $cardBtnLabel = (string)$trophyOption['name'] . ' in Platz ' . $trophyEditorSlot . ' legen';
                                  }
                              }
                          }
                      ?>
                      <article class="ach-card pe-trophy-card<?= $optionPos > 0 ? ' is-picked' : '' ?>" data-trophy-card data-id="<?= $optionId ?>" data-name="<?= e((string)$trophyOption['name']) ?>" data-icon="<?= e($optionIconKey) ?>" data-game="<?= e((string)$trophyOptionGroup['name']) ?>" data-date="<?= e($optionDate) ?>" data-desc="<?= e((string)$trophyOption['description']) ?>" data-rarity="<?= e($optionRarity['text']) ?>" data-rare="<?= !empty($optionRarity['rare']) ? '1' : '0' ?>" data-recent="<?= $optionRecent ? '1' : '0' ?>" data-rarity-pct="<?= (int)$optionRarity['percent'] ?>" data-rarity-count="<?= (int)$optionRarity['unlocked_count'] ?>" data-unlocked-ts="<?= $optionUnlockedTs ? (int)$optionUnlockedTs : 0 ?>" data-search="<?= e($optionSearch) ?>">
                        <div class="ach-icon" aria-hidden="true"><?= achievement_icon($optionIconKey, 18) ?></div>
                        <div class="ach-body">
                          <h4><?= e((string)$trophyOption['name']) ?></h4>
                          <p><?= e((string)$trophyOption['description']) ?></p>
                          <div class="ach-meta">
                            <span class="ach-xp"><?= e($optionLine) ?></span>
                            <?php if ($optionRarity['text'] !== ''): ?><span class="ach-rarity">· <?= e($optionRarity['text']) ?></span><?php endif; ?>
                            <?php if ($optionRarity['rare']): ?><span class="ach-rare-badge">Selten</span><?php endif; ?>
                          </div>
                          <div class="ach-vitrine-actions pe-trophy-card-actions">
                            <button type="submit" form="trophy-vitrine-form" name="trophy_action" value="<?= e($cardBtnValue) ?>" class="btn btn-ghost btn-sm" data-trophy-card-action data-id="<?= $optionId ?>" aria-label="<?= e($cardBtnLabel) ?>"<?= $cardBtnHidden ? ' hidden' : '' ?><?= $cardBtnDisabled ? ' disabled title="Dieser Erfolg steht bereits in deiner Vitrine."' : '' ?>><?= icon('trophy', 12) ?> <span data-trophy-card-action-text><?= e($cardBtnText) ?></span></button>
                          </div>
                        </div>
                      </article>
                      <?php endforeach; ?>
                    </div>
                  </div>
                  <?php endforeach; ?>
                </div>
                <p class="text-muted pe-trophy-empty" id="trophy-picker-empty" role="status" hidden>Keine Erfolge passen zu Suche und Filtern.</p>
              </div>
              <div class="pe-trophy-actions">
                <button type="submit" form="trophy-vitrine-form" class="btn btn-secondary btn-sm"><?= icon('save', 13) ?> Vitrine speichern</button>
              </div>
              <?php endif; ?>
              <?php endif; ?>
            </section>
            <?= $peSlotHtml['trophy_style'] ?? '' ?>
            </div>

            <div class="pe-panel" id="pe-panel-konto" role="tabpanel" aria-labelledby="pe-tab-konto" data-pe-panel="konto" tabindex="0"<?= $editorTab === 'konto' ? '' : ' hidden' ?>>
              <section class="pe-section">
                <h4><?= icon('settings', 14) ?> Konto &amp; Einstellungen</h4>
                <p class="text-muted pe-konto-hint">Benutzername, E-Mail-Adresse, Passwort, Spiele-Einstellungen, Newsletter und Kontolöschung findest du in den Einstellungen.</p>
                <div class="pe-konto-links">
                  <a class="btn btn-secondary btn-sm" href="<?= url('settings.php') ?>"><?= icon('settings', 13) ?> Einstellungen öffnen</a>
                  <a class="btn btn-ghost btn-sm" href="<?= url('settings.php#inventar-sichtbarkeit') ?>">Inventar-Sichtbarkeit</a>
                  <a class="btn btn-ghost btn-sm" href="<?= url('settings.php#vitrine-sichtbarkeit') ?>">Vitrine-Sichtbarkeit</a>
                </div>
              </section>
            </div>

            <div class="modal-actions profile-edit-actions">
              <a class="btn btn-ghost" href="<?= url('profile.php') ?>" data-profile-edit-close>Schließen</a>
              <a class="btn btn-secondary" href="<?= url('shop.php?tab=style') ?>"><?= icon('store', 14) ?> Zum Shop</a>
            </div>
          </div>
        </div>
        <?php $profileEditModal = (string)ob_get_clean(); ?>
        <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($canChallenge): ?>
    <?= versus_picker_modal() ?>
    <?php endif; ?>
</main>
<?= $profileEditModal ?>

<?php if (!$isOwn && $me && $relation === 'none'): ?>
<script>
document.getElementById('btn-add-friend')?.addEventListener('click', async function () {
    const btn = this;
    btn.disabled = true;
    btn.textContent = 'Sende…';
    const res = await Platform.post('/friends.php', { action: 'send', user_id: <?= (int)$profile['id'] ?> });
    if (res.ok) {
        Platform.toast(res.message || 'Anfrage gesendet!', 'success');
        btn.textContent = 'Anfrage gesendet';
    } else {
        Platform.toast(res.error || 'Fehler beim Senden.', 'error');
        btn.disabled = false;
        btn.textContent = '+ Freund hinzufügen';
    }
});
</script>
<?php endif; ?>

<?php if ($isOwn): ?>
<script>
(function () {
    const overlay = document.getElementById('profile-edit');
    const openBtn = document.getElementById('profile-edit-open');
    if (!overlay || !openBtn) return;
    const box = overlay.querySelector('.profile-edit-box');
    const scrollKey = 'profileEditScroll';

    function focusables() {
        return Array.from(overlay.querySelectorAll('a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled])'));
    }

    function setOpen(open) {
        overlay.classList.toggle('open', open);
        overlay.inert = !open;
        if (open) overlay.removeAttribute('aria-hidden');
        else overlay.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = open ? 'hidden' : '';
        if (window.history && history.replaceState) {
            const activeTab = window.NexusProfileTabs && typeof window.NexusProfileTabs.active === 'function'
                ? window.NexusProfileTabs.active() : 'look';
            history.replaceState(null, '', open ? '?edit=1&tab=' + encodeURIComponent(activeTab) : location.pathname);
        }
        if (!open) openBtn.focus();
    }

    if (overlay.classList.contains('open')) {
        document.body.style.overflow = 'hidden';
        // Nach einem Ausrüsten leitet das Formular neu auf ?edit=1 um: Die
        // Scrollposition des Dialogs wird deshalb kurz zwischengespeichert.
        // Bei einer Meldung steht der Hinweis oben im Dialog; dann nicht ans
        // Formular zurückspringen, sonst bleibt die Meldung unsichtbar.
        const alertBox = overlay.querySelector('.alert');
        let hashTarget = null;
        if (location.hash.length > 1) {
            const candidate = document.getElementById(location.hash.slice(1));
            // Sprungziele in Editor-Panels übernimmt profile-editor-tabs.js
            // zusammen mit dem passenden Reiter (samt klebender Vorschau).
            if (candidate && overlay.contains(candidate) && !candidate.closest('[data-pe-panel]')) hashTarget = candidate;
        }
        try {
            const saved = sessionStorage.getItem(scrollKey);
            sessionStorage.removeItem(scrollKey);
            if (!hashTarget) {
                if (alertBox && box) box.scrollTop = 0;
                else if (saved !== null && box) box.scrollTop = parseInt(saved, 10) || 0;
            }
        } catch (e) {}
        if (hashTarget && box) {
            // Deep-Link (z. B. von games.php) direkt zum Lieblingsspiel führen.
            const top = hashTarget.getBoundingClientRect().top - box.getBoundingClientRect().top + box.scrollTop - 16;
            box.scrollTop = Math.max(0, top);
        }
        // Auch beim serverseitig geöffneten Editor liegt der Fokus im Dialog.
        // Erst nach dem Sprungziel-Scroll des Browsers fokussieren, sonst landet er auf <body>.
        const focusStart = function () {
            const start = focusables()[0];
            if (start) start.focus({ preventScroll: true });
        };
        if (document.readyState === 'complete') window.requestAnimationFrame(focusStart);
        else window.addEventListener('load', function () { window.requestAnimationFrame(focusStart); }, { once: true });
    }

    openBtn.addEventListener('click', function (event) {
        event.preventDefault();
        setOpen(true);
        const first = focusables()[0];
        if (first) first.focus();
    });
    overlay.querySelectorAll('[data-profile-edit-close]').forEach(function (el) {
        el.addEventListener('click', function (event) {
            event.preventDefault();
            setOpen(false);
        });
    });
    overlay.addEventListener('click', function (event) {
        if (event.target === overlay) setOpen(false);
    });
    overlay.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('submit', function () {
            try { sessionStorage.setItem(scrollKey, String(box ? box.scrollTop : 0)); } catch (e) {}
        });
    });
    document.addEventListener('keydown', function (event) {
        // Die Erfolgsliste im Editor schließt zuerst mit Escape und markiert das Event.
        if (event.defaultPrevented) return;
        if (!overlay.classList.contains('open')) return;
        if (event.key === 'Escape') { setOpen(false); return; }
        if (event.key !== 'Tab') return;
        // Fokus im Dialog halten (aria-modal).
        const list = focusables();
        if (!list.length) return;
        if (!overlay.contains(document.activeElement)) {
            event.preventDefault();
            (event.shiftKey ? list[list.length - 1] : list[0]).focus();
            return;
        }
        const first = list[0];
        const last = list[list.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
})();
</script>
<?php endif; ?>

<?php if ($isOwn && $dashboardOrderOpen): ?>
<script>
(function () {
    // Nach dem Verschieben den Fokus auf dem nächsten Pfeil der Karte halten.
    function focusMovedCard() {
        var target = document.querySelector('#dashboard-order button[autofocus]');
        if (target && !target.disabled) target.focus();
    }
    if (document.readyState === 'complete') focusMovedCard();
    else window.addEventListener('load', focusMovedCard);
})();
</script>
<?php endif; ?>

<?php page_footer();
