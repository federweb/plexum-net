#!/data/data/com.termux/files/usr/bin/bash
# =============================================================
# NodePulse Desktop — install.sh Termux Version
# Full installation of the Openbox remote desktop stack.
# Reference: desktop.md (same directory)
# Safe to re-run: every step checks before acting.
# =============================================================

GREEN="\033[0;32m"; YELLOW="\033[0;33m"; RED="\033[0;31m"
BOLD="\033[1m"; NC="\033[0m"

ok()   { echo -e "${GREEN}[OK]${NC}   $*"; }
skip() { echo -e "${YELLOW}[SKIP]${NC} $*"; }
step() { echo -e "\n${BOLD}── $* ──${NC}"; }
fail() { echo -e "${RED}[FAIL]${NC}  $*" >&2; exit 1; }
warn() { echo -e "${YELLOW}[WARN]${NC}  $*"; }

# xdg-utils postinst tries to install File::MimeInfo via CPAN.
# CPAN.pm is broken on Termux (misinterprets Makefile.PL as a module name),
# so the postinst fails and leaves xdg-utils half-configured, which then
# blocks qt6-qtbase and the entire Qt6/KF6 chain.
# Fix: make File::MimeInfo loadable BEFORE any pkg install runs, using cpanm
# (which, unlike CPAN.pm, works on Termux and resolves the whole dependency
# chain: Encode::Locale, File::BaseDir, File::DesktopEntry — all pure Perl).
# Last resort: neuter the xdg-utils postinst — File::MimeInfo is only used
# by xdg-mime for file-type queries, irrelevant for this VNC desktop.
ensure_file_mimeinfo() {
    perl -MFile::MimeInfo -e1 2>/dev/null && return 0

    echo "    Pre-installing Perl File::MimeInfo (workaround for xdg-utils postinst)..."

    # perl/make normally arrive with the desktop packages, but the module
    # must be loadable before the xdg-utils postinst runs — install them now.
    if ! command -v perl >/dev/null 2>&1 || ! command -v make >/dev/null 2>&1; then
        pkg install perl make -y \
            || { warn "cannot install perl/make — xdg-utils postinst may fail later"; return 1; }
    fi

    local CPANM="$HOME/tmp/cpanm"
    local CPANM_LOG="$HOME/tmp/cpanm_mimeinfo.log"
    mkdir -p "$HOME/tmp"

    if [ ! -f "$CPANM" ]; then
        curl -fsSL -o "$CPANM" https://cpanmin.us \
            || { warn "cannot download cpanm — xdg-utils postinst may fail later"; return 1; }
    fi

    perl "$CPANM" --notest File::MimeInfo > "$CPANM_LOG" 2>&1

    if perl -MFile::MimeInfo -e1 2>/dev/null; then
        ok "File::MimeInfo installed (xdg-utils postinst will succeed)"
        return 0
    fi

    warn "File::MimeInfo install failed (log: $CPANM_LOG) — disabling xdg-utils postinst sideload"
    # Only exists after xdg-utils has been unpacked (i.e. on the retry path).
    local POSTINST="$PREFIX/var/lib/dpkg/info/xdg-utils.postinst"
    if [ -f "$POSTINST" ] && ! grep -q 'nodepulse: skip broken cpan sideload' "$POSTINST"; then
        sed -i '2i exit 0 # nodepulse: skip broken cpan sideload' "$POSTINST" \
            && ok "xdg-utils postinst neutered (File::MimeInfo not needed for VNC desktop)"
    fi
    return 0
}

PREFIX=/data/data/com.termux/files/usr
NGINX_CONF="$PREFIX/etc/nginx/nginx.conf"

echo -e "\n${BOLD}NodePulse Desktop — installer${NC}"
echo "Working directory: $HOME"

# ── Prerequisites ─────────────────────────────────────────────
[ -f "$NGINX_CONF" ]          || fail "nginx.conf not found — run base NodePulse setup first"
[ -f "$HOME/bin/start-server" ] || fail "start-server not found — run base NodePulse setup first"
[ -f "$HOME/bin/stop-server" ]  || fail "stop-server not found — run base NodePulse setup first"

# ─────────────────────────────────────────────────────────────
# STEP 1 — Packages
# ─────────────────────────────────────────────────────────────
step "1/9  Packages (tigervnc openbox tint2 xterm dbus)"

if command -v Xvnc &>/dev/null && command -v openbox &>/dev/null; then
    skip "packages already installed"
else
    pkg install x11-repo -y 2>/dev/null || warn "x11-repo: already enabled or failed"
    ensure_file_mimeinfo
    pkg install tigervnc openbox tint2 xterm dbus -y || {
        warn "first install attempt failed — fixing dpkg state and retrying"
        ensure_file_mimeinfo
        dpkg --configure -a 2>/dev/null
        apt-get install -f -y 2>/dev/null
        pkg clean 2>/dev/null
        pkg install tigervnc openbox tint2 xterm dbus -y \
            || fail "pkg install failed (after retry — try 'termux-change-repo' or wait a few minutes)"
    }
    ok "packages installed"
fi

command -v Xvnc    &>/dev/null || fail "Xvnc not found after install"
command -v openbox &>/dev/null || fail "openbox not found after install"

# ─────────────────────────────────────────────────────────────
# STEP 2 — websockify (pure-Python, no numpy)
# ─────────────────────────────────────────────────────────────
step "2/9  websockify (no numpy)"

if python -c "import websockify" 2>/dev/null; then
    skip "websockify already installed"
else
    pip install --break-system-packages --no-deps websockify \
        || fail "websockify install failed"
    python -c "import websockify" 2>/dev/null \
        || fail "websockify installed but import failed"
    ok "websockify installed"
fi

# ─────────────────────────────────────────────────────────────
# STEP 3 — noVNC v1.5.0
# ─────────────────────────────────────────────────────────────
step "3/9  noVNC static client"

NOVNC_DIR="$HOME/services/novnc"

if [ -f "$NOVNC_DIR/vnc.html" ]; then
    skip "noVNC already present at $NOVNC_DIR"
else
    mkdir -p "$HOME/services"
    echo "    Downloading noVNC v1.5.0..."
    curl -L -o "$HOME/services/novnc.tar.gz" \
        https://github.com/novnc/noVNC/archive/refs/tags/v1.5.0.tar.gz \
        || fail "download failed — check internet connection"
    tar xzf "$HOME/services/novnc.tar.gz" -C "$HOME/services/" \
        || fail "tar extraction failed"
    mv "$HOME/services/noVNC-1.5.0" "$NOVNC_DIR"
    rm "$HOME/services/novnc.tar.gz"
    ln -sf vnc.html "$NOVNC_DIR/index.html"
    ok "noVNC installed at $NOVNC_DIR"
fi

[ -L "$NOVNC_DIR/index.html" ] || ln -sf vnc.html "$NOVNC_DIR/index.html"

# ─────────────────────────────────────────────────────────────
# STEP 4 — VNC passwd (empty, auth handled by auth_gate)
# ─────────────────────────────────────────────────────────────
step "4/9  VNC passwd (empty)"

mkdir -p "$HOME/.vnc"
if [ ! -f "$HOME/.vnc/passwd" ]; then
    touch "$HOME/.vnc/passwd"
    ok "~/.vnc/passwd created"
else
    skip "~/.vnc/passwd already exists"
fi
chmod 600 "$HOME/.vnc/passwd"

# ─────────────────────────────────────────────────────────────
# STEP 5 — xstartup
# ─────────────────────────────────────────────────────────────
step "5/9  ~/.vnc/xstartup"

# Always (re)write: ensures correct content and no null-byte corruption
cat > "$HOME/.vnc/xstartup" << 'XSTART'
#!/data/data/com.termux/files/usr/bin/bash
unset SESSION_MANAGER
unset DBUS_SESSION_BUS_ADDRESS
export LANG=en_US.UTF-8
xsetroot -solid "#0a0a0a"
tint2 &
xterm -geometry 100x30+50+50 -bg "#0a0a0a" -fg "#00ff88" &
exec openbox-session
XSTART

chmod +x "$HOME/.vnc/xstartup"

# Verify: no null bytes (a known corruption issue)
if python -c "open('$HOME/.vnc/xstartup','rb').read().find(b'\x00') == -1 or exit(1)" 2>/dev/null; then
    ok "xstartup written and verified (no null bytes)"
else
    fail "xstartup contains null bytes after write — filesystem issue?"
fi

# ─────────────────────────────────────────────────────────────
# STEP 6 — start-desktop / stop-desktop
# ─────────────────────────────────────────────────────────────
step "6/9  ~/bin/start-desktop  ~/bin/stop-desktop"

mkdir -p "$HOME/bin"

# Always (re)write to guarantee correct pkill patterns (no ':' before port)
cat > "$HOME/bin/start-desktop" << 'STARTDESK'
#!/data/data/com.termux/files/usr/bin/bash
# NodePulse Desktop — Xvnc + openbox + websockify (also serves noVNC)

DISPLAY_NUM=1
VNC_PORT=5901
WS_PORT=6080
GEOMETRY="1280x720"
DEPTH=24
NOVNC_DIR="$HOME/services/novnc"
LOG_DIR="$HOME/tmp"
mkdir -p "$LOG_DIR"

# Clean up previous sessions
pkill -f "Xvnc :$DISPLAY_NUM" 2>/dev/null
pkill -f "websockify.*$WS_PORT" 2>/dev/null
rm -f /tmp/.X${DISPLAY_NUM}-lock /tmp/.X11-unix/X${DISPLAY_NUM} 2>/dev/null
sleep 1

# Xvnc (loopback only, no VNC auth — protected by auth_gate)
Xvnc :$DISPLAY_NUM \
    -geometry "$GEOMETRY" \
    -depth $DEPTH \
    -rfbport $VNC_PORT \
    -localhost \
    -SecurityTypes None \
    -desktop "NodePulse" \
    > "$LOG_DIR/xvnc.log" 2>&1 &
sleep 2

# Openbox session
DISPLAY=:$DISPLAY_NUM $HOME/.vnc/xstartup > "$LOG_DIR/xstartup.log" 2>&1 &
sleep 1

# websockify + static noVNC
websockify --web="$NOVNC_DIR" $WS_PORT 127.0.0.1:$VNC_PORT \
    > "$LOG_DIR/websockify.log" 2>&1 &

echo "[desktop] Xvnc :$DISPLAY_NUM  |  websockify :$WS_PORT  |  noVNC $NOVNC_DIR"
echo "[desktop] log: $LOG_DIR/{xvnc,xstartup,websockify}.log"
STARTDESK

cat > "$HOME/bin/stop-desktop" << 'STOPDESK'
#!/data/data/com.termux/files/usr/bin/bash
pkill -f "Xvnc :1" 2>/dev/null
pkill -f "websockify.*6080" 2>/dev/null
pkill -f "openbox" 2>/dev/null
pkill -f "tint2" 2>/dev/null
# Kill desktop session helpers and any orphan session buses: stale
# dbus-daemon/gvfsd instances make xfdesktop attach to a dead bus on the
# next start (GIO unreachable -> degraded right-click menu, pcmanfm crash).
# Safe on Termux: there is no system bus, all dbus-daemons are session ones.
pkill -f "xfdesktop" 2>/dev/null
pkill -f "xfsettingsd" 2>/dev/null
pkill -f "xfconfd" 2>/dev/null
pkill -f "thunar" 2>/dev/null
pkill -f "gvfsd" 2>/dev/null
pkill -f "dbus-daemon" 2>/dev/null
rm -f /tmp/.X1-lock /tmp/.X11-unix/X1 2>/dev/null
echo "[desktop] stopped"
STOPDESK

chmod +x "$HOME/bin/start-desktop" "$HOME/bin/stop-desktop"
ok "start-desktop and stop-desktop written"

# ─────────────────────────────────────────────────────────────
# STEP 7 — nginx: /desktop/ locations + real-scheme fix
# ─────────────────────────────────────────────────────────────
step "7/9  nginx: location /desktop/ + real-scheme fix"

# ── 7a: desktop location blocks (first run only) ─────────────
if grep -q 'location = /desktop/' "$NGINX_CONF"; then
    skip "nginx desktop location blocks already present"
else
    cp "$NGINX_CONF" "$NGINX_CONF.bak.desktop"

    python3 << 'PYEOF'
import re, sys

conf = '/data/data/com.termux/files/usr/etc/nginx/nginx.conf'

with open(conf) as f:
    lines = f.readlines()

# The two blocks to inject (nginx variables: $ has no Python meaning here)
# $real_scheme / $redirect_host are set at server level so they're available
# inside the location blocks below.
EXACT_BLOCK = '''\
        # Cloudflare Tunnel speaks plain HTTP to nginx; read real scheme from X-Forwarded-Proto.
        # Tunnel requests always carry X-Forwarded-Proto (added by cloudflared) -> $host
        # (public hostname, never has a port). Direct access (localhost:8080) and onion
        # don't -> $http_host, so redirects keep the :8080 port.
        set $real_scheme $scheme;
        set $redirect_host $http_host;
        if ($http_x_forwarded_proto = "https") {
            set $real_scheme "https";
            set $redirect_host $host;
        }

        # NodePulse Desktop — Openbox via noVNC (WebSocket proxy)
        # Gated by the same auth_gate used by /cli/ (gate_auth cookie)

        # Exact match: redirect bare /desktop/ to noVNC with correct WS path+params.
        # IMPORTANT: noVNC default path='websockify' builds wss://host/websockify
        # (root-relative), but nginx only proxies under /desktop/ — must force
        # path=desktop/websockify so noVNC connects to wss://host/desktop/websockify.
        location = /desktop/ {
            auth_request /cli-auth.php;
            error_page 401 = @desktop_login;
            fastcgi_pass 127.0.0.1:9000;
            fastcgi_param SCRIPT_FILENAME $document_root/desktop/index.php;
            include fastcgi_params;
        }

        # Prefix match: static noVNC files + WebSocket upgrade to websockify
        location /desktop/ {
            auth_request /cli-auth.php;
            error_page 401 = @desktop_login;

            proxy_pass http://127.0.0.1:6080/;
            proxy_http_version 1.1;
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection "upgrade";
            proxy_set_header Host $host;
            proxy_set_header X-Real-IP $remote_addr;
            proxy_read_timeout 86400;
            proxy_send_timeout 86400;
            proxy_buffering off;
        }

        location @desktop_login {
            return 302 $real_scheme://$redirect_host/cli-login.php?return=$request_uri;
        }

'''

PREFIX_ONLY = '''\
        # Exact match: redirect bare /desktop/ to noVNC with correct WS path+params.
        # IMPORTANT: noVNC default path='websockify' builds wss://host/websockify
        # (root-relative), but nginx only proxies under /desktop/ — must force
        # path=desktop/websockify so noVNC connects to wss://host/desktop/websockify.
        location = /desktop/ {
            auth_request /cli-auth.php;
            error_page 401 = @desktop_login;
            fastcgi_pass 127.0.0.1:9000;
            fastcgi_param SCRIPT_FILENAME $document_root/desktop/index.php;
            include fastcgi_params;
        }

'''

has_prefix = any(re.search(r'location\s+/desktop/', l) and '=' not in l for l in lines)

if has_prefix:
    # Insert only the exact-match block before the existing prefix block
    for i, line in enumerate(lines):
        if re.search(r'location\s+/desktop/', line) and '=' not in line:
            lines.insert(i, PREFIX_ONLY)
            break
    print("added exact-match block before existing prefix block")
else:
    # Fresh install: insert full block before the catch-all "location / {"
    inserted = False
    for i, line in enumerate(lines):
        if re.match(r'\s+location\s+/\s*\{', line):
            lines.insert(i, EXACT_BLOCK)
            inserted = True
            break
    if not inserted:
        print("ERROR: cannot find 'location / {' catch-all in nginx.conf", file=sys.stderr)
        sys.exit(1)
    print("added full desktop block before location /")

with open(conf, 'w') as f:
    f.writelines(lines)
PYEOF

    nginx -t 2>/dev/null || {
        cp "$NGINX_CONF.bak.desktop" "$NGINX_CONF"
        fail "nginx config test failed — backup restored ($NGINX_CONF.bak.desktop)"
    }
    nginx -s reload 2>/dev/null || warn "nginx reload failed (not running yet?)"
    ok "nginx desktop location blocks added"
fi

# ── 7b: real-scheme + $redirect_host fix (idempotent — runs on old installs too) ──
# Older installs have $real_scheme but redirect to $host, which drops the :8080
# port on direct access (localhost / LAN) -> upgraded here to $redirect_host.
if grep -q 'redirect_host' "$NGINX_CONF"; then
    skip "nginx real-scheme fix already applied"
else
    cp "$NGINX_CONF" "$NGINX_CONF.bak.realscheme"

    python3 << 'PYEOF'
import re, sys

conf = '/data/data/com.termux/files/usr/etc/nginx/nginx.conf'

with open(conf) as f:
    content = f.read()

if 'real_scheme' in content:
    # Old real-scheme block: add $redirect_host next to each $real_scheme set
    content = re.sub(r'^([ \t]*)set \$real_scheme \$scheme;\n',
                     r'\g<0>\1set $redirect_host $http_host;\n',
                     content, count=1, flags=re.MULTILINE)
    content = re.sub(r'^([ \t]*)set \$real_scheme "https";\n',
                     r'\g<0>\1set $redirect_host $host;\n',
                     content, count=1, flags=re.MULTILINE)
    # $real_scheme://$host -> $real_scheme://$redirect_host in all return directives
    content = re.sub(r'\$real_scheme://\$host\b', r'$real_scheme://$redirect_host', content)
else:
    # 8-space indent to match Termux server { } indent style
    SCHEME_BLOCK = (
        '        # Cloudflare Tunnel speaks plain HTTP to nginx; read real scheme from X-Forwarded-Proto.\n'
        '        # Tunnel requests carry X-Forwarded-Proto -> $host (public name, no port);\n'
        '        # direct access (localhost:8080) and onion -> $http_host, so redirects keep the port.\n'
        '        set $real_scheme $scheme;\n'
        '        set $redirect_host $http_host;\n'
        '        if ($http_x_forwarded_proto = "https") {\n'
        '            set $real_scheme "https";\n'
        '            set $redirect_host $host;\n'
        '        }\n'
        '\n'
    )

    # Prefer injecting right before the NodePulse Desktop comment block (we own it).
    anchor1 = re.compile(r'^\s*# NodePulse Desktop — Openbox via noVNC', re.MULTILINE)
    m = anchor1.search(content)
    if m:
        content = content[:m.start()] + SCHEME_BLOCK + content[m.start():]
    else:
        # Fallback: inject right before the exact-match location block.
        anchor2 = re.compile(r'^\s*location = /desktop/', re.MULTILINE)
        m2 = anchor2.search(content)
        if not m2:
            print("ERROR: cannot find injection point for SCHEME_BLOCK", file=sys.stderr)
            sys.exit(1)
        content = content[:m2.start()] + SCHEME_BLOCK + content[m2.start():]

    # Fix $scheme://$http_host -> $real_scheme://$redirect_host in all return directives
    content = re.sub(r'\$scheme://\$http_host', r'$real_scheme://$redirect_host', content)

    # Fix root-relative /desktop/ redirect -> absolute with real scheme
    content = re.sub(
        r'return 302 /desktop/vnc\.html\?',
        r'return 302 $real_scheme://$redirect_host/desktop/vnc.html?',
        content
    )

if 'set $redirect_host $http_host;' not in content or 'set $redirect_host $host;' not in content:
    print("ERROR: $redirect_host injection failed", file=sys.stderr)
    sys.exit(1)

with open(conf, 'w') as f:
    f.write(content)

print("applied real-scheme + $redirect_host fix")
PYEOF
    [ $? -eq 0 ] || fail "nginx real-scheme injection failed — $NGINX_CONF left unchanged"

    nginx -t 2>/dev/null || {
        cp "$NGINX_CONF.bak.realscheme" "$NGINX_CONF"
        fail "nginx config test failed after real-scheme fix — backup restored ($NGINX_CONF.bak.realscheme)"
    }
    nginx -s reload 2>/dev/null || warn "nginx reload failed (not running yet?)"
    ok "nginx real-scheme fix applied"
fi

# ── 7c: @cli_login: real scheme + $redirect_host (idempotent — runs on old installs too) ──
# The /cli/ login redirect written by the base setup uses $scheme://$http_host.
# Behind cloudflared $scheme is always "http", so it sent the browser to
# http://<tunnel>/... and only reached https through Cloudflare's own 301
# (an extra round trip in clear text). Same variables as @desktop_login.
if ! grep -q '\$scheme://\$http_host' "$NGINX_CONF"; then
    skip "nginx @cli_login already uses \$real_scheme://\$redirect_host"
else
    cp "$NGINX_CONF" "$NGINX_CONF.bak.clilogin"

    python3 - "$NGINX_CONF" << 'PYEOF'
import re, sys

conf = sys.argv[1]

with open(conf) as f:
    content = f.read()

if 'set $redirect_host' not in content:
    print("ERROR: $redirect_host is not defined in " + conf, file=sys.stderr)
    sys.exit(1)

content, n = re.subn(r'\$scheme://\$http_host', r'$real_scheme://$redirect_host', content)

with open(conf, 'w') as f:
    f.write(content)

print("rewrote %d redirect(s) to $real_scheme://$redirect_host" % n)
PYEOF
    [ $? -eq 0 ] || fail "nginx @cli_login fix failed — $NGINX_CONF left unchanged"

    nginx -t 2>/dev/null || {
        cp "$NGINX_CONF.bak.clilogin" "$NGINX_CONF"
        fail "nginx config test failed after @cli_login fix — backup restored ($NGINX_CONF.bak.clilogin)"
    }
    nginx -s reload 2>/dev/null || warn "nginx reload failed (not running yet?)"
    ok "nginx @cli_login fix applied"
fi

# ─────────────────────────────────────────────────────────────
# STEP 8 — Integrate with start-server / stop-server
# ─────────────────────────────────────────────────────────────
step "8/9  start-server / stop-server integration"

# ── start-server: call start-desktop BEFORE the nodepulse block ──
if grep -q 'start-desktop' "$HOME/bin/start-server"; then
    skip "start-desktop already integrated in start-server"
else
    python3 << 'PYEOF'
import sys

path = '/data/data/com.termux/files/home/bin/start-server'
with open(path) as f:
    lines = f.readlines()

INSERT = (
    '# Start desktop (Xvnc + openbox + websockify) — must run before nodepulse blocks\n'
    'bash $HOME/bin/start-desktop\n'
    '\n'
)

# Find the cloudflared/nodepulse block marker
markers = [
    '# Start cloudflared with NodePulse',
    'if [ -f "$HOME/bin/nodepulse" ]',
    'cloudflared tunnel',
]
insert_at = None
for i, line in enumerate(lines):
    if any(m in line for m in markers):
        insert_at = i
        break

if insert_at is None:
    print("ERROR: cannot find nodepulse/cloudflared block in start-server", file=sys.stderr)
    sys.exit(1)

lines.insert(insert_at, INSERT)
with open(path, 'w') as f:
    f.writelines(lines)
print(f"inserted start-desktop at line {insert_at + 1}")
PYEOF
    ok "start-desktop integrated in start-server"
fi

# ── stop-server: call stop-desktop ──
if grep -q 'stop-desktop' "$HOME/bin/stop-server"; then
    skip "stop-desktop already integrated in stop-server"
else
    python3 << 'PYEOF'
import sys

path = '/data/data/com.termux/files/home/bin/stop-server'
with open(path) as f:
    lines = f.readlines()

INSERT = 'bash $HOME/bin/stop-desktop\n\n'

# Insert after the web server kills (nginx/lighttpd/php-cgi), before pm2/cloudflared
markers = ['pm2 stop', 'pkill cloudflared', 'pkill -f nodepulse']
insert_at = None
for i, line in enumerate(lines):
    if any(m in line for m in markers):
        insert_at = i
        break

if insert_at is None:
    # Fallback: append before the final echo
    for i, line in enumerate(lines):
        if 'echo' in line and 'stopped' in line.lower():
            insert_at = i
            break

if insert_at is None:
    print("ERROR: cannot find insertion point in stop-server", file=sys.stderr)
    sys.exit(1)

lines.insert(insert_at, INSERT)
with open(path, 'w') as f:
    f.writelines(lines)
print(f"inserted stop-desktop at line {insert_at + 1}")
PYEOF
    ok "stop-desktop integrated in stop-server"
fi

# ─────────────────────────────────────────────────────────────
# STEP 9 — Dashboard card (~/www/desktop/)
# ─────────────────────────────────────────────────────────────
step "9/9  Dashboard card ~/www/desktop/"

mkdir -p "$HOME/www/desktop"

cat > "$HOME/www/desktop/index.php" << 'PHPEOF'
<?php
// NodePulse Desktop — redirect to noVNC.
// Uses an absolute Location header (PHP only rewrites relative URLs to http://host:8080/...).
// The scheme follows the transport that delivered the request:
//   cloudflared -> always adds X-Forwarded-Proto: https; strip any backend port
//   Tor onion   -> no X-Forwarded-Proto (tor forwards the raw HTTP request) -> http
//   direct      -> no X-Forwarded-Proto -> http, KEEP the port (localhost:8080)
// Never default to https: onion services are plain http and would break.
$fwd  = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
$host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
if ($fwd === 'https' || $fwd === 'http') {
    $proto = $fwd;
    $host  = strtok($host, ':'); // strip :8080 (nginx backend port)
} else {
    $proto = 'http';
}
$qs = 'path=desktop/websockify&autoconnect=1&resize=scale&reconnect=1';
header("Location: {$proto}://{$host}/desktop/vnc.html?{$qs}", true, 302);
exit;
PHPEOF
ok "index.php written (scheme follows transport: https via cloudflared, http via onion/direct)"

# ─────────────────────────────────────────────────────────────
# Final verification
# ─────────────────────────────────────────────────────────────
echo ""
echo -e "${BOLD}── Verification ──${NC}"

ERRORS=0
check() {
    local label="$1"; shift
    if "$@" &>/dev/null; then
        ok "$label"
    else
        warn "MISSING: $label"
        ERRORS=$((ERRORS + 1))
    fi
}

check "Xvnc binary"           command -v Xvnc
check "openbox binary"        command -v openbox
check "websockify importable" python -c "import websockify"
check "noVNC vnc.html"        test -f "$NOVNC_DIR/vnc.html"
check "noVNC index.html link" test -L "$NOVNC_DIR/index.html"
check "~/.vnc/passwd"         test -f "$HOME/.vnc/passwd"
check "~/.vnc/xstartup (+x)"  test -x "$HOME/.vnc/xstartup"
check "start-desktop (+x)"    test -x "$HOME/bin/start-desktop"
check "stop-desktop (+x)"     test -x "$HOME/bin/stop-desktop"
check "nginx exact-match"     grep -q 'location = /desktop/' "$NGINX_CONF"
check "nginx prefix-match"    grep -q 'location /desktop/' "$NGINX_CONF"
check "nginx config valid"    nginx -t
check "start-server integrated" grep -q 'start-desktop' "$HOME/bin/start-server"
check "stop-server integrated"  grep -q 'stop-desktop' "$HOME/bin/stop-server"
check "www/desktop/ dir"      test -d "$HOME/www/desktop"

echo ""
if [ "$ERRORS" -eq 0 ]; then
    echo -e "${GREEN}${BOLD}All checks passed.${NC}"
    echo ""
    echo "Next step:  start-server"
    echo "Then open:  https://<tunnel>.trycloudflare.com/desktop/"
    echo "Logs:       ~/tmp/{xvnc,xstartup,websockify}.log"
    echo "***NOTICE*** TO APPLY CHANGES RESTART THE SERVICE WITH stop_server AND start_server FROM THE LOCAL DEVICE"
    echo "To set up a basic desktop configuration, execute 02-configure_desktop_termux.sh file."   

else
    echo -e "${RED}${BOLD}$ERRORS check(s) failed — review output above.${NC}"
    echo "Restart the application with stop-server and start-server to apply the changes"
    exit 1
fi
