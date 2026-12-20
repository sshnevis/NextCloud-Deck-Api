#!/bin/sh
#
# Runs as root on the server. deploy/deploy.sh uploads this script next to the archive and
# starts it; it is not meant to be started by hand.
#
#   install-remote.sh <archive.tar.gz> <aio|plain> <container> <apps-path> <owner>
#
#     archive     deckbot.tar.gz created by deploy/deploy.sh (top-level folder "deckbot")
#     kind        aio   = Nextcloud All-in-One: files and occ live inside the Docker container
#                 plain = ordinary installation: <apps-path> is a directory on this host
#     container   name of the Nextcloud container (aio only)
#     apps-path   folder of the custom apps, as seen inside the container (aio) or on this host (plain)
#     owner       user the web server / PHP runs as (files get this owner)
#
# The app folder is replaced atomically: the new version is unpacked next to the old one
# and swapped in with two renames, so a web request never sees a half-written app.
set -eu

ARCHIVE="$1"
KIND="$2"
CONTAINER="$3"
APPS="$4"
OWNER="$5"
APP=deckbot

[ -f "$ARCHIVE" ] || {
	echo "install-remote.sh: archive $ARCHIVE not found" >&2
	exit 1
}

# Executed either inside the container (aio) or on this host (plain). Variables come from
# the environment so that no path is ever interpolated into the script text.
INNER=$(cat <<'EOF'
set -eu
cd "$APPS"
rm -rf deckbot.new deckbot.old
mkdir deckbot.new
tar -xzf "$ARCHIVE" -C deckbot.new --strip-components=1
[ -f deckbot.new/appinfo/info.xml ] || { echo "install-remote.sh: appinfo/info.xml missing in the archive" >&2; exit 1; }
find deckbot.new -type d -exec chmod 755 {} +
find deckbot.new -type f -exec chmod 644 {} +
chown -R "$OWNER:$OWNER" deckbot.new
if [ -d deckbot ]; then
	mv deckbot deckbot.old
fi
mv deckbot.new deckbot
rm -rf deckbot.old
rm -f "$ARCHIVE"
echo "installed $(find deckbot -type f | wc -l) files in $APPS/deckbot (owner $OWNER)"
EOF
)

case "$KIND" in
aio)
	# docker cp does not create directories inside the container: use a flat path there.
	INNER_ARCHIVE=/tmp/deckbot.tar.gz
	;;
plain)
	INNER_ARCHIVE="$ARCHIVE"
	;;
*)
	echo "install-remote.sh: unknown kind '$KIND' (aio or plain)" >&2
	exit 1
	;;
esac

if [ "$KIND" = "aio" ]; then
	docker cp "$ARCHIVE" "$CONTAINER:$INNER_ARCHIVE"
	docker exec -e APPS="$APPS" -e OWNER="$OWNER" -e ARCHIVE="$INNER_ARCHIVE" "$CONTAINER" sh -c "$INNER"
else
	APPS="$APPS" OWNER="$OWNER" ARCHIVE="$INNER_ARCHIVE" sh -c "$INNER"
fi
