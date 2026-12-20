#!/bin/sh
#
# Install or update the deckbot app on the server, enable it and check that it answers.
#
#   deploy/deploy.sh             package the app (repo root), upload, install into Nextcloud, enable, check
#   deploy/deploy.sh --status    only show what the server has (nothing is uploaded)
#   deploy/deploy.sh --disable   occ app:disable (files and tables stay)
#   deploy/deploy.sh --remove    disable and delete the app folder (database tables stay)
#
# Connection and installation details come from .secrets/server.env (template:
# deploy/server.env.example). Passwords are never printed and never appear on a command line.
#
# Supported installations:
#   NC_KIND=aio    Nextcloud All-in-One (Docker). The app goes into the custom_apps volume of
#                  the Nextcloud container; occ runs through "docker exec".
#   NC_KIND=plain  a normal installation on the host: the app goes into NC_APPS_PATH; occ runs
#                  as NC_WEB_USER.
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DEPLOY="$ROOT/deploy"
APP=deckbot

[ -f "$ROOT/.secrets/server.env" ] || {
	echo "deploy/deploy.sh: $ROOT/.secrets/server.env not found (copy deploy/server.env.example there and fill it in)" >&2
	exit 1
}
# shellcheck disable=SC1090
. "$ROOT/.secrets/server.env"
: "${SSH_HOST:?SSH_HOST missing in .secrets/server.env}"
: "${SSH_USER:?SSH_USER missing in .secrets/server.env}"

NC_KIND="${NC_KIND:-aio}"
case "$NC_KIND" in
aio)
	: "${AIO_CONTAINER:?AIO_CONTAINER missing in .secrets/server.env}"
	: "${AIO_APPS_PATH:?AIO_APPS_PATH missing in .secrets/server.env}"
	: "${AIO_OWNER:?AIO_OWNER missing in .secrets/server.env}"
	TARGET="$AIO_CONTAINER"
	APPS="$AIO_APPS_PATH"
	OWNER="$AIO_OWNER"
	OCC="docker exec -u $AIO_OWNER $AIO_CONTAINER php occ"
	;;
plain)
	: "${NC_ROOT:?NC_ROOT missing in .secrets/server.env}"
	: "${NC_APPS_PATH:?NC_APPS_PATH missing in .secrets/server.env}"
	: "${NC_WEB_USER:?NC_WEB_USER missing in .secrets/server.env}"
	NC_PHP="${NC_PHP:-php}"
	TARGET="-"
	APPS="$NC_APPS_PATH"
	OWNER="$NC_WEB_USER"
	OCC="cd $NC_ROOT && runuser -u $NC_WEB_USER -- $NC_PHP occ"
	;;
*)
	echo "deploy/deploy.sh: unknown NC_KIND '$NC_KIND' (aio or plain)" >&2
	exit 1
	;;
esac

# Run an occ command on the server (as the web server user, through sudo).
occ() {
	"$DEPLOY/sudo.sh" "$OCC $*"
}

# Run one shell line where the app files live: inside the Nextcloud container (aio) or on the host.
in_apps_dir() {
	case "$NC_KIND" in
	aio) "$DEPLOY/sudo.sh" "docker exec $AIO_CONTAINER sh -c 'cd $APPS && $*'" ;;
	plain) "$DEPLOY/sudo.sh" "cd $APPS && $*" ;;
	esac
}

enabled_on_server() {
	occ app:list 2>/dev/null | awk '
		/^Enabled:/  { section = 1; next }
		/^Disabled:/ { section = 0; next }
		section && $2 == "'"$APP"':" { found = 1 }
		END { exit found ? 0 : 1 }'
}

show_status() {
	echo "--- server ---"
	occ status | grep -E "versionstring|maintenance:"
	echo "--- deck ---"
	occ app:list | grep -E "^  - deck" | sed 's/^ *//' || true
	echo "--- $APP ---"
	if enabled_on_server; then
		occ app:list | grep -E "^  - $APP:" | sed 's/^ *//'
		occ app:getpath "$APP" 2>/dev/null | sed 's/^/path: /' || true
	else
		echo "$APP is not enabled"
	fi
	if [ -n "${NEXTCLOUD_BASE_URL:-}" ]; then
		code=$(curl -s -m 20 -o /dev/null -w '%{http_code}' "$NEXTCLOUD_BASE_URL/index.php/apps/$APP/api/v1/ping" || echo "000")
		echo "GET /index.php/apps/$APP/api/v1/ping without token -> HTTP $code (expected: 401 when the app is enabled)"
	fi
}

case "${1:-}" in
"")
	;;
--status)
	show_status
	exit 0
	;;
--disable)
	occ app:disable "$APP"
	show_status
	exit 0
	;;
--remove)
	occ app:disable "$APP" 2>/dev/null || true
	in_apps_dir "rm -rf $APP"
	echo "removed the $APP folder from $APPS (database tables of the app are kept)"
	exit 0
	;;
*)
	echo "usage: deploy/deploy.sh [--status | --disable | --remove]" >&2
	exit 2
	;;
esac

echo "=== 1. Local syntax check ==="
PHP_BIN="${PHP_BIN:-}"
if [ -z "$PHP_BIN" ]; then
	if command -v php >/dev/null 2>&1; then
		PHP_BIN=php
	elif [ -x /c/xampp/php/php.exe ]; then
		PHP_BIN=/c/xampp/php/php.exe
	fi
fi
if [ -n "$PHP_BIN" ]; then
	find "$ROOT/appinfo" "$ROOT/lib" "$ROOT/templates" -name '*.php' -print0 \
		| xargs -0 -n 1 "$PHP_BIN" -l | grep -c "No syntax errors" | sed 's/$/ PHP files pass php -l/'
else
	echo "skip  (no PHP binary found; set PHP_BIN to enable this step)"
fi

echo "=== 2. Package the app folders ==="
ARCHIVE="$DEPLOY/$APP.tar.gz"
# The repository root is the app; the archive gets a synthetic "$APP/" top folder so that
# install-remote.sh (--strip-components=1) keeps working unchanged.
# owner 0 and fixed modes make the archive identical whatever the Windows workstation puts in
tar -czf "$ARCHIVE" --owner=0 --group=0 --numeric-owner --mode='u=rwX,go=rX' \
	--transform "s,^,$APP/," -C "$ROOT" appinfo css img js lib templates composer.json
echo "$(tar -tzf "$ARCHIVE" | grep -c -v '/$') files, $(du -h "$ARCHIVE" | cut -f1)"

echo "=== 3. Upload ==="
REMOTE="/tmp/$APP-deploy-$$"
"$DEPLOY/ssh.sh" "mkdir -p $REMOTE && chmod 700 $REMOTE"
cleanup() {
	"$DEPLOY/ssh.sh" "rm -rf $REMOTE" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM
"$DEPLOY/ssh.sh" "cat > $REMOTE/$APP.tar.gz" <"$ARCHIVE"
"$DEPLOY/ssh.sh" "cat > $REMOTE/install-remote.sh" <"$DEPLOY/install-remote.sh"
rm -f "$ARCHIVE"

echo "=== 4. Install into Nextcloud ==="
"$DEPLOY/sudo.sh" "sh $REMOTE/install-remote.sh $REMOTE/$APP.tar.gz $NC_KIND $TARGET $APPS $OWNER"

echo "=== 5. Enable / migrate ==="
if enabled_on_server; then
	# "occ migrations:migrate" exists only with debug mode on. A new migration ships with a higher
	# <version> in info.xml; Nextcloud then reports needsDbUpgrade and "occ upgrade" runs it.
	if occ status --output=json | grep -q '"needsDbUpgrade":true'; then
		echo "$APP is enabled; a database upgrade is pending -> occ upgrade"
		occ upgrade | tail -n 5
	else
		echo "$APP is enabled; no database upgrade pending"
	fi
else
	occ app:enable "$APP"
fi

echo "=== 6. Status ==="
show_status
