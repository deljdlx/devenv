#!/usr/bin/env bash
set -euo pipefail

# Bootstrap: REPO_ROOT, cd, .env
# shellcheck disable=SC1091
. "$(dirname "$0")/../_env.sh"

VOLUME_NAME="${COMPOSE_PROJECT_NAME:-devenv}_db_data"
BACKUP_DIR="backups"

mkdir -p "$BACKUP_DIR"

# List available backups
echo -e "\e[94mAvailable backup files:\e[0m"
ls -1 "$BACKUP_DIR" 2>/dev/null || { echo "No backups found."; exit 1; }

# Ask for backup file
read -rp "Enter the backup file name: " BACKUP_FILE
if [ -z "$BACKUP_FILE" ]; then
  echo -e "\e[31mNo backup file name provided. Exiting.\e[0m"
  exit 1
fi

if [ ! -f "${BACKUP_DIR}/${BACKUP_FILE}" ]; then
  echo -e "\e[31mBackup file '${BACKUP_DIR}/${BACKUP_FILE}' does not exist. Exiting.\e[0m"
  exit 1
fi

read -rp "Are you sure you want to restore '$VOLUME_NAME' from '$BACKUP_FILE'? This will overwrite existing data. (y/n): " CONFIRM
if [[ "$CONFIRM" != "y" ]]; then
  echo -e "\e[31mRestore cancelled.\e[0m"
  exit 1
fi

echo "Stopping db service..."
docker compose stop db

echo "Restoring volume '$VOLUME_NAME' from '${BACKUP_DIR}/${BACKUP_FILE}'..."
docker run --rm \
  -v "${VOLUME_NAME}:/data" \
  -v "$(pwd)/${BACKUP_DIR}:/backup:ro" \
  alpine sh -c "cd /data && tar -xzf /backup/${BACKUP_FILE}"

echo "Starting db service..."
docker compose start db

echo "Restore completed."
