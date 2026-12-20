#!/bin/sh
#
# Run on the server for the first time on 2026-12-20 (fourth session): token, seed, unseed,
# foreign-card, settings, log, assigned and card-row work; "setting" was fixed afterwards (--value)
# and has not been re-run yet.
#
# Runs as root on the server. deploy/run-remote.sh uploads it (together with the installation
# settings as environment variables) and starts it; do not start it by hand.
#
#   server-part.sh token        <admin-uid> <token-name>   create a bot token through the admin API of
#                                                          the app and exercise that API (smoke row 22)
#   server-part.sh seed         <admin-uid> <board-title>  create the test board and its cards in the
#                                                          Deck of <admin-uid> (document 07, section 3)
#   server-part.sh unseed       <admin-uid> <board-title>  delete that test board again
#   server-part.sh foreign-card <admin-uid>                print the id of one card on a board that
#                                                          <admin-uid> cannot read (smoke row 12)
#   server-part.sh setting      <key> <value>              store one app setting with occ (empty value
#                                                          = back to the default); keys: not_done_label_title,
#                                                          not_done_label_color, not_done_comment_template,
#                                                          not_done_clear_done, notifier_url_template (empty = off)
#   server-part.sh settings                                print the stored app settings
#   server-part.sh log          [minutes]                  recent nextcloud.log entries (deckbot, deck, errors)
#   server-part.sh assigned     <admin-uid>                read-only: card ids assigned to <admin-uid>, by state
#   server-part.sh card-row     <card id>                  read-only: raw database row of one card
#   server-part.sh activity     <card id>                  read-only: Deck activity entries of one card
#   server-part.sh notifications <admin-uid> [minutes]     read-only: recent notifications of <admin-uid>
#
# Environment (set by deploy/run-remote.sh): NC_BASE_URL, AIO_CONTAINER, AIO_OWNER.
# Optional: DB_CONTAINER, DB_NAME, DB_USER (defaults: the All-in-One database container).
#
# "token", "seed", "unseed" and "foreign-card" act as <admin-uid> through Nextcloud's HTTP API.
# For that a temporary app password of that account is created with "occ user:auth-tokens:add".
# It exists only while this script runs, is handed to curl through a private config file (never on
# a command line), is never printed, and is deleted at the end - also after an error.
#
# Output for the caller: lines of the form NAME=value. For "token" the last line is BOT_TOKEN=<secret>,
# the only moment at which the secret leaves the server.
set -eu

MODE="${1:?mode: token | seed | unseed | foreign-card | setting | settings}"
ADMIN="${2:-}"
ARG3="${3:-}"
: "${NC_BASE_URL:?NC_BASE_URL not set}"
: "${AIO_CONTAINER:?AIO_CONTAINER not set}"
: "${AIO_OWNER:?AIO_OWNER not set}"
DB_CONTAINER="${DB_CONTAINER:-nextcloud-aio-database}"
DB_NAME="${DB_NAME:-nextcloud_database}"
DB_USER="${DB_USER:-nextcloud}"

occ() { docker exec -u "$AIO_OWNER" "$AIO_CONTAINER" php occ --no-ansi "$@"; }
sql() { docker exec "$DB_CONTAINER" psql -U "$DB_USER" -d "$DB_NAME" -At -c "$1"; }

# ---------------------------------------------------------------- temporary app password
APP_TOKEN_ID=""
APP_PASSWORD=""

token_ids() {
	occ user:auth-tokens:list --output=json "$ADMIN" | jq -r '.[].id' | sort
}

login() {
	before="$(token_ids)"
	output="$(occ user:auth-tokens:add "$ADMIN" 2>&1 || true)"
	after="$(token_ids)"
	APP_TOKEN_ID=""
	for id in $after; do
		case " $before " in
		*" $id "*) ;;
		*)
			APP_TOKEN_ID="$id"
			break
			;;
		esac
	done
	# The password is the last field of the last output line ("...: XXXXX-XXXXX-XXXXX-XXXXX-XXXXX").
	APP_PASSWORD="$(printf '%s\n' "$output" | sed 's/\x1b\[[0-9;]*m//g' | tail -n 1 | sed -E 's/^.*: //')"
	if [ -z "$APP_TOKEN_ID" ] || [ -z "$APP_PASSWORD" ]; then
		echo "server-part.sh: could not create a temporary app password for $ADMIN" >&2
		exit 1
	fi
}

logout() {
	if [ -n "$APP_TOKEN_ID" ]; then
		occ user:auth-tokens:delete "$ADMIN" "$APP_TOKEN_ID" >/dev/null 2>&1 || true
		APP_TOKEN_ID=""
		APP_PASSWORD=""
	fi
}
trap logout EXIT INT TERM HUP

# ---------------------------------------------------------------- HTTP helpers (acting as <ADMIN>)
# The server may not reach its own public address (no hairpin NAT). In that case the domain is
# pinned to 127.0.0.1:443, where the web server of the installation listens.
RESOLVE=""
reach() {
	if ! curl -s -o /dev/null -m 10 "$NC_BASE_URL/status.php"; then
		host="$(printf '%s\n' "$NC_BASE_URL" | sed -E 's#^https?://([^/:]+).*#\1#')"
		RESOLVE="--resolve $host:443:127.0.0.1"
		curl -s -o /dev/null -m 10 $RESOLVE "$NC_BASE_URL/status.php" || {
			echo "server-part.sh: the installation is not reachable from the server" >&2
			exit 1
		}
	fi
}

# api <method> <path> [json-body]: <path> is relative to NC_BASE_URL. The response body ends up
# in $BODY, the HTTP status in $STATUS. Nothing is printed, so responses that contain a secret
# stay inside this script.
api() {
	method="$1"
	path="$2"
	body="${3:-}"
	config="$(mktemp)"
	chmod 600 "$config"
	printf 'user = "%s:%s"\n' "$ADMIN" "$APP_PASSWORD" >"$config"
	if [ -n "$body" ]; then
		out="$(curl -sS -m 30 $RESOLVE -K "$config" -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
			-H 'Content-Type: application/json' -X "$method" --data "$body" -w '\n%{http_code}' "$NC_BASE_URL$path")"
	else
		out="$(curl -sS -m 30 $RESOLVE -K "$config" -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
			-X "$method" -w '\n%{http_code}' "$NC_BASE_URL$path")"
	fi
	rm -f "$config"
	STATUS="$(printf '%s\n' "$out" | tail -n 1)"
	BODY="$(printf '%s\n' "$out" | sed '$d')"
}

case "$MODE" in
token)
	[ -n "$ADMIN" ] && [ -n "$ARG3" ] || {
		echo "usage: server-part.sh token <admin-uid> <token-name>" >&2
		exit 2
	}
	OCS="/ocs/v2.php/apps/deckbot/api/v1/admin"
	reach
	login
	failed=0
	expect() {
		# $1 = wanted HTTP status, $2 = what
		if [ "$STATUS" = "$1" ]; then
			echo "ok    $2 (HTTP $STATUS)"
		else
			echo "FAIL  $2 (got HTTP $STATUS, wanted $1): $(printf '%s\n' "$BODY" | head -c 300)" >&2
			failed=1
		fi
	}

	echo "--- admin API of the app, called as $ADMIN ---"
	api GET "$OCS/settings"
	expect 200 "GET settings"
	printf '%s\n' "$BODY" | jq -c '{settings: .ocs.data.settings, deck: .ocs.data.deck}' | sed 's/^/      /'

	api GET "$OCS/tokens"
	expect 200 "GET tokens"
	echo "      existing tokens: $(printf '%s\n' "$BODY" | jq -c '[.ocs.data.tokens[] | {id, name, status}]')"

	api POST "$OCS/tokens" '{"name":"   "}'
	expect 400 "POST tokens with an empty name is refused with a readable message"
	echo "      message: $(printf '%s\n' "$BODY" | jq -r '.ocs.data.message')"

	api POST "$OCS/tokens" '{"name":"smoke-temporary"}'
	expect 200 "POST tokens (temporary token)"
	# newest first: the first active token with that name is the one just created
	tmp_id="$(printf '%s\n' "$BODY" | jq -r '[.ocs.data.tokens[] | select(.name == "smoke-temporary" and .status == "active")] | .[0].id')"
	echo "      secret handed out on creation: $(printf '%s\n' "$BODY" | jq -r '.ocs.data.secret | length') characters"

	api DELETE "$OCS/tokens/$tmp_id"
	expect 200 "DELETE the temporary token"
	api DELETE "$OCS/tokens/$tmp_id"
	expect 200 "DELETE it a second time is harmless"
	api GET "$OCS/tokens"
	if [ "$(printf '%s\n' "$BODY" | jq -r ".ocs.data.tokens[] | select(.id == $tmp_id) | .status")" = "revoked" ]; then
		echo "ok    the revoked token is listed with the status revoked"
	else
		echo "FAIL  the revoked token is not listed as revoked" >&2
		failed=1
	fi

	api PUT "$OCS/settings" '{"notDoneCommentTemplate":"","notDoneLabelTitle":"","notDoneLabelColor":"CC0000","notDoneClearDone":"1"}'
	expect 400 "PUT settings with an empty comment template is refused"
	api PUT "$OCS/settings" '{"notDoneCommentTemplate":"x","notDoneLabelTitle":"","notDoneLabelColor":"pink","notDoneClearDone":"1"}'
	expect 400 "PUT settings with an invalid label color is refused"
	api GET "$OCS/settings"
	# GET answers with the stored keys (snake_case), PUT takes the parameter names (camelCase)
	current="$(printf '%s\n' "$BODY" | jq -c '.ocs.data.settings | {
		notDoneCommentTemplate: .not_done_comment_template,
		notDoneLabelTitle: .not_done_label_title,
		notDoneLabelColor: .not_done_label_color,
		notDoneClearDone: .not_done_clear_done}')"
	api PUT "$OCS/settings" "$current"
	expect 200 "PUT settings with unchanged values is accepted"

	if [ "$failed" -ne 0 ]; then
		echo "server-part.sh: admin API checks failed, no bot token was created" >&2
		exit 1
	fi

	# The real token. Its secret is printed for the caller and stored nowhere else.
	api POST "$OCS/tokens" "{\"name\":\"$ARG3\"}"
	expect 200 "POST tokens ($ARG3)"
	secret="$(printf '%s\n' "$BODY" | jq -r '.ocs.data.secret')"
	token_id="$(printf '%s\n' "$BODY" | jq -r --arg n "$ARG3" '[.ocs.data.tokens[] | select(.name == $n and .status == "active")] | .[0].id')"
	if [ -z "$secret" ] || [ "$secret" = "null" ]; then
		echo "server-part.sh: no secret in the answer" >&2
		exit 1
	fi
	logout
	echo "ok    temporary app password of $ADMIN deleted again"
	echo "BOT_TOKEN_ID=$token_id"
	echo "BOT_TOKEN=$secret"
	;;
seed | unseed)
	[ -n "$ADMIN" ] && [ -n "$ARG3" ] || {
		echo "usage: server-part.sh $MODE <admin-uid> <board-title>" >&2
		exit 2
	}
	reach
	login
	DECK="/index.php/apps/deck/api/v1.0"
	api GET "$DECK/boards"
	board_id="$(printf '%s\n' "$BODY" | jq -r --arg t "$ARG3" '[.[] | select(.title == $t and .deletedAt == 0)] | .[0].id // empty')"

	if [ "$MODE" = "unseed" ]; then
		if [ -z "$board_id" ]; then
			echo "no board named \"$ARG3\" found in the Deck of $ADMIN - nothing to delete"
			exit 0
		fi
		api DELETE "$DECK/boards/$board_id"
		echo "deleted test board \"$ARG3\" (id $board_id) - HTTP $STATUS"
		exit 0
	fi

	if [ -n "$board_id" ]; then
		echo "test board \"$ARG3\" already exists (id $board_id), nothing is created"
		api GET "$DECK/boards/$board_id"
		printf '%s\n' "$BODY" | jq -r '.stacks[] | "stack \(.id): \(.title) (\(.cards | length) cards)"'
		exit 0
	fi

	# must_succeed <what>: the last api call has to have answered 200
	must_succeed() {
		[ "$STATUS" = "200" ] || {
			echo "server-part.sh: $1 failed (HTTP $STATUS): $(printf '%s\n' "$BODY" | head -c 300)" >&2
			exit 1
		}
	}

	api POST "$DECK/boards" "{\"title\":\"$ARG3\",\"color\":\"0082C9\"}"
	must_succeed "creating the board"
	board_id="$(printf '%s\n' "$BODY" | jq -r '.id')"
	echo "created board \"$ARG3\" (id $board_id)"

	# three lists, as in document 07, section 3
	order=0
	for title in "To do" "Doing" "Done"; do
		api POST "$DECK/boards/$board_id/stacks" "{\"title\":\"$title\",\"order\":$order}"
		must_succeed "creating the list $title"
		eval "stack_$(echo "$title" | tr 'A-Z ' 'a-z_')=$(printf '%s\n' "$BODY" | jq -r '.id')"
		order=$((order + 1))
	done

	# card <variable> <json-body> [assign]: creates a card in the list "To do", stores its id and
	# assigns <ADMIN> when the third argument is "assign". The "users" field of the create call
	# cannot be used: Deck 1.16 reads $card->id there, which is null, and answers 400.
	card() {
		api POST "$DECK/boards/$board_id/stacks/$stack_to_do/cards" "$2"
		must_succeed "creating a card"
		card_id="$(printf '%s\n' "$BODY" | jq -r '.id')"
		eval "$1=$card_id"
		if [ "${3:-}" = "assign" ]; then
			api PUT "$DECK/boards/$board_id/stacks/$stack_to_do/cards/$card_id/assignUser" "{\"userId\":\"$ADMIN\"}"
			must_succeed "assigning card $card_id"
		fi
	}
	card CARD_A "{\"title\":\"DeckBot test A - normal card\",\"type\":\"plain\",\"order\":1,\"description\":\"Created by deploy/smoke/server-part.sh. **Normal** open card assigned to the owner, no due date.\"}" assign
	card CARD_B "{\"title\":\"DeckBot test B - overdue\",\"type\":\"plain\",\"order\":2,\"description\":\"Created by deploy/smoke/server-part.sh. Assigned card with a due date in the past.\",\"duedate\":\"$(date -u -d '-3 days' '+%Y-%m-%dT10:00:00+00:00')\"}" assign
	card CARD_C "{\"title\":\"DeckBot test C - second card\",\"type\":\"plain\",\"order\":3,\"description\":\"Created by deploy/smoke/server-part.sh. Second assigned card without due date.\"}" assign
	card CARD_D "{\"title\":\"DeckBot test D - done\",\"type\":\"plain\",\"order\":4,\"description\":\"Created by deploy/smoke/server-part.sh. Assigned card that is already done.\"}" assign
	card CARD_E "{\"title\":\"DeckBot test E - archived\",\"type\":\"plain\",\"order\":5,\"description\":\"Created by deploy/smoke/server-part.sh. Assigned card that is archived.\"}" assign
	card CARD_F "{\"title\":\"DeckBot test F - no assignee\",\"type\":\"plain\",\"order\":6,\"description\":\"Created by deploy/smoke/server-part.sh. Must not appear in the list: nobody is assigned.\"}"

	# one label and one comment on card A
	api POST "$DECK/boards/$board_id/labels" '{"title":"Bot test","color":"FF0000"}'
	must_succeed "creating the label"
	label_id="$(printf '%s\n' "$BODY" | jq -r '.id')"
	api PUT "$DECK/boards/$board_id/stacks/$stack_to_do/cards/$CARD_A/assignLabel" "{\"labelId\":$label_id}"
	must_succeed "attaching the label"
	api POST "/ocs/v2.php/apps/deck/api/v1.0/cards/$CARD_A/comments" '{"message":"First comment, so that the card has a comment list."}'
	must_succeed "writing the comment"

	# done state of D and archived state of E through Deck's own routes
	api PUT "/index.php/apps/deck/cards/$CARD_D/done"
	must_succeed "marking card D done"
	api PUT "$DECK/boards/$board_id/stacks/$stack_to_do/cards/$CARD_E/archive"
	must_succeed "archiving card E"

	logout
	BOARD_ID="$board_id"
	STACK_TODO="$stack_to_do"
	LABEL_ID="$label_id"
	for name in BOARD_ID STACK_TODO LABEL_ID CARD_A CARD_B CARD_C CARD_D CARD_E CARD_F; do
		eval "echo \"$name=\$$name\""
	done
	;;
foreign-card)
	[ -n "$ADMIN" ] || {
		echo "usage: server-part.sh foreign-card <admin-uid>" >&2
		exit 2
	}
	reach
	login
	api GET "/index.php/apps/deck/api/v1.0/boards"
	visible="$(printf '%s\n' "$BODY" | jq -r '[.[].id] | map(tostring) | join(",")')"
	logout
	# Every card that is not deleted, with its board: "<card id>:<board id>".
	ids="$(sql "select c.id || ':' || s.board_id from oc_deck_cards c join oc_deck_stacks s on s.id = c.stack_id join oc_deck_boards b on b.id = s.board_id where c.deleted_at = 0 and s.deleted_at = 0 and b.deleted_at = 0 and b.owner <> '$ADMIN' order by c.id" | tr '\n' ' ')"
	for pair in $ids; do
		card_id="${pair%%:*}"
		board_id="${pair#*:}"
		case ",$visible," in
		*",$board_id,"*) continue ;;
		esac
		echo "FOREIGN_CARD_ID=$card_id"
		exit 0
	done
	echo "server-part.sh: no card outside the boards of $ADMIN found" >&2
	exit 1
	;;
setting)
	[ -n "$ADMIN" ] && [ -n "$ARG3" ] || {
		echo "usage: server-part.sh setting <key> <value>" >&2
		exit 2
	}
	if [ "$ARG3" = "default" ]; then
		occ config:app:delete deckbot "$ADMIN"
	else
		occ config:app:set deckbot "$ADMIN" --value "$ARG3"
	fi
	;;
assigned)
	# assigned <admin-uid>: read-only cross-check of GET /cards - ids of the cards assigned directly
	# to <admin-uid> on boards that are not archived or deleted, by state (open / done / archived)
	sql "select case when c.archived then 'archived' when c.done is not null then 'done' else 'open' end as state,
		string_agg(c.id::text, ',' order by c.id) from oc_deck_cards c
		join oc_deck_stacks s on s.id = c.stack_id join oc_deck_boards b on b.id = s.board_id
		join oc_deck_assigned_users a on a.card_id = c.id and a.type = 0 and a.participant = '$ADMIN'
		where c.deleted_at = 0 and s.deleted_at = 0 and b.deleted_at = 0 and not b.archived group by 1 order by 1"
	;;
card-row)
	# card-row <card id>: the raw database row of one card (read-only; shows how dates come back)
	sql "select id, duedate, done, archived, last_modified, pg_typeof(duedate) from oc_deck_cards where id = $((ADMIN + 0))"
	;;
activity)
	# activity <card id>: Deck activity entries of one card (read-only), one line per entry and
	# affected user: time (UTC) | author | affected user | subject
	sql "select to_char(to_timestamp(timestamp) at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS') || ' | ' || \"user\" || ' | ' || affecteduser || ' | ' || subject
		from oc_activity where app = 'deck' and object_type = 'deck_card' and object_id = $((ADMIN + 0)) order by activity_id"
	;;
notifications)
	# notifications <uid> [minutes]: notifications of <uid> from the last <minutes> (default 120), read-only
	minutes="${ARG3:-120}"
	sql "select to_char(to_timestamp(timestamp) at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS') || ' | ' || app || ' | ' || subject
		from oc_notifications where \"user\" = '$ADMIN' and timestamp >= extract(epoch from now())::bigint - $((minutes * 60)) order by notification_id"
	;;
log)
	# log [minutes]: entries of nextcloud.log from the last <minutes> (default 30) that belong to
	# deckbot or deck, or have level >= 3 (error); traces shortened to the first frames
	minutes="${ADMIN:-30}"
	file="$(occ log:file 2>/dev/null | sed -n 's/^Log file: //p')"
	[ -n "$file" ] || file="$(occ config:system:get datadirectory)/nextcloud.log"
	since="$(date -u -d "-$minutes minutes" '+%Y-%m-%dT%H:%M:%S')"
	docker exec "$AIO_CONTAINER" tail -n 3000 "$file" | jq -c --arg since "$since" '
		select(.time >= $since and (.app == "deckbot" or .app == "deck" or .level >= 3))
		| {time, level, app, url, message: (.message | tostring | .[0:600]),
		   exception: (.exception | if type == "object" then {Exception, Message, File, Line, Trace: ((.Trace // [])[0:4] | map({file, line, class, function}))} else . end)}' 2>/dev/null || true
	;;
settings)
	for key in not_done_comment_template not_done_label_title not_done_label_color not_done_clear_done notifier_url_template; do
		printf '%s = [%s]\n' "$key" "$(occ config:app:get deckbot "$key" 2>/dev/null || true)"
	done
	;;
*)
	echo "server-part.sh: unknown mode '$MODE'" >&2
	exit 2
	;;
esac
