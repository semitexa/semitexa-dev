#!/usr/bin/env bash
# roave/backward-compatibility-check for the package in the current directory,
# run inside the release clone's app container: the image carries the bcmath
# and intl it needs (2026-10-30), the host's PHP may not. release-bc-gate.php
# calls it per package, as `cd <package> && release-bc-check-in-clone.sh
# --from=<ref> --to=HEAD --format=json`, where <ref> is the previous tag made
# readable (readableFrom(): an unreferenced commit of the tag's tree with
# src/ as a classmap, in the package's own .git, which the container sees
# through the mount), and only for a package that had @api
# at its previous tag, so roave is installed (into var/tools/roave of the clone)
# the first time one does.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
source "$SCRIPT_DIR/common.sh"

case "$PWD/" in
    "$RELEASE_ROOT"/*) ;;
    *) echo "not inside the release clone: $PWD" >&2; exit 2 ;;
esac
inside="/var/www/html/${PWD#"$RELEASE_ROOT"/}"
tool=/var/www/html/var/tools/roave

# Exit 125 / 127 is "the checker could not be run", which the gate never
# exempts: compose and php answer 1 for these, the same as roave failing to
# read a tag.
if ! compose exec -T app true >/dev/null 2>&1; then
    echo "the release clone's app container does not answer" >&2
    exit 125
fi
if ! compose exec -T app test -x "$tool/vendor/bin/roave-backward-compatibility-check"; then
    # Composer refuses a --working-dir that does not exist yet.
    compose exec -T app mkdir -p "$tool"
    if ! compose exec -T app composer require --no-interaction --no-progress --working-dir="$tool" \
        'roave/backward-compatibility-check:^8.27' >&2; then
        echo "composer could not install roave into $tool" >&2
        exit 127
    fi
fi
if ! compose exec -T app test -x "$tool/vendor/bin/roave-backward-compatibility-check"; then
    echo "roave is not installed in $tool" >&2
    exit 127
fi

# Its exit status is the answer: 0 no break, 3 breaks, anything else not checked.
# The old tag is only read; see release-bc-gate.php on advisory blocking.
compose exec -T -e COMPOSER_POLICY_ADVISORIES_BLOCK=0 -w "$inside" app php "$tool/vendor/bin/roave-backward-compatibility-check" "$@"
