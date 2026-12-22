/**
 * NodeIcon — deterministic, highly distinguishable identicons for node IDs.
 *
 * Every node ID (e.g. "48e1d273efee") is hashed and turned into:
 *   - a silhouette  (8 shapes: circle, square, diamond, hexagon, triangle, shield, leaf, badge)
 *   - a main color  (12 well-separated hues)
 *   - a pattern color (light / dark / 3 contrasting vivid hues)
 *   - a 5x5 mirror-symmetric pattern (15 bits, ~32k variants)
 *
 * Silhouette + color pair are readable at a glance (480 coarse classes);
 * the pattern makes the full icon practically unique (~15.7M combinations).
 * The icon also gets a short verbal name, e.g. "teal hexagon · white",
 * handy for talking about a node ("the teal hexagon one").
 *
 * Usage:
 *   <span data-node-icon="48e1d273efee"></span>
 *   include node-icon.js in the page, then:
 *   NodeIcon.render();                           // renders every [data-node-icon]
 *
 *   NodeIcon.svg(id, size)   -> SVG markup string
 *   NodeIcon.features(id)    -> { shape, hue, fg, pattern, name, ... }
 *   NodeIcon.render(root)    -> (re)renders [data-node-icon] elements under root
 *   NodeIcon.observe(root)   -> auto-renders elements added later (AJAX lists)
 *
 * node-icon.php is the server-side twin (renders the same icon as /favicon.ico):
 * keep features() in sync with node_icon_features() there.
 */
(function (global) {
  'use strict';

  // ---------------------------------------------------------------------------
  // Hashing: cyrb53-style 32-bit mixer, seeded, so we can draw as many bits as needed
  // ---------------------------------------------------------------------------
  function hash32(str, seed) {
    var h1 = 0xdeadbeef ^ seed, h2 = 0x41c6ce57 ^ seed;
    for (var i = 0; i < str.length; i++) {
      var ch = str.charCodeAt(i);
      h1 = Math.imul(h1 ^ ch, 2654435761);
      h2 = Math.imul(h2 ^ ch, 1597334677);
    }
    h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
    h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
    return (h1 ^ h2) >>> 0;
  }

  // Returns a function that yields n fresh pseudo-random bits per call
  function bitSource(key) {
    var word = 0, left = 0, seed = 0;
    return function take(n) {
      var out = 0;
      for (var i = 0; i < n; i++) {
        if (left === 0) { word = hash32(key, seed++); left = 32; }
        out = (out * 2) + (word & 1);
        word >>>= 1; left--;
      }
      return out;
    };
  }

  // ---------------------------------------------------------------------------
  // Palette and shapes
  // ---------------------------------------------------------------------------
  var HUE_NAMES = ['red', 'orange', 'amber', 'yellow', 'lime', 'green',
                   'teal', 'cyan', 'azure', 'blue', 'violet', 'magenta'];

  // Hue in degrees for each palette slot (hand-tuned for perceptual spacing)
  var HUES = [0, 25, 42, 56, 85, 130, 168, 188, 205, 228, 270, 318];

  // Perceptually "light" hues need a darker vivid pattern color for contrast
  function isLightHue(idx) { return idx >= 2 && idx <= 7; }

  function hexPoints(cx, cy, r, sides, rotDeg) {
    var pts = [];
    for (var i = 0; i < sides; i++) {
      var a = (rotDeg + i * 360 / sides) * Math.PI / 180;
      pts.push((cx + r * Math.cos(a)).toFixed(2) + ',' + (cy + r * Math.sin(a)).toFixed(2));
    }
    return pts.join(' ');
  }

  function starPoints(cx, cy, rOut, rIn, spikes) {
    var pts = [];
    for (var i = 0; i < spikes * 2; i++) {
      var r = (i % 2 === 0) ? rOut : rIn;
      var a = (-90 + i * 180 / spikes) * Math.PI / 180;
      pts.push((cx + r * Math.cos(a)).toFixed(2) + ',' + (cy + r * Math.sin(a)).toFixed(2));
    }
    return pts.join(' ');
  }

  // Each shape: SVG element markup (viewBox 0 0 100 100) and the box where the pattern grid sits
  var SHAPES = [
    { name: 'circle',   el: '<circle cx="50" cy="50" r="47"/>',                               grid: [22, 22, 56] },
    { name: 'square',   el: '<rect x="5" y="5" width="90" height="90" rx="14"/>',            grid: [20, 20, 60] },
    { name: 'diamond',  el: '<polygon points="50,1 99,50 50,99 1,50"/>',                     grid: [27, 27, 46] },
    { name: 'hexagon',  el: '<polygon points="' + hexPoints(50, 50, 49, 6, -90) + '"/>',     grid: [24, 24, 52] },
    { name: 'triangle', el: '<polygon points="50,3 98,92 2,92"/>',                           grid: [30, 44, 40] },
    { name: 'shield',   el: '<path d="M50 3 L93 15 V47 C93 73 74 90 50 98 C26 90 7 73 7 47 V15 Z"/>', grid: [24, 20, 52] },
    { name: 'leaf',     el: '<path d="M5 50 C5 19 19 5 50 5 H95 V50 C95 81 81 95 50 95 H5 Z"/>',      grid: [21, 21, 58] },
    { name: 'badge',    el: '<polygon points="' + starPoints(50, 50, 49, 41, 12) + '"/>',     grid: [25, 25, 50] }
  ];

  // ---------------------------------------------------------------------------
  // Feature extraction
  // ---------------------------------------------------------------------------
  function normalize(id) { return String(id == null ? '' : id).trim().toLowerCase(); }

  function features(id) {
    var key = normalize(id);
    var take = bitSource(key);

    var shapeIdx = take(16) % SHAPES.length;
    var hueIdx = take(16) % HUES.length;
    var fgMode = take(16) % 5; // 0 light, 1 dark, 2..4 vivid (offset 5, 6, 7 slots ~ complementary)

    var bg = 'hsl(' + HUES[hueIdx] + ',70%,' + (isLightHue(hueIdx) ? '48%' : '55%') + ')';
    var fg, fgName;
    if (fgMode === 0) {
      fg = 'hsl(' + HUES[hueIdx] + ',35%,94%)'; fgName = 'white';
    } else if (fgMode === 1) {
      fg = 'hsl(' + HUES[hueIdx] + ',55%,13%)'; fgName = 'black';
    } else {
      var fgIdx = (hueIdx + 3 + fgMode) % HUES.length; // +5, +6, +7 slots
      fg = 'hsl(' + HUES[fgIdx] + ',85%,' + (isLightHue(hueIdx) ? '28%' : '78%') + ')';
      fgName = HUE_NAMES[fgIdx];
    }

    // 15 bits -> 5 rows x 3 columns, mirrored to 5x5
    var bits = take(15);
    var count = 0;
    for (var b = bits; b; b >>>= 1) count += b & 1;
    if (count < 4) bits ^= 0x7fff; // avoid nearly empty patterns

    return {
      id: key,
      shape: SHAPES[shapeIdx].name,
      shapeIndex: shapeIdx,
      hue: HUE_NAMES[hueIdx],
      hueIndex: hueIdx,
      fg: fgName,
      fgMode: fgMode,
      bgColor: bg,
      fgColor: fg,
      pattern: bits,
      name: HUE_NAMES[hueIdx] + ' ' + SHAPES[shapeIdx].name + ' · ' + fgName
    };
  }

  // ---------------------------------------------------------------------------
  // SVG rendering
  // ---------------------------------------------------------------------------
  var clipCounter = 0;

  function escapeXml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' }[c];
    });
  }

  function svg(id, size) {
    size = size || 40;
    var f = features(id);
    var shape = SHAPES[f.shapeIndex];
    var clipId = 'ni-clip-' + (++clipCounter);
    var gx = shape.grid[0], gy = shape.grid[1], cell = shape.grid[2] / 5;

    var cells = '';
    for (var row = 0; row < 5; row++) {
      for (var col = 0; col < 3; col++) {
        if (!((f.pattern >>> (row * 3 + col)) & 1)) continue;
        var y = (gy + row * cell).toFixed(2);
        // Slight overlap (+0.4) avoids hairline gaps between adjacent cells
        var w = (cell + 0.4).toFixed(2);
        cells += '<rect x="' + (gx + col * cell).toFixed(2) + '" y="' + y + '" width="' + w + '" height="' + w + '"/>';
        if (col !== 2) {
          cells += '<rect x="' + (gx + (4 - col) * cell).toFixed(2) + '" y="' + y + '" width="' + w + '" height="' + w + '"/>';
        }
      }
    }

    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" width="' + size + '" height="' + size + '"' +
      ' role="img" aria-label="' + escapeXml(f.name) + '">' +
      '<title>' + escapeXml(f.name + ' — ' + f.id) + '</title>' +
      '<defs><clipPath id="' + clipId + '">' + shape.el + '</clipPath></defs>' +
      '<g fill="' + f.bgColor + '">' + shape.el + '</g>' +
      '<g fill="' + f.fgColor + '" clip-path="url(#' + clipId + ')">' + cells + '</g>' +
      '</svg>';
  }

  // ---------------------------------------------------------------------------
  // DOM helpers
  // ---------------------------------------------------------------------------
  function render(root) {
    root = root || document;
    var nodes = root.querySelectorAll('[data-node-icon]');
    for (var i = 0; i < nodes.length; i++) renderOne(nodes[i]);
  }

  function renderOne(el) {
    var id = el.getAttribute('data-node-icon');
    if (el.getAttribute('data-node-icon-rendered') === id) return; // already up to date
    var size = parseInt(el.getAttribute('data-node-icon-size'), 10) || 40;
    el.innerHTML = svg(id, size);
    el.setAttribute('data-node-icon-rendered', id);
    if (!el.title) el.title = features(id).name;
  }

  function observe(root) {
    root = root || document.body;
    render(root);
    var mo = new MutationObserver(function () { render(root); });
    mo.observe(root, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-node-icon'] });
    return mo;
  }

  var api = { svg: svg, features: features, render: render, observe: observe };

  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else global.NodeIcon = api;
})(typeof window !== 'undefined' ? window : this);
