/* =========================================================================
   Secure Notes · NodePulse — client logic
   - Board notes: titles listed, body fetched on "reveal" (consumes a view).
   - Link-only notes: AES-256-GCM in the browser, key only in the URL fragment.
   - Private notes: PBKDF2-SHA256 -> 512 bits = AES-256-GCM key + auth token.
   All rendering uses textContent / DOM nodes (no innerHTML with user data).
   ========================================================================= */
(function () {
    'use strict';

    const CFG = JSON.parse(document.body.dataset.config || '{}');
    const API_URL = 'api.php';
    const AAD_LINK = new TextEncoder().encode('securenotes/link/v1');
    const AAD_PRIV = new TextEncoder().encode('securenotes/private/v1');
    const ID_RE = /^[a-f0-9]{32}$/;
    const KEY_RE = /^[A-Za-z0-9_-]{43}$/;      // 32 bytes, base64url, no padding
    const MIN_PASSWORD = 10;

    const $ = (id) => document.getElementById(id);
    const baseUrl = location.origin + location.pathname;

    const state = {
        notes: [],              // board list from the server
        revealed: new Map(),    // id -> revealed note (kept for this page session)
        open: new Set(),        // ids currently expanded
        sort: 'newest',
        offset: 0,              // serverNow - clientNow
        focusId: null,          // note to expand after loading (#n= links)
        priv: null,             // { id, auth } of the opened private note
        linkNote: null,         // { id, key } for #s= links
    };

    /* ================= Utilities ================= */

    const nowServer = () => Math.floor(Date.now() / 1000) + state.offset;

    function formatLeft(sec) {
        if (sec <= 0) return 'expired';
        if (sec < 60) return sec + 's';
        if (sec < 3600) return Math.floor(sec / 60) + 'm';
        if (sec < 86400) { const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60); return h + 'h' + (m ? ' ' + m + 'm' : ''); }
        const d = Math.floor(sec / 86400), h = Math.floor((sec % 86400) / 3600);
        return d + 'd' + (h ? ' ' + h + 'h' : '');
    }
    const formatDate = (unix) => new Date(unix * 1000).toLocaleString();
    const viewsText = (v) => v === null ? 'unlimited views' : (v === 1 ? '1 view left' : v + ' views left');

    function el(tag, cls, text) {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    }

    function setMsg(node, text, kind) {
        node.textContent = text || '';
        node.classList.toggle('is-ok', kind === 'ok');
        node.classList.toggle('is-error', kind === 'error');
    }

    let toastTimer = null;
    function toast(text, kind) {
        const t = $('toast');
        t.textContent = text;
        t.className = 'sn-toast show' + (kind === 'error' ? ' is-error' : '');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => t.classList.remove('show'), 2600);
    }

    async function copyText(text) {
        try {
            await navigator.clipboard.writeText(text);
        } catch (e) {
            const ta = el('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            ta.remove();
        }
        toast('Copied to clipboard');
    }

    function setBusy(btn, busy, label) {
        btn.disabled = busy;
        btn.classList.toggle('is-loading', busy);
        if (label) btn.querySelector('.btn-label').textContent = label;
    }

    // XSS-safe linkifier: builds text and <a> nodes, http/https only.
    const URL_RE = /\b((?:https?:\/\/|www\.)[^\s<>"']+)/gi;
    function linkify(container, raw) {
        container.textContent = '';
        let last = 0, m;
        URL_RE.lastIndex = 0;
        while ((m = URL_RE.exec(raw)) !== null) {
            if (m.index > last) container.appendChild(document.createTextNode(raw.slice(last, m.index)));
            let url = m[1], trail = '';
            const tm = url.match(/[),.!?;:]+$/);
            if (tm) { trail = tm[0]; url = url.slice(0, -trail.length); }
            const href = url.startsWith('www.') ? 'https://' + url : url;
            if (/^https?:\/\//i.test(href)) {
                const a = el('a', '', url);
                a.href = href;
                a.target = '_blank';
                a.rel = 'noopener noreferrer ugc';
                container.appendChild(a);
            } else {
                container.appendChild(document.createTextNode(url));
            }
            if (trail) container.appendChild(document.createTextNode(trail));
            last = m.index + m[0].length;
        }
        if (last < raw.length) container.appendChild(document.createTextNode(raw.slice(last)));
    }

    /* ================= Encoding + crypto ================= */

    function b64(u8) {
        let s = '';
        for (let i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000));
        return btoa(s);
    }
    function unb64(str) {
        const s = atob(str), u8 = new Uint8Array(s.length);
        for (let i = 0; i < s.length; i++) u8[i] = s.charCodeAt(i);
        return u8;
    }
    const b64url = (u8) => b64(u8).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    const unb64url = (s) => unb64(s.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - s.length % 4) % 4));
    const rand = (n) => crypto.getRandomValues(new Uint8Array(n));
    const enc = (o) => new TextEncoder().encode(JSON.stringify(o));
    const dec = (buf) => JSON.parse(new TextDecoder().decode(buf));

    async function aesKey(raw) {
        return crypto.subtle.importKey('raw', raw, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']);
    }

    async function linkEncrypt(payload) {
        const keyRaw = rand(32), iv = rand(12);
        const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: AAD_LINK }, await aesKey(keyRaw), enc(payload));
        return { iv: b64(iv), ct: b64(new Uint8Array(ct)), key: b64url(keyRaw) };
    }

    async function linkDecrypt(ivB64, ctB64, keyStr) {
        const pt = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64(ivB64), additionalData: AAD_LINK },
                                               await aesKey(unb64url(keyStr)), unb64(ctB64));
        return dec(pt);
    }

    // PBKDF2 -> 64 bytes: [0..32) AES-GCM key, [32..64) server auth token.
    async function privDerive(password, salt, iterations) {
        const material = await crypto.subtle.importKey('raw', new TextEncoder().encode(password.normalize('NFC')),
                                                       'PBKDF2', false, ['deriveBits']);
        const bits = new Uint8Array(await crypto.subtle.deriveBits(
            { name: 'PBKDF2', hash: 'SHA-256', salt, iterations }, material, 512));
        const key = await aesKey(bits.slice(0, 32));
        const auth = b64(bits.slice(32));
        bits.fill(0);
        return { key, auth };
    }

    /* ================= API ================= */

    async function api(payload) {
        let res, data;
        try {
            res = await fetch(API_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
                credentials: 'same-origin',
                cache: 'no-store',
            });
        } catch (e) {
            throw new Error('Network error. Check your connection.');
        }
        try { data = await res.json(); } catch (e) { throw new Error('Unexpected server response (' + res.status + ')'); }
        if (!data.success) {
            const err = new Error(data.message || 'Request failed');
            err.status = res.status;
            throw err;
        }
        return data;
    }

    /* ================= Navigation ================= */

    function showView(name) {
        document.querySelectorAll('.sn-view').forEach(v => v.classList.toggle('hidden', v.id !== 'view-' + name));
        document.querySelectorAll('.sn-tab').forEach(t => t.classList.toggle('is-active', t.dataset.view === name));
        if (name === 'board') loadBoard();
    }

    /* ================= Board ================= */

    async function loadBoard() {
        try {
            const data = await api({ action: 'list' });
            state.offset = data.now - Math.floor(Date.now() / 1000);
            const ids = new Set(data.notes.map(n => n.id));
            // Notes revealed in this session stay readable even if they are gone now.
            state.revealed.forEach((r, id) => { if (!ids.has(id)) data.notes.push(Object.assign({ gone: true }, r)); });
            state.notes = data.notes;
            setMsg($('boardMsg'), '');
            renderBoard();
            if (state.focusId) {
                const id = state.focusId;
                state.focusId = null;
                if (state.notes.some(n => n.id === id)) { toggleNote(id, true); scrollToNote(id); }
                else setMsg($('boardMsg'), 'The linked note no longer exists: it expired or reached its view limit.', 'error');
            }
        } catch (e) {
            setMsg($('boardMsg'), e.message, 'error');
        }
    }

    function sortedNotes() {
        const list = state.notes.slice();
        if (state.sort === 'soonest') list.sort((a, b) => a.expires - b.expires);
        else list.sort((a, b) => b.created - a.created);
        return list;
    }

    function renderBoard() {
        const ul = $('noteList');
        ul.textContent = '';
        const list = sortedNotes();
        $('noteCount').textContent = list.filter(n => !n.gone).length;
        $('emptyState').classList.toggle('hidden', list.length > 0);
        const frag = document.createDocumentFragment();
        list.forEach(n => frag.appendChild(buildNote(n)));
        ul.appendChild(frag);
    }

    function buildNote(n) {
        const li = el('li', 'note');
        li.dataset.id = n.id;
        li.dataset.expires = n.expires;
        if (state.open.has(n.id)) li.classList.add('is-open');
        if (n.gone) li.classList.add('is-gone');

        const head = el('div', 'note-head');
        head.setAttribute('role', 'button');
        head.setAttribute('tabindex', '0');
        head.setAttribute('aria-expanded', state.open.has(n.id) ? 'true' : 'false');
        head.appendChild(el('span', 'note-dot'));
        head.appendChild(el('span', 'note-title', n.title));
        const meta = el('span', 'note-meta');
        meta.appendChild(el('span', 'badge badge-ttl'));
        meta.appendChild(el('span', 'badge badge-views', n.gone ? 'deleted' : viewsText(n.views_left)));
        head.appendChild(meta);
        head.appendChild(el('span', 'note-caret', '\u25BE'));

        const body = el('div', 'note-body');
        li.appendChild(head);
        li.appendChild(body);
        fillNoteBody(body, n);

        const toggle = () => toggleNote(n.id);
        head.addEventListener('click', toggle);
        head.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });

        updateCountdown(li);
        return li;
    }

    function fillNoteBody(body, n) {
        body.textContent = '';
        const r = state.revealed.get(n.id);
        if (r) {
            const text = el('div', 'sn-note-text');
            linkify(text, r.body);
            body.appendChild(text);
            if (r.views_left === 0) {
                body.appendChild(el('p', 'sn-notice', 'This was the last allowed view: the note has been deleted from the server. Copy it now if you need it.'));
            }
            const foot = el('div', 'sn-note-foot');
            foot.appendChild(el('span', '', 'Created ' + formatDate(r.created)));
            foot.appendChild(el('span', '', 'Expires ' + formatDate(r.expires)));
            body.appendChild(foot);
            const actions = el('div', 'sn-actions');
            const cBtn = el('button', 'btn-ghost', 'Copy text');
            cBtn.type = 'button';
            cBtn.addEventListener('click', () => copyText(r.body));
            actions.appendChild(cBtn);
            if (!n.gone && r.views_left !== 0) {
                const lBtn = el('button', 'btn-ghost', 'Copy link');
                lBtn.type = 'button';
                lBtn.addEventListener('click', () => copyText(baseUrl + '#n=' + n.id));
                actions.appendChild(lBtn);
            }
            body.appendChild(actions);
            return;
        }
        // Not revealed yet: explain the cost of reading when views are limited.
        const p = el('p', 'sn-hint', n.views_left === null
            ? 'Opening…'
            : n.views_left === 1
            ? 'This note can be read only one more time. Once you reveal it, it is deleted for everyone.'
            : 'Reading this note uses 1 of its ' + n.views_left + ' remaining views.');
        const btn = el('button', 'btn-primary');
        btn.type = 'button';
        btn.appendChild(el('span', 'btn-label', 'Reveal note'));
        btn.appendChild(el('span', 'btn-spinner'));
        btn.addEventListener('click', () => revealBoardNote(n.id, btn));
        const msg = el('p', 'sn-msg');
        body.appendChild(p);
        const act = el('div', 'sn-actions');
        act.appendChild(btn);
        act.appendChild(msg);
        body.appendChild(act);
    }

    function findLi(id) {
        return document.querySelector('.note[data-id="' + id + '"]');
    }

    function scrollToNote(id) {
        const li = findLi(id);
        if (li) li.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    function toggleNote(id, forceOpen) {
        const li = findLi(id);
        if (!li) return;
        const open = forceOpen === true ? true : !li.classList.contains('is-open');
        li.classList.toggle('is-open', open);
        li.querySelector('.note-head').setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) state.open.add(id); else state.open.delete(id);
        const n = state.notes.find(x => x.id === id);
        // Unlimited notes cost nothing to read: reveal right away.
        if (open && n && !n.gone && n.views_left === null && !state.revealed.has(id)) {
            revealBoardNote(id, li.querySelector('.note-body .btn-primary'));
        }
    }

    async function revealBoardNote(id, btn) {
        if (btn) setBusy(btn, true);
        try {
            const r = await api({ action: 'open', id });
            state.revealed.set(id, { id, title: r.title, body: r.body, created: r.created, expires: r.expires, views_left: r.views_left });
            const n = state.notes.find(x => x.id === id);
            if (n) { n.views_left = r.views_left; if (r.views_left === 0) n.gone = true; }
            const li = findLi(id);
            if (li && n) li.replaceWith(buildNote(n));
            $('noteCount').textContent = state.notes.filter(x => !x.gone).length;
        } catch (e) {
            if (btn) setBusy(btn, false);
            if (e.status === 404) { toast(e.message, 'error'); loadBoard(); }
            else {
                const msg = btn && btn.parentElement.querySelector('.sn-msg');
                if (msg) setMsg(msg, e.message, 'error'); else toast(e.message, 'error');
            }
        }
    }

    function updateCountdown(li) {
        const left = parseInt(li.dataset.expires, 10) - nowServer();
        const badge = li.querySelector('.badge-ttl');
        if (badge) badge.textContent = left > 0 ? formatLeft(left) + ' left' : 'expired';
        li.classList.toggle('urgent', left > 0 && left <= 120);
        li.classList.toggle('expiring', left > 120 && left <= 900);
    }

    function tick() {
        if ($('view-board').classList.contains('hidden')) return;
        let refresh = false;
        document.querySelectorAll('.note').forEach(li => {
            updateCountdown(li);
            if (!li.classList.contains('is-gone') && parseInt(li.dataset.expires, 10) <= nowServer()) refresh = true;
        });
        if (refresh) loadBoard();   // the reload also purges the expired note server-side
    }

    /* ================= New note ================= */

    function currentKind() { return document.querySelector('input[name="kind"]:checked').value; }

    function syncNewForm() {
        const priv = currentKind() === 'private';
        const linkOnly = $('fLinkOnly').checked;
        $('publicOpts').classList.toggle('hidden', priv);
        $('privateOpts').classList.toggle('hidden', !priv);
        const max = priv ? CFG.maxPrivateText : CFG.maxBody;
        $('fBody').maxLength = max;
        $('bodyMax').textContent = max;
        $('submitBtn').querySelector('.btn-label').textContent = priv ? 'Encrypt & save' : (linkOnly ? 'Create secret link' : 'Publish to the board');
        updateCounters();
    }

    function updateCounters() {
        const pairs = [[$('fTitle'), $('titleCount'), CFG.maxTitle], [$('fBody'), $('bodyCount'), $('fBody').maxLength]];
        pairs.forEach(([input, counter, max]) => {
            const len = input.value.length;
            counter.textContent = len;
            counter.parentElement.classList.toggle('is-warn', len > max * 0.85);
        });
    }

    function passwordScore(p) {
        if (!p) return 0;
        let s = 0;
        if (p.length >= MIN_PASSWORD) s++;
        if (p.length >= 14) s++;
        if (p.length >= 20) s++;
        const classes = [/[a-z]/, /[A-Z]/, /[0-9]/, /[^A-Za-z0-9]/].filter(r => r.test(p)).length;
        if (classes >= 3) s++;
        if (/^(.)\1+$/.test(p) || /^(?:password|123456|qwerty)/i.test(p)) s = 0;
        return Math.min(s, 4);
    }

    function updateStrength() {
        const p = $('fPass').value;
        const s = p.length < MIN_PASSWORD ? (p ? 0.5 : 0) : passwordScore(p);
        const labels = ['', 'Fair', 'Good', 'Strong', 'Very strong'];
        $('strengthBar').style.width = (s / 4 * 100) + '%';
        $('strengthBar').dataset.score = Math.ceil(s);
        $('strengthLabel').textContent = !p ? '' : (p.length < MIN_PASSWORD ? 'Too short (' + p.length + '/' + MIN_PASSWORD + ')' : labels[s] || 'Weak');
    }

    function selectedRadio(name) {
        const r = document.querySelector('input[name="' + name + '"]:checked');
        return r ? parseInt(r.value, 10) : null;
    }

    function showResult(opts) {
        $('newForm').classList.add('hidden');
        $('newResult').classList.remove('hidden');
        $('resTitle').textContent = opts.title;
        $('resText').textContent = opts.text;
        $('resLabel1').textContent = opts.label1;
        $('resValue1').value = opts.value1;
        $('resRow2').classList.toggle('hidden', !opts.value2);
        $('resLabel2').textContent = opts.label2 || '';
        $('resValue2').value = opts.value2 || '';
    }

    function resetNewForm() {
        $('newForm').reset();
        $('newForm').classList.remove('hidden');
        $('newResult').classList.add('hidden');
        $('resValue1').value = ''; $('resValue2').value = '';
        syncNewForm();
        updateStrength();
    }

    async function submitNew(e) {
        e.preventDefault();
        const msg = $('formMsg');
        const kind = currentKind();
        const title = $('fTitle').value.trim();
        const body = $('fBody').value.trim();

        if (!title) return setMsg(msg, 'Please enter a title.', 'error');
        if (!body) return setMsg(msg, 'Please write some text.', 'error');
        if (title.length > CFG.maxTitle) return setMsg(msg, 'The title is too long.', 'error');
        if (body.length > $('fBody').maxLength) return setMsg(msg, 'The text is too long.', 'error');

        const pass = $('fPass').value;
        const ttl = selectedRadio('ttl'), views = selectedRadio('views');
        if (kind === 'private') {
            if (pass.length < MIN_PASSWORD) return setMsg(msg, 'The password must be at least ' + MIN_PASSWORD + ' characters.', 'error');
            if (pass !== $('fPass2').value) return setMsg(msg, 'The two passwords do not match.', 'error');
        } else {
            if (ttl === null) return setMsg(msg, 'Choose when the note disappears.', 'error');
            if (views === null) return setMsg(msg, 'Choose how many times it can be read.', 'error');
        }

        const btn = $('submitBtn');
        let ok = false;
        try {
            if (kind === 'private') {
                setBusy(btn, true, 'Encrypting…');
                setMsg(msg, '');
                const salt = rand(16), iv = rand(12);
                const { key, auth } = await privDerive(pass, salt, CFG.iterations);
                const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: AAD_PRIV }, key, enc({ t: title, b: body }));
                const r = await api({ action: 'private_create', salt: b64(salt), iv: b64(iv), ct: b64(new Uint8Array(ct)), auth, iterations: CFG.iterations });
                showResult({
                    title: 'Private note saved',
                    text: 'Save the note ID somewhere safe. To read the note you need both the ID and your password.',
                    label1: 'Note ID', value1: r.id,
                    label2: 'Shortcut link (still asks for the password)', value2: baseUrl + '#p=' + r.id,
                });
            } else {
                const linkOnly = $('fLinkOnly').checked;
                setBusy(btn, true);
                setMsg(msg, '');
                const when = formatLeft(ttl);
                const limit = views === 0 ? '' : ' or after ' + (views === 1 ? '1 view' : views + ' views');
                if (linkOnly) {
                    const sealed = await linkEncrypt({ t: title, b: body });
                    const r = await api({ action: 'create_public', listed: false, iv: sealed.iv, ct: sealed.ct, ttl, max_views: views });
                    showResult({
                        title: 'Secret link created',
                        text: 'Send this link to the person who should read the note. The decryption key is inside the link and is not stored anywhere: this is the only time you can copy it. The note disappears in ' + when + limit + '.',
                        label1: 'Secret link', value1: baseUrl + '#s=' + r.id + '.' + sealed.key,
                    });
                } else {
                    const r = await api({ action: 'create_public', listed: true, title, body, ttl, max_views: views });
                    showResult({
                        title: 'Note published',
                        text: 'Your note is on the public board. It disappears in ' + when + limit + '.',
                        label1: 'Direct link', value1: baseUrl + '#n=' + r.id,
                    });
                }
            }
            ok = true;
        } catch (err) {
            setMsg(msg, err.message || 'Something went wrong.', 'error');
        } finally {
            setBusy(btn, false);
            syncNewForm();
            if (ok) {
                // Clear the note and password from the form once it is saved.
                $('newForm').reset();
                syncNewForm();
                setMsg(msg, '');
            }
            updateStrength();
        }
    }

    /* ================= Private notes ================= */

    async function openPrivate(e) {
        e.preventDefault();
        const msg = $('privMsg');
        const id = $('pId').value.trim().toLowerCase();
        const pass = $('pPass').value;
        if (!ID_RE.test(id)) return setMsg(msg, 'The note ID must be 32 characters (0-9, a-f).', 'error');
        if (!pass) return setMsg(msg, 'Please enter the password.', 'error');

        const btn = $('openBtn');
        setBusy(btn, true, 'Decrypting…');
        setMsg(msg, '');
        try {
            const p = await api({ action: 'private_salt', id });
            const { key, auth } = await privDerive(pass, unb64(p.salt), p.iterations);
            const r = await api({ action: 'private_open', id, auth });
            let note;
            try {
                note = dec(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64(r.iv), additionalData: AAD_PRIV }, key, unb64(r.ct)));
            } catch (x) {
                throw new Error('The note could not be decrypted (corrupted data).');
            }
            state.priv = { id, auth };
            $('pPass').value = '';
            $('privTitle').textContent = note.t;
            linkify($('privText'), note.b);
            state.priv.body = note.b;
            $('privCreated').textContent = 'Created ' + formatDate(r.created);
            $('privForm').classList.add('hidden');
            $('privResult').classList.remove('hidden');
        } catch (err) {
            setMsg(msg, err.message, 'error');
        } finally {
            setBusy(btn, false, 'Decrypt');
        }
    }

    function closePrivate() {
        state.priv = null;
        $('privTitle').textContent = '';
        $('privText').textContent = '';
        $('privResult').classList.add('hidden');
        $('privForm').classList.remove('hidden');
        setMsg($('privMsg'), '');
    }

    async function deletePrivate() {
        if (!state.priv) return;
        if (!confirm('Delete this note permanently? This cannot be undone.')) return;
        try {
            await api({ action: 'private_delete', id: state.priv.id, auth: state.priv.auth });
            closePrivate();
            $('pId').value = '';
            setMsg($('privMsg'), 'The note has been deleted.', 'ok');
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    /* ================= Link-only notes ================= */

    async function initLinkView(id, key) {
        state.linkNote = { id, key };
        showView('link');
        const info = $('linkInfo');
        if (!ID_RE.test(id) || !KEY_RE.test(key)) {
            info.textContent = 'This link is incomplete or damaged. Ask the sender to copy it again.';
            return;
        }
        try {
            const p = await api({ action: 'peek', id });
            state.offset = p.now - Math.floor(Date.now() / 1000);
            const left = formatLeft(p.expires - p.now);
            if (p.views_left === null) info.textContent = 'This note can be read until it expires in ' + left + '.';
            else if (p.views_left === 1) info.textContent = 'This note can be read only once. After you reveal it, it is destroyed. Make sure you can copy it.';
            else info.textContent = 'This note can be read ' + p.views_left + ' more times and expires in ' + left + '.';
            $('revealBtn').classList.remove('hidden');
        } catch (err) {
            info.textContent = err.message;
        }
    }

    async function revealLink() {
        const { id, key } = state.linkNote;
        const btn = $('revealBtn');
        setBusy(btn, true);
        try {
            const r = await api({ action: 'open', id });
            let note;
            try { note = await linkDecrypt(r.iv, r.ct, key); }
            catch (x) { throw new Error('The note could not be decrypted: the link key is wrong or damaged.'); }
            $('linkIntro').classList.add('hidden');
            $('linkTitle').textContent = note.t;
            linkify($('linkText'), note.b);
            state.linkNote.body = note.b;
            $('linkFoot').textContent = r.views_left === 0
                ? 'This was the last view: the note has been destroyed on the server.'
                : (r.views_left === null ? 'Expires ' + formatDate(r.expires) : viewsText(r.views_left) + ' · expires ' + formatDate(r.expires));
            $('linkResult').classList.remove('hidden');
        } catch (err) {
            setBusy(btn, false);
            setMsg($('linkMsg'), err.message, 'error');
        }
    }

    /* ================= Boot ================= */

    function readFragment() {
        const h = location.hash.slice(1);
        // Strip the fragment right away: it may carry a decryption key and
        // must not linger in the address bar, history or saved return paths.
        if (h) history.replaceState(null, '', location.pathname + location.search);
        const m = /^([nsp])=(.+)$/.exec(h);
        return m ? { type: m[1], value: m[2] } : null;
    }

    function bind() {
        document.querySelectorAll('.sn-tab').forEach(t => t.addEventListener('click', () => showView(t.dataset.view)));
        document.querySelectorAll('[data-goto]').forEach(b => b.addEventListener('click', () => showView(b.dataset.goto)));
        document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', () => copyText($(b.dataset.copy).value)));

        document.querySelectorAll('.sn-seg-btn').forEach(b => b.addEventListener('click', () => {
            document.querySelectorAll('.sn-seg-btn').forEach(x => x.classList.toggle('is-active', x === b));
            state.sort = b.dataset.sort;
            renderBoard();
        }));
        $('refreshBtn').addEventListener('click', () => {
            $('refreshBtn').classList.add('is-spinning');
            loadBoard().finally(() => setTimeout(() => $('refreshBtn').classList.remove('is-spinning'), 400));
        });

        document.querySelectorAll('input[name="kind"]').forEach(r => r.addEventListener('change', () => { setMsg($('formMsg'), ''); syncNewForm(); }));
        $('fLinkOnly').addEventListener('change', syncNewForm);
        $('fTitle').addEventListener('input', updateCounters);
        $('fBody').addEventListener('input', updateCounters);
        $('fPass').addEventListener('input', updateStrength);
        $('newForm').addEventListener('submit', submitNew);
        $('anotherBtn').addEventListener('click', resetNewForm);

        $('privForm').addEventListener('submit', openPrivate);
        $('privClose').addEventListener('click', closePrivate);
        $('privDelete').addEventListener('click', deletePrivate);
        $('privCopy').addEventListener('click', () => state.priv && copyText(state.priv.body));

        $('revealBtn').addEventListener('click', revealLink);
        $('linkCopy').addEventListener('click', () => state.linkNote && copyText(state.linkNote.body));
    }

    function boot() {
        const frag = readFragment();
        bind();
        syncNewForm();
        setInterval(tick, 5000);

        if (!window.crypto || !crypto.subtle) {
            toast('This browser cannot encrypt: private and link-only notes need HTTPS or localhost.', 'error');
        }

        if (frag && frag.type === 's') {
            const dot = frag.value.indexOf('.');
            initLinkView(dot > 0 ? frag.value.slice(0, dot) : frag.value, dot > 0 ? frag.value.slice(dot + 1) : '');
        } else if (frag && frag.type === 'p') {
            showView('private');
            if (ID_RE.test(frag.value)) { $('pId').value = frag.value; $('pPass').focus(); }
        } else {
            if (frag && frag.type === 'n' && ID_RE.test(frag.value)) state.focusId = frag.value;
            showView('board');
        }
    }

    boot();
})();
