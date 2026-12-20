#!/bin/sh
#
# Writes Runner/config.php (git-ignored) from .secrets/server.env and the BOT_TOKEN=... line that
# "deploy/smoke/local.sh server token <name>" stored in .secrets/smoke/token.txt. Prints nothing secret.
set -eu

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck disable=SC1091
. "$ROOT/.secrets/server.env"

token="$(sed -n 's/^BOT_TOKEN=//p' "$ROOT/.secrets/smoke/token.txt" | tail -n 1 | tr -d '\r')"
printf '%s' "$token" | grep -Eq '^[A-Za-z0-9]{40}$' || {
	echo "write-runner-config.sh: no valid BOT_TOKEN in .secrets/smoke/token.txt" >&2
	exit 1
}

umask 077
cat >"$ROOT/Runner/config.php" <<EOF
<?php
// Real values for the Runner. Git-ignored - never commit this file (template: config.example.php).
define('NEXTCLOUD_BASE_URL', '$NEXTCLOUD_BASE_URL');
define('BOT_TOKEN', '$token');
define('TEST_BALE_ID', '$TEST_BALE_ID');
EOF
# The token now lives in Runner/config.php only.
sed -i 's/^BOT_TOKEN=.*/BOT_TOKEN=<moved to Runner\/config.php>/' "$ROOT/.secrets/smoke/token.txt"
echo "Runner/config.php written (token of 40 characters)"
