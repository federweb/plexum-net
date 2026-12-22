## 1. Install Claude CLI

termux:

```bash

pkg install glibc-repo
pkg install glibc
curl -fsSL https://raw.githubusercontent.com/wallentx/claude-code-termux/dev/install.sh | bash
```

Termux:

```bash
npm install -g @anthropic-ai/claude-code@2.1.112
export DISABLE_AUTOUPDATER=1

run with last model:
ANTHROPIC_MODEL=claude-opus-4-8 claude
```
