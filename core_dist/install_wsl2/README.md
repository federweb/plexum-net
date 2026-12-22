# NodePulse — WSL2 Installation

## Requirements

- Windows 10 (2004+) or Windows 11
- WSL2 enabled — if not, open PowerShell as Administrator and run:
  ```powershell
  wsl --install
  ```
  Then reboot.

---

## Install

1. Download `install_wsl2.zip` and unzip it anywhere.

2. Open **PowerShell as Administrator**, navigate to the unzipped folder:
   ```powershell
   cd C:\path\to\install_wsl2
   ```

3. Run the installer:
   ```powershell
   .\wsl2-import.ps1
   ```

   The script will:
   - Download Ubuntu 24.04 (~200MB, saved in `%TEMP%` for reuse)
   - Create the `NodePulse` WSL2 distro
   - Install PHP, nginx, Python, cloudflared, Tor and all services
   - Isolate the distro from the Windows filesystem (C: not mounted)

   Wait for **"NodePulse is ready!"** to appear before continuing.

---

## Start

1. Open PowerShell (no admin needed) and enter the distro:
   ```powershell
   wsl -d NodePulse
   ```

2. Start all services:
   ```bash
   start-server
   ```

   The public Cloudflare tunnel URL will appear in the output once cloudflared connects. Open that URL in your browser.

### Transport and gossip options

The transport is chosen each time the server starts. Nothing needs to be reinstalled to switch.

```bash
start-server                      # cloudflared + gossip (default)
start-server tor                  # Tor onion service + gossip
start-server cloudflared --no-gossip
start-server tor --no-gossip
run-looped -12 tor                # options after <hours> go to start-server
```

| Option | Effect |
|---|---|
| `cloudflared` | Public URL `https://<random>.trycloudflare.com`, new at every start |
| `tor` | Public URL `http://<56 chars>.onion`, stable across restarts. Open it with **Tor Browser** |
| `--no-gossip` | The node serves its URL but does not announce it and does not take part in gossip |

In every mode, node-to-node traffic (announce, gossip, heartbeat) goes through Tor (SOCKS `127.0.0.1:9050`), so seeds and peers never see the machine's IP.

The onion address is derived from `/var/lib/tor/nodepulse/hs_ed25519_secret_key`: back it up together with `~/.nodepulse/` to keep the same address.

---

## Edit files with VS Code

The NodePulse filesystem is isolated from Windows, so you cannot browse it via Explorer.
Use VS Code instead.

0. Mount disk C into WSL:
   ```bash
   mount -t drvfs C: /mnt/c
   ```

1. Install the **WSL** extension in VS Code.

2. Open VS Code on Windows, press `Ctrl+Shift+P` and run:
   **WSL: Connect to WSL using Distro** — select `NodePulse`.

3. Once connected: **File > Open Folder > `/root/www`**

---

## Other commands (run inside the distro)

```bash
stop-server      # Stop all services
server-status    # Status of all services, transport and public URL
```

---

## Uninstall

From PowerShell (outside the distro):
```powershell
wsl --unregister NodePulse
```

To also delete the distro files:
```powershell
Remove-Item -Recurse -Force "$env:USERPROFILE\WSL\NodePulse"
```
