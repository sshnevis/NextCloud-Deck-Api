#!/bin/sh
#
# Self-test of .githooks/pre-commit with harmless dummy values:
#
#   .githooks/pre-commit-selftest.sh
#
# It stages three scratch files in the real index (clean, one dummy "password", one dummy bot
# token), runs the hook with the dummy value injected through the environment, compares the
# result with what is expected, and restores the index afterwards. Whatever is staged before
# stays staged; nothing is committed and no real secret is read or copied.

set -u

ROOT="$(git rev-parse --show-toplevel)" || exit 1
cd "$ROOT" || exit 1
GIT_DIR="$(git rev-parse --git-dir)"
HOOK="$ROOT/.githooks/pre-commit"

# The index is backed up and put back at the end, also when the test is interrupted.
[ -f "$GIT_DIR/index" ] || : >"$GIT_DIR/index"
BACKUP="$(mktemp)"
cp "$GIT_DIR/index" "$BACKUP"
SCRATCH=".githooks/.selftest-clean.txt .githooks/.selftest-value.txt .githooks/.selftest-token.txt"
restore() {
	cp "$BACKUP" "$GIT_DIR/index"
	rm -f "$BACKUP" $SCRATCH "$GIT_DIR/deckbot-secret-values.tmp"
}
trap restore EXIT INT TERM HUP

DUMMY_VALUE="selftest-dummy-password"
# Built at run time so that no token-shaped string is ever stored in this file (the hook would flag it).
DUMMY_TOKEN="9876543210:$(printf '%s' 'ABCDEFGHIJKLMNOPQRSTUVWXYZ')123456789"
printf 'nothing to see here\n' >.githooks/.selftest-clean.txt
printf 'password = %s\n' "$DUMMY_VALUE" >.githooks/.selftest-value.txt
printf 'token = "%s"\n' "$DUMMY_TOKEN" >.githooks/.selftest-token.txt
git add -f $SCRATCH

out="$(DECKBOT_HOOK_SELFTEST_VALUES="$DUMMY_VALUE" "$HOOK" 2>&1)"
code=$?

fail=0
check() {
	# $1 = expected (yes|no), $2 = description, $3... = strings that must all be present / absent
	expect="$1"
	what="$2"
	shift 2
	found=yes
	for needle in "$@"; do
		printf '%s\n' "$out" | grep -qF -- "$needle" || found=no
	done
	if [ "$found" = "$expect" ]; then
		echo "ok    $what"
	else
		echo "FAIL  $what" >&2
		fail=1
	fi
}

[ "$code" -ne 0 ] && echo "ok    hook rejects the commit (exit code $code)" || { echo "FAIL  hook accepted the commit" >&2; fail=1; }
check yes "the dummy credential value is detected" "local secret files"
check yes "the dummy bot token is detected" "secret pattern"
check yes "the file with the dummy value is named" ".selftest-value.txt"
check yes "the file with the dummy token is named" ".selftest-token.txt"
check no "the clean file is not reported" ".selftest-clean.txt"
check no "the dummy value is never printed" "$DUMMY_VALUE"
check no "the dummy token is never printed" "$DUMMY_TOKEN"
[ ! -e "$GIT_DIR/deckbot-secret-values.tmp" ] && echo "ok    temporary pattern file removed" || { echo "FAIL  temporary pattern file left behind" >&2; fail=1; }

if [ "$fail" -eq 0 ]; then
	echo "SELFTEST PASSED"
else
	echo "SELFTEST FAILED" >&2
	echo "--- hook output ---" >&2
	printf '%s\n' "$out" >&2
fi
exit "$fail"
