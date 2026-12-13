#!/usr/bin/env sh
#
# Zapíše verzi aplikace z gitu do souboru `version` v kořeni projektu (mimo git).
# Formát: "<git describe --tags> | <datum posledního commitu>", čte ho App\Core\Version.
# Nápověda: sh bin/deploy/git-version.sh -h

set -u

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
ROOT_DIR=$(cd "$SCRIPT_DIR/../.." && pwd)
GIT_DIR=$ROOT_DIR

usage() {
	cat <<'EOF'
Usage:
  sh bin/deploy/git-version.sh [--dir <path>]

Writes "<version> | <last commit date>" into the `version` file in the project root.
The version comes from `git describe --tags` ("dev-master" when there is no tag).

Options:
  -d, --dir <path>   directory of the git repository (default: project root),
                     for servers where the git checkout lives outside the application
  -h, --help         show this help

Examples:
  sh bin/deploy/git-version.sh
  sh bin/deploy/git-version.sh --dir /git/directory/to/project
EOF
}

while [ $# -gt 0 ]; do
	case "$1" in
		-d|--dir)
			[ $# -ge 2 ] || { echo "Error: $1 requires a path." >&2; exit 2; }
			GIT_DIR=$2
			shift 2
			;;
		--dir=*)
			GIT_DIR=${1#--dir=}
			shift
			;;
		-h|--help)
			usage
			exit 0
			;;
		*)
			echo "Error: unknown argument '$1'." >&2
			usage >&2
			exit 2
			;;
	esac
done

if ! git -C "$GIT_DIR" rev-parse --git-dir >/dev/null 2>&1; then
	echo "Error: '$GIT_DIR' is not a git repository." >&2
	exit 1
fi

version=$(git -C "$GIT_DIR" describe --tags 2>/dev/null)
timestamp=$(git -C "$GIT_DIR" log -1 --pretty='%cd' --date=format:'%Y/%m/%d %H:%M:%S')

if [ -z "$version" ]; then
	version="dev-master"
fi

echo "${version} | ${timestamp}" > "$ROOT_DIR/version"
echo "Version written to $ROOT_DIR/version: ${version} | ${timestamp}"
