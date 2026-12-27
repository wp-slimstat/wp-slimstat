#!/usr/bin/env bash
#
# verify-autoloader.sh — verify the production classmap autoloader and scoped
# dependencies without leaving the local checkout stuck in --no-dev mode.
#
#   bash bin/verify-autoloader.sh             builds --no-dev -o, runs checks, restores --dev
#   bash bin/verify-autoloader.sh --keep-prod keeps the production autoloader (CI / PHP 7.4)
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

KEEP_PROD=0
if [ "${1:-}" = "--keep-prod" ]; then
  KEEP_PROD=1
fi

restore_dev() {
  if [ "$KEEP_PROD" -eq 0 ] && [ -d vendor/phpunit ]; then
    composer dump-autoload --dev --quiet
  fi
}
trap restore_dev EXIT

composer build:autoload --quiet
php tests/autoloader-production-test.php
php tests/classmap-completeness-test.php
php tests/scoped-dependencies-parity-test.php
php tests/scoped-runtime-test.php
