#!/bin/sh
# Run one command as root on the test server:
#
#   deploy/sudo.sh 'occ status'                  any shell line
#   deploy/sudo.sh 'cat /var/log/syslog | tail'  pipes are fine (it is one shell line)
#
# The sudo password travels on ssh's stdin (sudo -S), never on a command line, so it
# shows up neither in the local nor in the remote process list.
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
[ -f "$ROOT/.secrets/server.env" ] || {
	echo "deploy/sudo.sh: $ROOT/.secrets/server.env not found" >&2
	exit 1
}
# shellcheck disable=SC1090
. "$ROOT/.secrets/server.env"
: "${SSH_PASSWORD:?SSH_PASSWORD missing in .secrets/server.env}"

# With "stdin is not a tty" sudo refuses to ask; -S makes it read the password from stdin.
# -p '' suppresses the prompt text that sudo would otherwise print to stderr.
printf '%s\n' "$SSH_PASSWORD" | "$ROOT/deploy/ssh.sh" "sudo -S -p '' -- sh -c $(printf '%s' "$*" | sed "s/'/'\\\\''/g; s/^/'/; s/$/'/")"
