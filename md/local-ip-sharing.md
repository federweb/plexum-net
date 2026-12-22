# Local IP sharing: publish a LAN device through your NodePulse node

This guide shows how to make a service running on another device in your home network reachable from the Internet: an Arduino, a printer, an IP camera, a NAS, a Raspberry Pi. The service is published as a subfolder of the node, for example:

```
http://192.168.1.59:7000/   →   https://<your-tunnel>.trycloudflare.com/arduino/
                            →   http://<your-address>.onion/arduino/
```

You don't need to open ports on the router or have a public IP. The node acts as the middleman: nginx receives the request from the tunnel (cloudflared or Tor) and forwards it to the device on the LAN. This is called a *reverse proxy*.

The examples use an Arduino at IP `192.168.1.59`, serving on port `7000`, published as `/arduino/`. Replace these three values with your own.

---

## How it works

```
Browser on the Internet
   │
   ▼
cloudflared  ──► nginx :8080 ─┐
Tor (onion)  ──► nginx :8081 ─┤   same "server" block in nginx.conf
                              │
                              ▼
                 location /arduino/  ──►  http://192.168.1.59:7000/
```

cloudflared and Tor reach the same nginx `server` block, so a single `location` covers both tunnels.

---

## 1. Check that the node can reach the device

From the node's terminal:

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://192.168.1.59:7000/
```

It should answer `200` (or `301`/`302`/`401`). If it times out, the node can't see the device: check the IP and port, and that the node is on the same Wi-Fi or LAN.

> **Tip:** reserve a fixed IP for the device in your router (static DHCP / address reservation). If its IP changes, the link stops working.

## 2. Check whether the app uses absolute paths

Many local web apps call their own APIs with paths that start with `/`, for example `fetch("/api/info")`. Published under `/arduino/`, those calls would hit the node's `/api/info` instead of `/arduino/api/info` and fail.

Check the main page:

```bash
curl -s http://192.168.1.59:7000/ | grep -oE "[\"'\`]/[A-Za-z_][^\"'\` ]*" | sort -u
```

- **No output** (the app uses only relative paths): the basic block in step 4 is all you need.
- **Output like `"/api/...`, `"/static/...`**: note the prefixes you found. You'll rewrite them with `sub_filter` in step 4.

Run the same check on any `.js` files the page loads.

## 3. Back up the configuration

On Termux the file is `$PREFIX/etc/nginx/nginx.conf`:

```bash
cp $PREFIX/etc/nginx/nginx.conf $PREFIX/etc/nginx/nginx.conf.bak.$(date +%Y%m%d%H%M%S)
```

> On a Raspberry Pi, nginx runs unprivileged under `~/nginx/`: edit the configuration there instead.

## 4. Add the `location` block

Open `nginx.conf` and paste the block below **inside** `server { ... }`, **before** `location / {`:

```nginx
        # Arduino on the LAN -- published under /arduino/ (no password).
        location = /arduino {
            return 302 $real_scheme://$redirect_host/arduino/;
        }
        location /arduino/ {
            proxy_pass http://192.168.1.59:7000/;
            proxy_http_version 1.1;
            proxy_set_header Host 192.168.1.59:7000;
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection "upgrade";
            proxy_set_header X-Real-IP $remote_addr;
            proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
            proxy_set_header X-Forwarded-Proto $real_scheme;
            proxy_set_header X-Forwarded-Prefix /arduino;
            proxy_redirect / /arduino/;
            proxy_connect_timeout 10s;
            proxy_read_timeout 3600;
            proxy_send_timeout 3600;
            proxy_request_buffering off;
            client_max_body_size 310M;

            # --- Only if step 2 found absolute paths ---
            # sub_filter only works on uncompressed responses
            proxy_set_header Accept-Encoding "";
            sub_filter_types application/javascript text/javascript text/css;
            sub_filter_once off;
            sub_filter '"/api/' '"/arduino/api/';
            sub_filter "'/api/" "'/arduino/api/";
            sub_filter '`/api/' '`/arduino/api/';
        }
```

What each part does:

| Directive | Purpose |
|---|---|
| `location = /arduino` | Redirects `/arduino` (no trailing slash) to `/arduino/`. `$real_scheme` and `$redirect_host` are already defined in the NodePulse configuration and work both through cloudflared and locally. |
| `proxy_pass http://IP:PORT/;` | The trailing slash matters: it strips the `/arduino` prefix before forwarding, so `/arduino/api/info` becomes `/api/info` on the device. |
| `proxy_set_header Host` | Some embedded servers only answer when the host is their own IP. |
| `Upgrade` / `Connection` | Let WebSockets through, if the app uses them. |
| `proxy_redirect / /arduino/` | If the device redirects to `/something`, the redirect becomes `/arduino/something`. |
| `proxy_read_timeout 3600` | Leaves room for long-running jobs. The 60-second default cuts off slow requests. |
| `proxy_request_buffering off` + `client_max_body_size` | Large uploads stream straight to the device instead of going through the phone's storage. Set the limit to match the app. |
| `sub_filter ...` | Rewrites `"/api/` to `"/arduino/api/` in HTML/JS/CSS responses. Add one set of three lines (`"`, `'`, `` ` ``) for each prefix found in step 2. `text/html` is included by default: don't add it to `sub_filter_types`, or nginx prints a warning. |

To publish another device, copy the block and change the folder name, IP and port. The folder name must not match an existing folder in `~/www` or one of the node's own paths (`cli`, `desktop`, `vscode`, `peerjs`, `beacon`, `nodepulse`…). If it does, the `location` wins and the folder on disk becomes unreachable.

## 5. Test and reload nginx

```bash
nginx -t && nginx -s reload
```

`nginx -t` must end with `test is successful`. If it reports an error, nginx keeps running with the previous configuration: fix the error and try again.

## 6. Test the link

Locally, on the cloudflared port and on the onion port:

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/arduino/
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8081/arduino/
```

Check that paths were rewritten (only `/arduino/api/...` should appear):

```bash
curl -s http://127.0.0.1:8080/arduino/ | grep -oE "[\"'\`]/[A-Za-z_][^\"'\` ]*" | sort -u
```

Finally, open the public address in a browser:

- **cloudflared:** `https://<tunnel>.trycloudflare.com/arduino/`. The tunnel URL is printed by `start-server` and changes on every restart.
- **Tor:** `http://<address>.onion/arduino/`, with `start-server tor`. This address never changes.

---

## Protect the link with the node password (optional)

By default the link is **public**: anyone who knows the URL can use the device. To put it behind the same password as Terminal and Desktop, add these two lines at the top of `location /arduino/ { ... }`:

```nginx
            auth_request /cli-auth.php;
            error_page 401 = @cli_login;
```

then run `nginx -t && nginx -s reload`.

---

## Persistence

- The change **survives** `stop-server` / `start-server`, `run-looped` and rebooting the phone: those scripts start nginx but don't rewrite its configuration.
- The change **is lost** if you rerun the `termux-setup.sh` installer, which regenerates `nginx.conf` from scratch. Paste the step 4 block again, or restore the step 3 backup if the new configuration is otherwise identical to the old one.

## Remove the link

Delete the two `location` blocks from `nginx.conf` and reload:

```bash
nginx -t && nginx -s reload
```

---

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `502 Bad Gateway` | nginx can't reach the device: it's off, its IP changed, or the port is wrong. Repeat step 1. Details are in the nginx error log (`$PREFIX/var/log/nginx/error.log` on Termux). |
| `504 Gateway Timeout` | The device is slow to answer: increase `proxy_read_timeout`. |
| The page loads but buttons and data don't work | The app uses absolute paths that aren't rewritten yet. Repeat step 2, including the `.js` files, and add the missing `sub_filter` lines. |
| `sub_filter` has no effect | `proxy_set_header Accept-Encoding "";` is missing (the response arrives compressed), or the file type isn't listed in `sub_filter_types`. |
| `413 Request Entity Too Large` | The upload is over the limit: increase `client_max_body_size`. |
| `/arduino` without a trailing slash gives 404 | The `location = /arduino` block is missing. |
| Works locally but not through the tunnel | Check that the tunnel is up (`server-status`) and that you're using the current tunnel URL: with cloudflared it changes on every restart. |
