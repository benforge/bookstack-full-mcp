#!/usr/bin/env bash
# Runs the install step of the module again, as an administrator does after
# an upgrade.
#
# Usage: tests/Http/bin/install-step.sh <instance-path>
set -euo pipefail

instance=${1:?usage: install-step.sh <instance-path>}

cd "$instance"
php artisan bookstack-full-mcp:install
