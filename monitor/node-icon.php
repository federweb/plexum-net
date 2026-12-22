<?php
/**
 * NodeIcon (PHP port) — server-side twin of node-icon.js.
 *
 * Produces the same identicon as NodeIcon.svg() (same hash, silhouette, colors
 * and 5x5 pattern) and rasterizes it into a multi-size .ico file using plain
 * PHP only: no GD, no Imagick, no zlib. The ICO holds 32-bit BGRA bitmaps
 * (16, 32, 48 px) with 4x4 supersampled anti-aliasing.
 *
 * Used by the dashboard (index.php) to turn the node identicon into the
 * site-wide /favicon.ico, which every page without its own <link rel="icon">
 * picks up automatically.
 *
 * Keep node_icon_features() in sync with features() in node-icon.js. Bump
 * NODE_ICON_ICO_VERSION whenever the output changes, so existing favicons
 * get regenerated on the next dashboard visit.
 *
 * API:
 *   node_icon_features($id)                          -> array (shape, hue, colors, pattern, name)
 *   node_icon_ico($id, [16, 32, 48])                 -> ICO binary string
 *   node_icon_ensure_favicon($id, $icoPath, $stamp)  -> bool, (re)writes the ICO only when needed
 */

// Library file: nothing to serve when requested directly
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

const NODE_ICON_ICO_VERSION = 1;

// -----------------------------------------------------------------------------
// Hashing: exact replica of the cyrb53-style mixer in node-icon.js.
// Values are kept as unsigned 32-bit ints; XOR/shift give the same bit patterns
// as JS int32 ops, and imul is split in 16-bit halves to avoid 64-bit overflow.
// -----------------------------------------------------------------------------
function node_icon_imul(int $a, int $b): int
{
    $lo = $a * ($b & 0xffff);
    $hi = (($a * ($b >> 16)) & 0xffff) << 16;
    return ($lo + $hi) & 0xffffffff;
}

function node_icon_hash32(string $str, int $seed): int
{
    $h1 = (0xdeadbeef ^ $seed) & 0xffffffff;
    $h2 = (0x41c6ce57 ^ $seed) & 0xffffffff;
    $n = strlen($str);
    // Node IDs are ASCII hex, so bytes match JS charCodeAt()
    for ($i = 0; $i < $n; $i++) {
        $ch = ord($str[$i]);
        $h1 = node_icon_imul($h1 ^ $ch, 2654435761);
        $h2 = node_icon_imul($h2 ^ $ch, 1597334677);
    }
    $h1 = node_icon_imul($h1 ^ ($h1 >> 16), 2246822507) ^ node_icon_imul($h2 ^ ($h2 >> 13), 3266489909);
    $h2 = node_icon_imul($h2 ^ ($h2 >> 16), 2246822507) ^ node_icon_imul($h1 ^ ($h1 >> 13), 3266489909);
    return ($h1 ^ $h2) & 0xffffffff;
}

// Returns a function that yields n fresh pseudo-random bits per call
function node_icon_bit_source(string $key): Closure
{
    $word = 0;
    $left = 0;
    $seed = 0;
    return function (int $n) use ($key, &$word, &$left, &$seed): int {
        $out = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($left === 0) {
                $word = node_icon_hash32($key, $seed++);
                $left = 32;
            }
            $out = $out * 2 + ($word & 1);
            $word >>= 1;
            $left--;
        }
        return $out;
    };
}

// -----------------------------------------------------------------------------
// Palette
// -----------------------------------------------------------------------------
const NODE_ICON_HUE_NAMES = ['red', 'orange', 'amber', 'yellow', 'lime', 'green',
                             'teal', 'cyan', 'azure', 'blue', 'violet', 'magenta'];
const NODE_ICON_HUES = [0, 25, 42, 56, 85, 130, 168, 188, 205, 228, 270, 318];

function node_icon_is_light_hue(int $idx): bool
{
    return $idx >= 2 && $idx <= 7;
}

// CSS hsl() -> [r, g, b] 0..255
function node_icon_hsl(float $h, float $s, float $l): array
{
    $s /= 100;
    $l /= 100;
    $a = $s * min($l, 1 - $l);
    $rgb = [];
    foreach ([0, 8, 4] as $n) {
        $k = fmod($n + $h / 30, 12);
        $rgb[] = (int) round(($l - $a * max(-1, min($k - 3, 9 - $k, 1))) * 255);
    }
    return $rgb;
}

// -----------------------------------------------------------------------------
// Shapes: same silhouettes as node-icon.js (viewBox 0 0 100 100), flattened to
// polygons, plus the box where the pattern grid sits: [x, y, size]
// -----------------------------------------------------------------------------
function node_icon_regular(float $cx, float $cy, float $r, int $sides, float $rotDeg): array
{
    $pts = [];
    for ($i = 0; $i < $sides; $i++) {
        $a = deg2rad($rotDeg + $i * 360 / $sides);
        $pts[] = [$cx + $r * cos($a), $cy + $r * sin($a)];
    }
    return $pts;
}

function node_icon_star(float $cx, float $cy, float $rOut, float $rIn, int $spikes): array
{
    $pts = [];
    for ($i = 0; $i < $spikes * 2; $i++) {
        $r = ($i % 2 === 0) ? $rOut : $rIn;
        $a = deg2rad(-90 + $i * 180 / $spikes);
        $pts[] = [$cx + $r * cos($a), $cy + $r * sin($a)];
    }
    return $pts;
}

// Appends a flattened cubic Bezier (current point = last point of $pts)
function node_icon_cubic(array &$pts, array $c1, array $c2, array $end, int $steps = 24): void
{
    [$x0, $y0] = end($pts);
    for ($i = 1; $i <= $steps; $i++) {
        $t = $i / $steps;
        $u = 1 - $t;
        $pts[] = [
            $u * $u * $u * $x0 + 3 * $u * $u * $t * $c1[0] + 3 * $u * $t * $t * $c2[0] + $t * $t * $t * $end[0],
            $u * $u * $u * $y0 + 3 * $u * $u * $t * $c1[1] + 3 * $u * $t * $t * $c2[1] + $t * $t * $t * $end[1],
        ];
    }
}

function node_icon_rounded_rect(float $x, float $y, float $w, float $h, float $r): array
{
    $pts = [];
    // Corner centers and start angles, clockwise from top-right
    $corners = [[$x + $w - $r, $y + $r, -90], [$x + $w - $r, $y + $h - $r, 0],
                [$x + $r, $y + $h - $r, 90], [$x + $r, $y + $r, 180]];
    foreach ($corners as [$cx, $cy, $start]) {
        for ($i = 0; $i <= 8; $i++) {
            $a = deg2rad($start + $i * 90 / 8);
            $pts[] = [$cx + $r * cos($a), $cy + $r * sin($a)];
        }
    }
    return $pts;
}

function node_icon_shapes(): array
{
    static $shapes = null;
    if ($shapes !== null) return $shapes;

    // shield: M50 3 L93 15 V47 C93 73 74 90 50 98 C26 90 7 73 7 47 V15 Z
    $shield = [[50, 3], [93, 15], [93, 47]];
    node_icon_cubic($shield, [93, 73], [74, 90], [50, 98]);
    node_icon_cubic($shield, [26, 90], [7, 73], [7, 47]);
    $shield[] = [7, 15];

    // leaf: M5 50 C5 19 19 5 50 5 H95 V50 C95 81 81 95 50 95 H5 Z
    $leaf = [[5, 50]];
    node_icon_cubic($leaf, [5, 19], [19, 5], [50, 5]);
    $leaf[] = [95, 5];
    $leaf[] = [95, 50];
    node_icon_cubic($leaf, [95, 81], [81, 95], [50, 95]);
    $leaf[] = [5, 95];

    $shapes = [
        ['name' => 'circle',   'poly' => node_icon_regular(50, 50, 47, 96, 0),        'grid' => [22, 22, 56]],
        ['name' => 'square',   'poly' => node_icon_rounded_rect(5, 5, 90, 90, 14),    'grid' => [20, 20, 60]],
        ['name' => 'diamond',  'poly' => [[50, 1], [99, 50], [50, 99], [1, 50]],      'grid' => [27, 27, 46]],
        ['name' => 'hexagon',  'poly' => node_icon_regular(50, 50, 49, 6, -90),       'grid' => [24, 24, 52]],
        ['name' => 'triangle', 'poly' => [[50, 3], [98, 92], [2, 92]],                'grid' => [30, 44, 40]],
        ['name' => 'shield',   'poly' => $shield,                                     'grid' => [24, 20, 52]],
        ['name' => 'leaf',     'poly' => $leaf,                                       'grid' => [21, 21, 58]],
        ['name' => 'badge',    'poly' => node_icon_star(50, 50, 49, 41, 12),          'grid' => [25, 25, 50]],
    ];
    return $shapes;
}

// -----------------------------------------------------------------------------
// Feature extraction (mirror of features() in node-icon.js)
// -----------------------------------------------------------------------------
function node_icon_features(string $id): array
{
    $key = strtolower(trim($id));
    $take = node_icon_bit_source($key);
    $shapes = node_icon_shapes();

    $shapeIdx = $take(16) % count($shapes);
    $hueIdx = $take(16) % count(NODE_ICON_HUES);
    $fgMode = $take(16) % 5; // 0 light, 1 dark, 2..4 vivid

    $hue = NODE_ICON_HUES[$hueIdx];
    $light = node_icon_is_light_hue($hueIdx);
    $bg = node_icon_hsl($hue, 70, $light ? 48 : 55);
    if ($fgMode === 0) {
        $fg = node_icon_hsl($hue, 35, 94);
        $fgName = 'white';
    } elseif ($fgMode === 1) {
        $fg = node_icon_hsl($hue, 55, 13);
        $fgName = 'black';
    } else {
        $fgIdx = ($hueIdx + 3 + $fgMode) % count(NODE_ICON_HUES);
        $fg = node_icon_hsl(NODE_ICON_HUES[$fgIdx], 85, $light ? 28 : 78);
        $fgName = NODE_ICON_HUE_NAMES[$fgIdx];
    }

    // 15 bits -> 5 rows x 3 columns, mirrored to 5x5
    $bits = $take(15);
    $count = 0;
    for ($b = $bits; $b; $b >>= 1) $count += $b & 1;
    if ($count < 4) $bits ^= 0x7fff; // avoid nearly empty patterns

    return [
        'id' => $key,
        'shape' => $shapes[$shapeIdx]['name'],
        'shapeIndex' => $shapeIdx,
        'hue' => NODE_ICON_HUE_NAMES[$hueIdx],
        'hueIndex' => $hueIdx,
        'fg' => $fgName,
        'fgMode' => $fgMode,
        'bgRgb' => $bg,
        'fgRgb' => $fg,
        'pattern' => $bits,
        'name' => NODE_ICON_HUE_NAMES[$hueIdx] . ' ' . $shapes[$shapeIdx]['name'] . ' · ' . $fgName,
    ];
}

// -----------------------------------------------------------------------------
// Rasterizer: scanline even-odd fill of the silhouette, pattern cells clipped
// to it, ss x ss samples per pixel. Returns rows (top-down) of [r, g, b, a].
// -----------------------------------------------------------------------------
function node_icon_raster(array $f, int $size, int $ss = 4): array
{
    $shape = node_icon_shapes()[$f['shapeIndex']];
    $poly = $shape['poly'];
    $np = count($poly);
    [$gx, $gy, $gsize] = $shape['grid'];
    $cell = $gsize / 5;
    $w = $cell + 0.4; // same slight overlap as the SVG version

    // Pattern cells as rectangles [x0, y0, x1, y1]
    $cells = [];
    for ($row = 0; $row < 5; $row++) {
        for ($col = 0; $col < 3; $col++) {
            if (!(($f['pattern'] >> ($row * 3 + $col)) & 1)) continue;
            $y0 = $gy + $row * $cell;
            foreach ($col !== 2 ? [$col, 4 - $col] : [$col] as $c) {
                $x0 = $gx + $c * $cell;
                $cells[] = [$x0, $y0, $x0 + $w, $y0 + $w];
            }
        }
    }

    $scale = 100 / $size;
    $samples = $ss * $ss;
    $out = [];

    for ($py = 0; $py < $size; $py++) {
        $cov = array_fill(0, $size, 0);
        $fgCount = array_fill(0, $size, 0);

        for ($sy = 0; $sy < $ss; $sy++) {
            $vy = ($py + ($sy + 0.5) / $ss) * $scale;

            // Silhouette crossings on this sample row
            $xs = [];
            for ($i = 0, $j = $np - 1; $i < $np; $j = $i++) {
                [$x1, $y1] = $poly[$j];
                [$x2, $y2] = $poly[$i];
                if (($y1 <= $vy) !== ($y2 <= $vy)) {
                    $xs[] = $x1 + ($vy - $y1) * ($x2 - $x1) / ($y2 - $y1);
                }
            }
            sort($xs);
            $nx = count($xs);

            // Pattern intervals on this sample row
            $spans = [];
            foreach ($cells as [$x0, $y0, $x1c, $y1c]) {
                if ($vy >= $y0 && $vy < $y1c) $spans[] = [$x0, $x1c];
            }

            $k = 0;
            for ($px = 0; $px < $size; $px++) {
                for ($sx = 0; $sx < $ss; $sx++) {
                    $vx = ($px + ($sx + 0.5) / $ss) * $scale;
                    while ($k < $nx && $xs[$k] < $vx) $k++;
                    if (!($k & 1)) continue; // outside the silhouette
                    $cov[$px]++;
                    foreach ($spans as [$a0, $a1]) {
                        if ($vx >= $a0 && $vx < $a1) { $fgCount[$px]++; break; }
                    }
                }
            }
        }

        $rowPx = [];
        for ($px = 0; $px < $size; $px++) {
            $n = $cov[$px];
            if ($n === 0) { $rowPx[] = [0, 0, 0, 0]; continue; }
            $t = $fgCount[$px] / $n;
            $rowPx[] = [
                (int) round($f['bgRgb'][0] + ($f['fgRgb'][0] - $f['bgRgb'][0]) * $t),
                (int) round($f['bgRgb'][1] + ($f['fgRgb'][1] - $f['bgRgb'][1]) * $t),
                (int) round($f['bgRgb'][2] + ($f['fgRgb'][2] - $f['bgRgb'][2]) * $t),
                (int) round($n * 255 / $samples),
            ];
        }
        $out[] = $rowPx;
    }
    return $out;
}

// -----------------------------------------------------------------------------
// ICO encoder: ICONDIR + entries + BITMAPINFOHEADER / bottom-up BGRA / AND mask
// -----------------------------------------------------------------------------
function node_icon_ico(string $id, array $sizes = [16, 32, 48]): string
{
    $f = node_icon_features($id);
    $images = [];

    foreach ($sizes as $s) {
        $px = node_icon_raster($f, $s);
        $maskRowBytes = (int) ceil($s / 32) * 4;
        $xor = '';
        $and = '';
        for ($y = $s - 1; $y >= 0; $y--) {
            $mask = array_fill(0, $maskRowBytes, 0);
            for ($x = 0; $x < $s; $x++) {
                [$r, $g, $b, $a] = $px[$y][$x];
                $xor .= chr($b) . chr($g) . chr($r) . chr($a);
                if ($a === 0) $mask[$x >> 3] |= 0x80 >> ($x & 7);
            }
            $and .= pack('C*', ...$mask);
        }
        // BITMAPINFOHEADER: height is doubled (XOR bitmap + AND mask)
        $header = pack('VVVvvVVVVVV', 40, $s, $s * 2, 1, 32, 0, strlen($xor) + strlen($and), 0, 0, 0, 0);
        $images[] = [$s, $header . $xor . $and];
    }

    $count = count($images);
    $dir = pack('vvv', 0, 1, $count);
    $offset = 6 + 16 * $count;
    $data = '';
    foreach ($images as [$s, $bin]) {
        $dim = $s >= 256 ? 0 : $s;
        $dir .= pack('CCCCvvVV', $dim, $dim, 0, 0, 1, 32, strlen($bin), $offset);
        $offset += strlen($bin);
        $data .= $bin;
    }
    return $dir . $data;
}

// -----------------------------------------------------------------------------
// Writes $icoPath for $id unless the stamp file says it is already current.
// Does nothing until the node id is a real hex id: right after install the node
// may take minutes to sync, and the favicon must not be built from a missing id.
// Atomic (temp file + rename); on any failure the existing file is left alone.
// -----------------------------------------------------------------------------
function node_icon_ensure_favicon(string $id, string $icoPath, string $stampPath): bool
{
    $id = strtolower(trim($id));
    if (!preg_match('/^[0-9a-f]{12,64}$/', $id)) return false;

    $stamp = NODE_ICON_ICO_VERSION . '|' . $id;
    if (is_file($icoPath) && @file_get_contents($stampPath) === $stamp) return true;
    if (!is_writable(dirname($icoPath))) return false;

    $tmp = $icoPath . '.tmp' . getmypid();
    if (@file_put_contents($tmp, node_icon_ico($id)) === false || !@rename($tmp, $icoPath)) {
        @unlink($tmp);
        return false;
    }

    $stampDir = dirname($stampPath);
    if (!is_dir($stampDir)) @mkdir($stampDir, 0700, true);
    @file_put_contents($stampPath, $stamp, LOCK_EX);
    return true;
}
