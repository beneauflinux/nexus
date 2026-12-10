<?php
/**
 * Impressum – Anbieterangaben und Kontakt.
 * Die Daten stammen aus includes/legal.php und werden auch von den
 * Nutzungsbedingungen und der Datenschutzerklärung verwendet.
 */
require_once __DIR__ . '/includes/init.php';

page_header(['title' => 'Impressum – ' . APP_NAME]);
?>

<main>
<div class="container section legal-page">
    <div class="section-head">
        <h1>Impressum</h1>
        <p class="sub">Wer diese Website betreibt und wie du uns erreichst</p>
    </div>

    <div class="card legal-card">
        <h2>Anbieter</h2>
        <p><?= legal_operator_html() ?></p>

        <h2>Kontakt</h2>
        <p>E-Mail: <?= legal_contact_link() ?><br>
        <?= legal_contact_page_link('Zum Kontaktformular') ?></p>

        <h2>Haftung für Inhalte</h2>
        <p>
            Als Diensteanbieter sind wir für eigene Inhalte auf diesen Seiten nach den allgemeinen
            Gesetzen verantwortlich. Wir sind jedoch nicht verpflichtet, übermittelte oder gespeicherte
            fremde Informationen zu überwachen oder nach Umständen zu forschen, die auf eine
            rechtswidrige Tätigkeit hinweisen. Verpflichtungen zur Entfernung oder Sperrung der
            Nutzung von Informationen nach den allgemeinen Gesetzen bleiben hiervon unberührt.
        </p>

        <h2>Haftung für Links</h2>
        <p>
            Unser Angebot enthält Links zu externen Websites Dritter, auf deren Inhalte wir keinen
            Einfluss haben. Deshalb können wir für diese fremden Inhalte auch keine Gewähr übernehmen.
            Für die Inhalte der verlinkten Seiten ist stets der jeweilige Anbieter verantwortlich.
        </p>

        <h2>Urheberrecht</h2>
        <p>
            Die durch den Betreiber erstellten Inhalte und Werke auf diesen Seiten unterliegen dem
            deutschen Urheberrecht. Vervielfältigung, Bearbeitung, Verbreitung und jede Art der
            Verwertung außerhalb der Grenzen des Urheberrechts bedürfen der schriftlichen Zustimmung.
        </p>
    </div>
</div>
</main>

<?php page_footer(); ?>
