<?php
require_once __DIR__ . '/includes/init.php';

$user = current_user();

$games = dbq(
    'SELECT g.*, COUNT(gs.id) AS plays
       FROM games g LEFT JOIN game_scores gs ON gs.game_id = g.id
      WHERE g.is_active = 1
      GROUP BY g.id
      ORDER BY g.sort_order'
)->fetchAll();

// Persönliche Bestwerte & gespeicherte Spielstände
$myBests = [];
$mySaves = [];
if ($user) {
    $rows = dbq(
        'SELECT g.id, g.score_direction, g.score_mode, g.score_label,
                MAX(gs.score_value) AS max_v, MIN(gs.score_value) AS min_v, SUM(gs.points_earned) AS sum_v
           FROM game_scores gs JOIN games g ON g.id = gs.game_id
          WHERE gs.user_id = ?
          GROUP BY g.id',
        [$user['id']]
    )->fetchAll();

    foreach ($rows as $r) {
        if ($r['score_mode'] === 'sum') {
            $myBests[$r['id']] = ['label' => $r['score_label'], 'value' => (int)$r['sum_v']];
        } elseif ($r['score_direction'] === 'asc') {
            $myBests[$r['id']] = ['label' => $r['score_label'], 'value' => (int)$r['min_v']];
        } else {
            $myBests[$r['id']] = ['label' => $r['score_label'], 'value' => (int)$r['max_v']];
        }
    }

    $saves = dbq('SELECT DISTINCT game_id FROM game_saves WHERE user_id = ?', [$user['id']])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($saves as $gid) $mySaves[(int)$gid] = true;
}

page_header(['title' => 'Alle Spiele – ' . APP_NAME, 'nav' => 'games']);
?>

<main>
    <div class="container section">
        <div class="section-head">
            <div>
                <h2>Spiele-Bibliothek</h2>
                <p class="sub">Alle Spiele direkt im Browser – mit Punktesystem, Bestwerten und Spielständen</p>
            </div>
        </div>

        <div class="games-grid mt-2">
            <?php foreach ($games as $g): 
                $best = $myBests[$g['id']] ?? null;
                $bestText = $best ? nf($best['value']) . ($g['score_direction'] === 'asc' ? '' : '') : null;
                if ($best && $g['game_key'] === 'sudoku') $bestText = format_time((int)$best['value']);
                echo game_card($g, ['plays' => (int)$g['plays']], $bestText, isset($mySaves[$g['id']]));
            endforeach; ?>
        </div>

        <?php if (!$user): ?>
        <div class="alert alert-info mt-3">
            💡 Hinweis: Du kannst alle Spiele als Gast testen. <a href="<?= url('register.php') ?>">Registriere dich</a>,
            um Punkte zu sammeln, Spielstände zu speichern und in Ranglisten zu erscheinen.
        </div>
        <?php endif; ?>
    </div>
</main>

<?php page_footer();
