#!/bin/sh
# Run a command on the test server over SSH (or act as a plain ssh/scp/sftp wrapper).
#
#   deploy/ssh.sh 'uptime'                 run a remote command
#   deploy/ssh.sh -N -L 8080:127.0.0.1:80  anything ssh accepts (tunnels, -N ...)
#   deploy/ssh-push.sh file /tmp/x         upload (see ssh-push.sh)
#
# Connection data comes from .secrets/server.env (git-ignored, local only). The password
# is handed to ssh through SSH_ASKPASS, never through the command line.
#
# When .secrets/server.env sets SSH_KEY=<path to private key> (relative to the project
# root) the key is used instead of the password.
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
[ -f "$ROOT/.secrets/server.env" ] || {
	echo "deploy/ssh.sh: $ROOT/.secrets/server.env not found (copy deploy/server.env.example and fill it in)" >&2
	exit 1
}
# shellcheck disable=SC1090
. "$ROOT/.secrets/server.env"
: "${SSH_HOST:?SSH_HOST missing in .secrets/server.env}"
: "${SSH_USER:?SSH_USER missing in .secrets/server.env}"
SSH_PORT="${SSH_PORT:-22}"

# The server identifies itself by IP: remember its host key on first contact.
OPTS="-p $SSH_PORT -o StrictHostKeyChecking=accept-new -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=4"

if [ -n "${SSH_KEY:-}" ]; then
	exec ssh $OPTS -i "$ROOT/$SSH_KEY" -o IdentitiesOnly=yes -o BatchMode=yes "$SSH_USER@$SSH_HOST" "$@"
fi

export SSH_ASKPASS="$ROOT/.secrets/askpass.sh"
export SSH_ASKPASS_REQUIRE=force
# Password only: do not burn authentication attempts on keys the agent may hold.
exec ssh $OPTS -o PubkeyAuthentication=no -o PreferredAuthentications=keyboard-interactive,password \
	"$SSH_USER@$SSH_HOST" "$@"
