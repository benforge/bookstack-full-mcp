#!/usr/bin/env bash
# Installs the module ZIP again with the BookStack installer, which replaces
# the module folder, then runs the module install step again.
#
# Usage: tests/Http/bin/reinstall-module.sh <instance-path> <module-zip>
set -euo pipefail

instance=${1:?usage: reinstall-module.sh <instance-path> <module-zip>}
zip_file=${2:?usage: reinstall-module.sh <instance-path> <module-zip>}

cd "$instance"
# The installer asks to confirm the install, then what to do with the existing module.
printf 'yes\nReplace existing module\n' | php artisan bookstack:install-module "$zip_file"
php artisan bookstack-full-mcp:install
