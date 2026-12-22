/* app.js — NodePulse Monitor core logic
   Requires style.js (NPStyle) to be loaded first; node-icon.js (NodeIcon) is optional. */

(function () {
  'use strict';

  var S = window.NPStyle;
  var DEFAULT_GOSSIP = 300; // seconds
  // Icon boxes: w x h is the box content, svg the rendered icon size (it may
  // spill vertically into the box padding, filling the box edge to edge)
  var ICON_BOX       = { w: 30, h: 30, svg: 30 }; // network seed card
  var MODAL_ICON_BOX = { w: 30, h: 30, svg: 30 }; // detail modal header
  var OFFLINE_AFTER_MS = 35 * 60 * 1000; // network seed with no contact for this long = offline

  var state = {
    data:           null,
    gossipInterval: DEFAULT_GOSSIP,
    currentPeer:    null,   // peer shown in the open modal
  };

  // ── Bootstrap ────────────────────────────────────────────────

  document.addEventListener('DOMContentLoaded', function () {
    document.getElementById('btn-refresh').addEventListener('click', loadData);
    document.getElementById('modal-close').addEventListener('click', closeModal);
    document.getElementById('modal-overlay').addEventListener('click', function (e) {
      if (e.target === this) closeModal();
    });
    loadData();
  });

  // ── Data loading ─────────────────────────────────────────────

  function loadData() {
    var main = document.getElementById('main-content');
    main.innerHTML = '<div class="loading-msg">Loading network...</div>';

    fetch('api.php')
      .then(function (r) { return r.json(); })
      .then(function (data) {
        state.data = data;
        if (data.node_config && data.node_config.gossip_interval_sec) {
          state.gossipInterval = data.node_config.gossip_interval_sec;
        }
        document.getElementById('generated-at').textContent =
          'Updated: ' + S.fmtTime(data.generated_at);
        renderAll(data);
      })
      .catch(function (err) {
        main.innerHTML = '<div class="detail-error">Load error: ' + S.esc(err.message) + '</div>';
      });
  }

  // ── Render all sections ──────────────────────────────────────

  function renderAll(data) {
    var main = document.getElementById('main-content');
    main.innerHTML = '';

    var bestTs = buildBestTsMap(data);
    var urlIds = buildUrlIdMap(data);

    var origins = sortByTs(normalizeOrigins(
      data.seeds_origin  && data.seeds_origin.seeds   ? data.seeds_origin.seeds   : [], bestTs, urlIds
    ));
    var originUrls = {};
    origins.forEach(function (o) { if (o.url) originUrls[normUrl(o.url)] = true; });

    var domains = sortByTs(normalizeDomains(
      data.seeds_domain  && data.seeds_domain.domains ? data.seeds_domain.domains : [], bestTs
    ).filter(function (d) { return !isStale(d.ts, 10); })
     .filter(function (d) { return !(d.url && originUrls[normUrl(d.url)]); }));
    var allNetwork = sortByTs(normalizeNetwork(
      data.seeds_network && data.seeds_network.seeds  ? data.seeds_network.seeds  : [], bestTs
    ));
    var network = allNetwork.filter(function (p) { return !isOffline(p); });
    var offline = allNetwork.filter(isOffline).map(function (p) {
      p._offline = true;
      p.status = 'inactive';
      return p;
    });

    main.appendChild(buildSection('Network Seeds', network));
    // Same TTL (and default) used by monitor_network_seeds() in api.php
    var ttlHours = parseInt(data.node_config && data.node_config.ttl_hours, 10) || 24;
    main.appendChild(buildSection('Offline Network Seeds', offline,
      '(disconnected for at least 15 min and no more than ' + ttlHours + ' hours)'));
    main.appendChild(buildSection('Domain Seeds',  domains));
    main.appendChild(buildSection('Origin Seeds',  origins));
  }

  // ── URL helpers ──────────────────────────────────────────────

  var ONION_BARE_RE = /^[a-z2-7]{16,56}\.onion(?=[\/:?#]|$)/i;

  function hostOf(url) {
    var m = /^[a-z][a-z0-9+.-]*:\/\/([^\/:?#]+)/i.exec(String(url || '').trim());
    if (m) return m[1].toLowerCase();
    m = ONION_BARE_RE.exec(String(url || '').trim());
    return m ? m[0].toLowerCase() : '';
  }

  function isOnion(url) {
    return /\.onion$/.test(hostOf(url));
  }

  // Onion services are reached over Tor, never over TLS: always http://
  function fixUrl(url) {
    url = String(url || '').trim();
    if (!isOnion(url)) return url;
    if (/^https?:\/\//i.test(url)) return url.replace(/^https?:\/\//i, 'http://');
    if (ONION_BARE_RE.test(url)) return 'http://' + url;
    return url;
  }

  // Normalized form for cross-list matching and dedup
  function normUrl(url) {
    return fixUrl(url).toLowerCase().replace(/\/+$/, '');
  }

  function transportOf(url) {
    var host = hostOf(url);
    if (!host) return '—';
    if (/\.onion$/.test(host)) return 'tor (.onion)';
    if (/\.trycloudflare\.com$/.test(host)) return 'cloudflared quick tunnel';
    return 'domain';
  }

  // ── Staleness check (age in days > threshold) ────────────────

  function isStale(ts, maxDays) {
    if (!ts) return false;
    var d = new Date(ts);
    if (isNaN(d.getTime())) return false;
    var ageMs = new Date() - d;
    return ageMs > maxDays * 24 * 60 * 60 * 1000;
  }

  // ── Sort by ts (newest first) ────────────────────────────────

  function sortByTs(arr) {
    return arr.sort(function (a, b) {
      if (a.ts > b.ts) return -1;
      if (a.ts < b.ts) return  1;
      return 0;
    });
  }

  // ── Normalizers ──────────────────────────────────────────────

  function bestTsFor(bestTs, node_id, url) {
    return (node_id && bestTs[node_id]) || (url && bestTs[normUrl(url)]) || '';
  }

  // url -> node_id, from every list that carries both (origins carry no node_id)
  function buildUrlIdMap(data) {
    var map = {};
    var lists = [
      data.directory     && data.directory.entries    ? data.directory.entries    : [],
      data.seeds_domain  && data.seeds_domain.domains ? data.seeds_domain.domains : [],
      data.seeds_network && data.seeds_network.seeds  ? data.seeds_network.seeds  : [],
      data.peers_online  && data.peers_online.peers   ? data.peers_online.peers   : []
    ];
    lists.forEach(function (arr) {
      arr.forEach(function (e) {
        if (e && e.url && e.node_id && !map[normUrl(e.url)]) map[normUrl(e.url)] = e.node_id;
      });
    });
    return map;
  }

  function normalizeOrigins(arr, bestTs, urlIds) {
    return arr.map(function (s) {
      var url = fixUrl(s.url);
      var id  = s.node_id || (url && urlIds[normUrl(url)]) || '';
      return { url: url, label: s.label || url || '?',
               status: s.status || 'unknown', ts: bestTsFor(bestTs, id, url),
               node_id: id, _type: 'origin', _raw: s };
    });
  }
  function normalizeDomains(arr, bestTs) {
    return arr.map(function (s) {
      var url = fixUrl(s.url);
      return { url: url, label: s.node_id || url || '?',
               status: s.status || 'domain', ts: bestTsFor(bestTs, s.node_id, url),
               node_id: s.node_id || '', _type: 'domain', _raw: s };
    });
  }
  function normalizeNetwork(arr, bestTs) {
    return arr.map(function (s) {
      var url = fixUrl(s.url);
      return { url: url, label: s.node_id || url || '?',
               status: s.status || 'active', ts: bestTsFor(bestTs, s.node_id, url),
               node_id: s.node_id || '', _type: 'network', _raw: s };
    });
  }

  // ── Best-timestamp map ──────────────────────────────────

  function buildBestTsMap(data) {
    var map = {};

    function track(key, iso) {
      if (!key || !iso) return;
      if (!map[key] || iso > map[key]) map[key] = iso;
    }

    function trackEntry(e, timestamps) {
      for (var i = 0; i < timestamps.length; i++) {
        if (e.node_id) track(e.node_id, timestamps[i]);
        if (e.url)     track(normUrl(e.url), timestamps[i]);
      }
    }

    var arr, j;

    arr = data.seeds_origin && data.seeds_origin.seeds ? data.seeds_origin.seeds : [];
    for (j = 0; j < arr.length; j++) trackEntry(arr[j], [arr[j].added_at]);

    arr = data.seeds_domain && data.seeds_domain.domains ? data.seeds_domain.domains : [];
    for (j = 0; j < arr.length; j++) trackEntry(arr[j], [arr[j].last_seen, arr[j].added_at]);

    arr = data.seeds_network && data.seeds_network.seeds ? data.seeds_network.seeds : [];
    for (j = 0; j < arr.length; j++) trackEntry(arr[j], [arr[j].last_seen]);

    arr = data.peers_online && data.peers_online.peers ? data.peers_online.peers : [];
    for (j = 0; j < arr.length; j++) trackEntry(arr[j], [arr[j].last_seen]);

    arr = data.directory && data.directory.entries ? data.directory.entries : [];
    for (j = 0; j < arr.length; j++) trackEntry(arr[j], [arr[j].signed_at, arr[j].last_seen]);

    return map;
  }

  // ── Section builder ──────────────────────────────────────────

  function buildSection(title, peers, note) {
    var section = el('div', 'section');

    var header = el('div', 'section-header');
    var h = el('h2', 'section-title');
    h.textContent = title;
    var count = el('span', 'section-count');
    count.textContent = peers.length;
    header.appendChild(h);
    header.appendChild(count);

    var onionCount = peers.filter(function (p) { return isOnion(p.url); }).length;
    if (onionCount) {
      var oc = el('span', 'section-count onion');
      oc.textContent = onionCount + ' onion';
      header.appendChild(oc);
    }
    // Optional small, non-uppercase note wrapped onto its own line under the title row
    if (note) {
      var n = el('span', 'section-note');
      n.textContent = note;
      header.appendChild(n);
    }
    section.appendChild(header);

    var list = el('div', 'peers-list');
    if (peers.length === 0) {
      var empty = el('div', 'empty-msg');
      empty.textContent = 'No peers in this category.';
      list.appendChild(empty);
    } else {
      peers.forEach(function (peer) { list.appendChild(buildCard(peer)); });
    }
    section.appendChild(list);
    return section;
  }

  // Network seed with no contact (best known timestamp) for OFFLINE_AFTER_MS or more
  function isOffline(peer) {
    var t = peer.ts ? new Date(peer.ts).getTime() : NaN;
    if (isNaN(t)) return true;
    return (Date.now() - t) >= OFFLINE_AFTER_MS;
  }

  // ── Node icon tile (icon in a box, first 3 chars of node_id below) ──

  function buildIconTile(nodeId, box) {
    var tile = el('div', 'node-tile');
    var icon = el('span', 'node-tile-icon');
    var tag  = el('div', 'node-tile-tag');

    if (nodeId) {
      icon.setAttribute('data-node-icon', nodeId);
      icon.setAttribute('data-node-icon-size', String(box.svg));
      icon.style.width = box.w + 'px';
      icon.style.height = box.h + 'px';
      tag.textContent = String(nodeId).slice(0, 3);
      if (window.NodeIcon) {
        var f = window.NodeIcon.features(nodeId);
        tag.style.color = f.bgColor;
        tile.title = nodeId + ' — ' + f.name;
      } else {
        tile.title = nodeId;
      }
    } else {
      tile.className += ' unknown';
      icon.style.width = box.w + 'px';
      icon.style.height = box.h + 'px';
      icon.textContent = '?';
      tag.textContent = '···';
      tile.title = 'node_id unknown';
    }

    tile.appendChild(icon);
    tile.appendChild(tag);
    return tile;
  }

  // ── Peer card ────────────────────────────────────────────────

  function buildCard(peer) {
    var onion = isOnion(peer.url);
    var card = el('div', 'peer-card' + (onion ? ' onion' : ''));

    // Node icons are shown for online network seeds only
    if (hasIcon(peer)) card.appendChild(buildIconTile(peer.node_id, ICON_BOX));

    var info = el('div', 'peer-info');
    var label = el('div', 'peer-label');
    label.textContent = peer.label;
    var url = el('div', 'peer-url');
    url.textContent = peer.url;
    url.title = peer.url;
    var meta = el('div', 'peer-meta');
    meta.innerHTML =
      S.badge(peer._type) +
      (onion ? onionBadge() : '') +
      S.dot(peer.status) +
      (peer.ts ? '<span class="peer-ts">' + S.esc(S.relTime(peer.ts)) + '</span>' : '');
    info.appendChild(label);
    info.appendChild(url);
    info.appendChild(meta);
    card.appendChild(info);

    var actions = el('div', 'peer-actions');

    var btnDetail = el('button', 'btn-detail');
    btnDetail.textContent = 'Detail';
    btnDetail.addEventListener('click', function () { openDetail(peer); });
    actions.appendChild(btnDetail);

    if (peer.url) {
      var btnNav = el('button', 'btn-navigate' + (onion ? ' onion' : ''));
      btnNav.textContent = 'Open URL';
      if (onion) btnNav.title = 'Tor hidden service: needs Tor Browser';
      btnNav.addEventListener('click', function () { window.open(peer.url, '_blank', 'noopener'); });
      actions.appendChild(btnNav);
    }

    card.appendChild(actions);
    return card;
  }

  function hasIcon(peer) {
    return peer._type === 'network' && !peer._offline;
  }

  function onionBadge() {
    return '<span class="badge badge-onion" title="Tor hidden service (http only)">◎ onion</span>';
  }

  // ── Modal ────────────────────────────────────────────────────

  function openDetail(peer) {
    state.currentPeer = peer;
    var iconBox = document.getElementById('modal-icon');
    if (iconBox) {
      iconBox.innerHTML = '';
      iconBox.style.display = hasIcon(peer) ? '' : 'none';
      if (hasIcon(peer)) iconBox.appendChild(buildIconTile(peer.node_id, MODAL_ICON_BOX));
    }
    document.getElementById('modal-title').textContent = peer.label;
    document.getElementById('modal-subtitle').textContent = peer.url;

    var ctx = lookupAll(peer);
    document.getElementById('modal-body').innerHTML = renderDetailBody(peer, ctx);
    document.getElementById('modal-overlay').classList.remove('hidden');
    verifyIdentity(peer, ctx);
  }

  function closeModal() {
    state.currentPeer = null;
    document.getElementById('modal-overlay').classList.add('hidden');
  }

  // ── Gossip sync ──────────────────────────────────────────────

  function syncPeer(peer, btn) {
    if (!peer || !peer.url) return;
    btn.disabled = true;
    btn.textContent = '⟳ Syncing...';

    fetch('sync.php?url=' + encodeURIComponent(peer.url))
      .then(function (r) { return r.json(); })
      .then(function (res) {
        btn.disabled = false;
        btn.textContent = '⟳ Sync';

        var resultEl = document.getElementById('sync-result');
        if (!resultEl) return;

        if (!res.ok) {
          resultEl.className = 'sync-result error';
          resultEl.textContent = '✗ ' + (res.error || 'Sync failed');
        } else {
          resultEl.className = 'sync-result ok';
          resultEl.textContent =
            '✓ Synced — received ' + res.received_entries + ' entries, ' +
            res.received_peers + ' peers. Local files updated.';
          // Reload local data to reflect merge
          loadDataSilent();
        }
      })
      .catch(function (err) {
        btn.disabled = false;
        btn.textContent = '⟳ Sync';
        var resultEl = document.getElementById('sync-result');
        if (resultEl) {
          resultEl.className = 'sync-result error';
          resultEl.textContent = '✗ ' + err.message;
        }
      });
  }

  // Reload local data without rebuilding the full UI (just updates state.data)
  function loadDataSilent() {
    fetch('api.php')
      .then(function (r) { return r.json(); })
      .then(function (data) {
        state.data = data;
        if (data.node_config && data.node_config.gossip_interval_sec) {
          state.gossipInterval = data.node_config.gossip_interval_sec;
        }
        document.getElementById('generated-at').textContent =
          'Updated: ' + S.fmtTime(data.generated_at);
      });
  }

  // ── Detail body — this peer across all local data sources ──

  function lookupAll(peer) {
    var d = state.data;
    return {
      origin:  findInOrigins(peer, d.seeds_origin),
      domain:  findInDomains(peer, d.seeds_domain),
      network: findInNetwork(peer, d.seeds_network),
      online:  findInPeers(peer, d.peers_online),
      dir:     findInDirectory(peer, d.directory)
    };
  }

  function renderDetailBody(peer, ctx) {
    var d    = state.data;
    var html = '';

    var originEntry  = ctx.origin;
    var domainEntry  = ctx.domain;
    var networkEntry = ctx.network;
    var onlineEntry  = ctx.online;
    var dirEntry     = ctx.dir;

    var urls   = collectUrls(peer, d);
    var bestTs = bestTsFor(buildBestTsMap(d), peer.node_id, peer.url);
    var first  = firstSeen(ctx, urls);

    // Node summary
    html += '<div class="json-card">';
    html += '<div class="json-card-title">node</div>';
    html += S.row('node_id', peer.node_id || 'unknown', peer.node_id ? '' : 'muted');
    if (peer.node_id && window.NodeIcon && hasIcon(peer)) {
      html += S.row('icon', window.NodeIcon.features(peer.node_id).name, 'muted');
    }
    html += S.row('transport', transportOf(peer.url), isOnion(peer.url) ? 'onion' : '');
    if (first.ts) {
      html += S.tsRow(first.key, first.ts);
      if (first.derived) {
        html += S.row('', 'no first_seen in network seeds: earliest timestamp found in local files', 'muted');
      }
    } else {
      html += S.row('first_seen', '—', 'muted');
    }
    if (bestTs) html += S.tsRow('last_seen (best)', bestTs);
    html += '</div>';

    // Every URL this node has been seen with
    html += '<div class="json-card">';
    html += '<div class="json-card-title">urls seen online (' + urls.length + ')</div>';
    if (urls.length === 0) {
      html += S.row('urls', 'none', 'muted');
    } else {
      urls.forEach(function (u) {
        var onion = isOnion(u.url);
        html += '<div class="url-row' + (onion ? ' onion' : '') + '">';
        html += '<div class="url-line">';
        html += '<a class="url-link" href="' + S.esc(u.url) + '" target="_blank" rel="noopener">' + S.esc(u.url) + '</a>';
        if (onion) html += onionBadge();
        html += '</div>';
        html += '<div class="url-meta">' + S.esc(u.sources.join(' · '));
        if (u.last_seen) {
          html += ' — last seen ' + S.esc(S.fmtTime(u.last_seen)) + ' (' + S.esc(S.relTime(u.last_seen)) + ')';
        }
        if (u.first_seen) html += ' — first seen ' + S.esc(S.fmtTime(u.first_seen));
        html += '</div></div>';
      });
    }
    html += '</div>';

    // seeds_origin.json
    html += '<div class="json-card">';
    html += '<div class="json-card-title">seeds_origin.json</div>';
    if (originEntry) {
      html += S.row('status', 'found', 'ok');
      html += S.row('label', originEntry.label || '—', 'muted');
      html += S.row('url', fixUrl(originEntry.url) || '—', 'muted');
      html += S.tsRow('added_at', originEntry.added_at);
    } else {
      html += S.row('status', 'not present', 'muted');
    }
    html += '</div>';

    // seeds_domain.json — public key and its fingerprint
    html += '<div class="json-card">';
    html += '<div class="json-card-title">seeds_domain.json</div>';
    if (domainEntry) {
      html += S.row('status', domainEntry.status || 'found', 'ok');
      html += S.row('node_id', domainEntry.node_id || '—', 'muted');
      html += S.row('url', fixUrl(domainEntry.url) || '—', 'muted');
      html += S.tsRow('registered_at', domainEntry.registered_at);
      html += S.tsRow('last_seen', domainEntry.last_seen);
      if (domainEntry.public_key) {
        html += pendingRow('key sha256 (DER)', 'np-fp-domain');
        html += pendingRow('node_id ↔ key', 'np-idm-domain');
        html += preBlock('public_key', domainEntry.public_key);
      } else {
        html += S.row('public_key', '—', 'muted');
      }
    } else {
      html += S.row('status', 'not present', 'muted');
    }
    html += '</div>';

    // Network seeds (derived from directory by api.php)
    html += '<div class="json-card">';
    html += '<div class="json-card-title">network seeds (derived from directory)</div>';
    if (networkEntry) {
      html += S.row('status', 'found', 'ok');
      html += S.row('node_id', networkEntry.node_id || '—', 'muted');
      html += S.row('url', fixUrl(networkEntry.url) || '—', isOnion(networkEntry.url) ? 'onion' : 'muted');
      if (networkEntry.first_seen) html += S.tsRow('first_seen', networkEntry.first_seen);
      else html += S.row('first_seen', 'not recorded', 'muted');
      html += S.tsRow('last_seen', networkEntry.last_seen);
      html += S.row('reliability', networkEntry.reliability != null ? networkEntry.reliability : '—', 'muted');
      var hist = historyOf(networkEntry);
      if (hist.length) html += S.row('url history', hist.length + ' url(s), listed above', 'muted');
    } else {
      html += S.row('status', 'not present', 'muted');
    }
    html += '</div>';

    // peers_online.json
    html += '<div class="json-card">';
    html += '<div class="json-card-title">peers_online.json</div>';
    if (onlineEntry) {
      html += S.row('status', 'online', 'ok');
      html += S.row('node_id', onlineEntry.node_id || '—', 'muted');
      html += S.row('url', fixUrl(onlineEntry.url) || '—', isOnion(onlineEntry.url) ? 'onion' : 'muted');
      html += S.row('type', onlineEntry.type || '—', 'muted');
      html += S.tsRow('last_seen', onlineEntry.last_seen);
    } else {
      html += S.row('status', 'not present', 'muted');
    }
    html += '</div>';

    // directory.json — signed entry
    html += '<div class="json-card">';
    html += '<div class="json-card-title">directory.json</div>';
    if (dirEntry) {
      html += S.row('status', 'found', 'ok');
      html += S.row('node_id', dirEntry.node_id || '—', 'muted');
      html += S.row('url', fixUrl(dirEntry.url) || '—', isOnion(dirEntry.url) ? 'onion' : 'muted');
      html += S.row('type', dirEntry.type || '—', 'muted');
      html += S.tsRow('signed_at', dirEntry.signed_at);
      html += S.tsRow('last_seen', dirEntry.last_seen);
      if (dirEntry.signature && dirEntry.public_key) {
        html += pendingRow('signature', 'np-sig-dir');
      }
      if (dirEntry.public_key) {
        if (domainEntry && domainEntry.public_key && samePem(domainEntry.public_key, dirEntry.public_key)) {
          html += S.row('public_key', 'same as seeds_domain.json', 'ok');
        } else {
          html += pendingRow('key sha256 (DER)', 'np-fp-dir');
          html += pendingRow('node_id ↔ key', 'np-idm-dir');
          html += preBlock('public_key', dirEntry.public_key);
        }
      } else {
        html += S.row('public_key', '—', 'muted');
      }
      if (dirEntry.signature) {
        html += preBlock('signed payload', buildPayload(dirEntry));
        html += preBlock('signature (base64)', dirEntry.signature);
      } else {
        html += S.row('signature', '—', 'muted');
      }
    } else {
      html += S.row('status', 'not present', 'muted');
    }
    html += '</div>';

    return html;
  }

  function pendingRow(key, id) {
    return '<div class="json-row"><span class="json-key">' + S.esc(key) + '</span>' +
           '<span id="' + id + '" class="json-val muted">checking…</span></div>';
  }

  function preBlock(label, text) {
    return '<div class="json-pre-label">' + S.esc(label) + '</div>' +
           '<pre class="json-pre">' + S.esc(String(text).replace(/\s+$/, '')) + '</pre>';
  }

  // ── URL history and first_seen ───────────────────────────────

  // Optional history array on a network seed entry: strings or {url, first_seen, last_seen}
  function historyOf(entry) {
    var h = entry && (entry.urls || entry.url_history);
    return Array.isArray(h) ? h : [];
  }

  // Every URL this node appears with, across all local files, newest first
  function collectUrls(peer, d) {
    var byUrl = {};
    var out = [];

    function add(url, source, lastSeen, firstSeen) {
      if (!url) return;
      var fixed = fixUrl(url);
      var key = normUrl(fixed);
      var u = byUrl[key];
      if (!u) {
        u = byUrl[key] = { url: fixed, sources: [], last_seen: '', first_seen: '' };
        out.push(u);
      }
      if (u.sources.indexOf(source) === -1) u.sources.push(source);
      if (lastSeen && lastSeen > u.last_seen) u.last_seen = lastSeen;
      if (firstSeen && (!u.first_seen || firstSeen < u.first_seen)) u.first_seen = firstSeen;
    }

    function matches(e) {
      if (!e) return false;
      if (peer.node_id) return e.node_id === peer.node_id;
      return !!(peer.url && e.url && normUrl(e.url) === normUrl(peer.url));
    }

    function each(arr, fn) {
      (Array.isArray(arr) ? arr : []).forEach(function (e) { if (matches(e)) fn(e); });
    }

    each(d.seeds_network && d.seeds_network.seeds, function (e) {
      add(e.url, 'network seeds', e.last_seen, e.first_seen);
      historyOf(e).forEach(function (h) {
        if (typeof h === 'string') add(h, 'network seeds history', '', '');
        else if (h && h.url) add(h.url, 'network seeds history', h.last_seen, h.first_seen);
      });
    });
    each(d.peers_online && d.peers_online.peers, function (e) {
      add(e.url, 'peers_online', e.last_seen, '');
    });
    each(d.directory && d.directory.entries, function (e) {
      add(e.url, 'directory', e.last_seen || e.signed_at, '');
    });
    each(d.seeds_domain && d.seeds_domain.domains, function (e) {
      add(e.url, 'seeds_domain', e.last_seen, e.registered_at);
    });
    // Origins carry no node_id: match them by URL against what was collected
    (d.seeds_origin && Array.isArray(d.seeds_origin.seeds) ? d.seeds_origin.seeds : []).forEach(function (o) {
      if (!o.url) return;
      if (byUrl[normUrl(o.url)] || (peer.url && normUrl(o.url) === normUrl(peer.url))) {
        add(o.url, 'seeds_origin', '', o.added_at);
      }
    });

    out.sort(function (a, b) {
      if (a.last_seen > b.last_seen) return -1;
      if (a.last_seen < b.last_seen) return 1;
      return 0;
    });
    return out;
  }

  // Real first_seen from the network seed entry if present, else the earliest known timestamp
  function firstSeen(ctx, urls) {
    if (ctx.network && ctx.network.first_seen) {
      return { key: 'first_seen', ts: ctx.network.first_seen, derived: false };
    }
    var cands = [];
    if (ctx.domain) cands.push(ctx.domain.registered_at, ctx.domain.last_seen);
    if (ctx.dir)    cands.push(ctx.dir.signed_at, ctx.dir.last_seen);
    if (ctx.network) cands.push(ctx.network.last_seen);
    if (ctx.online) cands.push(ctx.online.last_seen);
    if (ctx.origin) cands.push(ctx.origin.added_at);
    urls.forEach(function (u) { cands.push(u.first_seen, u.last_seen); });
    var min = '';
    cands.forEach(function (t) { if (t && (!min || t < min)) min = t; });
    return { key: 'first_seen (earliest known)', ts: min, derived: true };
  }

  // ── Identity checks (WebCrypto, async) ───────────────────────

  // Same payload the nodes sign: "node_id|url|signed_at", with the URL exactly as signed
  function buildPayload(entry) {
    return entry.node_id + '|' + entry.url + '|' + entry.signed_at;
  }

  function samePem(a, b) {
    return String(a).replace(/\s+/g, '') === String(b).replace(/\s+/g, '');
  }

  function b64ToBytes(b64) {
    var bin = atob(String(b64).replace(/\s+/g, ''));
    var out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
  }

  function pemToDer(pem) {
    return b64ToBytes(String(pem).replace(/-----[^-]+-----/g, ''));
  }

  function toHex(buf) {
    var bytes = new Uint8Array(buf), s = '';
    for (var i = 0; i < bytes.length; i++) s += ('0' + bytes[i].toString(16)).slice(-2);
    return s;
  }

  function verifyIdentity(peer, ctx) {
    function set(id, text, cls) {
      if (state.currentPeer !== peer) return; // modal moved on to another peer
      var e = document.getElementById(id);
      if (!e) return;
      e.textContent = text;
      e.className = 'json-val' + (cls ? ' ' + cls : '');
    }

    var subtle = window.crypto && window.crypto.subtle;
    if (!subtle) {
      ['np-fp-domain', 'np-idm-domain', 'np-fp-dir', 'np-idm-dir', 'np-sig-dir'].forEach(function (id) {
        set(id, 'unavailable (WebCrypto needs HTTPS or localhost)', 'muted');
      });
      return;
    }

    // node_id = first 12 hex chars of SHA-256 of the DER public key
    function checkKey(entry, suffix) {
      if (!entry || !entry.public_key) return;
      var der;
      try { der = pemToDer(entry.public_key); }
      catch (e) { set('np-fp-' + suffix, 'invalid PEM', 'error'); set('np-idm-' + suffix, '—', 'muted'); return; }
      subtle.digest('SHA-256', der).then(function (h) {
        var hex = toHex(h);
        set('np-fp-' + suffix, hex, '');
        var ok = hex.slice(0, 12) === entry.node_id;
        set('np-idm-' + suffix, ok ? 'match ✓' : 'MISMATCH ✗ (' + hex.slice(0, 12) + ')', ok ? 'ok' : 'error');
      }, function (err) {
        set('np-fp-' + suffix, 'error: ' + err.message, 'error');
      });
    }

    checkKey(ctx.domain, 'domain');
    checkKey(ctx.dir, 'dir');

    var dir = ctx.dir;
    if (dir && dir.signature && dir.public_key) {
      var der, sig;
      try { der = pemToDer(dir.public_key); sig = b64ToBytes(dir.signature); }
      catch (e) { set('np-sig-dir', 'malformed key or signature', 'error'); return; }
      subtle.importKey('spki', der, { name: 'RSASSA-PKCS1-v1_5', hash: 'SHA-256' }, false, ['verify'])
        .then(function (key) {
          return subtle.verify('RSASSA-PKCS1-v1_5', key, sig, new TextEncoder().encode(buildPayload(dir)));
        })
        .then(function (ok) {
          set('np-sig-dir', ok ? 'valid ✓ (RSA-SHA256)' : 'INVALID ✗', ok ? 'ok' : 'error');
        })
        .catch(function (err) {
          set('np-sig-dir', 'error: ' + err.message, 'error');
        });
    }
  }

  // ── Lookup helpers ───────────────────────────────────────────

  function findInList(peer, arr) {
    if (!Array.isArray(arr)) return null;
    var i, e;
    if (peer.node_id) {
      for (i = 0; i < arr.length; i++) {
        if (arr[i] && arr[i].node_id === peer.node_id) return arr[i];
      }
    }
    if (peer.url) {
      var target = normUrl(peer.url);
      for (i = 0; i < arr.length; i++) {
        e = arr[i];
        if (e && e.url && normUrl(e.url) === target && (!peer.node_id || !e.node_id)) return e;
      }
    }
    return null;
  }

  function findInOrigins(peer, seeds_origin) {
    if (!seeds_origin || !seeds_origin.seeds) return null;
    return findInList(peer, seeds_origin.seeds);
  }

  function findInDomains(peer, seeds_domain) {
    if (!seeds_domain || !seeds_domain.domains) return null;
    return findInList(peer, seeds_domain.domains);
  }

  function findInNetwork(peer, seeds_network) {
    if (!seeds_network || !seeds_network.seeds) return null;
    return findInList(peer, seeds_network.seeds);
  }

  function findInPeers(peer, peers_online) {
    if (!peers_online || !peers_online.peers) return null;
    return findInList(peer, peers_online.peers);
  }

  function findInDirectory(peer, directory) {
    if (!directory || !directory.entries) return null;
    return findInList(peer, directory.entries);
  }

  // ── Utility ──────────────────────────────────────────────────

  function el(tag, className) {
    var e = document.createElement(tag);
    if (className) e.className = className;
    return e;
  }

})();
