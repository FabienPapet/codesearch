/* CodeSearch — interactions légères (sans dépendance) */
(function () {
    'use strict';

    // ---------- raccourci "/" : focus sur la recherche ----------
    document.addEventListener('keydown', function (e) {
        if (e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey) {
            var tag = (document.activeElement && document.activeElement.tagName) || '';
            if (tag === 'INPUT' || tag === 'TEXTAREA') return;
            var q = document.getElementById('q');
            if (q) { e.preventDefault(); q.focus(); q.select(); }
        }
    });

    // ---------- chips de dépôts (page d'accueil) ----------
    document.querySelectorAll('.chip[data-q]').forEach(function (chip) {
        chip.addEventListener('click', function () {
            var q = document.getElementById('q');
            if (!q) return;
            q.value = chip.getAttribute('data-q');
            var form = q.closest('form');
            if (form) form.submit();
        });
    });

    // ---------- exploration GitHub / GitLab ----------
    var browseInput = document.getElementById('browse-q');
    var browseList = document.getElementById('browse-results');

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function browse(provider) {
        if (!browseList) return;
        var q = browseInput ? browseInput.value.trim() : '';
        browseList.innerHTML = '<li class="muted">Recherche…</li>';

        fetch('/api/browse?provider=' + encodeURIComponent(provider) + '&q=' + encodeURIComponent(q), {
            headers: { 'Accept': 'application/json' }
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                browseList.innerHTML = '';
                if (!data.ok) {
                    browseList.innerHTML = '<li class="muted">Erreur : ' + escapeHtml(data.error) + '</li>';
                    return;
                }
                if (!data.items || data.items.length === 0) {
                    browseList.innerHTML = '<li class="muted">Aucun résultat.</li>';
                    return;
                }
                data.items.forEach(function (item) {
                    var li = document.createElement('li');
                    li.innerHTML =
                        '<span class="badge">' + escapeHtml(provider) + '</span>' +
                        '<strong>' + escapeHtml(item.full_name || item.name) + '</strong>' +
                        '<span class="desc" title="' + escapeHtml(item.description) + '">' + escapeHtml(item.description) + '</span>' +
                        (item.stars != null ? '<span class="muted small">★ ' + item.stars + '</span>' : '');

                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'btn btn-sm';
                    btn.textContent = 'ajouter';
                    btn.addEventListener('click', function () { addItem(item, provider); });
                    li.appendChild(btn);
                    browseList.appendChild(li);
                });
            })
            .catch(function (e) {
                browseList.innerHTML = '<li class="muted">Erreur réseau : ' + escapeHtml(e.message) + '</li>';
            });
    }

    function addItem(item, provider) {
        // Formulaire caché POST /repos/add
        var form = document.createElement('form');
        form.method = 'post';
        form.action = '/repos/add';
        var url = document.createElement('input');
        url.type = 'hidden';
        url.name = 'url';
        url.value = item.url || '';
        form.appendChild(url);

        var tokenEnv = document.createElement('input');
        tokenEnv.type = 'hidden';
        tokenEnv.name = 'token_env';
        tokenEnv.value = provider === 'github' ? 'GITHUB_TOKEN' : 'GITLAB_TOKEN';
        form.appendChild(tokenEnv);

        document.body.appendChild(form);
        form.submit();
    }

    document.querySelectorAll('.browse [data-provider]').forEach(function (btn) {
        btn.addEventListener('click', function () { browse(btn.getAttribute('data-provider')); });
    });

    if (browseInput) {
        browseInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); browse('github'); }
        });
    }
})();
