#!/usr/bin/env bash

#==============================================================================
# duckduck-install.sh
#
# Installs and configures the NodePulse "DuckDuckGo Search" app
# (~/www/duckduck/: web UI + JSON API in front of a Python DuckDuckGo HTML
# scraper) on another NodePulse node.
#
# Supported platforms (auto-detected):
#   - Termux (Android)       pkg
#   - WSL2 (Ubuntu/Debian)   apt
#   - Raspberry Pi OS        apt
#   - macOS                  Homebrew
#
# Self-contained: scraper.py, requirements.txt, api.php and index.php are
# embedded below, so the target machine does not need a copy of the sources.
#
# What it does:
#   1. installs python3 + venv + GNU timeout (+ php mbstring on Debian)
#   2. writes ~/www/duckduck/{index.php,api.php} and
#      ~/www/duckduck/duckduck_scraper/{scraper.py,requirements.txt}
#      (changed files are backed up as <name>.<timestamp>.bak)
#   3. creates the Python venv in duckduck_scraper/venv and installs deps
#      (a venv copied from another machine/arch is detected and rebuilt)
#   4. creates the cache/ directory (writable by php-cgi)
#   5. adds nginx deny rules so only index.php / api.php are public
#      (duckduck_scraper/, cache/ and *.bak are blocked), then reloads nginx
#   6. tests the scraper from the CLI and the API over HTTP (127.0.0.1:8080)
#
# Idempotent: safe to re-run (e.g. to update the app on a node).
#
# Usage:
#   bash duckduck-install.sh                  # full install
#   bash duckduck-install.sh --www /path/www  # different web root (default ~/www)
#   bash duckduck-install.sh --no-nginx       # don't touch the nginx config
#   bash duckduck-install.sh --no-test        # skip the final tests
#   bash duckduck-install.sh --force-venv     # always rebuild the venv
#   NGINX_CONF=/path/nginx.conf bash duckduck-install.sh   # force nginx file
#
# Requires the standard NodePulse stack (nginx :8080 + php-cgi :9000 with
# document root ~/www). If nginx/php are missing the app files are still
# installed, but the HTTP part is skipped with a warning.
#
# Note: on macOS the stock bash 3.2 is enough; on Termux run it with `bash`.
#==============================================================================

set -uo pipefail

WWW_ROOT="${WWW_ROOT:-$HOME/www}"
DO_NGINX=1
DO_TEST=1
FORCE_VENV=0

while [ $# -gt 0 ]; do
    case "$1" in
        --www)        WWW_ROOT="${2:?--www requires a path}"; shift ;;
        --no-nginx)   DO_NGINX=0 ;;
        --no-test)    DO_TEST=0 ;;
        --force-venv) FORCE_VENV=1 ;;
        -h|--help)    sed -n '3,45p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unknown option: $1 (see --help)" >&2; exit 2 ;;
    esac
    shift
done

DD_DIR="$WWW_ROOT/duckduck"
SCRAPER_DIR="$DD_DIR/duckduck_scraper"
VENV_DIR="$SCRAPER_DIR/venv"
CACHE_DIR="$DD_DIR/cache"
STAMP="$(date +%Y%m%d%H%M%S)"

log()  { echo "[duckduck] $*"; }
warn() { echo "[duckduck] WARNING: $*" >&2; }
die()  { echo "[duckduck] ERROR: $*" >&2; exit 1; }
have() { command -v "$1" >/dev/null 2>&1; }

# Run a command as root when needed (Termux/macOS: never; Linux: sudo if not root)
SUDO=""
if [ "$(id -u)" -ne 0 ] && have sudo; then SUDO="sudo"; fi

#------------------------------------------------------------------------------
# 0. Platform detection
#------------------------------------------------------------------------------
PLATFORM="linux"
if [ -n "${PREFIX:-}" ] && echo "$PREFIX" | grep -q "com.termux"; then
    PLATFORM="termux"
elif [ "$(uname -s)" = "Darwin" ]; then
    PLATFORM="macos"
elif grep -qi microsoft /proc/version 2>/dev/null; then
    PLATFORM="wsl2"
elif grep -qi raspberry /proc/device-tree/model 2>/dev/null; then
    PLATFORM="raspberry"
fi
log "platform: $PLATFORM ($(uname -m)) — web root: $WWW_ROOT"

[ -d "$WWW_ROOT" ] || { warn "$WWW_ROOT does not exist, creating it (is the NodePulse stack installed?)"; mkdir -p "$WWW_ROOT" || die "cannot create $WWW_ROOT"; }

#------------------------------------------------------------------------------
# 1. System packages: python3 + venv, GNU timeout, curl
#------------------------------------------------------------------------------
log "step 1: system packages..."
case "$PLATFORM" in
    termux)
        NEED=""
        have python3   || NEED="$NEED python"
        have timeout   || NEED="$NEED coreutils"
        have curl      || NEED="$NEED curl"
        if [ -n "$NEED" ]; then
            log "pkg install:$NEED"
            pkg install -y $NEED || die "pkg install failed"
        fi
        ;;
    macos)
        have brew || die "Homebrew not found — install it from https://brew.sh and re-run"
        NEED=""
        have python3 || NEED="$NEED python"
        { have gtimeout || have timeout; } || NEED="$NEED coreutils"
        if [ -n "$NEED" ]; then
            log "brew install:$NEED"
            brew install $NEED || die "brew install failed"
        fi
        ;;
    *)
        have apt-get || die "apt-get not found — unsupported distro, install python3 + python3-venv manually"
        NEED=""
        have python3 || NEED="$NEED python3"
        have curl    || NEED="$NEED curl"
        have timeout || NEED="$NEED coreutils"
        # venv/ensurepip is a separate package on Debian/Ubuntu
        if have python3 && ! python3 -c 'import ensurepip, venv' 2>/dev/null; then
            NEED="$NEED python3-venv"
        elif ! have python3; then
            NEED="$NEED python3-venv python3-pip"
        fi
        # api.php uses mb_strlen()
        if have php && ! php -m 2>/dev/null | grep -qi '^mbstring$'; then
            NEED="$NEED php-mbstring"
            PHP_EXT_ADDED=1
        fi
        if [ -n "$NEED" ]; then
            log "apt-get install:$NEED"
            $SUDO apt-get update -qq || warn "apt-get update failed, trying install anyway"
            $SUDO apt-get install -y $NEED || die "apt-get install failed"
        fi
        ;;
esac

PYTHON="$(command -v python3)" || die "python3 not found after install"
"$PYTHON" -c 'import sys; sys.exit(0 if sys.version_info >= (3, 8) else 1)' \
    || die "python3 >= 3.8 required (found $("$PYTHON" -V 2>&1))"
log "python: $("$PYTHON" -V 2>&1) ($PYTHON)"

# Absolute path of GNU timeout, baked into api.php: php-cgi may run with a
# minimal PATH (e.g. without /opt/homebrew/bin on macOS).
TIMEOUT_BIN=""
for t in timeout gtimeout; do
    if have "$t" && "$t" 1 true >/dev/null 2>&1; then TIMEOUT_BIN="$(command -v "$t")"; break; fi
done
if [ -z "$TIMEOUT_BIN" ]; then
    warn "GNU timeout not found: api.php will call the scraper without a wall-clock cap"
else
    log "timeout: $TIMEOUT_BIN"
fi

if ! have php; then
    warn "php not found: the app files will be installed but cannot be served until the NodePulse stack (nginx + php-cgi) is installed"
elif ! php -m 2>/dev/null | grep -qi '^mbstring$'; then
    warn "PHP extension mbstring missing: api.php needs mb_strlen()"
fi

#------------------------------------------------------------------------------
# 2. App files
#------------------------------------------------------------------------------
log "step 2: writing app files to $DD_DIR ..."
mkdir -p "$SCRAPER_DIR" || die "cannot create $SCRAPER_DIR"

# write_file <dest>   (content on stdin)
# Writes atomically; if the destination exists with different content it is
# kept as <dest>.<timestamp>.bak (nginx blocks *.bak under /duckduck/).
write_file() {
    local dest="$1" tmp
    tmp="$(mktemp "${dest}.XXXXXX")" || die "mktemp failed for $dest"
    cat > "$tmp"
    if [ -f "$dest" ]; then
        if cmp -s "$tmp" "$dest"; then
            rm -f "$tmp"; log "  unchanged: ${dest#$WWW_ROOT/}"; return 0
        fi
        cp -p "$dest" "${dest}.${STAMP}.bak"
        log "  updated:   ${dest#$WWW_ROOT/} (old copy: $(basename "$dest").${STAMP}.bak)"
    else
        log "  created:   ${dest#$WWW_ROOT/}"
    fi
    chmod 644 "$tmp"
    mv -f "$tmp" "$dest"
}

write_file "$SCRAPER_DIR/requirements.txt" <<'EOF_DD_REQUIREMENTS'
requests==2.34.2
beautifulsoup4==4.15.0
EOF_DD_REQUIREMENTS

write_file "$SCRAPER_DIR/scraper.py" <<'EOF_DD_SCRAPER'
#!/usr/bin/env python3
"""
DuckDuckGo HTML SERP scraper — modified from the apiserpent.com reference method.

Changes vs. the original blog snippet:
  - CLI wrapper (argparse) emitting one JSON object on stdout instead of print()s,
    so it can be invoked as a subprocess from an HTTP API.
  - Pagination via the `s` offset param, so max-results can exceed one page (~25 hits).
  - Safe-search control (kp param: strict / moderate / off).
  - Rotates across a small pool of realistic desktop User-Agents instead of one fixed UA.
  - Backoff tuned down (fewer attempts, shorter caps) since this runs synchronously
    behind a web request — a caller is waiting, so it must fail fast rather than
    retry for a minute.
  - All failure paths return a structured {"ok": false, "error": ...} JSON object
    with a non-zero exit code instead of raising, so the caller never has to parse
    a Python traceback.
"""
import argparse
import json
import random
import sys
import time
from urllib.parse import urlparse, parse_qs, unquote

import requests
from bs4 import BeautifulSoup

ENDPOINT = "https://html.duckduckgo.com/html/"
RESULTS_PER_PAGE = 30

USER_AGENTS = [
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
    "(KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36",
    "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 "
    "(KHTML, like Gecko) Version/17.4 Safari/605.1.15",
    "Mozilla/5.0 (X11; Linux x86_64; rv:126.0) Gecko/20100101 Firefox/126.0",
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:126.0) Gecko/20100101 Firefox/126.0",
    "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 "
    "(KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36",
]

SAFE_SEARCH = {"strict": "1", "moderate": "-1", "off": "-2"}


def headers():
    return {
        "User-Agent": random.choice(USER_AGENTS),
        "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
        "Accept-Language": "en-US,en;q=0.9",
        "Referer": "https://html.duckduckgo.com/",
    }


def decode_uddg(href):
    if not href:
        return href
    qs = parse_qs(urlparse(href).query)
    if "uddg" in qs:
        return unquote(qs["uddg"][0])
    return href


def fetch_page(session, query, region, safe, offset, timeout):
    data = {"q": query, "kl": region, "kp": SAFE_SEARCH.get(safe, "-1")}
    if offset:
        data["s"] = str(offset)
    resp = session.post(ENDPOINT, data=data, headers=headers(), timeout=timeout)
    if resp.status_code == 202:
        raise RuntimeError("rate-limited (HTTP 202)")
    resp.raise_for_status()
    return resp.text


def clean_text(node):
    # get_text(strip=True) would glue words around <b> highlight tags
    # ("Pythonis a ..."); collapse whitespace instead.
    return " ".join(node.get_text().split())


def parse_results(html, start_position):
    soup = BeautifulSoup(html, "html.parser")
    out = []
    for row in soup.select(".result"):
        link = row.select_one("a.result__a")
        snippet = row.select_one(".result__snippet")
        if not link:
            continue
        out.append(
            {
                "position": start_position + len(out) + 1,
                "title": clean_text(link),
                "url": decode_uddg(link.get("href")),
                "snippet": clean_text(snippet) if snippet else None,
            }
        )
    return out


def with_backoff(fetch, tries, base_delay):
    last_exc = None
    for attempt in range(tries):
        try:
            return fetch()
        except Exception as exc:  # noqa: BLE001 - surfaced to caller as JSON
            last_exc = exc
            if attempt == tries - 1:
                break
            delay = min(base_delay * (2 ** attempt), 8.0) + random.uniform(0, 0.5)
            time.sleep(delay)
    raise RuntimeError(str(last_exc) if last_exc else "unknown scrape failure")


def scrape(query, region, max_results, safe, timeout, tries, base_delay):
    session = requests.Session()
    results = []
    offset = 0
    pages_fetched = 0
    max_pages = 4  # hard cap: never fetch more than ~120 results per call

    while len(results) < max_results and pages_fetched < max_pages:
        html = with_backoff(
            lambda: fetch_page(session, query, region, safe, offset, timeout),
            tries=tries,
            base_delay=base_delay,
        )
        page_results = parse_results(html, len(results))
        pages_fetched += 1
        if not page_results:
            break
        results.extend(page_results)
        offset += RESULTS_PER_PAGE
        if len(results) < max_results and pages_fetched < max_pages:
            time.sleep(base_delay + random.uniform(0, 0.5))

    return results[:max_results]


def main():
    parser = argparse.ArgumentParser(description="Scrape DuckDuckGo HTML SERP")
    parser.add_argument("-q", "--query", required=True)
    parser.add_argument("--region", default="us-en")
    parser.add_argument("--max", type=int, default=10)
    parser.add_argument("--safe", choices=list(SAFE_SEARCH), default="moderate")
    parser.add_argument("--timeout", type=float, default=12.0)
    parser.add_argument("--tries", type=int, default=3)
    parser.add_argument("--base-delay", type=float, default=1.2)
    args = parser.parse_args()

    query = args.query.strip()
    if not query:
        print(json.dumps({"ok": False, "error": "empty query"}))
        sys.exit(1)

    max_results = max(1, min(args.max, 50))
    started = time.time()

    try:
        results = scrape(
            query,
            args.region,
            max_results,
            args.safe,
            args.timeout,
            args.tries,
            args.base_delay,
        )
    except Exception as exc:  # noqa: BLE001
        print(json.dumps({"ok": False, "error": str(exc)}))
        sys.exit(1)

    print(
        json.dumps(
            {
                "ok": True,
                "query": query,
                "region": args.region,
                "safe": args.safe,
                "count": len(results),
                "elapsed_ms": int((time.time() - started) * 1000),
                "engine": "html.duckduckgo.com",
                "results": results,
            }
        )
    )
    sys.exit(0)


if __name__ == "__main__":
    main()
EOF_DD_SCRAPER
chmod 755 "$SCRAPER_DIR/scraper.py"

write_file "$DD_DIR/index.php" <<'EOF_DD_INDEX'
<?php
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<title>DuckDuckGo Scraper API</title>
<style>
  body { font-family: system-ui, sans-serif; max-width: 720px; margin: 2rem auto; padding: 0 1rem; color: #222; }
  form { display: flex; gap: .5rem; flex-wrap: wrap; margin-bottom: 1.5rem; }
  input, select, button { font-size: 1rem; padding: .4rem .6rem; }
  input[name=q] { flex: 1; min-width: 200px; }
  #out { white-space: pre-wrap; background: #f5f5f5; padding: 1rem; border-radius: 6px; font-family: monospace; font-size: .85rem; }
  .result { margin-bottom: 1rem; }
  .result a { font-weight: bold; }
  .meta { color: #666; font-size: .85rem; }
</style>
</head>
<body>
<h1>DuckDuckGo Scraper API</h1>
<p>Endpoint: <code>GET /duckduck/api.php?q=&lt;query&gt;&amp;region=us-en&amp;max=10&amp;safe=moderate</code></p>
<form id="f">
  <input type="text" name="q" placeholder="query di ricerca" required>
  <select name="region">
    <option value="us-en">us-en</option>
    <option value="it-it">it-it</option>
    <option value="wt-wt">wt-wt (nessuna)</option>
  </select>
  <select name="safe">
    <option value="moderate" selected>safe: moderate</option>
    <option value="strict">safe: strict</option>
    <option value="off">safe: off</option>
  </select>
  <input type="number" name="max" value="10" min="1" max="50" style="width:5rem">
  <button type="submit">Cerca</button>
</form>
<div id="out">I risultati appariranno qui.</div>
<script>
document.getElementById('f').addEventListener('submit', async (e) => {
  e.preventDefault();
  const params = new URLSearchParams(new FormData(e.target));
  const out = document.getElementById('out');
  out.textContent = 'Caricamento...';
  try {
    const res = await fetch('api.php?' + params.toString());
    const data = await res.json();
    if (!data.ok) {
      out.textContent = 'Errore: ' + data.error;
      return;
    }
    out.innerHTML = `<div class="meta">${data.count} risultati in ${data.elapsed_ms}ms — cache: ${data.cached}</div>` +
      data.results.map(r => `<div class="result">
        <div>${r.position}. <a href="${r.url}" target="_blank" rel="noopener">${r.title}</a></div>
        <div class="meta">${r.url}</div>
        <div>${r.snippet ?? ''}</div>
      </div>`).join('');
  } catch (err) {
    out.textContent = 'Errore di rete: ' + err;
  }
});
</script>
</body>
</html>
EOF_DD_INDEX

# api.php: @@TIMEOUT_BIN@@ is replaced with the path detected above
sed "s|@@TIMEOUT_BIN@@|${TIMEOUT_BIN}|" <<'EOF_DD_API' | write_file "$DD_DIR/api.php"
<?php
/**
 * duckduck/api.php — HTTP API in front of the modified DuckDuckGo HTML scraper.
 *
 * GET /duckduck/api.php?q=<query>&region=us-en&max=10&safe=moderate
 *
 * Adds two things the raw scraper does not have on its own:
 *   - a short-lived file cache (mirrors the JSON-file storage style used by
 *     the other NodePulse apps), so repeated identical queries don't hit
 *     DuckDuckGo again and don't risk tripping its rate limiter;
 *   - a global throttle lock, so concurrent requests to this endpoint are
 *     serialized with a minimum spacing before they reach DuckDuckGo.
 */

header('Content-Type: application/json');
header('Cache-Control: no-cache');

const SCRAPER_DIR    = __DIR__ . '/duckduck_scraper';
const PYTHON_BIN     = SCRAPER_DIR . '/venv/bin/python3';
const SCRAPER_SCRIPT = SCRAPER_DIR . '/scraper.py';
const CACHE_DIR      = __DIR__ . '/cache';
const CACHE_TTL      = 600;      // seconds
const THROTTLE_FILE  = CACHE_DIR . '/.throttle';
const THROTTLE_MIN_GAP = 1.5;    // seconds between outbound scrapes
const PROC_TIMEOUT   = 25;       // seconds, hard wall-clock cap on the subprocess
// Absolute path of GNU timeout (gtimeout on macOS), written by the installer;
// '' = not available, the scraper then relies on its own HTTP timeouts.
const TIMEOUT_BIN    = '@@TIMEOUT_BIN@@';

function fail($code, $error) {
    http_response_code($code);
    echo json_encode(array('ok' => false, 'error' => $error));
    exit;
}

$query = isset($_GET['q']) ? trim($_GET['q']) : '';
if ($query === '') {
    fail(400, 'missing required parameter: q');
}
if (mb_strlen($query) > 200) {
    fail(400, 'query too long (max 200 chars)');
}

$region = isset($_GET['region']) ? trim($_GET['region']) : 'us-en';
if (!preg_match('/^[a-z]{2}-[a-z]{2}$/i', $region)) {
    fail(400, 'invalid region format (expected e.g. us-en)');
}

$max = isset($_GET['max']) ? (int)$_GET['max'] : 10;
if ($max < 1) $max = 1;
if ($max > 50) $max = 50;

$safe = isset($_GET['safe']) ? strtolower(trim($_GET['safe'])) : 'moderate';
if (!in_array($safe, array('strict', 'moderate', 'off'), true)) {
    fail(400, 'invalid safe value (strict|moderate|off)');
}

if (!is_dir(CACHE_DIR)) {
    @mkdir(CACHE_DIR, 0775, true);
}

$cache_key  = sha1($query . '|' . $region . '|' . $max . '|' . $safe);
$cache_file = CACHE_DIR . '/' . $cache_key . '.json';

if (file_exists($cache_file) && (time() - filemtime($cache_file)) < CACHE_TTL) {
    $cached = json_decode(file_get_contents($cache_file), true);
    if (is_array($cached)) {
        $cached['cached'] = true;
        echo json_encode($cached);
        exit;
    }
}

// --- Throttle: serialize outbound scrapes with a minimum spacing ---
$lock = fopen(THROTTLE_FILE, 'c+');
if ($lock && flock($lock, LOCK_EX)) {
    $last = (float)fread($lock, 64);
    $now  = microtime(true);
    $wait = THROTTLE_MIN_GAP - ($now - $last);
    if ($wait > 0) {
        usleep((int)($wait * 1000000));
    }
    ftruncate($lock, 0);
    rewind($lock);
    fwrite($lock, (string)microtime(true));
    fflush($lock);
    // lock released after the scrape call below, so overlapping requests
    // really do wait for each other rather than racing on the timestamp.
} else {
    $lock = null;
}

// --- Invoke the modified scraper ---
$timeout_prefix = TIMEOUT_BIN !== ''
    ? escapeshellarg(TIMEOUT_BIN) . ' ' . PROC_TIMEOUT . ' '
    : '';
$cmd = sprintf(
    '%s%s %s -q %s --region %s --max %d --safe %s 2>&1',
    $timeout_prefix,
    escapeshellarg(PYTHON_BIN),
    escapeshellarg(SCRAPER_SCRIPT),
    escapeshellarg($query),
    escapeshellarg($region),
    $max,
    escapeshellarg($safe)
);

$output    = shell_exec($cmd);
$exit_code = null; // shell_exec doesn't expose it directly; inferred from output below

if ($lock) {
    flock($lock, LOCK_UN);
    fclose($lock);
}

if ($output === null || trim($output) === '') {
    fail(502, 'scraper produced no output (timeout or crash)');
}

$decoded = json_decode(trim($output), true);
if (!is_array($decoded)) {
    fail(502, 'scraper returned non-JSON output: ' . substr($output, 0, 300));
}

if (empty($decoded['ok'])) {
    fail(502, isset($decoded['error']) ? $decoded['error'] : 'unknown scraper error');
}

$decoded['cached'] = false;
file_put_contents($cache_file, json_encode($decoded));

echo json_encode($decoded);
EOF_DD_API

#------------------------------------------------------------------------------
# 3. Python venv + dependencies
#------------------------------------------------------------------------------
log "step 3: python venv..."
venv_ok() {
    [ -x "$VENV_DIR/bin/python3" ] \
        && "$VENV_DIR/bin/python3" -c 'import requests, bs4' >/dev/null 2>&1
}

if [ "$FORCE_VENV" -eq 1 ] || { [ -e "$VENV_DIR" ] && ! [ -x "$VENV_DIR/bin/python3" ] ; } \
   || { [ -x "$VENV_DIR/bin/python3" ] && ! "$VENV_DIR/bin/python3" -c 'pass' >/dev/null 2>&1; }; then
    # forced, or a venv copied from another machine/arch (broken interpreter)
    if [ -e "$VENV_DIR" ]; then
        log "  moving old venv to venv.${STAMP}-bak"
        mv "$VENV_DIR" "${VENV_DIR}.${STAMP}-bak" || die "cannot move old venv"
    fi
fi

if [ ! -x "$VENV_DIR/bin/python3" ]; then
    log "  creating venv with $PYTHON"
    "$PYTHON" -m venv "$VENV_DIR" || die "venv creation failed (Debian/Ubuntu: apt-get install python3-venv)"
fi

if venv_ok && [ "$FORCE_VENV" -eq 0 ]; then
    log "  dependencies already installed"
else
    "$VENV_DIR/bin/python3" -m pip install -q --upgrade pip >/dev/null 2>&1 || true
    if ! "$VENV_DIR/bin/python3" -m pip install -q -r "$SCRAPER_DIR/requirements.txt"; then
        warn "pinned versions failed (old python?), installing latest compatible requests + beautifulsoup4"
        "$VENV_DIR/bin/python3" -m pip install -q requests beautifulsoup4 || die "pip install failed"
    fi
    venv_ok || die "venv still cannot import requests/bs4"
fi
log "  $("$VENV_DIR/bin/python3" -c 'import requests, bs4; print("requests", requests.__version__, "- beautifulsoup4", bs4.__version__)')"

#------------------------------------------------------------------------------
# 4. Cache directory (php-cgi writes JSON results + throttle lock here)
#------------------------------------------------------------------------------
log "step 4: cache directory..."
mkdir -p "$CACHE_DIR" && chmod 775 "$CACHE_DIR" || die "cannot create $CACHE_DIR"
PHP_USER="$(ps -eo user,comm 2>/dev/null | awk '$2 ~ /php-(cgi|fpm)/ {print $1; exit}')"
if [ -n "$PHP_USER" ] && [ "$PHP_USER" != "$(id -un)" ] && [ "$PLATFORM" != "termux" ]; then
    warn "php runs as '$PHP_USER', not '$(id -un)': granting it write access to cache/"
    $SUDO chown "$PHP_USER" "$CACHE_DIR" 2>/dev/null || chmod 777 "$CACHE_DIR"
fi

#------------------------------------------------------------------------------
# 5. nginx deny rules (only index.php / api.php are public)
#------------------------------------------------------------------------------
NGINX_RELOADED=0
find_nginx_conf() {
    local c
    if [ -n "${NGINX_CONF:-}" ]; then echo "$NGINX_CONF"; return; fi
    for c in \
        "$HOME/nginx/nginx.conf" \
        /etc/nginx/sites-enabled/nodepulse \
        /etc/nginx/sites-enabled/* \
        /etc/nginx/conf.d/*.conf \
        "${PREFIX:-/nonexistent}/etc/nginx/nginx.conf" \
        /opt/homebrew/etc/nginx/servers/* \
        /opt/homebrew/etc/nginx/nginx.conf \
        /usr/local/etc/nginx/servers/* \
        /usr/local/etc/nginx/nginx.conf \
        /etc/nginx/nginx.conf; do
        [ -f "$c" ] || continue
        if grep -Eq '^[[:space:]]*listen[[:space:]]+([0-9.]+:)?8080[;[:space:]]' "$c"; then
            echo "$c"; return
        fi
    done
}

nginx_cmd() {
    # NodePulse on Raspberry runs a user-level nginx with its own prefix
    if [ "$NGX_CONF" = "$HOME/nginx/nginx.conf" ]; then
        nginx "$@" -c "$HOME/nginx/nginx.conf" -p "$HOME/nginx/"
    elif [ -w "$NGX_CONF" ] || [ -z "$SUDO" ]; then
        nginx "$@"
    else
        $SUDO nginx "$@"
    fi
}

if [ "$DO_NGINX" -eq 1 ]; then
    log "step 5: nginx deny rules..."
    NGX_CONF="$(find_nginx_conf)"
    if ! have nginx; then
        warn "nginx not found, skipping (re-run after installing the NodePulse stack)"
    elif [ -z "$NGX_CONF" ] || [ ! -f "$NGX_CONF" ]; then
        warn "no nginx config with 'listen 8080' found — set NGINX_CONF=/path and re-run, or add manually:"
        echo "    location ~ ^/duckduck/(duckduck_scraper|cache)/ { deny all; }"
        echo "    location ~ ^/duckduck/.*\\.bak\$ { deny all; }"
    elif grep -q 'duckduck/(duckduck_scraper|cache)' "$NGX_CONF"; then
        log "  rules already present in $NGX_CONF"
    else
        log "  patching $NGX_CONF"
        WSUDO=""; [ -w "$NGX_CONF" ] || WSUDO="$SUDO"
        # Keep the backup out of the config tree: nginx.conf loads every file
        # in sites-enabled/ (Debian/WSL2) and servers/ (Homebrew), so a copy
        # left there becomes a duplicate server block on :8080/:8081
        # ("conflicting server name localhost").
        NGX_BAK_DIR="$HOME/.nodepulse/backup"
        mkdir -p "$NGX_BAK_DIR" || die "cannot create $NGX_BAK_DIR"
        NGX_BAK="$NGX_BAK_DIR/$(basename "$NGX_CONF").${STAMP}.bak"
        $WSUDO cp -p "$NGX_CONF" "$NGX_BAK" || die "cannot back up $NGX_CONF"
        log "  backup: $NGX_BAK"
        TMP_NGX="$(mktemp)"
        # Insert the block before the catch-all "location / {" (or, failing
        # that, before "location ~ \.php$"): regex locations are evaluated in
        # order, so the deny rules must precede the PHP handler.
        awk '
            BEGIN { done = 0 }
            !done && ($0 ~ /^[[:space:]]*location[[:space:]]+\/[[:space:]]*\{/ || $0 ~ /^[[:space:]]*location[[:space:]]+~[[:space:]]+\\\.php/) {
                print "    # --- DuckDuckGo scraper: only index.php / api.php are public ---"
                print "    location ~ ^/duckduck/(duckduck_scraper|cache)/ { deny all; }"
                print "    location ~ ^/duckduck/.*\\.bak$ { deny all; }"
                print ""
                done = 1
            }
            { print }
            END { if (!done) exit 3 }
        ' "$NGX_CONF" > "$TMP_NGX"
        if [ $? -ne 0 ]; then
            rm -f "$TMP_NGX"
            warn "no 'location / {' or 'location ~ \\.php' found in $NGX_CONF — add the deny rules manually"
        else
            $WSUDO cp "$TMP_NGX" "$NGX_CONF" && rm -f "$TMP_NGX"
            if nginx_cmd -t >/dev/null 2>&1; then
                log "  nginx -t OK"
                if pgrep -x nginx >/dev/null 2>&1; then
                    nginx_cmd -s reload && NGINX_RELOADED=1 && log "  nginx reloaded"
                else
                    log "  nginx not running: rules active at next start-server"
                fi
            else
                warn "nginx -t failed, restoring $NGX_BAK"
                nginx_cmd -t 2>&1 | sed 's/^/    /'
                $WSUDO cp -p "$NGX_BAK" "$NGX_CONF"
            fi
        fi
    fi
else
    log "step 5: nginx skipped (--no-nginx)"
fi

#------------------------------------------------------------------------------
# 6. Tests
#------------------------------------------------------------------------------
if [ "$DO_TEST" -eq 1 ]; then
    log "step 6: tests..."
    OUT="$("$VENV_DIR/bin/python3" "$SCRAPER_DIR/scraper.py" -q "duckduckgo" --max 3 2>&1)"
    if echo "$OUT" | grep -q '"ok": true'; then
        log "  scraper CLI: OK ($(echo "$OUT" | grep -o '"count": [0-9]*'))"
    else
        warn "scraper CLI failed (network / DuckDuckGo rate limit?): $(echo "$OUT" | head -c 300)"
    fi

    if have curl && curl -s -o /dev/null -m 3 http://127.0.0.1:8080/ 2>/dev/null; then
        sleep 3   # space out the two live queries (DuckDuckGo rate-limits with HTTP 202)
        API="$(curl -s -m 40 'http://127.0.0.1:8080/duckduck/api.php?q=nodepulse&max=3' 2>&1)"
        if echo "$API" | grep -q '"ok":true'; then
            log "  HTTP api.php: OK"
        else
            warn "HTTP api.php failed: $(echo "$API" | head -c 300)"
            [ "${PHP_EXT_ADDED:-0}" = "1" ] && warn "php-mbstring was just installed: run start-server to restart php-cgi, then retry"
        fi
        CODE="$(curl -s -o /dev/null -w '%{http_code}' -m 5 http://127.0.0.1:8080/duckduck/duckduck_scraper/scraper.py)"
        if [ "$CODE" = "403" ] || [ "$CODE" = "404" ]; then
            log "  scraper dir blocked: OK (HTTP $CODE)"
        else
            warn "duckduck_scraper/ is reachable over HTTP (HTTP $CODE): check the nginx deny rules"
        fi
    else
        warn "nothing listening on 127.0.0.1:8080 — run start-server, then open /duckduck/"
    fi
fi

echo ""
echo "============================================"
echo "  DuckDuckGo Search installed ($PLATFORM)"
echo "  Files:  $DD_DIR"
echo "  UI:     http://127.0.0.1:8080/duckduck/"
echo "  API:    http://127.0.0.1:8080/duckduck/api.php?q=<query>&region=us-en&max=10&safe=moderate"
echo "  Remote: https://<tunnel>.trycloudflare.com/duckduck/"
echo "============================================"
