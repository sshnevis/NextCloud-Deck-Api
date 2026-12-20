#!/bin/sh
#
# Local front end for deploy/smoke/server-part.sh and for curl calls against the bot API.
# Values from .secrets/server.env (account, Bale id, address) are filled in here, so they never
# have to be typed, and every output is masked before it reaches the terminal.
#
#   deploy/smoke/local.sh server <mode> [args...]   run server-part.sh <mode> <NC_ADMIN_UID> [args...]
#                                                   ("setting", "settings", "log", "card-row" and
#                                                   "activity" get no uid)
#   deploy/smoke/local.sh occ <args...>             occ in the Nextcloud container; the arguments
#                                                   @UID@ and @BALE@ become NC_ADMIN_UID and TEST_BALE_ID
#   deploy/smoke/local.sh mask                      mask stdin (filter for any other output)
#
# The raw output of "server" goes to .secrets/smoke/<mode>.txt (git-ignored). A line BOT_TOKEN=...
# is never printed; Runner/config.php is written from it by deploy/smoke/write-runner-config.sh.
set -eu

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck disable=SC1091
. "$ROOT/.secrets/server.env"

host_of() { printf '%s\n' "$1" | sed -E 's#^https?://([^/:]+).*#\1#'; }

mask() {
	BOT_TOKEN_VALUE=""
	if [ -f "$ROOT/Runner/config.php" ]; then
		BOT_TOKEN_VALUE="$(sed -nE "s/^define\(\s*'BOT_TOKEN'\s*,\s*'(.+)'\s*\)\s*;.*\$/\1/p" "$ROOT/Runner/config.php")"
	fi
	awk -v v1="${NEXTCLOUD_BASE_URL:-}" -v v2="$(host_of "${NEXTCLOUD_BASE_URL:-}")" -v v3="${SSH_HOST:-}" \
		-v v4="${NC_ADMIN_EMAIL:-}" -v v5="${NC_ADMIN_UID:-}" -v v6="${TEST_BALE_ID:-}" -v v7="$BOT_TOKEN_VALUE" \
		-v v8="${TEST_BALE_NAME:-}" -v v9="${TEST_BALE_USERNAME:-}" '
		function rep(s, value, label,    out, i) {
			if (length(value) < 3) return s
			out = ""
			while ((i = index(s, value)) > 0) {
				out = out substr(s, 1, i - 1) label
				s = substr(s, i + length(value))
			}
			return out s
		}
		/^BOT_TOKEN=/ { print "BOT_TOKEN=<hidden>"; next }
		{
			s = rep($0, v7, "<BOT_TOKEN>")
			s = rep(s, v1, "<NEXTCLOUD_BASE_URL>")
			s = rep(s, v2, "<host>")
			s = rep(s, v3, "<SSH_HOST>")
			s = rep(s, v4, "<NC_ADMIN_EMAIL>")
			s = rep(s, v6, "<TEST_BALE_ID>")
			s = rep(s, v5, "<NC_ADMIN_UID>")
			s = rep(s, v8, "<TEST_BALE_NAME>")
			s = rep(s, v9, "<TEST_BALE_USERNAME>")
			print s
		}'
}

case "${1:-}" in
server)
	shift
	mode="${1:?mode}"
	shift
	mkdir -p "$ROOT/.secrets/smoke"
	out="$ROOT/.secrets/smoke/$mode.txt"
	case "$mode" in
	setting | settings | log | card-row | activity) set -- "$mode" "$@" ;;
	*) set -- "$mode" "$NC_ADMIN_UID" "$@" ;;
	esac
	status=0
	"$ROOT/deploy/run-remote.sh" "$ROOT/deploy/smoke/server-part.sh" "$@" >"$out" 2>&1 || status=$?
	mask <"$out"
	echo "(exit $status; raw output in .secrets/smoke/$mode.txt)"
	exit $status
	;;
occ)
	shift
	line=""
	for argument in "$@"; do
		case "$argument" in
		@UID@) argument="$NC_ADMIN_UID" ;;
		@BALE@) argument="$TEST_BALE_ID" ;;
		esac
		line="$line '$(printf '%s' "$argument" | sed "s/'/'\\\\''/g")'"
	done
	status=0
	"$ROOT/deploy/sudo.sh" "docker exec -u ${AIO_OWNER:-www-data} ${AIO_CONTAINER:-nextcloud-aio-nextcloud} php occ$line" 2>&1 | mask || status=$?
	exit $status
	;;
mask)
	mask
	;;
*)
	echo "usage: deploy/smoke/local.sh server <mode> [args...] | occ <args with @UID@ / @BALE@> | mask" >&2
	exit 2
	;;
esac
