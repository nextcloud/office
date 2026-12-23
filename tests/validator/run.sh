#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Runs Microsoft's WOPI validator against a running Nextcloud with this app enabled,
# then compares the result with known-failures.txt. Use an instance without an editor
# server: setup.php turns editing on there with a placeholder wopi_url, and leaves it so.
# For the run, the app in office_validator/ is installed on that Nextcloud; it adds
# DeleteFile, so use a test instance only.
# Needs Docker. Same environment as tests/run-integration.sh:
#   OFFICE_IT_CONTAINER   run against the Nextcloud in this container instead of
#                         this host
#   OFFICE_APP_DIR        the app inside that container
#                         (default /var/www/html/apps-extra/office)
#   OFFICE_TEST_BASE_URL  the URL the server answers on (default http://localhost)
#   NEXTCLOUD_ROOT        the server checkout (default /var/www/html)
# Extra arguments go to the validator, e.g. -g Locks or -n <test name>.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."

base_url="${OFFICE_TEST_BASE_URL:-http://localhost}"
image=office-wopi-validator
# Tests passing today. A test whose feature CheckFileInfo stops advertising is skipped,
# not failed, so this catches that. Raise it when more tests pass. The PutRelativeFile and
# rename groups run only because office_validator/ adds DeleteFile, which office doesn't
# offer. None of the counted tests is a test of DeleteFile: they use it to set up or clean up,
# and the group that tests it needs containers, so it is skipped.
min_passed=53

app_php() {
	if [ -z "${OFFICE_IT_CONTAINER:-}" ]; then
		php "$@"
		return
	fi
	docker exec -i -u www-data -w "${OFFICE_APP_DIR:-/var/www/html/apps-extra/office}" \
		-e "OFFICE_TEST_BASE_URL=$base_url" -e "NEXTCLOUD_ROOT=${NEXTCLOUD_ROOT:-/var/www/html}" \
		"$OFFICE_IT_CONTAINER" php "$@"
}

docker build -q -t "$image" tests/validator >/dev/null

# The test-only app that adds DeleteFile. It is removed on exit; a killed run skips that, so a
# copy left behind is removed first. Anything else under its name is left alone.
stand_in=office_validator
stand_in_marker=.copied-by-office-validator-run
server_root="${NEXTCLOUD_ROOT:-/var/www/html}"
# No bare `return` here: in the EXIT trap, bash 5 gives it the status the script is exiting
# with, not the command's.
on_server() {
	if [ -z "${OFFICE_IT_CONTAINER:-}" ]; then
		"$@"
	else
		docker exec -i -u www-data "$OFFICE_IT_CONTAINER" "$@"
	fi
}
remove_stand_in() {
	on_server test -e "$server_root/apps/$stand_in" || return 0
	# Empty: a run stopped between making the folder and marking it.
	on_server rmdir "$server_root/apps/$stand_in" 2>/dev/null && return 0
	if ! on_server test -f "$server_root/apps/$stand_in/$stand_in_marker"; then
		echo "$server_root/apps/$stand_in exists and isn't this script's copy. Remove it first." >&2
		return 1
	fi
	on_server php "$server_root/occ" app:disable "$stand_in" >/dev/null || true
	on_server rm -rf "$server_root/apps/$stand_in"
}
remove_stand_in
# Refused here, a server with an editor never gets DeleteFile.
app_php tests/validator/setup.php --check
trap remove_stand_in EXIT
on_server mkdir "$server_root/apps/$stand_in"
on_server touch "$server_root/apps/$stand_in/$stand_in_marker"
tar -C "tests/validator/$stand_in" -cf - . | on_server tar -C "$server_root/apps/$stand_in" -xf -
on_server php "$server_root/occ" app:enable --force "$stand_in" >/dev/null

file_and_keys="$(app_php tests/validator/setup.php)"
read -r file_id token proof_key old_proof_key <<<"$file_and_keys"
# The end of the file's WOPI address, as the editor is given it.
instance_id="$(on_server php "$server_root/occ" config:system:get instanceid)"
wopi_url="$base_url/index.php/apps/office/wopi/files/${file_id}_$instance_id"

# A server still on its old app config lets every request through unchecked, and the run would
# pass. One unsigned request shows that the test proof keys are in force.
status="$(on_server curl -s -o /dev/null -w '%{http_code}' "$wopi_url?access_token=$token" || true)"
if [ "$status" != 500 ]; then
	echo "An unsigned WOPI request got $status instead of 500: the test proof keys aren't checked. See the Nextcloud log." >&2
	exit 1
fi

# The validator reaches the server as the tests do: on this host, or inside the container.
network=host
if [ -n "${OFFICE_IT_CONTAINER:-}" ]; then
	network="container:$OFFICE_IT_CONTAINER"
fi

# Exits non-zero on any failure or skip; known-failures.txt decides instead.
# The keys go by name, so they aren't on the command line.
output="$(VALIDATOR_PROOF_KEY="$proof_key" VALIDATOR_OLD_PROOF_KEY="$old_proof_key" \
	docker run --rm --memory 512m --network "$network" \
	-e VALIDATOR_PROOF_KEY -e VALIDATOR_OLD_PROOF_KEY "$image" \
	-w "$wopi_url" -t "$token" -l 0 "$@" || true)"
echo "$output"
echo

# A partial run (-g, -n) has nothing to compare against.
if [ $# -gt 0 ]; then
	exit 0
fi
app_php tests/validator/compare.php tests/validator/known-failures.txt "$min_passed" <<<"$output"
