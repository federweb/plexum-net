# DuckDuckGo Search on NodePulse (Termux / WSL2 / Raspberry Pi / macOS)

A guide to installing the **DuckDuckGo Search** app (`~/www/duckduck/`) on another NodePulse node. The app is a small web UI and JSON API in front of a Python scraper for DuckDuckGo's HTML results page. It is served by the node's existing nginx + php-cgi and reachable through the same cloudflared quick tunnel.

The install is fully automated by [`duckduck-install.sh`](duckduck-install.sh), which sits next to this file. This page explains what the script does, how to use the API, and how to fix the usual problems.

**Tested on:** WSL2 (Ubuntu, x86_64, Python 3.12, PHP 8.3). The Termux, Raspberry Pi OS and macOS branches follow the same steps with that platform's package manager, but have not been run end to end yet.

---

## How it works

```
browser / client
   │  https://<random>.trycloudflare.com/duckduck/        (cloudflared quick tunnel)
   ▼
nginx :8080  (document root ~/www)
   ├── /duckduck/index.php          web UI (search form, renders results)
   ├── /duckduck/api.php            JSON API
   │      │  shell_exec: timeout 25 venv/bin/python3 scraper.py -q ... (one process per search)
   │      ▼
   │   duckduck_scraper/scraper.py  ──POST──▶ https://html.duckduckgo.com/html/
   ├── /duckduck/duckduck_scraper/  deny all   (code + venv)
   ├── /duckduck/cache/             deny all   (cached JSON results)
   └── /duckduck/*.bak              deny all
```

- **No new daemons or ports.** The app is plain PHP files plus a Python script that `api.php` runs for each search. It uses the NodePulse stack already on the node: nginx `:8080` and php-cgi `:9000`. Nothing needs to be added to `start-server` / `stop-server`.
- **`scraper.py`** posts the query to `html.duckduckgo.com/html/` and parses the results with BeautifulSoup. It prints a single JSON object. It also:
  - fetches more than one page of results (up to 4 pages / 50 results);
  - supports safe-search;
  - rotates between several User-Agents;
  - retries with a short backoff, so it gives up quickly when DuckDuckGo refuses;
  - returns `{"ok": false, "error": ...}` instead of a traceback when it fails.
- **`api.php`** adds two protections in front of the scraper:
  - a **10-minute file cache** in `cache/` (same JSON-file approach as the other NodePulse apps), so the same query twice doesn't hit DuckDuckGo again;
  - a **global throttle lock** (`cache/.throttle`), so searches from concurrent requests run one at a time, at least 1.5 s apart.
- The scraper runs in its own **Python venv** (`duckduck_scraper/venv`) with two dependencies: `requests` and `beautifulsoup4`.

---

## 1. Get the script onto the target node

Pick one:

```bash
# a) copy it from a node that already has it
scp ~/www/md/duckduck/duckduck-install.sh user@target:~

# b) download it from a running node: ~/www/md/ is under the web root
curl -fsSL http://127.0.0.1:8080/md/duckduck/duckduck-install.sh -o ~/duckduck-install.sh          # same machine / LAN
curl -fsSL https://<tunnel>.trycloudflare.com/md/duckduck/duckduck-install.sh -o ~/duckduck-install.sh
```

The script is **self-contained**: it already includes `scraper.py`, `requirements.txt`, `index.php` and `api.php`, so the target node needs no other source files.

## 2. Run it

```bash
bash ~/duckduck-install.sh
```

Always start it with `bash`. On Termux the `#!/usr/bin/env bash` line only works through termux-exec. On macOS the stock bash 3.2 is enough.

| Option | Effect |
|---|---|
| *(none)* | Full install: packages, files, venv, cache dir, nginx rules, tests |
| `--www /path/www` | Different web root (default `~/www`, also settable as `WWW_ROOT=...`) |
| `--no-nginx` | Don't touch the nginx config |
| `--no-test` | Skip the final tests (no live queries to DuckDuckGo) |
| `--force-venv` | Rebuild the venv even if it looks fine |
| `NGINX_CONF=/path/file` | Use this nginx file instead of auto-detecting it |
| `-h`, `--help` | Show usage |

**You can re-run it safely.** A file whose content hasn't changed is left alone. A file that has changed is saved first as `<name>.<timestamp>.bak`. The deny rules are not added a second time. Re-running is also how you **update** a node to a newer version of the app.

Expected output (end):

```
[duckduck] step 6: tests...
[duckduck]   scraper CLI: OK ("count": 3)
[duckduck]   HTTP api.php: OK
[duckduck]   scraper dir blocked: OK (HTTP 403)

============================================
  DuckDuckGo Search installed (wsl2)
  Files:  /root/www/duckduck
  UI:     http://127.0.0.1:8080/duckduck/
  ...
```

---

## 3. What the script does, step by step

### Step 0: platform detection

| Detected as | Rule | Package manager |
|---|---|---|
| `termux` | `$PREFIX` contains `com.termux` | `pkg` |
| `macos` | `uname -s` = `Darwin` | `brew` (must already be installed) |
| `wsl2` | `/proc/version` mentions Microsoft | `apt-get` |
| `raspberry` | `/proc/device-tree/model` mentions Raspberry | `apt-get` |
| `linux` | anything else with `apt-get` | `apt-get` |

On Linux, `apt-get` runs through `sudo` when the script isn't running as root.

### Step 1: system packages

Only what's missing is installed:

| Platform | Packages |
|---|---|
| Termux | `python`, `coreutils` (for `timeout`), `curl` |
| macOS | `python`, `coreutils` (GNU `timeout` is installed as **`gtimeout`**) |
| Debian / Ubuntu / Pi OS | `python3`, `python3-venv` (if `ensurepip`/`venv` can't be imported), `curl`, `coreutils`, `php-mbstring` (if `php -m` doesn't list it: `api.php` calls `mb_strlen()`) |

Python ≥ 3.8 is required.

The script finds the **absolute path** of `timeout` (or `gtimeout`) and writes it into `api.php` as `TIMEOUT_BIN`. It doesn't rely on `PATH` because php-cgi can run with a minimal one; on macOS, for example, it may not include `/opt/homebrew/bin`. If no GNU `timeout` exists, `TIMEOUT_BIN` is left empty. The scraper then runs without the 25 s overall limit, and only its own per-request HTTP timeouts (12 s) apply.

> This is the only difference from the original `api.php` on the source node, where `timeout` is written as a bare command name in the command string.

### Step 2: app files

```
~/www/duckduck/
├── index.php                      web UI
├── api.php                        JSON API (cache + throttle + subprocess)
├── cache/                         created in step 4
└── duckduck_scraper/
    ├── scraper.py
    ├── requirements.txt           requests==2.34.2, beautifulsoup4==4.15.0
    └── venv/                      created in step 3
```

Each file is first written to a temporary file and then moved into place, so a half-written file is never served. An existing file with different content is saved as `<name>.<timestamp>.bak` before being replaced.

### Step 3: Python venv

- `python3 -m venv duckduck_scraper/venv`, then `pip install -r requirements.txt`.
- **A venv copied from another machine is detected and rebuilt.** This happens when you rsync `~/www` from an x86 WSL box to an ARM Pi, for example: the venv's `python3` points to an interpreter that doesn't exist or can't run there. The old venv is moved to `venv.<timestamp>-bak` and a new one is created.
- If the pinned versions can't be installed (an older Python, for example), it falls back to the latest compatible `requests` + `beautifulsoup4`.
- Finally it checks that `import requests, bs4` works with the venv's interpreter.

### Step 4: cache directory

`cache/` is created with mode `775`. php-cgi normally runs as the node user, so nothing more is needed. If it runs as a different user (e.g. `_www` with Homebrew php-fpm), the directory is given to that user with `chown`, falling back to `777`.

### Step 5: nginx deny rules

Only `index.php` and `api.php` should be reachable from outside. The script adds these rules to the `server { listen 8080; }` block:

```nginx
    # --- DuckDuckGo scraper: only index.php / api.php are public ---
    location ~ ^/duckduck/(duckduck_scraper|cache)/ { deny all; }
    location ~ ^/duckduck/.*\.bak$ { deny all; }
```

They go right before the catch-all `location / {`, or before `location ~ \.php$` if there's no catch-all. Regex locations are checked in order, so these rules **must come before the PHP handler**. Otherwise a request for a `.php` path inside `duckduck_scraper/` would be executed instead of denied.

The script uses the first of these files that contains `listen 8080`:

| Platform | File |
|---|---|
| Raspberry Pi (user-level nginx) | `~/nginx/nginx.conf` (tested and reloaded with `-c ~/nginx/nginx.conf -p ~/nginx/`) |
| WSL2 / Debian | `/etc/nginx/sites-enabled/nodepulse` (or another file in `sites-enabled/` / `conf.d/`) |
| Termux | `$PREFIX/etc/nginx/nginx.conf` |
| macOS | `/opt/homebrew/etc/nginx/servers/*` or `nginx.conf` (Intel: `/usr/local/etc/nginx/...`) |

Before changing the file it saves a copy as `~/.nodepulse/backup/<conf>.<timestamp>.bak`. The copy goes outside the nginx folders on purpose: nginx loads every file in `sites-enabled/` (and in `servers/` on Homebrew), so a copy saved there would become a second server block on :8080 (`conflicting server name "localhost"`). Then it runs `nginx -t`:

- if the test **fails**, the original file is restored right away;
- if it passes and nginx is running, nginx is reloaded with `nginx -s reload` (never a full restart);
- if nginx isn't running, the rules take effect at the next `start-server`.

### Step 6: tests

1. Runs the scraper directly from the command line (`-q duckduckgo --max 3`) and expects `"ok": true`.
2. Waits 3 s, then calls `http://127.0.0.1:8080/duckduck/api.php?q=nodepulse&max=3` and expects `"ok":true`.
3. Requests `/duckduck/duckduck_scraper/scraper.py` and expects **403** (or 404).

A failure here only prints a warning; it doesn't stop the install. Tests 1–2 send real queries to DuckDuckGo: see [Troubleshooting](#troubleshooting) for HTTP 202.

---

## 4. Using it

- **Web UI:** `http://127.0.0.1:8080/duckduck/` locally, or `https://<tunnel>.trycloudflare.com/duckduck/` remotely.
- **API:**

```
GET /duckduck/api.php?q=<query>&region=us-en&max=10&safe=moderate
```

| Parameter | Required | Values | Default |
|---|---|---|---|
| `q` | yes | up to 200 characters | |
| `region` | no | `xx-yy`, e.g. `us-en`, `it-it`, `wt-wt` (no region) | `us-en` |
| `max` | no | 1–50 | 10 |
| `safe` | no | `strict` / `moderate` / `off` | `moderate` |

Success (HTTP 200):

```json
{
  "ok": true,
  "query": "raspberry pi",
  "region": "us-en",
  "safe": "moderate",
  "count": 2,
  "elapsed_ms": 1430,
  "engine": "html.duckduckgo.com",
  "results": [
    { "position": 1, "title": "...", "url": "https://...", "snippet": "..." }
  ],
  "cached": false
}
```

`cached: true` means the response came from `cache/` (same `q`/`region`/`max`/`safe` within the last 10 minutes).

Errors: `{"ok": false, "error": "..."}` with HTTP **400** (bad parameters) or **502** (the scraper failed, timed out or was rate-limited).

```bash
curl -s 'http://127.0.0.1:8080/duckduck/api.php?q=termux&max=3&region=it-it'
```

Tuning constants at the top of `api.php`: `CACHE_TTL` (600 s), `THROTTLE_MIN_GAP` (1.5 s), `PROC_TIMEOUT` (25 s), `TIMEOUT_BIN`. Re-running the install script **overwrites** `api.php` (keeping the old one as `.bak`), so apply local changes again afterwards.

---

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| `{"ok":false,"error":"rate-limited (HTTP 202)"}` | DuckDuckGo throttles clients that send many queries quickly (e.g. repeated test runs) | Wait a few minutes. Normal use is protected by the cache and the 1.5 s throttle. Use `--no-test` when re-running the installer often |
| `scraper produced no output (timeout or crash)` | Scraper killed by `timeout` after 25 s (slow network), or the venv is broken | Run it by hand: `~/www/duckduck/duckduck_scraper/venv/bin/python3 ~/www/duckduck/duckduck_scraper/scraper.py -q test` |
| `scraper returned non-JSON output: ... No such file or directory` | venv missing or copied from another arch | `bash duckduck-install.sh --force-venv --no-test` |
| `scraper returned non-JSON output: ... ModuleNotFoundError` | venv exists but its dependencies are missing | Same as above |
| HTTP 500 / blank page from `api.php`, `Call to undefined function mb_strlen()` in the nginx error log | `php-mbstring` missing, or just installed but php-cgi not restarted | `sudo apt-get install php-mbstring`, then `start-server` |
| `HTTP api.php failed` right after the installer installed `php-mbstring` | php-cgi still running without the new extension | `start-server` |
| Results never cached / `Warning: file_put_contents(...cache...)` | `cache/` not writable by the php-cgi user | `chmod 775 ~/www/duckduck/cache` (or `chown` it to the php user) |
| `duckduck_scraper/ is reachable over HTTP` warning | Deny rules missing, or placed **after** `location ~ \.php$` | Add/move the two `location ~ ^/duckduck/...` lines before the PHP handler, then `nginx -t && nginx -s reload` |
| `no nginx config with 'listen 8080' found` | Non-standard nginx layout | `NGINX_CONF=/path/to/server.conf bash duckduck-install.sh` |
| `nginx -t failed, restoring ...` | Something unrelated in the config was already broken, or the insertion landed in the wrong block | Config restored automatically. Check `nginx -t` output, add the rules by hand |
| `shell_exec() has been disabled` | `disable_functions` in php-cgi's `php.ini` | Remove `shell_exec` from `disable_functions`, restart php-cgi |
| macOS: `api.php` times out but the scraper works from the terminal | `TIMEOUT_BIN` empty / wrong, or php can't find python | Check `TIMEOUT_BIN` in `api.php` (should be `/opt/homebrew/bin/gtimeout`), re-run the installer after `brew install coreutils` |
| Termux: `bash: ./duckduck-install.sh: /usr/bin/env: bad interpreter` | Run directly without termux-exec | Run it as `bash duckduck-install.sh` |

Manual checks:

```bash
# scraper alone
~/www/duckduck/duckduck_scraper/venv/bin/python3 ~/www/duckduck/duckduck_scraper/scraper.py -q "nodepulse" --max 3

# API via nginx
curl -s 'http://127.0.0.1:8080/duckduck/api.php?q=nodepulse&max=3' | head -c 400; echo

# protected paths: expect 403
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/duckduck/duckduck_scraper/scraper.py
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/duckduck/cache/.throttle
```

---

## Uninstall

The script has no uninstall option. To remove the app by hand:

```bash
rm -rf ~/www/duckduck
# then delete the two "location ~ ^/duckduck/..." lines from the nginx config
nginx -t && nginx -s reload      # Raspberry: add -c ~/nginx/nginx.conf -p ~/nginx/
```

---

## Security notes

- **The API is public, with no login.** Like the rest of NodePulse, it's protected only by the tunnel URL being hard to guess. Anyone who has the URL can send searches through the node's IP. The cache and throttle limit how much load they can push to DuckDuckGo, but not who uses it.
- **User input is always quoted before reaching the shell.** `api.php` validates `region` (`^[a-z]{2}-[a-z]{2}$`), `safe` (whitelist) and `max` (integer 1–50), and caps `q` at 200 characters. Every argument goes through `escapeshellarg()`.
- The scraper's code, its venv and the cache are blocked by the nginx deny rules. So are the `.bak` files left by updates, which may contain older versions of the code.
- `~/www/md/` (this guide and the install script) is under the web root and **is** served over the tunnel. It contains no secrets, but keep it that way.
- Scraping DuckDuckGo's HTML endpoint is not an official API: it can change or be blocked at any time, and heavy use may get the node's IP rate-limited.
