#!/usr/bin/env sh
#
# Porovná strukturu databáze cíle (produkce, test) s lokální databází nebo s jiným cílem.
# Obě strany vypíše www/deploy/runner.php (akce schema): lokálně z příkazové řádky, na cíli přes HTTP.
# Nápověda: sh bin/deploy/db-checker.sh -h

set -u

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
. "$SCRIPT_DIR/common.sh"

usage() {
	cat <<'EOF'
Usage:
  sh bin/deploy/db-checker.sh [options] <target> [<reference>]

Compares the database structure of <target> against <reference> (default: the local database)
and reports where they differ. "local" refers to the local database, any other name to a profile
bin/deploy/<name>.env (URL, TOKEN, INSECURE), the same as for trigger.sh.

Compared by default: tables, columns (type, null, default, auto increment), primary keys,
indexes, foreign keys (incl. on delete / on update), views and triggers (existence only).
Tables listed in config/deploy.ini [db] ignore[] are skipped.

Options:
  --strict         also compare collations, engines, column order and comments
  --ignore-names   compare indexes and foreign keys by definition only, ignore their names
  --dump           print the normalized schema of <target> instead of comparing
  -u URL           runner URL of <target> (overrides its profile)
  -t TOKEN         token of <target> (overrides its profile)
  -k               skip SSL certificate verification (internal networks with a custom CA)
  -q               quiet mode, exit code only
  -h, --help       show this help

Exit codes:
  0 structures match, 1 differences found, 2 invalid usage,
  3 schema could not be read (network, runner error, different database platforms)

Examples:
  sh bin/deploy/db-checker.sh production
  sh bin/deploy/db-checker.sh -k test
  sh bin/deploy/db-checker.sh --ignore-names production test
  sh bin/deploy/db-checker.sh --dump production > production-schema.txt
EOF
}


# fetch_schema <název> <soubor> – uloží normalizovaný výpis strany do souboru
fetch_schema() {
	if [ "$1" = local ]; then
		php_run www/deploy/runner.php schema > "$2" 2> "$WORK/error"
		_fs_rc=$?
		_fs_hint="local runner exit code $_fs_rc"
	else
		if [ "$1" = "$TARGET" ]; then
			load_profile "$1" "$OPT_URL" "$OPT_TOKEN" "$OPT_INSECURE"
		else
			load_profile "$1" "" "" "$OPT_INSECURE"
		fi

		runner_request schema > "$2" 2> "$WORK/error"
		_fs_rc=$?
		_fs_hint="client exit code $_fs_rc"
	fi

	if ! head -n 1 "$2" | grep -qx '# schema 1'; then
		[ "$QUIET" = 1 ] || { cat "$WORK/error" "$2" >&2; }
		fail "Cannot read the database schema of '$1' ($_fs_hint)." 3
	fi
}

platform_of() {
	sed -n 's/^# platform //p' "$1" | head -n 1
}

# MariaDB a MySQL jsou jedna rodina (výpis je sjednocený), PostgreSQL druhá
family_of() {
	case "$1" in
		mariadb\ *|mysql\ *) echo mysql ;;
		*) echo "${1%% *}" ;;
	esac
}


# --- argumenty ----------------------------------------------------------------

OPT_URL=
OPT_TOKEN=
OPT_INSECURE=
STRICT=0
IGNORE_NAMES=0
DUMP=0

while [ $# -gt 0 ]; do
	case "$1" in
		--strict) STRICT=1 ;;
		--ignore-names) IGNORE_NAMES=1 ;;
		--dump) DUMP=1 ;;
		-k) OPT_INSECURE=1 ;;
		-q) QUIET=1 ;;
		-u|-t)
			[ $# -ge 2 ] || fail "$1 requires a value."
			[ "$1" = -u ] && OPT_URL=$2 || OPT_TOKEN=$2
			shift
			;;
		-h|--help) usage; exit 0 ;;
		--) shift; break ;;
		-*) echo "Error: unknown option '$1'." >&2; usage >&2; exit 2 ;;
		*) break ;;
	esac
	shift
done

[ $# -ge 1 ] && [ $# -le 2 ] || { usage >&2; exit 2; }
TARGET=$1
REFERENCE=${2:-local}
[ "$DUMP" = 1 ] && [ $# -eq 2 ] && fail "--dump takes a single target."
[ "$TARGET" = "$REFERENCE" ] && fail "Target and reference are the same ('$TARGET')."

WORK=$(mktemp -d "${TMPDIR:-/tmp}/db-checker.XXXXXX") || fail "Cannot create a temporary directory." 3
trap 'rm -rf "$WORK"' EXIT
trap 'exit 130' INT TERM


# --- výpis --------------------------------------------------------------------

if [ "$DUMP" = 1 ]; then
	fetch_schema "$TARGET" "$WORK/target"
	cat "$WORK/target"
	exit 0
fi


# --- porovnání ----------------------------------------------------------------

fetch_schema "$REFERENCE" "$WORK/reference"
fetch_schema "$TARGET" "$WORK/target"

REFERENCE_PLATFORM=$(platform_of "$WORK/reference")
TARGET_PLATFORM=$(platform_of "$WORK/target")
if [ "$(family_of "$REFERENCE_PLATFORM")" != "$(family_of "$TARGET_PLATFORM")" ]; then
	fail "Cannot compare different database platforms: $REFERENCE ($REFERENCE_PLATFORM) vs. $TARGET ($TARGET_PLATFORM)." 3
fi

say "Comparing $TARGET ($TARGET_PLATFORM) with $REFERENCE ($REFERENCE_PLATFORM) …"

# Řádek výpisu: <druh>\t<objekt>\t<definice>. Výstup: tabulka, druh, popis, stav, hodnota reference, hodnota cíle.
awk -F '\t' -v ref="$WORK/reference" -v strict="$STRICT" -v ignoreNames="$IGNORE_NAMES" '
	/^#/ || NF == 0 { next }
	{
		side = (FILENAME == ref) ? "r" : "t"
		kind = $1; object = $2; def = (NF >= 3) ? $3 : ""
		if (!strict && (kind == "collation" || kind == "engine" || kind == "position" || kind == "comment")) {
			next
		}

		if (ignoreNames && (kind == "index" || kind == "fk")) {
			dot = index(object, ".")
			if (dot) object = substr(object, 1, dot - 1)
			key = kind "\t" object "\t" def
			count[side, key]++
			value[side, key] = count[side, key] "x"
		} else {
			key = kind "\t" object
			value[side, key] = def
		}

		present[side, key] = 1
		keys[key] = 1
	}
	END {
		for (key in keys) {
			split(key, part, "\t")
			kind = part[1]; object = part[2]
			table = object
			dot = index(object, ".")
			if (dot) table = substr(object, 1, dot - 1)
			label = kind " " object (part[3] != "" ? " " part[3] : "")

			inReference = (("r", key) in present)
			inTarget = (("t", key) in present)
			if (inReference && !inTarget) {
				status = "missing"
			} else if (!inReference && inTarget) {
				status = "extra"
			} else if (value["r", key] != value["t", key]) {
				status = "differs"
			} else {
				continue
			}

			print table "\t" kind "\t" label "\t" status "\t" value["r", key] "\t" value["t", key]
		}
	}
' "$WORK/reference" "$WORK/target" | LC_ALL=C sort -t "$(printf '\t')" -k1,1 -k2,2 -k3,3 > "$WORK/diff"

DIFFERENCES=$(wc -l < "$WORK/diff" | tr -d ' ')
if [ "$DIFFERENCES" -eq 0 ]; then
	say "Structures match."
	exit 0
fi

if [ "$QUIET" != 1 ]; then
	echo
	awk -F '\t' -v refName="$REFERENCE" -v targetName="$TARGET" '
		function pad(text, width) {
			while (length(text) < width) text = text " "
			return text
		}
		BEGIN {
			width = (length(refName) > length(targetName) ? length(refName) : length(targetName)) + 2
		}
		{
			if ($1 != table) {
				if (NR > 1) print ""
				table = $1
				print table
			}

			if ($4 == "missing" || $4 == "extra") {
				status = ($4 == "missing" ? "missing on " : "only on ") targetName
				if (length($3) > 44) {
					print "  ✗ " $3
					print "      " status
				} else {
					print "  ✗ " pad($3, 44) " " status
				}
			} else {
				print "  ✗ " $3
				print "      " pad(refName ":", width) ($5 != "" ? $5 : "(empty)")
				print "      " pad(targetName ":", width) ($6 != "" ? $6 : "(empty)")
			}
		}
	' "$WORK/diff"
	echo
	echo "$DIFFERENCES difference(s) found."
fi

exit 1
