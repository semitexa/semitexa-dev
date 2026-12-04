#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
source "$SCRIPT_DIR/common.sh"

CURRENT_STAGE="session-initialization"
init_release_session

run_stage() {
    local stage="$1"
    shift

    local log_file="$RELEASE_STATE_DIR/${stage}.log"
    CURRENT_STAGE="$stage"
    : >"$log_file"

    # A pipeline, not > >(tee …): process substitution runs on its own, so the
    # stage could return while tee still held its last lines, and the next
    # reader of the log (upgrade-notes-removed, the failure tail below) saw a
    # partial file (review, semitexa-dev#267). pipefail keeps the command's status.
    if ! "$@" 2>&1 | tee "$log_file"; then
        local failure_output
        failure_output="$(tail -n 120 "$log_file")"
        if [ -n "$failure_output" ]; then
            fail "Stage '${stage}' failed. Recent output:
${failure_output}"
        fi
        fail "Stage '${stage}' failed without captured output."
    fi
}

# THE CHEAP GATES REPORT TOGETHER, NOT ONE PER RUN.
#
# Every stage used to abort the whole preflight, so N independent problems cost
# N runs. Measured 2026-09-19: five unrelated blockers -- an undeclared floor, a
# stale version, three packages whose sweeps were never pushed, and a phpstan
# ceiling -- took SEVEN preflight runs at ~12 minutes each, because each run
# revealed exactly one of them.
#
# The structural gates below are read-only, take seconds, and do not depend on
# each other's outcome. So they run as a group: every failure is collected and
# printed together, and the preflight stops once. The expensive stages after
# them (containers, phpunit, playwright) still stop at the first failure, where
# one-at-a-time is the right trade.
SOFT_FAILURES=()

run_soft_stage() {
    local stage="$1"
    shift

    local log_file="$RELEASE_STATE_DIR/${stage}.log"
    CURRENT_STAGE="$stage"
    : >"$log_file"

    # A pipeline, not > >(tee …): process substitution runs on its own, so the
    # stage could return while tee still held its last lines, and the next
    # reader of the log (upgrade-notes-removed, the failure tail below) saw a
    # partial file (review, semitexa-dev#267). pipefail keeps the command's status.
    if ! "$@" 2>&1 | tee "$log_file"; then
        local failure_output
        failure_output="$(tail -n 40 "$log_file")"
        SOFT_FAILURES+=("${stage}
${failure_output}")
        warn "Stage '${stage}' failed — continuing to collect the rest."
        return 0
    fi
}

report_soft_failures() {
    [ "${#SOFT_FAILURES[@]}" -eq 0 ] && return 0

    local names=() entry
    for entry in "${SOFT_FAILURES[@]}"; do
        names+=("${entry%%$'\n'*}")
    done

    printf '\n\033[1;31m%s structural gate(s) failed — all of them, not just the first:\033[0m\n' "${#SOFT_FAILURES[@]}" >&2
    for entry in "${SOFT_FAILURES[@]}"; do
        printf '\n\033[1m--- %s ---\033[0m\n' "${entry%%$'\n'*}" >&2
        printf '%s\n' "${entry#*$'\n'}" >&2
    done

    CURRENT_STAGE="$(printf '%s, ' "${names[@]}")"
    CURRENT_STAGE="${CURRENT_STAGE%, }"
    fail "Structural gates failed: ${CURRENT_STAGE}. Fix them together and re-run once."
}

on_exit() {
    local status=$?
    # A second INT or TERM while this handler runs must not end it before the
    # restore, and the traps below would turn one into an exit. ':' rather than
    # '': an ignored signal is inherited, and a hung server:start could no
    # longer be stopped with Ctrl-C.
    trap : INT TERM
    if [ "$status" -ne 0 ]; then
        # Not fatal: under set -e a report that cannot be written (a full disk)
        # would end this handler before the dev stack is restored (review, dev#296).
        # In a subshell too: the report loads the release session, and with no
        # session.env that calls fail, which exits. An exit here ends the handler
        # before the restore below, and || does not catch an exit.
        ( write_failure_report "$CURRENT_STAGE" "$(report_failure_reason)" ) || warn "Could not write the failure report"
        printf '\nRELEASE READINESS: FAIL\n'
        # No finalize follows a failed preflight, and finalize is what starts the
        # dev stack the stop stage took down (the two share host ports). A failed
        # run left the workspace without its app until someone ran server:start
        # (20.11). The script does nothing when dev was not running.
        "$SCRIPT_DIR/release-restore-dev.sh" || warn "Could not restart the dev stack: run bin/semitexa server:start in the workspace"
    fi
    # The run's own status, whatever the handler met on the way.
    exit "$status"
}

trap on_exit EXIT
# A signal becomes an exit with its conventional status, so the handler above
# sees a failure and restores the dev stack. Left alone, SIGTERM ran the handler
# with status 0, so nothing was restored, and a SIGINT sent to this shell alone
# let the run carry on. A trap waits for the command in the foreground to end,
# so a TERM sent to the preflight alone takes effect when the running stage
# ends, which can take minutes for phpunit or playwright.
trap 'exit 130' INT
trap 'exit 143' TERM

run_stage "sync-masters" "$SCRIPT_DIR/release-sync-masters.sh"
# FIRST of the structural gates, because it is the only one that can explain the
# others. Every gate after this reads origin or the clone; a commit that never
# left the authoring workspace is invisible to all of them, and a registry that
# describes such code reads as a regression in whatever package it measures.
run_soft_stage "workspace-is-pushed" "$SCRIPT_DIR/release-workspace-is-pushed.sh"
# sync-root-tests removed: the root semitexa.dev/tests/ release-smoke suite was
# superseded by the module/package-level tests/E2E convention, which the release
# clone's playwright.config testMatch ('packages/*/tests/E2E/**',
# 'src/modules/*/tests/E2E/**') runs directly in the automated-checks stage. The
# old root tests/ dir is gone and was never in testMatch, so this stage synced
# files that never ran.
# Constraint FORMS plus the question that matters: does the release a package
# floored actually contain what that package uses. Two kinds of "uses" are
# checked — a PHP class, named by an import or written out in full, and a Twig
# function the dependency registers, which a template reaches with no import
# and no class name anywhere.
#
# STILL INVISIBLE, and named here rather than discovered during a release: a
# Twig VARIABLE a provider binds into the render context, and a template
# NAMESPACE a consumer extends. Neither has a registration site to compare a
# tagged release against, so neither is checkable the way a class or a function
# is. A floor for one of those is still found by a person.
run_soft_stage "check-internal-constraints" php "$SCRIPT_DIR/release-check-internal-constraints.php"
# A floor declared but not dated. An author writes WHICH dependency needs one —
# extra.semitexa.floors: {"semitexa/core": "next"} — and the release writes the
# version, because until the tag exists the date is a guess and a guess goes
# stale the moment a release slips. MEASURED 2026-09-16: os floored prompt at
# the day the author expected, review ran a day past it, and preflight died on
# "that tag is not in semitexa-prompt". This stage reports every declaration still
# undated. It is a report, not the step: finalize dates them — bump-packages.php commits
# each floor on develop, fast-forwards master and pushes both before the first tag, and
# refuses to tag a tree that still says `next`.
run_soft_stage "floors-are-dated" php "$SCRIPT_DIR/release-resolve-floors.php" --check
# Not a gate — a question, printed where the operator is already reading. The
# constraint check above compares CLASS declarations, so a new public METHOD on
# a class that shipped months ago is invisible to it: ssr called
# Request::getServedPath() on 2026-09-18 while its floor named a core that had
# no such method, and only a person remembering stood in the way.
run_soft_stage "new-public-api" php "$SCRIPT_DIR/release-new-public-api.php"
# What this release deprecated, as upgrade notes beside the release report. The
# stability contract promises a deprecated @api part 90 days of warning, and a
# @deprecated tag in a vendor file warns only whoever opens that file.
run_soft_stage "upgrade-notes" php "$SCRIPT_DIR/release-upgrade-notes.php" --version="$RELEASE_VERSION" --write="$REPORT_DIR/UPGRADE-${RELEASE_VERSION}.md"
# The settings and doctor checks this release newly requires, appended to the
# same notes; a newly named setting that its package's CHANGELOG does not
# mention stops the cut. On 2026-11-20 a consumer's prod returned 500 for a
# missing APP_SECRET that no CHANGELOG had named for three weeks
# (tk-new-required-setting-reaches-prod-silently).
run_soft_stage "required-settings" php "$SCRIPT_DIR/release-required-settings.php" --version="$RELEASE_VERSION" --write="$REPORT_DIR/UPGRADE-${RELEASE_VERSION}.md"
# The shipped capability index is generated in the monorepo and travels inside
# semitexa/dev. Without this stage a package that gained a capability could be
# released while the index still described the previous shape — and an index
# that has silently rotted teaches a confidently shrinking subset of the
# framework, which is worse than shipping none at all.
run_soft_stage "capability-index-freshness" "$SCRIPT_DIR/release-capability-index-check.sh"
# semitexa/installer's own scaffold manifest, which update reads from vendor/ from
# step 2 of one source for bin/semitexa: it describes scaffold/ in a form every
# released update reads, and keeps every hash of the installer's last tag.
run_soft_stage "installer-manifest-fresh" "$SCRIPT_DIR/release-installer-manifest-check.sh"
# Every package requires what it loads (tk-lint-dependencies-gate): an edge
# nobody declared works only while ultimate installs everything together.
run_soft_stage "dependencies-declared" "$SCRIPT_DIR/release-dependencies-check.sh"
# The sites that run on the framework boot on what we are about to ship. The
# private semitexa.com packages were outside every gate until 2026-10-08, when a
# feed the new core refused kept the host's auto-deploy rolling back for three days.
run_soft_stage "downstream-discovery" "$SCRIPT_DIR/release-downstream-discovery.sh"
# Refresh the clone's application code before the containers come up. The package
# tree is pulled every release, but src/ was not — so a package change needing a
# matching consumer-side change was smoke-tested against frozen app code. That is
# how a stale test double survived a release and failed the NEXT preflight instead
# of its own. --code-only leaves the clone's .env and composer.json alone.
# Everything above is cheap and independent; stop here with the full list
# rather than spending twelve minutes to reveal the next one.
report_soft_failures

run_stage "sync-release-code" "$SCRIPT_DIR/release-sync-root.sh" --code-only
# ...and its infrastructure, which no stage refreshed until now. The clone had
# drifted far enough that its checks were not measuring what we ship: no node, so
# RenderParityTest SKIPPED and a green preflight said nothing about parity; no
# imagemagick webp delegate while a WebP image pipeline was being released. A
# gate that cannot run is worse than a gate that is missing, because the summary
# line looks the same.
run_stage "sync-clone-infra" "$SCRIPT_DIR/release-sync-clone-infra.sh"
run_stage "stop-semitexa-containers" "$SCRIPT_DIR/release-stop-semitexa.sh"
run_stage "start-release-clone" "$SCRIPT_DIR/release-start-rls.sh"
run_stage "sync-release-schema" "$SCRIPT_DIR/release-orm-sync.sh"
# The stability contract: a break on what a package marked @api at its previous
# tag stops the cut, unless that part was deprecated 90 days before. roave runs
# in the clone's app container (it needs bcmath and intl); a package with no
# @api at its tag is not checked, so the stage costs nothing until one marks it.
run_stage "bc-gate" env SEMITEXA_BC_CHECK="$SCRIPT_DIR/release-bc-check-in-clone.sh" php "$SCRIPT_DIR/release-bc-gate.php" --version="$RELEASE_VERSION"
# The notes again, now with what the gate allowed: an @api part removed after
# its 90-day deprecation is the one change a user must act on (tk-stab-upgrade-notes).
run_stage "upgrade-notes-removed" php "$SCRIPT_DIR/release-upgrade-notes.php" --version="$RELEASE_VERSION" --write="$REPORT_DIR/UPGRADE-${RELEASE_VERSION}.md" --removed="$RELEASE_STATE_DIR/bc-gate.log"
# upgrade-notes-removed rewrote the file: the two sections go back under it.
run_stage "required-settings-notes" php "$SCRIPT_DIR/release-required-settings.php" --version="$RELEASE_VERSION" --write="$REPORT_DIR/UPGRADE-${RELEASE_VERSION}.md"
# A release run must not accept a skipped check. With this set, a missing node
# fails RenderParityTest instead of skipping it, so the clone can never again
# report parity it did not measure. docker-compose.test.yml passes it through to
# the phpunit service; unset (an ordinary local run) keeps the skip.
export SEMITEXA_PARITY_REQUIRED=1
run_stage "automated-checks" "$SCRIPT_DIR/release-auto-checks.sh"
CURRENT_STAGE="preflight-complete"

write_pending_report

if [ -s "$RELEASE_DIVERGENCE_FILE" ]; then
    printf '\n\033[1;33m⚠ develop is ahead of master for some packages:\033[0m\n'
    while IFS="$(printf '\t')" read -r name ahead develop_sha master_sha; do
        [ -n "$name" ] || continue
        printf '  %s: develop @ %s is %s commit(s) ahead of master @ %s\n' \
            "$name" "$develop_sha" "$ahead" "$master_sha"
    done <"$RELEASE_DIVERGENCE_FILE"
    printf '  Merge develop→master (GitHub PR or /review-prep) before finalize, or finalize will be a no-op for these packages.\n'
fi

printf '\nRELEASE READINESS: PASS\n'
