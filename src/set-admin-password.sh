#!/usr/bin/env bash
set +x
set -euo pipefail
cd -- "$(dirname -- "$0")"
php_bin=${1:-/www/server/php/82/bin/php}
web_group=${2:-www}
read -rs -p 'New admin password (14 to 72 bytes): ' password
printf '\n'
read -rs -p 'Confirm admin password: ' confirmation
printf '\n'
if [[ "$password" != "$confirmation" ]]; then
    printf 'The passwords differ. Please try again.\n' >&2
    exit 1
fi
unset confirmation
printf '%s\n' "$password" | "$php_bin" set-admin-password.php "$web_group"
unset password
