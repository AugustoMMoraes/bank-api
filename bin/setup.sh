#!/usr/bin/env bash
# One-shot local setup. From a fresh clone this:
#   1. creates .env from .env.example (if missing)
#   2. installs Composer dependencies (incl. dev: pint, phpstan — the gate tools)
#   3. generates the application key
#   4. fetches the FrankenPHP binary (Octane)
#   5. activates the green-gate pre-commit hook
#
# When it finishes, start the server with:
#   bin/serve.sh 8000          # pins --workers=1
set -euo pipefail
cd "$(dirname "$0")/.."

[ -f .env ] || cp .env.example .env

composer install
php artisan key:generate
php artisan octane:install --server=frankenphp

git config core.hooksPath .githooks
chmod +x .githooks/pre-commit bin/*.sh

cat <<'EOF'

Setup complete. Start the server with:

  bin/serve.sh 8000

EOF
