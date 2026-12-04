#!/usr/bin/env bash
# Fail the release when a package loads another package's class without
# requiring it, or semitexa/core loads any other package's class
# (tk-lint-dependencies-gate). Such an edge works while every package is
# installed together, as ultimate installs them, and breaks the first install
# that takes the package alone. ai:verify runs the same lint on the packages a
# change touches; this runs it on all of them, in the monorepo where every
# package is on disk. Today's cases are a baseline that only shrinks.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
source "$SCRIPT_DIR/common.sh"

cd "$DEV_ROOT"

if bin/semitexa lint:dependencies; then
    exit 0
fi

cat >&2 <<'MSG'

A package loads another package's class without requiring it. Require that
package, or guard the load with class_exists() and list it under suggest.
In semitexa/core, put a contract in core that the other package implements.

MSG
exit 1
