#!/usr/bin/env sh
#
# Spouštěč deploy akcí na cílovém serveru (www/deploy/runner.php) a balení vendor/.
# Nápověda: sh bin/deploy/trigger.sh -h

set -u

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
ROOT_DIR=$(cd "$SCRIPT_DIR/../.." && pwd)
TIMEOUT=600

usage() {
	cat <<'EOF'
Usage:
  sh bin/deploy/trigger.sh [options] <target> <action>
  sh bin/deploy/trigger.sh pack

Server actions (HTTP POST to www/deploy/runner.php):
  status   check connection and token, print server state (maintenance, PHP, OPcache, vendor)
  cache    clear temp/cache (except [cache] keep[] in config/deploy.ini) and reset OPcache
  before   turn maintenance mode on (site returns 503) – run before the FTP upload
  after    clear cache, reset OPcache and turn maintenance mode off – run after the upload
  vendor   extract the uploaded temp/deploy/vendor.zip and atomically replace vendor/

Local actions:
  pack     build temp/deploy/vendor.zip (composer install --no-dev) in a separate
           directory; the local vendor/ with dev dependencies stays untouched.
           Composer runs in the php container if it is running, otherwise locally.

Target:
  profile name – loads bin/deploy/<target>.env (template: production.env.example)
    URL=https://www.example.com/deploy/runner.php
    TOKEN=<first line of config/.deploy on the server>
    INSECURE=0

Options (override profile values):
  -u URL     runner URL
  -t TOKEN   token (otherwise profile or the DEPLOY_TOKEN environment variable)
  -k         skip SSL certificate verification (internal networks with a custom CA)
  -q         quiet mode, exit code only
  -h         show this help

Exit codes:
  0 OK, 1 server action failed, 2 invalid usage, 3 network / HTTP client error

Examples:
  sh bin/deploy/trigger.sh production status
  sh bin/deploy/trigger.sh -k test after
  sh bin/deploy/trigger.sh -u https://10.0.0.5/deploy/runner.php -t xxx -k cache

FTP deployment flow:
  sh bin/deploy/trigger.sh pack                 # only when dependencies changed
  sh bin/deploy/trigger.sh production before
  #   … FTP upload of the application (+ temp/deploy/vendor.zip) …
  sh bin/deploy/trigger.sh production vendor    # only when dependencies changed
  sh bin/deploy/trigger.sh production after
EOF
}

fail() {
	echo "Error: $1" >&2
	exit "${2:-2}"
}

say() {
	[ "$QUIET" = 1 ] || echo "$@"
}


# --- pack ---------------------------------------------------------------------

composer_run() {
	if command -v docker >/dev/null 2>&1 \
		&& (cd "$ROOT_DIR" && docker compose ps --status running --services 2>/dev/null) | grep -qx php; then
		(cd "$ROOT_DIR" && docker compose exec -T php composer "$@")
	elif command -v composer >/dev/null 2>&1; then
		(cd "$ROOT_DIR" && composer "$@")
	else
		fail "Composer is not available (neither the php container nor a local composer)." 1
	fi
}

pack() {
	command -v zip >/dev/null 2>&1 || fail "The zip program is missing." 1

	BUILD_REL=temp/deploy/build
	BUILD_DIR="$ROOT_DIR/$BUILD_REL"
	ZIP_FILE="$ROOT_DIR/temp/deploy/vendor.zip"

	rm -rf "$BUILD_DIR"
	mkdir -p "$BUILD_DIR" || fail "Cannot create $BUILD_REL" 1
	cp "$ROOT_DIR/composer.json" "$BUILD_DIR/"
	if [ -f "$ROOT_DIR/composer.lock" ]; then
		cp "$ROOT_DIR/composer.lock" "$BUILD_DIR/"
	else
		echo "Warning: composer.lock does not exist, dependencies will be resolved anew." >&2
	fi

	say "Installing dependencies without dev into $BUILD_REL …"
	if [ "$QUIET" = 1 ]; then
		composer_run install --working-dir="$BUILD_REL" --no-dev --optimize-autoloader --no-interaction --no-progress --quiet \
			|| fail "composer install failed." 1
	else
		composer_run install --working-dir="$BUILD_REL" --no-dev --optimize-autoloader --no-interaction --no-progress \
			|| fail "composer install failed." 1
	fi

	rm -f "$ZIP_FILE"
	(cd "$BUILD_DIR" && zip -rqX "$ZIP_FILE" vendor) || fail "Creating the archive failed." 1
	rm -rf "$BUILD_DIR"

	say "Done: temp/deploy/vendor.zip ($(du -h "$ZIP_FILE" | cut -f1))"
	say "Upload it via FTP to temp/deploy/vendor.zip and run the vendor action."
}


# --- požadavek na runner ------------------------------------------------------

request() {
	if command -v curl >/dev/null 2>&1; then
		set -- -sS -X POST --max-time "$TIMEOUT" \
			-H "X-Deploy-Token: $TOKEN" --data "action=$ACTION"
		[ "$INSECURE" = 1 ] && set -- "$@" --insecure
		curl "$@" "$URL"
	elif command -v wget >/dev/null 2>&1; then
		set -- -q -O - --content-on-error --tries=1 --timeout="$TIMEOUT" \
			--header="X-Deploy-Token: $TOKEN" --post-data="action=$ACTION"
		[ "$INSECURE" = 1 ] && set -- "$@" --no-check-certificate
		wget "$@" "$URL"
	else
		fail "Neither curl nor wget is available." 3
	fi
}


# --- argumenty ----------------------------------------------------------------

OPT_URL=
OPT_TOKEN=
OPT_INSECURE=
QUIET=0

while getopts "u:t:kqh" opt; do
	case "$opt" in
		u) OPT_URL=$OPTARG ;;
		t) OPT_TOKEN=$OPTARG ;;
		k) OPT_INSECURE=1 ;;
		q) QUIET=1 ;;
		h) usage; exit 0 ;;
		*) usage >&2; exit 2 ;;
	esac
done
shift $((OPTIND - 1))

if [ "${1:-}" = pack ] && [ $# -eq 1 ]; then
	pack
	exit 0
fi

[ $# -eq 2 ] || { usage >&2; exit 2; }
TARGET=$1
ACTION=$2

case "$ACTION" in
	status|cache|before|after|vendor) ;;
	*) fail "Unknown action '$ACTION' (status, cache, before, after, vendor, pack)." ;;
esac

URL=
TOKEN=${DEPLOY_TOKEN:-}
INSECURE=0
PROFILE="$SCRIPT_DIR/$TARGET.env"
if [ -f "$PROFILE" ]; then
	# shellcheck disable=SC1090
	. "$PROFILE"
elif [ -z "$OPT_URL" ]; then
	fail "Profile bin/deploy/$TARGET.env does not exist (template: bin/deploy/production.env.example), or pass -u and -t."
fi

[ -n "$OPT_URL" ] && URL=$OPT_URL
[ -n "$OPT_TOKEN" ] && TOKEN=$OPT_TOKEN
[ -n "$OPT_INSECURE" ] && INSECURE=$OPT_INSECURE

[ -n "$URL" ] || fail "Runner URL is missing."
[ -n "$TOKEN" ] || fail "Token is missing."

say "→ $TARGET: $ACTION ($URL)"
BODY=$(request)
RC=$?

if [ -z "$BODY" ]; then
	fail "No response from the server (client exit code $RC). Custom certificate? Try -k." 3
fi

say "$BODY"
if printf '%s' "$BODY" | grep -Eq '"ok": ?true'; then
	exit 0
fi
exit 1
