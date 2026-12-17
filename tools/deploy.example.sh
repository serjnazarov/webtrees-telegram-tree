#!/usr/bin/env bash
# Example deployment script for a webtrees installation.
#
# Copy to tools/deploy.sh, adjust SSH_HOST / WEBROOT, and run:
#   tools/deploy.sh
#
# This script only copies the module files; it does not modify the database
# or webtrees configuration. Back up the existing module folder first.
set -euo pipefail

SSH_HOST="${SSH_HOST:-your-ssh-alias}"
WEBROOT="${WEBROOT:-/path/to/webtrees}"          # directory containing index.php
MODULE_DIR="${WEBROOT}/modules_v4/telegram-tree"
BACKUP_DIR="${WEBROOT}/../backups"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

STAMP="$(date -u +%Y%m%d-%H%M%S)"
echo "== backup: ${BACKUP_DIR}/telegram-tree-${STAMP}.tar.gz"
ssh "$SSH_HOST" "mkdir -p '${BACKUP_DIR}' && \
  (cd '${WEBROOT}/modules_v4' && tar czf '${BACKUP_DIR}/telegram-tree-${STAMP}.tar.gz' telegram-tree 2>/dev/null || true)"

echo "== uploading to ${MODULE_DIR}"
ssh "$SSH_HOST" "mkdir -p '${MODULE_DIR}'"
rsync -az --delete --exclude '.git' --exclude '.env' --exclude '.creds' \
  "${ROOT}/module/" "${SSH_HOST}:${MODULE_DIR}/"

echo "== permissions"
ssh "$SSH_HOST" "find '${MODULE_DIR}' -type d -exec chmod 755 {} + ; find '${MODULE_DIR}' -type f -exec chmod 644 {} +"

echo "== done. Restart the background poller from the module admin page if you use it."
