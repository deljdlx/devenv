#!/usr/bin/env bash
set -euo pipefail

# Bootstrap: REPO_ROOT, cd, .env
# shellcheck disable=SC1091
. "$(dirname "$0")/../_env.sh"

VOLUME_NAME="${COMPOSE_PROJECT_NAME:-devenv}_db_data"
BACKUP_DIR="backups"

mkdir -p "$BACKUP_DIR"

BACKUP_FILE="${BACKUP_DIR}/${VOLUME_NAME}_$(date +%Y-%m-%d_%H-%M-%S).tar.gz"

echo "Stopping db service for data consistency..."
docker compose stop db

echo "Backing up volume '$VOLUME_NAME' to '$BACKUP_FILE'..."
docker run --rm \
  -v "${VOLUME_NAME}:/from:ro" \
  -v "$(pwd)/${BACKUP_DIR}:/to" \
  alpine tar -czf "/to/$(basename "$BACKUP_FILE")" -C /from .

echo "Starting db service..."
docker compose start db

echo "Backup completed: $BACKUP_FILE"
