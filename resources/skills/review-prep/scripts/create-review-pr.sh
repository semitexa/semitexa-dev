#!/usr/bin/env bash
set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo=""
checks_file=""
base_branch=""
title=""
body_source=""
allow_private_evidence=0
allow_over_limit=0

while [ "$#" -gt 0 ]; do
    case "$1" in
        --checks-file)
            checks_file="${2:-}"
            shift 2
            ;;
        --base)
            base_branch="${2:-}"
            shift 2
            ;;
        --title)
            title="${2:-}"
            shift 2
            ;;
        --body-file)
            body_source="${2:-}"
            shift 2
            ;;
        --allow-over-limit)
            # A review answer that needs a PR in another repository, said in the PR.
            allow_over_limit=1
            shift
            ;;
        --allow-private-evidence)
            # Only when the operator said so for THIS description.
            allow_private_evidence=1
            shift
            ;;
        *)
            if [ -z "$repo" ]; then
                repo="$1"
            else
                printf 'Unexpected argument: %s\n' "$1" >&2
                exit 1
            fi
            shift
            ;;
    esac
done

[ -n "$repo" ] || { printf 'Usage: %s /absolute/path/to/repo [--checks-file /tmp/file] [--base branch] [--title title] [--body-file /tmp/body.md] [--allow-private-evidence] [--allow-over-limit]\n' "$0" >&2; exit 1; }
if [ -n "$body_source" ]; then
    [ -f "$body_source" ] || { printf 'Body file not found: %s\n' "$body_source" >&2; exit 1; }
    # An empty file is the likelier mistake than a missing one -- a heredoc that
    # failed still leaves the path behind. Refusing here beats opening a PR with
    # no description and noticing on GitHub.
    [ -s "$body_source" ] || { printf 'Body file is empty: %s\n' "$body_source" >&2; exit 1; }
fi

branch="$(git -C "$repo" rev-parse --abbrev-ref HEAD)"
case "$branch" in
    master|main)
        printf 'Refusing to create a PR from protected branch: %s\n' "$branch" >&2
        exit 1
        ;;
esac

if [ -z "$base_branch" ]; then
    if [ "$branch" = "develop" ]; then
        for candidate in master main; do
            if git -C "$repo" show-ref --verify --quiet "refs/remotes/origin/$candidate"; then
                base_branch="$candidate"
                break
            fi
        done
    else
        for candidate in develop master main; do
            if git -C "$repo" show-ref --verify --quiet "refs/remotes/origin/$candidate"; then
                base_branch="$candidate"
                break
            fi
        done
    fi
fi

[ -n "$base_branch" ] || { printf 'Could not determine base branch for %s\n' "$repo" >&2; exit 1; }

repo_slug="$(gh repo view --json nameWithOwner --jq '.nameWithOwner' --repo "$(git -C "$repo" remote get-url origin)" 2>/dev/null || true)"
if [ -z "$repo_slug" ]; then
    remote_url="$(git -C "$repo" remote get-url origin)"
    repo_slug="$(printf '%s' "$remote_url" | sed -E 's#.*github.com[:/]([^/]+/[^/.]+)(\.git)?#\1#')"
fi

[ -n "$repo_slug" ] || { printf 'Could not determine GitHub repo slug for %s\n' "$repo" >&2; exit 1; }

if [ -z "$title" ]; then
    title="$(python3 "$script_dir/generate-review-summary.py" "$repo" | python3 -c 'import json,sys; print(json.load(sys.stdin)["pr_title"])')"
fi

# `--body-file` is for the case the skill body asks for: a description whose
# "What to Review" and "What to Verify" are derived from the actual change
# rather than from the file list. Writing one by hand used to mean leaving this
# script and reaching for `gh pr edit`, which is exactly the call that fails on
# orgs carrying Projects (classic) — the failure this script already works
# around below. Routing a hand-written body through here keeps that workaround
# in one place instead of re-learning it at the terminal.
body_file="$(mktemp)"
trap 'rm -f "$body_file"' EXIT
if [ -n "$body_source" ]; then
    cat "$body_source" > "$body_file"
else
    "$script_dir/render-pr-body.sh" "$repo" "$checks_file" "$base_branch" > "$body_file"
fi

# The description is published the moment the PR exists, and a screenshot or
# a local path an agent pasted as "proof" goes with it (PixelLeak, 2026-09).
# Checked before the push, so a refusal leaves nothing behind on GitHub.
title_file="$(mktemp)"
trap 'rm -f "$body_file" "$title_file"' EXIT
printf '%s\n' "$title" > "$title_file"
if [ "$allow_private_evidence" -eq 0 ]; then
    check_status=0
    python3 "$script_dir/check-public-text.py" "title=$title_file" "description=$body_file" || check_status=$?
    if [ "$check_status" -ne 0 ]; then
        if [ "$check_status" -eq 3 ]; then
            printf 'Refusing to publish: the PR title or description carries private review evidence (above).\nRemove it, or pass --allow-private-evidence if the operator approved publishing it.\n' >&2
        else
            printf 'Refusing to publish: the private-evidence check could not run (exit %s).\n' "$check_status" >&2
        fi
        exit 1
    fi
fi

# The make-it limits as a gate, not a sentence (tk-prepush-refuses-red-verify): one
# open PR per repository, at most MAKE_IT_WIP in review. On 12.11 a fourth PR was
# opened by hand. Only a NEW PR is held back; updating the open one is a review answer.
open_pr="$(gh pr list --repo "$repo_slug" --head "$branch" --base "$base_branch" --state open --json number --jq '.[0].number' 2>/dev/null || true)"
if { [ -z "$open_pr" ] || [ "$open_pr" = "null" ]; } && [ "$allow_over_limit" -eq 0 ]; then
    wip="$script_dir/../../make-it/scripts/wip.sh"
    if [ -f "$wip" ]; then
        wip_status=0
        # The listing it reads is of one owner: this repository's.
        wip_answer="$(MAKE_IT_OWNER="${repo_slug%%/*}" bash "$wip" --can-open "$repo_slug" 2>&1)" || wip_status=$?
        if [ "$wip_status" -ne 0 ]; then
            printf 'Refusing to open a PR for %s: %s\nWait for a merge, or pass --allow-over-limit for a review answer that needs this PR (and say so in it).\n' "$repo_slug" "$wip_answer" >&2
            exit 1
        fi
    fi
fi

git -C "$repo" push -u origin HEAD

existing_pr="$(gh pr list --repo "$repo_slug" --head "$branch" --base "$base_branch" --state open --json number --jq '.[0].number' 2>/dev/null || true)"
if [ -n "$existing_pr" ] && [ "$existing_pr" != "null" ]; then
    # REST rather than `gh pr edit`: on orgs that still carry Projects (classic),
    # gh's edit path issues a GraphQL query touching projectCards and fails with
    # a deprecation error even though the edit itself is valid.
    python3 - "$repo_slug" "$existing_pr" "$title" "$body_file" <<'PY'
import json, subprocess, sys
slug, number, title, body_file = sys.argv[1:5]
payload = {"title": title, "body": open(body_file).read()}
p = subprocess.run(
    ["gh", "api", "-X", "PATCH", f"repos/{slug}/pulls/{number}", "--input", "-", "--jq", ".html_url"],
    input=json.dumps(payload), capture_output=True, text=True,
)
sys.stdout.write(p.stdout or p.stderr)
sys.exit(p.returncode)
PY
    printf 'Updated PR #%s for %s\n' "$existing_pr" "$repo_slug"
    pr_number="$existing_pr"
    created=0
else
    pr_url="$(gh pr create --repo "$repo_slug" --base "$base_branch" --head "$branch" --title "$title" --body-file "$body_file")"
    printf '%s\n' "$pr_url"
    pr_number="${pr_url##*/}"
    created=1
fi

# CodeRabbit review request — the one that actually reviews these PRs.
#
# CodeRabbit review nudge — narrowed 2026-09-07 to the case that still needs it.
#
# This used to fire on EVERY pull request. The reasoning was sound when written:
# auto reviews were disabled on base branches other than the default, every PR
# here targets master from develop, and so none was reviewed unless a human
# asked. "No findings" and "never looked" are the same silence.
#
# That stopped being true. MEASURED 2026-09-06: thirteen PRs opened with this
# trigger suppressed were auto-reviewed anyway, within a minute, two of them
# with inline findings. So on a NEWLY OPENED PR the comment adds nothing — and
# it is not free. It is a command, and commands are rate limited separately from
# automatic reviews: "Review rate limited. Note: CodeRabbit is an incremental
# review system... This command is applicable only when automatic reviews are
# paused." Every PR opened in this session drew that reply, spending quota to
# ask for a review that was already running.
#
# The UPDATED-PR case is different and is kept. An incremental reviewer declines
# to re-read commits it has already passed over, so a PR that gained commits
# needs `full review` rather than `review`. Nothing has been measured to show
# that a plain push triggers a fresh pass on its own, and there is live evidence
# the other way: commit 2b15989 pushed to semitexa-dev#69 sat unreviewed.
#
# Set SEMITEXA_PR_CODERABBIT=0 to skip. Only that exact value skips: matching on
# "= 1" instead would let SEMITEXA_PR_CODERABBIT=true silently disable the
# request, and a review trigger that turns itself off without saying so is the
# failure this block exists to prevent.
if [ "${SEMITEXA_PR_CODERABBIT:-1}" != "0" ] && [ -n "${pr_number:-}" ] && [ "$created" -eq 0 ]; then
    if gh pr comment "$pr_number" --repo "$repo_slug" --body "@coderabbitai full review" >/dev/null 2>&1; then
        printf 'Asked CodeRabbit to re-review the new commits on #%s\n' "$pr_number"
    else
        # Loud, not silent: an unreviewed update that nobody knows is unreviewed
        # is exactly what this block exists to prevent.
        printf 'WARNING: could not ask CodeRabbit to re-review #%s — its new commits may go unreviewed\n' "$pr_number" >&2
    fi
fi

# The Cursor Bugbot trigger used to be posted here. Removed 2026-09-07.
#
# It rested on an assumption that stopped being true: "if Cursor is not on the
# org the comment simply sits there unanswered", i.e. one harmless line. Cursor
# IS on the semitexa org now, and the trigger is answered every time —
# MEASURED on semitexa-dev#69, two seconds after posting:
#
#   cursor[bot]: Skipping Bugbot: Bugbot is disabled for this repository.
#
# Bugbot is enabled per repository, and no repository is enabled: its dashboard
# reports 0/0 for every organisation, including two connected long before this.
# So the line no longer sat quietly unanswered — it guaranteed a reply on every
# single PR saying nothing was reviewed. Noise on a review channel is not
# neutral: it is how the findings that matter stop being read.
#
# Do not restore this without first confirming a repository is actually enabled
# in the Bugbot dashboard. Posting a trigger nothing acts on is worse than
# posting none.
