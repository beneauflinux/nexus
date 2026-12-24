<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/versus_picker.php';
require_login();

$user = current_user();

page_header([
    'title' => 'Freunde – ' . APP_NAME,
    'nav'   => 'friends',
    'js'    => ['assets/js/versus-picker.js'],
]);
?>

<main>
    <div class="container section">
        <div class="page-head">
            <div>
                <h1>Freunde</h1>
                <p class="page-lede">Finde Spieler, schicke Anfragen und vergleiche euch im Freundes-Leaderboard.</p>
            </div>
            <div class="page-actions">
                <a class="btn btn-ghost" href="<?= url('leaderboard.php?board=friends') ?>"><?= icon('users', 15) ?> Freundes-Rangliste</a>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-head">
                <div>
                    <h2>Spieler suchen</h2>
                    <p class="card-sub">Benutzernamen eingeben, um Spieler zu finden und Anfragen zu schicken.</p>
                </div>
            </div>
            <form id="search-form" class="friend-search" autocomplete="off">
                <label class="games-search" for="search-q">
                    <span class="sr-only">Spieler suchen</span>
                    <?= icon('search', 14) ?>
                    <input type="text" id="search-q" placeholder="Benutzername suchen…" minlength="2" aria-label="Spieler suchen">
                </label>
                <button class="btn btn-primary" type="submit">Suchen</button>
            </form>
            <div id="search-results" class="mt-2"></div>
        </div>

        <div class="card mb-3">
            <div class="card-head">
                <div>
                    <h2>Spieleinladungen</h2>
                    <p class="card-sub">1v1-Herausforderungen und laufende Einladungen.</p>
                </div>
                <span id="invites-count" class="text-muted"></span>
            </div>
            <div id="invites-list"><p class="text-muted mb-0">Wird geladen…</p></div>
            <div id="challenges-list" class="mt-2"></div>
        </div>

        <div class="friends-grid">
            <div class="card">
                <div class="card-head">
                    <div>
                        <h2>Meine Freunde</h2>
                        <p class="card-sub">Eure gemeinsamen Partien und Ranglisten.</p>
                    </div>
                    <span id="friend-count" class="text-muted"></span>
                </div>
                <div id="friends-list"><p class="text-muted mb-0">Wird geladen…</p></div>
                <a class="card-link mt-2" href="<?= url('leaderboard.php?board=friends') ?>">Freundes-Rangliste ansehen <?= icon('arrow-right', 13) ?></a>
            </div>

            <div class="friends-rail">
                <div class="card">
                    <div class="card-head">
                        <h2>Anfragen</h2>
                        <span id="incoming-count" class="text-muted"></span>
                    </div>
                    <div id="incoming-list"><p class="text-muted mb-0">Wird geladen…</p></div>
                </div>

                <div class="card">
                    <div class="card-head">
                        <h2>Gesendet</h2>
                        <span id="outgoing-count" class="text-muted"></span>
                    </div>
                    <div id="outgoing-list"><p class="text-muted mb-0">Wird geladen…</p></div>
                </div>
            </div>
        </div>
    </div>

    <?= versus_picker_modal() ?>
</main>

<script>
(function () {
    'use strict';

    const esc = Platform.escapeHtml;

    function userRow(u, relation) {
        const profileHref = `<?= url('profile.php') ?>?u=${encodeURIComponent(u.username)}`;
        let action = '';
        if (relation === 'none')       action = `<button class="btn btn-secondary btn-sm" data-act="send" data-uid="${u.id}">+ Anfragen</button>`;
        if (relation === 'friends')    action = `<button class="btn btn-primary btn-sm" data-versus-pick="${u.id}" data-versus-name="${esc(u.username)}" title="Zu einer 1v1-Partie herausfordern">1v1</button> <button class="btn btn-danger btn-sm" data-act="remove" data-uid="${u.id}">Entfernen</button>`;
        if (relation === 'outgoing')   action = `<button class="btn btn-ghost btn-sm" data-act="cancel" data-uid="${u.id}">Zurückziehen</button>`;
        if (relation === 'incoming')   action = `<button class="btn btn-success btn-sm" data-act="accept" data-uid="${u.id}">Annehmen</button> <button class="btn btn-ghost btn-sm" data-act="decline" data-uid="${u.id}">Ablehnen</button>`;

        return `
        <div class="friend-row flex items-center gap-1 mb-1" style="padding:10px 12px; background:var(--bg-soft); border:1px solid var(--border); border-radius:var(--radius-sm);">
            <span class="online-dot ${u.online ? '' : 'offline'}" title="${u.online ? 'Online' : 'Offline'}"></span>
            <div class="friend-row-main">
                <a class="friend-row-avatar" href="${profileHref}" aria-label="Profil von @${esc(u.username)}">${avatarHtml(u)}</a>
                <span class="friend-row-body">
                    <span class="friend-row-name-line">
                        <a class="friend-name-link" href="${profileHref}"><strong>${Platform.userNameHtml(u)}</strong></a>${Platform.titleChipHtml(u)}${Platform.miniShowcaseHtml(u)}
                    </span>
                    <span class="text-muted" style="font-size:.78rem;">Lv. ${u.level} · ${u.points.toLocaleString('de-DE')} Punkte</span>
                </span>
            </div>
            <div class="friend-row-actions">${action}</div>
        </div>`;
    }

    function avatarHtml(u) {
        // Preset wird serverseitig konsistent berechnet (identisch zu PHP avatar_html)
        const preset = u.preset || 'a1';
        const initial = esc((u.username || '?').charAt(0).toUpperCase());
        return `<span class="avatar ${preset}" style="width:40px;height:40px;font-size:16px;">${initial}</span>`;
    }

    async function loadList() {
        const res = await Platform.post('/friends.php?action=list', null);
        if (!res.ok) return;

        document.getElementById('friend-count').textContent  = res.friends.length ? `(${res.friends.length})` : '';
        document.getElementById('incoming-count').textContent = res.incoming.length ? `(${res.incoming.length})` : '';
        document.getElementById('outgoing-count').textContent = res.outgoing.length ? `(${res.outgoing.length})` : '';

        document.getElementById('friends-list').innerHTML =
            res.friends.length ? res.friends.map(u => userRow(u, 'friends')).join('')
            : '<p class="text-muted mb-0">Noch keine Freunde. Nutze die Spielersuche oben!</p>';
        document.getElementById('incoming-list').innerHTML =
            res.incoming.length ? res.incoming.map(u => userRow(u, 'incoming')).join('')
            : '<p class="text-muted mb-0">Keine offenen Anfragen.</p>';
        document.getElementById('outgoing-list').innerHTML =
            res.outgoing.length ? res.outgoing.map(u => userRow(u, 'outgoing')).join('')
            : '<p class="text-muted mb-0">Keine gesendeten Anfragen.</p>';
    }

    // ------------------------------------------------------------ Spieleinladungen (1v1)

    function inviteRow(inv) {
        const f = inv.from;
        const profileHref = `<?= url('profile.php') ?>?u=${encodeURIComponent(f.username)}`;
        return `
        <div class="friend-row flex items-center gap-1 mb-1" style="padding:10px 12px; background:var(--bg-soft); border:1px solid var(--border); border-radius:var(--radius-sm);">
            <span class="online-dot ${f.online ? '' : 'offline'}"></span>
            <div class="friend-row-main">
                <a class="friend-row-avatar" href="${profileHref}" aria-label="Profil von @${esc(f.username)}">${avatarHtml(f)}</a>
                <span class="friend-row-body">
                    <span class="friend-row-name-line">
                        <a class="friend-name-link" href="${profileHref}"><strong>${Platform.userNameHtml(f)}</strong></a>${Platform.titleChipHtml(f)}${Platform.miniShowcaseHtml(f)}
                        <span class="friend-row-text">fordert dich heraus</span>
                    </span>
                    <span class="text-muted" style="font-size:.78rem;">${esc(inv.game_name)} · Lv. ${f.level}</span>
                </span>
            </div>
            <div class="friend-row-actions">
                <button class="btn btn-success btn-sm" data-iact="invite-accept" data-iid="${inv.invitation_id}">Annehmen &amp; spielen</button>
                <button class="btn btn-ghost btn-sm" data-iact="invite-decline" data-iid="${inv.invitation_id}">Ablehnen</button>
            </div>
        </div>`;
    }

    function challengeRow(c) {
        const t = c.to;
        const profileHref = `<?= url('profile.php') ?>?u=${encodeURIComponent(t.username)}`;
        return `
        <div class="friend-row flex items-center gap-1 mb-1" style="padding:8px 12px; background:var(--bg-soft); border:1px solid var(--border); border-radius:var(--radius-sm);">
            <div class="friend-row-main">
                <a class="friend-row-avatar" href="${profileHref}" aria-label="Profil von @${esc(t.username)}">${avatarHtml(t)}</a>
                <span class="friend-row-body">
                    <span class="friend-row-name-line">
                        <span class="friend-row-text">Deine Herausforderung an</span>
                        <a class="friend-name-link" href="${profileHref}"><strong>${Platform.userNameHtml(t)}</strong></a>${Platform.titleChipHtml(t)}${Platform.miniShowcaseHtml(t)}
                    </span>
                    <span class="text-muted" style="font-size:.78rem;">${esc(c.game_name)} · wartet auf Annahme…</span>
                </span>
            </div>
            <div class="friend-row-actions">
                <button class="btn btn-ghost btn-sm" data-iact="invite-cancel" data-iid="${c.invitation_id}">Abbrechen</button>
            </div>
        </div>`;
    }

    async function loadInvites() {
        const res = await Platform.post('/invites.php?action=list', null);
        if (!res.ok) return;

        const inBox = document.getElementById('invites-list');
        const outBox = document.getElementById('challenges-list');
        const count = document.getElementById('invites-count');

        const incoming = res.incoming || [];
        const outgoing = res.outgoing || [];
        const accepted = res.outgoing_accepted || [];

        count.textContent = (incoming.length + outgoing.length) ? `(${incoming.length + outgoing.length})` : '';

        let outHtml = incoming.length ? incoming.map(inviteRow).join('') : '';
        // Bereits angenommene Herausforderungen → direkt zur Partie
        accepted.forEach(c => {
            outHtml += `
            <div class="friend-row flex items-center gap-1 mb-1" style="padding:10px 12px; background:rgba(52,211,153,.08); border:1px solid rgba(52,211,153,.35); border-radius:var(--radius-sm);">
                <span class="friend-row-main friend-row-status">
                    <a class="friend-name-link" href="<?= url('profile.php') ?>?u=${encodeURIComponent(c.to.username)}"><strong>${Platform.userNameHtml(c.to)}</strong></a>${Platform.titleChipHtml(c.to)}${Platform.miniShowcaseHtml(c.to)}
                    <span class="friend-row-text">hat angenommen!</span>
                </span>
                <a class="btn btn-success btn-sm" href="${encodeURI(c.url)}">Zum Spiel</a>
            </div>`;
        });
        inBox.innerHTML = outHtml || '<p class="text-muted mb-0">Keine offenen Spieleinladungen. Fordere Freunde mit 1v1 heraus.</p>';

        outBox.innerHTML = outgoing.length
            ? '<h4 class="text-muted" style="font-size:.8rem; margin:10px 0 6px;">GESSEND</h4>' + outgoing.map(challengeRow).join('')
            : '';
    }

    // Die gemeinsame Spielwahl (assets/js/versus-picker.js) meldet den Versand
    // als Event – die Einladungsliste wird danach aufgefrischt.
    document.addEventListener('versus:challenge-sent', function () { loadInvites(); });

    // Klick-Delegation für Einladungs-Buttons
    document.addEventListener('click', async function (e) {
        const ibtn = e.target.closest('[data-iact]');
        if (!ibtn) return;
        const iact = ibtn.dataset.iact, iid = ibtn.dataset.iid;
        ibtn.disabled = true;

        if (iact === 'invite-accept') {
            const res = await Platform.post('/invites.php', { action: 'accept', invitation_id: iid });
            if (res.ok && res.url) {
                Platform.toast('Partie gestartet!', 'success');
                window.location.href = res.url;
            } else {
                Platform.toast(res.error || 'Fehler.', 'error');
                ibtn.disabled = false;
                await loadInvites();
            }
            return;
        }
        if (iact === 'invite-decline' || iact === 'invite-cancel') {
            const res = await Platform.post('/invites.php', { action: iact === 'invite-decline' ? 'decline' : 'cancel', invitation_id: iid });
            if (res.ok) Platform.toast(res.message || 'Erledigt!', 'success');
            else Platform.toast(res.error || 'Fehler.', 'error');
            await loadInvites();
            return;
        }
    });

    // Klick-Delegation für alle Aktions-Buttons
    document.addEventListener('click', async function (e) {
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const act = btn.dataset.act, uid = btn.dataset.uid;
        btn.disabled = true;

        const res = await Platform.post('/friends.php', { action: act, user_id: uid });
        if (res.ok) Platform.toast(res.message || 'Erledigt!', 'success');
        else { Platform.toast(res.error || 'Fehler.', 'error'); btn.disabled = false; return; }
        await loadList();
        await doSearch(currentQuery, false);
    });

    // Suche
    let currentQuery = '';
    async function doSearch(q, showEmpty) {
        currentQuery = q;
        const box = document.getElementById('search-results');
        if (!q || q.length < 2) { box.innerHTML = ''; return; }
        const res = await Platform.post('/friends.php', { action: 'search', q: q });
        if (!res.ok) { box.innerHTML = `<div class="alert alert-error">${esc(res.error)}</div>`; return; }
        if (!res.results.length) {
            box.innerHTML = showEmpty ? '<p class="text-muted mb-0">Keine Spieler gefunden.</p>' : '';
            return;
        }
        box.innerHTML = res.results.map(u => userRow(u, u.relation)).join('');
    }

    document.getElementById('search-form').addEventListener('submit', function (e) {
        e.preventDefault();
        doSearch(document.getElementById('search-q').value.trim(), true);
    });

    loadList();
    loadInvites();
})();
</script>

<?php page_footer();
