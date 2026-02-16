### ─────────────────────────────────────────────────────────────────────────────
### Bootstrap: resolve REPO_ROOT, cd into it, load .env
### Source this file from any script: . "$(dirname "$0")/../_env.sh"
### ─────────────────────────────────────────────────────────────────────────────

# REPO_ROOT = parent of scripts/
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

# Load .env if present
if [ -f .env ]; then
  # shellcheck disable=SC1091
  set -a; . ./.env; set +a
fi
