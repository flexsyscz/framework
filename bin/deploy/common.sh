# Sdílené funkce skriptů v bin/deploy/ – nespouští se samostatně, načítá se přes:
#   SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
#   . "$SCRIPT_DIR/common.sh"
#
# Nastaví ROOT_DIR, QUIET (0) a TIMEOUT (600 s), pokud už nejsou nastavené.
# Hlášky jsou anglicky (skripty nepoužívají překlady).

ROOT_DIR=$(cd "$SCRIPT_DIR/../.." && pwd)
TIMEOUT=${TIMEOUT:-600}
QUIET=${QUIET:-0}

fail() {
	echo "Error: $1" >&2
	exit "${2:-2}"
}

say() {
	[ "$QUIET" = 1 ] || echo "$@"
}


# load_profile <cíl> [url] [token] [insecure]
# Načte bin/deploy/<cíl>.env a nastaví URL, TOKEN, INSECURE. Neprázdné argumenty mají přednost,
# token lze zadat i proměnnou prostředí DEPLOY_TOKEN.
load_profile() {
	_lp_target=$1
	_lp_url=${2:-}
	_lp_token=${3:-}
	_lp_insecure=${4:-}

	URL=
	TOKEN=
	INSECURE=0
	_lp_profile="$SCRIPT_DIR/$_lp_target.env"
	if [ -f "$_lp_profile" ]; then
		# shellcheck disable=SC1090
		. "$_lp_profile"
	elif [ -z "$_lp_url" ]; then
		fail "Profile bin/deploy/$_lp_target.env does not exist (template: bin/deploy/production.env.example), or pass -u and -t."
	fi

	[ -z "$TOKEN" ] && TOKEN=${DEPLOY_TOKEN:-}
	[ -n "$_lp_url" ] && URL=$_lp_url
	[ -n "$_lp_token" ] && TOKEN=$_lp_token
	[ -n "$_lp_insecure" ] && INSECURE=$_lp_insecure

	[ -n "$URL" ] || fail "Runner URL is missing for target '$_lp_target'."
	[ -n "$TOKEN" ] || fail "Token is missing for target '$_lp_target'."
	return 0
}


# runner_request <akce> – POST na $URL s tokenem $TOKEN, vypíše tělo odpovědi.
# Návratový kód je kód HTTP klienta (curl/wget).
runner_request() {
	if command -v curl >/dev/null 2>&1; then
		set -- -sS -X POST --max-time "$TIMEOUT" \
			-H "X-Deploy-Token: $TOKEN" --data "action=$1"
		[ "$INSECURE" = 1 ] && set -- "$@" --insecure
		curl "$@" "$URL"
	elif command -v wget >/dev/null 2>&1; then
		set -- -q -O - --content-on-error --tries=1 --timeout="$TIMEOUT" \
			--header="X-Deploy-Token: $TOKEN" --post-data="action=$1"
		[ "$INSECURE" = 1 ] && set -- "$@" --no-check-certificate
		wget "$@" "$URL"
	else
		fail "Neither curl nor wget is available." 3
	fi
}


# Běží kontejner php z compose.yaml?
php_container_running() {
	command -v docker >/dev/null 2>&1 \
		&& (cd "$ROOT_DIR" && docker compose ps --status running --services 2>/dev/null) | grep -qx php
}


# php_run <argumenty…> – PHP v kontejneru php, pokud běží, jinak lokální; cesty relativně ke kořeni projektu.
php_run() {
	if php_container_running; then
		(cd "$ROOT_DIR" && docker compose exec -T php php "$@")
	elif command -v php >/dev/null 2>&1; then
		(cd "$ROOT_DIR" && php "$@")
	else
		fail "PHP is not available (neither the php container nor a local php)." 3
	fi
}


# composer_run <argumenty…> – Composer v kontejneru php, pokud běží, jinak lokální.
composer_run() {
	if php_container_running; then
		(cd "$ROOT_DIR" && docker compose exec -T php composer "$@")
	elif command -v composer >/dev/null 2>&1; then
		(cd "$ROOT_DIR" && composer "$@")
	else
		fail "Composer is not available (neither the php container nor a local composer)." 1
	fi
}
