<?php
/**
 * 2FA Vault — personal authenticator (Google Authenticator-style) kept on the node.
 * Logged-in users only (shared auth_gate session). Data and code generation: api.php.
 */
require_once __DIR__ . '/../auth_gate.php';

if (empty($_SESSION['tfa_csrf'])) $_SESSION['tfa_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['tfa_csrf'];
session_write_close();

header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#ffffff">
<title>Authenticator</title>
<style>
  :root {
    --bg: #fff; --fg: #111; --muted: #6b7280; --line: #e5e7eb; --card: #fff;
    --accent: #3b82f6; --accent-soft: #eff6ff; --danger: #dc2626; --sheet: #fff;
    --input: #fff; --shadow: 0 6px 24px rgba(0,0,0,.18);
  }
  @media (prefers-color-scheme: dark) {
    :root {
      --bg: #0f1115; --fg: #e5e7eb; --muted: #9ca3af; --line: #23262d; --card: #0f1115;
      --accent: #60a5fa; --accent-soft: #172033; --danger: #f87171; --sheet: #181b21;
      --input: #0f1115; --shadow: 0 6px 24px rgba(0,0,0,.6);
    }
  }
  * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
  html, body { margin: 0; background: var(--bg); color: var(--fg); }
  body { font-family: system-ui, sans-serif; max-width: 560px; margin: 0 auto; min-height: 100vh;
         padding-bottom: calc(96px + env(safe-area-inset-bottom)); }
  button { font: inherit; color: inherit; }
  .hidden { display: none !important; }

  /* Header */
  header { position: sticky; top: 0; z-index: 5; background: var(--bg); border-bottom: 1px solid var(--line);
           display: flex; align-items: center; gap: .25em; padding: .5em .5em; padding-top: calc(.5em + env(safe-area-inset-top)); }
  header h1 { flex: 1; font-size: 1.2em; margin: 0 .25em; font-weight: 600; }
  .icon-btn { background: none; border: 0; width: 44px; height: 44px; border-radius: 50%; font-size: 1.3em;
              display: inline-flex; align-items: center; justify-content: center; cursor: pointer; text-decoration: none; color: var(--fg); }
  .icon-btn:active { background: var(--line); }
  #searchBar { padding: .5em 1em; border-bottom: 1px solid var(--line); }
  input, select, textarea { width: 100%; padding: .7em; font: inherit; font-size: 16px; border: 1px solid var(--line);
         border-radius: 8px; background: var(--input); color: var(--fg); }
  input:focus, select:focus, textarea:focus { outline: 2px solid var(--accent); border-color: transparent; }
  textarea { font-family: monospace; font-size: 13px; min-height: 8em; resize: vertical; }

  /* Account list */
  #list { list-style: none; margin: 0; padding: 0; }
  .acct { display: flex; align-items: center; gap: .75em; padding: .9em 1em; border-bottom: 1px solid var(--line);
          cursor: pointer; user-select: none; }
  .acct:active { background: var(--accent-soft); }
  .avatar { flex: none; width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
            color: #fff; font-weight: 600; font-size: 1.1em; }
  .info { flex: 1; min-width: 0; }
  .label { font-size: .9em; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .label b { color: var(--fg); font-weight: 600; }
  .code { font-family: ui-monospace, monospace; font-size: 2em; letter-spacing: .06em; color: var(--accent); line-height: 1.2; }
  .acct.expiring .code { color: var(--danger); animation: blink 1s steps(2) infinite; }
  @keyframes blink { 50% { opacity: .45; } }
  .side { flex: none; display: flex; align-items: center; gap: .15em; }
  .pie { width: 26px; height: 26px; transform: rotate(-90deg); }
  .pie circle { fill: none; stroke-width: 26; stroke: var(--accent); transition: stroke-dashoffset .5s linear; }
  .pie .bg { stroke: var(--line); }
  .acct.expiring .pie circle:not(.bg) { stroke: var(--danger); }
  .more { width: 36px; height: 44px; font-size: 1.2em; color: var(--muted); }
  .empty { text-align: center; color: var(--muted); padding: 4em 2em; line-height: 1.6; }
  .empty .big { font-size: 3em; }

  /* FAB */
  #fab { position: fixed; right: max(1.25em, calc(50vw - 280px + 1.25em)); bottom: calc(1.25em + env(safe-area-inset-bottom));
         width: 60px; height: 60px; border-radius: 18px; border: 0; background: var(--accent); color: #fff; font-size: 2em;
         box-shadow: var(--shadow); cursor: pointer; z-index: 6; }
  #fab:active { transform: scale(.95); }

  /* Bottom sheet */
  #shade { position: fixed; inset: 0; background: rgba(0,0,0,.4); z-index: 10; }
  #sheet { position: fixed; left: 0; right: 0; bottom: 0; z-index: 11; max-width: 560px; margin: 0 auto; background: var(--sheet);
           border-radius: 16px 16px 0 0; box-shadow: var(--shadow); padding: .5em 1.25em calc(1.25em + env(safe-area-inset-bottom));
           max-height: 90vh; overflow-y: auto; }
  #sheet .grip { width: 40px; height: 4px; border-radius: 2px; background: var(--line); margin: .25em auto .75em; }
  #sheet h2 { font-size: 1.1em; margin: .25em 0 .75em; }
  #sheet p { color: var(--muted); font-size: .9em; line-height: 1.5; margin: .25em 0 .9em; }
  .menu-item { display: flex; align-items: center; gap: .9em; width: 100%; background: none; border: 0; padding: .9em .25em;
               font-size: 1em; text-align: left; cursor: pointer; border-radius: 8px; }
  .menu-item:active { background: var(--accent-soft); }
  .menu-item .mi { width: 1.6em; text-align: center; font-size: 1.2em; }
  .menu-item.danger { color: var(--danger); }
  .field { margin-bottom: .8em; }
  .field label { display: block; font-size: .85em; color: var(--muted); margin-bottom: .3em; }
  .row { display: flex; gap: .6em; }
  .row .field { flex: 1; }
  details { margin-bottom: .8em; }
  summary { cursor: pointer; color: var(--accent); font-size: .9em; padding: .3em 0 .6em; }
  .actions { display: flex; gap: .6em; justify-content: flex-end; margin-top: .5em; }
  .btn { padding: .7em 1.2em; border-radius: 10px; border: 1px solid var(--line); background: none; cursor: pointer; font-size: .95em; }
  .btn.primary { background: var(--accent); border-color: var(--accent); color: #fff; }
  .btn.danger { background: var(--danger); border-color: var(--danger); color: #fff; }
  .btn:disabled { opacity: .5; }
  .err { color: var(--danger); font-size: .88em; min-height: 1.2em; margin: .25em 0; }

  /* Scanner */
  #scanner { position: fixed; inset: 0; z-index: 20; background: #000; display: flex; flex-direction: column; }
  #scanner video { flex: 1; width: 100%; min-height: 0; object-fit: cover; }
  #scanFrame { position: absolute; top: 50%; left: 50%; width: min(70vw, 300px); aspect-ratio: 1; transform: translate(-50%, -60%);
               border: 3px solid rgba(255,255,255,.9); border-radius: 18px; box-shadow: 0 0 0 100vmax rgba(0,0,0,.45); pointer-events: none; }
  #scanBar { padding: 1em 1em calc(1em + env(safe-area-inset-bottom)); display: flex; gap: .6em; align-items: center; color: #fff; }
  #scanBar span { flex: 1; font-size: .9em; opacity: .85; }
  #scanBar .btn { color: #fff; border-color: rgba(255,255,255,.4); }

  /* Toast */
  #toast { position: fixed; left: 50%; bottom: calc(6.5em + env(safe-area-inset-bottom)); transform: translateX(-50%);
           background: #111; color: #fff; padding: .65em 1.1em; border-radius: 10px; font-size: .92em; z-index: 30;
           opacity: 0; transition: opacity .2s; pointer-events: none; max-width: 90vw; text-align: center; }
  #toast.show { opacity: .95; }
</style>
</head>
<body>

<header>
  <a class="icon-btn" href="./" title="Back to code generator" aria-label="Back">&#8249;</a>
  <h1>Authenticator</h1>
  <button class="icon-btn" id="searchBtn" title="Search" aria-label="Search">&#128269;</button>
  <button class="icon-btn" id="menuBtn" title="Menu" aria-label="Menu">&#8942;</button>
</header>
<div id="searchBar" class="hidden"><input id="search" type="search" placeholder="Search accounts" autocomplete="off"></div>

<ul id="list"></ul>
<div id="empty" class="empty hidden">
  <div class="big">&#128272;</div>
  No accounts yet.<br>Tap <b>+</b> to add your first code.
</div>

<button id="fab" title="Add account" aria-label="Add account">+</button>

<div id="shade" class="hidden"></div>
<div id="sheet" class="hidden" role="dialog" aria-modal="true"><div class="grip"></div><div id="sheetBody"></div></div>

<div id="scanner" class="hidden">
  <video id="video" playsinline muted></video>
  <div id="scanFrame"></div>
  <div id="scanBar">
    <span id="scanMsg">Point the camera at the QR code</span>
    <button class="btn" id="scanClose">Cancel</button>
  </div>
</div>

<input type="file" id="qrFile" accept="image/*" class="hidden">
<input type="file" id="txtFile" accept=".txt,text/plain" class="hidden">
<div id="toast"></div>

<script>
'use strict';
const CSRF = <?= json_encode($csrf) ?>;
const $ = id => document.getElementById(id);

/* ------------------------------------------------------------------ API */
async function api(action, body) {
  const opt = body === undefined
    ? { credentials: 'same-origin', cache: 'no-store' }
    : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }, body: JSON.stringify(body) };
  const r = await fetch('api.php?action=' + action, opt);
  let j;
  try { j = await r.json(); } catch { throw new Error('Server error (' + r.status + ')'); }
  if (r.status === 401) { location.reload(); throw new Error('Not authenticated'); }
  if (!j.success) throw new Error(j.message || 'Request failed');
  return j;
}

/* ------------------------------------------------------------------ UI helpers */
let toastTimer;
function toast(msg) {
  const t = $('toast');
  t.textContent = msg;
  t.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('show'), 2200);
}

function el(tag, attrs = {}, ...kids) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'class') e.className = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else if (v !== false && v != null) e.setAttribute(k, v === true ? '' : v);
  }
  for (const k of kids) if (k != null) e.append(k);
  return e;
}

function openSheet(...nodes) {
  $('sheetBody').replaceChildren(...nodes);
  $('shade').classList.remove('hidden');
  $('sheet').classList.remove('hidden');
  const f = $('sheetBody').querySelector('[autofocus]');
  if (f) setTimeout(() => f.focus(), 50);
}
function closeSheet() {
  $('shade').classList.add('hidden');
  $('sheet').classList.add('hidden');
  $('sheetBody').replaceChildren();
}
$('shade').addEventListener('click', closeSheet);
document.addEventListener('keydown', e => { if (e.key === 'Escape') { if (!$('scanner').classList.contains('hidden')) stopScan(); else closeSheet(); } });

const menuItem = (icon, text, onclick, cls = '') => el('button', { class: 'menu-item ' + cls, onclick }, el('span', { class: 'mi' }, icon), text);
const field = (label, input) => el('div', { class: 'field' }, el('label', {}, label), input);

function groupCode(c) {
  if (!c) return '';
  const h = c.length === 8 ? 4 : 3;
  return c.slice(0, h) + ' ' + c.slice(h);
}

function hue(s) {
  let h = 0;
  for (const ch of s) h = (h * 31 + ch.codePointAt(0)) >>> 0;
  return h % 360;
}

async function copyText(text) {
  try {
    if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(text); return true; }
  } catch {}
  const ta = el('textarea', { style: 'position:fixed;opacity:0;top:0;left:0' });
  ta.value = text;
  document.body.append(ta);
  ta.select();
  let ok = false;
  try { ok = document.execCommand('copy'); } catch {}
  ta.remove();
  return ok;
}

/* ------------------------------------------------------------------ State & rendering */
let accounts = [];
let offset = 0;          // server clock - client clock, ms
let loading = false;
const hotpCodes = {};    // id -> last generated HOTP code (kept client-side only)

async function load() {
  if (loading) return;
  loading = true;
  try {
    const j = await api('list');
    offset = j.server_time - Date.now();
    accounts = j.accounts;
    render();
  } catch (e) {
    toast(e.message);
  } finally {
    loading = false;
  }
}

function render() {
  const q = $('search').value.trim().toLowerCase();
  const list = $('list');
  const rows = [];
  for (const a of accounts) {
    if (q && !(a.issuer + ' ' + a.name).toLowerCase().includes(q)) continue;
    const title = a.issuer || a.name;
    const isHotp = a.type === 'hotp';

    const label = el('div', { class: 'label' });
    if (a.issuer) label.append(el('b', {}, a.issuer), a.name ? ' (' + a.name + ')' : '');
    else label.append(el('b', {}, a.name));

    const code = el('div', { class: 'code' }, isHotp ? (hotpCodes[a.id] ? groupCode(hotpCodes[a.id]) : '––– –––') : groupCode(a.code));
    const side = el('div', { class: 'side' });
    if (isHotp) {
      side.append(el('button', { class: 'icon-btn', title: 'Generate next code', 'aria-label': 'Generate next code',
        onclick: ev => { ev.stopPropagation(); nextHotp(a); } }, '\u21bb'));
    } else {
      side.append(pie());
    }
    side.append(el('button', { class: 'icon-btn more', title: 'Account options', 'aria-label': 'Account options',
      onclick: ev => { ev.stopPropagation(); accountMenu(a); } }, '\u22ee'));

    const li = el('li', { class: 'acct', 'data-id': a.id, onclick: () => copyCode(a) },
      el('div', { class: 'avatar', style: `background:hsl(${hue(title)} 55% 48%)` }, (title.trim()[0] || '?').toUpperCase()),
      el('div', { class: 'info' }, label, code),
      side);
    if (!isHotp) li._totp = { a, code, pie: side.firstChild };
    rows.push(li);
  }
  list.replaceChildren(...rows);
  $('empty').classList.toggle('hidden', accounts.length > 0);
  if (accounts.length && !rows.length) list.append(el('li', { class: 'empty' }, 'No matching accounts'));
  tick();
}

const CIRC = 2 * Math.PI * 13;
function pie() {
  const ns = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(ns, 'svg');
  svg.setAttribute('viewBox', '0 0 52 52');
  svg.setAttribute('class', 'pie');
  for (const cls of ['bg', 'fg']) {
    const c = document.createElementNS(ns, 'circle');
    c.setAttribute('cx', 26); c.setAttribute('cy', 26); c.setAttribute('r', 13);
    c.setAttribute('class', cls);
    c.style.strokeDasharray = CIRC;
    svg.append(c);
  }
  return svg;
}

function tick() {
  if (document.hidden) return;
  const now = (Date.now() + offset) / 1000;
  let stale = false;
  for (const li of $('list').children) {
    const t = li._totp;
    if (!t) continue;
    const a = t.a;
    const step = Math.floor(now / a.period);
    if (step !== a.step) {
      // Roll over to the pre-computed next code until fresh data arrives
      if (step === a.step + 1 && a.next) { a.code = a.next; a.next = null; a.step = step; t.code.textContent = groupCode(a.code); }
      stale = true;
    }
    const left = a.period - (now % a.period);
    t.pie.lastChild.style.strokeDashoffset = CIRC * (1 - left / a.period);
    li.classList.toggle('expiring', left <= 5);
  }
  if (stale) load();
}
setInterval(tick, 500);
document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });

async function copyCode(a) {
  const c = a.type === 'hotp' ? hotpCodes[a.id] : a.code;
  if (!c) { toast('Tap \u21bb to generate a code'); return; }
  toast(await copyText(c) ? 'Code copied' : c);
}

async function nextHotp(a) {
  try {
    const j = await api('hotp', { id: a.id });
    hotpCodes[a.id] = j.code;
    render();
    copyCode(a);
  } catch (e) { toast(e.message); }
}

$('search').addEventListener('input', render);
$('searchBtn').addEventListener('click', () => {
  const bar = $('searchBar');
  bar.classList.toggle('hidden');
  if (bar.classList.contains('hidden')) { $('search').value = ''; render(); }
  else $('search').focus();
});

/* ------------------------------------------------------------------ Account menu */
function accountMenu(a) {
  const i = accounts.indexOf(a);
  openSheet(
    el('h2', {}, a.issuer || a.name),
    menuItem('\u270e', 'Rename', () => renameForm(a)),
    i > 0 ? menuItem('\u2191', 'Move up', () => move(a, -1)) : null,
    i < accounts.length - 1 ? menuItem('\u2193', 'Move down', () => move(a, 1)) : null,
    menuItem('\u{1F5D1}', 'Delete', () => deleteConfirm(a), 'danger'),
  );
}

function renameForm(a) {
  const issuer = el('input', { value: a.issuer, maxlength: 100, autocomplete: 'off' });
  const name = el('input', { value: a.name, maxlength: 100, autocomplete: 'off', autofocus: true });
  const err = el('div', { class: 'err' });
  const save = el('button', { class: 'btn primary', type: 'submit' }, 'Save');
  openSheet(el('form', { onsubmit: async ev => {
      ev.preventDefault();
      save.disabled = true;
      try { await api('update', { id: a.id, issuer: issuer.value, name: name.value }); closeSheet(); load(); }
      catch (e) { err.textContent = e.message; save.disabled = false; }
    } },
    el('h2', {}, 'Rename account'),
    field('Account name', name), field('Issuer', issuer), err,
    el('div', { class: 'actions' }, el('button', { class: 'btn', type: 'button', onclick: closeSheet }, 'Cancel'), save)));
}

async function move(a, dir) {
  closeSheet();
  try { await api('move', { id: a.id, dir }); load(); } catch (e) { toast(e.message); }
}

function deleteConfirm(a) {
  const err = el('div', { class: 'err' });
  openSheet(
    el('h2', {}, 'Delete ' + (a.issuer || a.name) + '?'),
    el('p', {}, 'Deleting this account will not turn off two-step verification on the service. Make sure you still have another way to sign in before you delete it.'),
    err,
    el('div', { class: 'actions' },
      el('button', { class: 'btn', onclick: closeSheet }, 'Cancel'),
      el('button', { class: 'btn danger', onclick: async ev => {
        ev.target.disabled = true;
        try { await api('delete', { id: a.id }); closeSheet(); toast('Account deleted'); load(); }
        catch (e) { err.textContent = e.message; ev.target.disabled = false; }
      } }, 'Delete')));
}

/* ------------------------------------------------------------------ Add */
$('fab').addEventListener('click', () => openSheet(
  el('h2', {}, 'Add a code'),
  menuItem('\u{1F4F7}', 'Scan a QR code', () => { closeSheet(); startScan(); }),
  menuItem('\u{1F5BC}', 'Read QR code from an image', () => { closeSheet(); $('qrFile').click(); }),
  menuItem('\u2328', 'Enter a setup key', manualForm),
  menuItem('\u{1F517}', 'Paste otpauth:// links', importForm),
));

function manualForm() {
  const name = el('input', { maxlength: 100, autocomplete: 'off', autofocus: true, placeholder: 'e.g. you@example.com' });
  const issuer = el('input', { maxlength: 100, autocomplete: 'off', placeholder: 'e.g. GitHub (optional)' });
  const secret = el('input', { autocomplete: 'off', spellcheck: 'false', autocapitalize: 'characters', placeholder: 'JBSWY3DPEHPK3PXP',
                                style: 'font-family:monospace' });
  const type = el('select', {}, el('option', { value: 'totp' }, 'Time based'), el('option', { value: 'hotp' }, 'Counter based'));
  const algo = el('select', {}, ...['SHA1', 'SHA256', 'SHA512'].map(v => el('option', { value: v }, v)));
  const digits = el('select', {}, ...['6', '7', '8'].map(v => el('option', { value: v }, v)));
  const period = el('input', { type: 'number', value: 30, min: 10, max: 300, inputmode: 'numeric' });
  const periodField = field('Period (s)', period);
  type.addEventListener('change', () => periodField.classList.toggle('hidden', type.value !== 'totp'));
  const err = el('div', { class: 'err' });
  const save = el('button', { class: 'btn primary', type: 'submit' }, 'Add');
  openSheet(el('form', { autocomplete: 'off', onsubmit: async ev => {
      ev.preventDefault();
      save.disabled = true;
      try {
        await api('add', { name: name.value, issuer: issuer.value, secret: secret.value, type: type.value,
                           algo: algo.value, digits: +digits.value, period: +period.value });
        closeSheet(); toast('Account added'); load();
      } catch (e) { err.textContent = e.message; save.disabled = false; }
    } },
    el('h2', {}, 'Enter account details'),
    field('Account name', name), field('Issuer', issuer), field('Your key', secret),
    el('details', {}, el('summary', {}, 'Advanced options'),
      field('Type of key', type),
      el('div', { class: 'row' }, field('Algorithm', algo), field('Digits', digits), periodField)),
    err,
    el('div', { class: 'actions' }, el('button', { class: 'btn', type: 'button', onclick: closeSheet }, 'Cancel'), save)));
}

async function importText(text) {
  const j = await api('import', { text });
  let msg = j.added === 1 ? '1 account added' : j.added + ' accounts added';
  if (j.skipped) msg += ', ' + j.skipped + ' already present';
  if (j.errors && j.errors.length) msg += ', ' + j.errors.length + ' invalid';
  toast(msg);
  load();
  return j;
}

function importForm() {
  const ta = el('textarea', { autofocus: true, spellcheck: 'false', placeholder: 'otpauth://totp/Example:you@example.com?secret=JBSWY3DPEHPK3PXP&issuer=Example' });
  const err = el('div', { class: 'err' });
  const save = el('button', { class: 'btn primary', type: 'submit' }, 'Import');
  const fileBtn = el('button', { class: 'btn', type: 'button', onclick: () => {
    $('txtFile').onchange = async () => {
      const f = $('txtFile').files[0];
      $('txtFile').value = '';
      if (f) ta.value = (ta.value ? ta.value + '\n' : '') + await f.text();
    };
    $('txtFile').click();
  } }, 'Load file');
  openSheet(el('form', { onsubmit: async ev => {
      ev.preventDefault();
      save.disabled = true;
      try { await importText(ta.value); closeSheet(); }
      catch (e) { err.textContent = e.message; save.disabled = false; }
    } },
    el('h2', {}, 'Import links'),
    el('p', {}, 'One otpauth:// link per line, a Google Authenticator export link (otpauth-migration://), or a backup file exported from this vault.'),
    ta, err,
    el('div', { class: 'actions' }, fileBtn, el('button', { class: 'btn', type: 'button', onclick: closeSheet }, 'Cancel'), save)));
}

/* ------------------------------------------------------------------ QR decoding */
let detector = null;
let jsqrLoaded = null;

async function qrDecoder() {
  if (detector) return detector;
  if ('BarcodeDetector' in window) {
    try {
      const fmts = await BarcodeDetector.getSupportedFormats();
      if (fmts.includes('qr_code')) return detector = new BarcodeDetector({ formats: ['qr_code'] });
    } catch {}
  }
  if (!jsqrLoaded) jsqrLoaded = new Promise((res, rej) => {
    const s = el('script', { src: 'vendor/jsQR.js' });
    s.onload = res;
    s.onerror = () => rej(new Error('Could not load the QR decoder'));
    document.head.append(s);
  });
  await jsqrLoaded;
  return null;
}

const canvas = document.createElement('canvas');
const ctx = canvas.getContext('2d', { willReadFrequently: true });

/** Decode a QR from a video element or an ImageBitmap; returns the text or null. */
async function decodeQR(src, w, h) {
  const det = await qrDecoder();
  if (det) {
    const r = await det.detect(src);
    return r.length ? r[0].rawValue : null;
  }
  const scale = Math.min(1, 1024 / Math.max(w, h));
  canvas.width = Math.round(w * scale);
  canvas.height = Math.round(h * scale);
  ctx.drawImage(src, 0, 0, canvas.width, canvas.height);
  const img = ctx.getImageData(0, 0, canvas.width, canvas.height);
  const r = window.jsQR(img.data, img.width, img.height, { inversionAttempts: 'attemptBoth' });
  return r ? r.data : null;
}

async function handleQR(text) {
  if (!/^otpauth(-migration)?:\/\//i.test(text)) { toast('This QR code is not a 2FA setup code'); return; }
  try { await importText(text); } catch (e) { toast(e.message); }
}

$('qrFile').addEventListener('change', async () => {
  const f = $('qrFile').files[0];
  $('qrFile').value = '';
  if (!f) return;
  try {
    const bmp = await createImageBitmap(f);
    const text = await decodeQR(bmp, bmp.width, bmp.height);
    if (!text) { toast('No QR code found in the image'); return; }
    await handleQR(text);
  } catch (e) { toast(e.message || 'Could not read the image'); }
});

/* ------------------------------------------------------------------ Camera scanner */
let stream = null;
let scanning = false;

async function startScan() {
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    toast(window.isSecureContext ? 'Camera not available on this device' : 'Camera needs HTTPS: use "Read QR code from an image"');
    return;
  }
  try {
    await qrDecoder();
    stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
  } catch (e) {
    toast(e.name === 'NotAllowedError' ? 'Camera permission denied' : (e.message || 'Camera not available'));
    return;
  }
  const v = $('video');
  v.srcObject = stream;
  $('scanner').classList.remove('hidden');
  $('scanMsg').textContent = 'Point the camera at the QR code';
  await v.play().catch(() => {});
  scanning = true;
  scanLoop();
}

async function scanLoop() {
  const v = $('video');
  while (scanning) {
    if (v.readyState >= 2 && v.videoWidth) {
      let text = null;
      try { text = await decodeQR(v, v.videoWidth, v.videoHeight); } catch {}
      if (text && scanning) {
        stopScan();
        await handleQR(text);
        return;
      }
    }
    await new Promise(r => setTimeout(r, 200));
  }
}

function stopScan() {
  scanning = false;
  if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; }
  $('video').srcObject = null;
  $('scanner').classList.add('hidden');
}
$('scanClose').addEventListener('click', stopScan);

/* ------------------------------------------------------------------ Main menu */
$('menuBtn').addEventListener('click', () => openSheet(
  el('h2', {}, 'Authenticator'),
  menuItem('\u2b07', 'Export backup', exportConfirm),
  menuItem('\u2b06', 'Import links or backup', importForm),
  menuItem('\u{1F511}', 'Single-key generator', () => { location.href = './'; }),
  menuItem('\u23fb', 'Log out', () => { location.href = 'vault.php?gate_logout=1'; }, 'danger'),
));

function exportConfirm() {
  const err = el('div', { class: 'err' });
  openSheet(
    el('h2', {}, 'Export backup'),
    el('p', {}, 'The file contains all your secret keys in clear text as otpauth:// links. Anyone who gets it can generate your codes: store it somewhere safe and delete it after use. You can import it here or in most authenticator apps.'),
    err,
    el('div', { class: 'actions' },
      el('button', { class: 'btn', onclick: closeSheet }, 'Cancel'),
      el('button', { class: 'btn primary', onclick: async ev => {
        ev.target.disabled = true;
        try {
          const j = await api('export', {});
          const blob = new Blob([j.uris.join('\n') + '\n'], { type: 'text/plain' });
          const a = el('a', { href: URL.createObjectURL(blob), download: 'nodepulse-2fa-' + new Date().toISOString().slice(0, 10) + '.txt' });
          document.body.append(a); a.click(); a.remove();
          setTimeout(() => URL.revokeObjectURL(a.href), 5000);
          closeSheet();
          toast(j.uris.length + ' accounts exported');
        } catch (e) { err.textContent = e.message; ev.target.disabled = false; }
      } }, 'Download')));
}

load();
</script>
</body>
</html>
