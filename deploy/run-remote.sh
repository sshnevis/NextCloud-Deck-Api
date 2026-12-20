#!/bin/sh
#
# Upload a server-side script and run it as root on the server, then remove it again:
#
#   deploy/run-remote.sh deploy/smoke/server-part.sh token <admin-uid> <token-name>
#
# The script gets the installation settings of .secrets/server.env as environment variables
# (NC_KIND, NC_BASE_URL, AIO_*, NC_*), everything else as arguments. Like deploy/deploy.sh it is
# for Nextcloud All-in-One and for plain installations.
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DEPLOY="$ROOT/deploy"

[ $# -ge 1 ] && [ -f "$1" ] || {
	echo "usage: deploy/run-remote.sh <server-side script> [args...]" >&2
	exit 2
}
# shellcheck disable=SC1090
. "$ROOT/.secrets/server.env"
: "${SSH_HOST:?SSH_HOST missing in .secrets/server.env}"
: "${SSH_USER:?SSH_USER missing in .secrets/server.env}"
: "${NEXTCLOUD_BASE_URL:?NEXTCLOUD_BASE_URL missing in .secrets/server.env}"

SCRIPT="$1"
shift
NAME="$(basename "$SCRIPT")"

ENVS="NC_KIND=${NC_KIND:-aio} NC_BASE_URL=$NEXTCLOUD_BASE_URL"
for variable in AIO_CONTAINER AIO_APPS_PATH AIO_OWNER NC_ROOT NC_APPS_PATH NC_WEB_USER NC_PHP DB_CONTAINER DB_NAME DB_USER; do
	eval "value=\${$variable:-}"
	[ -n "$value" ] && ENVS="$ENVS $variable=$value"
done

REMOTE="/tmp/deckbot-run-$$"
cleanup() {
	"$DEPLOY/ssh.sh" "rm -rf $REMOTE" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

# Single-quote every argument so that values with spaces (a board title) survive the remote shell.
ARGS=""
for argument in "$@"; do
	ARGS="$ARGS '$(printf '%s' "$argument" | sed "s/'/'\\\\''/g")'"
done

"$DEPLOY/ssh.sh" "mkdir -p $REMOTE && chmod 700 $REMOTE"
"$DEPLOY/ssh.sh" "cat > $REMOTE/$NAME" <"$SCRIPT"
"$DEPLOY/sudo.sh" "env $ENVS sh $REMOTE/$NAME$ARGS"
