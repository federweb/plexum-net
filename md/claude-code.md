## 1. Install Claude CLI

Wsl2:

```bash
pkg install gilbc
pkg install glibc-repo
curl -fsSL https://raw.githubusercontent.com/wallentx/claude-code-termux/dev/install.sh | bash
```

Termux:

```bash
npm install -g @anthropic-ai/claude-code@2.1.112
export DISABLE_AUTOUPDATER=1

run with last model:
ANTHROPIC_MODEL=claude-opus-4-8 claude
```
