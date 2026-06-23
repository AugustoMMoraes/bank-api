#!/usr/bin/env bash
# BANK-8: always start with a SINGLE resident worker so every request shares one
# in-memory store. More than one worker splits the store across processes and makes
# balances diverge — a consistency bug, not just a perf choice.
set -euo pipefail
cd "$(dirname "$0")/.."
exec php artisan octane:start --server=frankenphp --workers=1 --port="${1:-8000}"
