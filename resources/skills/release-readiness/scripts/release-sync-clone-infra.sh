#!/usr/bin/env bash
#
# Bring the release clone's infrastructure files back in line with the scaffold
# we are about to ship.
#
# The release flow syncs CODE — packages every run, src/ since the sync-release-code
# stage — but never infra, so the clone's Dockerfile and compose files stayed
# frozen at whatever the clone was created with. MEASURED 2026-09-06 against a
# clone that had drifted for months: no node (RenderParityTest silently SKIPPED,
# so the 2026-09-02 preflight reported green on parity it never checked), no pcov,
# no imagemagick webp/jpeg/heic delegates while we were shipping a WebP image
# pipeline, no 512M worker memory_limit, and a compose file still describing
# RabbitMQ two transports ago.
#
# That is the release verifying itself inside an environment older than the one
# it ships. This stage closes the gap: the clone is a disposable approximation of
# a fresh install, so drift here is never wanted, and a changed file simply gets
# copied. The next stage runs `bin/semitexa install`, which rebuilds the image
# when the Dockerfile moved.
#
# .env and .env.default are NOT touched: the clone's own environment carries its
# isolated *.rls.semitexa.test domains and its port, and overwriting those would
# hand the shared local router the dev project's hostnames.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=/dev/null
source "$SCRIPT_DIR/common.sh"

SCAFFOLD_DIR="${SEMITEXA_SCAFFOLD_DIR:-$DEV_ROOT/packages/semitexa-installer/scaffold}"

[ -d "$SCAFFOLD_DIR" ] || fail "Scaffold directory not found: $SCAFFOLD_DIR"

# Everything the clone runs on. Overlays are included because bin/semitexa picks
# them up by filename — a missing docker-compose.nats.yml means the clone quietly
# runs without the transport the release ships.
INFRA_FILES=(
    Dockerfile
    docker-compose.yml
    docker-compose.test.yml
    docker-compose.mysql.yml
    docker-compose.redis.yml
    docker-compose.nats.yml
    docker-compose.ollama.yml
    docker-compose.worker.yml
    # Points the runner at the E2E phase's own app; bin/semitexa adds it to
    # the file set for that run only (tk-e2e-own-database).
    docker-compose.e2e.yml
    # The edge (Caddy) for a project on the internet. The clone sets no
    # EDGE_DOMAINS, so it is never loaded there; synced so the clone's file
    # set is the scaffold's, like every other overlay.
    docker-compose.edge.yml
    # The local router's labels on the app (ep-local-router-on-caddy): the
    # clone's bin/semitexa loads it on every compose call.
    docker-compose.router.yml
    # The app on the shared router network (tk-router-shared-network): the
    # clone's bin/semitexa adds it when router_default exists on the machine.
    docker-compose.router-net.yml
    # A command's own container beside the running site, and the site's own
    # image (tk-two-images-and-limits): without the first the clone's
    # bin/semitexa runs commands inside the site's container, and without the
    # second CLI_MEMORY_LIMIT and CLI_CPUS limit nothing there.
    docker-compose.command.yml
    docker-compose.command-limits.yml
    docker-compose.http.yml
    docker-compose.site.yml
    # Every Dockerfile a compose file above builds. docker-compose.test.yml
    # names the runner image semitexa/e2e-runner:<playwright>-axe<version>, and
    # the rebuild below builds it from this file: with the compose file synced
    # and this one not, the clone built a runner WITHOUT axe from its
    # 2026-09-08 Dockerfile and tagged it with the axe tag. Image tags are the
    # machine's, not the project's, so every release replaced the runner of
    # every project here with one whose page checks and a11y specs cannot load
    # (seen 05.11 and 10.11, tk-e2e-runner-image-tag-without-axe).
    docker/e2e-runner/Dockerfile
    # The CLI itself. Only the full root sync copied it, and preflight runs
    # --code-only, so on 2026-11-11 the clone still ran the bin/semitexa of
    # 2026-09-06: every release verified the shipped project with a CLI two
    # months old (no isolated E2E phase), and starting it reopened the shared
    # router on 0.0.0.0 (tk-release-clone-runs-old-cli).
    bin/semitexa
)

changed=()

for file in "${INFRA_FILES[@]}"; do
    source_file="$SCAFFOLD_DIR/$file"
    target_file="$RELEASE_ROOT/$file"

    if [ ! -f "$source_file" ]; then
        # The CLI is not an optional overlay: without it the clone keeps the old
        # one and every later stage runs on it (review, semitexa-dev#230).
        [ "$file" = bin/semitexa ] && fail "The scaffold has no bin/semitexa ($source_file): the release clone would keep its old CLI."
        # Not every overlay exists in every scaffold generation; a file we do not
        # ship is not drift.
        continue
    fi

    if [ -f "$target_file" ] && cmp -s "$source_file" "$target_file"; then
        # Same bytes, but the CLI may have lost its mode: it still has to run (review, semitexa-dev#230).
        case "$file" in bin/*) chmod +x "$target_file" ;; esac
        continue
    fi

    mkdir -p "$(dirname "$target_file")"
    cp "$source_file" "$target_file"
    # The CLI runs as ./bin/semitexa, whatever mode the scaffold checkout gave it.
    case "$file" in bin/*) chmod +x "$target_file" ;; esac
    changed+=("$file")
done

# The scaffold's compose set carries a `setup` service: a FIRST-RUN bootstrap for
# a consumer install, which fetches semitexa/ultimate and copies it into the bind
# mount. The release clone is not that. It is a workspace whose vendor/semitexa/*
# entries are SYMLINKS into packages/, and the bootstrap dies on them —
# "cp: target '/var/www/html/./vendor/semitexa/core' is not a directory" — taking
# every service that depends on it down with it, phpunit included. MEASURED here
# the first time this stage synced compose in.
#
# The marker is the mechanism the bootstrap itself offers, and writing it states
# something true: this clone IS bootstrapped, just by the path-repo route rather
# than by composer create-project.
ensure_bootstrap_marker() {
    local marker="$RELEASE_ROOT/var/install/bootstrap-complete.json"

    [ -f "$marker" ] && return 0

    # Only for a clone that really is installed. On anything else the bootstrap
    # SHOULD run, and claiming otherwise would leave it half-built.
    if [ ! -f "$RELEASE_ROOT/composer.json" ] || [ ! -f "$RELEASE_ROOT/vendor/autoload.php" ]; then
        return 0
    fi

    mkdir -p "$RELEASE_ROOT/var/install"
    printf '{\n  "status": "ok",\n  "installed_package": "semitexa/ultimate",\n  "installed_at": "%s",\n  "bootstrap_version": 1,\n  "note": "release clone: installed from path repositories, not by the first-run bootstrap"\n}\n' \
        "$(date -u +'%Y-%m-%dT%H:%M:%SZ')" > "$marker"

    ok "Marked the release clone as bootstrapped so the scaffold's first-run setup stays out of its path repositories"
}

ensure_bootstrap_marker

# The bootstrap does not merely fail on a path-repo clone — it damages it. When
# it ran here it reached `composer install --no-dev` before dying, which
# regenerated the clone's autoloader WITHOUT dev dependencies. The next test run
# then died on "Class PHPUnit\TextUI\Application not found" with every source
# file present and only the classmap wrong. So the marker is written first,
# before this stage runs any compose command that could start `setup`, and the
# check below states plainly when a clone still needs its dev install back.
# A root-run container inside the clone leaves root-owned files behind, and the
# next composer run — which is not root — then dies on "Failed to open stream:
# Permission denied" halfway through vendor/. Same class of problem the release
# scripts already normalise for var/log, and worth doing before anything else
# touches vendor.
normalize_clone_ownership() {
    local uid gid
    uid="$(id -u)"
    gid="$(id -g)"

    find "$RELEASE_ROOT/vendor" "$RELEASE_ROOT/var" -maxdepth 2 ! -user "$uid" -print -quit 2>/dev/null | grep -q . || return 0

    warn "Files inside the release clone are owned by another user; normalizing so composer and the test runner can write"
    docker run --rm -v "$RELEASE_ROOT:/clone" alpine \
        sh -c "chown -R ${uid}:${gid} /clone/vendor /clone/var" >/dev/null 2>&1 \
        || warn "Could not normalize ownership inside the release clone; a later stage may fail on permissions"
}

normalize_clone_ownership

if [ -f "$RELEASE_ROOT/vendor/composer/autoload_classmap.php" ] \
    && ! grep -q 'PHPUnit' "$RELEASE_ROOT/vendor/composer/autoload_classmap.php"
then
    # Every source file is present and only the map is wrong, so the failure
    # arrives as "Class PHPUnit\TextUI\Application not found" with nothing
    # pointing at the autoloader. Say it here instead.
    fail "The release clone's autoloader carries no dev dependencies, so its test stages cannot run. Restore them with: (cd $RELEASE_ROOT && ./bin/semitexa install)"
fi

# The image is rebuilt from a MARKER, not from "did we copy a file this run".
#
# Copying happens before building, so a run whose copy succeeded and whose build
# then failed leaves the new Dockerfile on disk with the old image still in use.
# The next run compares file to file, finds them identical, reports "already
# matches" and skips the rebuild — and every later stage runs on the environment
# we thought we had replaced. That is the same failure this whole stage exists to
# end, one level up. Reported by CodeRabbit on semitexa-dev#59.
#
# The marker records the checksum of the Dockerfile that produced the CURRENT
# images, and it is written only after a build succeeds. A missing marker also
# forces a rebuild, so a clone this stage has never touched is never assumed
# current.
IMAGE_MARKER="$RELEASE_ROOT/var/install/clone-image.sha256"

# Every Dockerfile the images are built from, not the app's alone: with only
# ./Dockerfile in the marker, a changed runner Dockerfile was copied in and the
# rebuild skipped, so the runner image built without axe stayed (review,
# semitexa-dev#220). A marker written before this list existed differs from
# the new checksum, so the first run after it rebuilds once.
BUILT_DOCKERFILES=(Dockerfile docker/e2e-runner/Dockerfile)

dockerfile_sha() {
    [ -f "$RELEASE_ROOT/Dockerfile" ] || return 1
    local file
    for file in "${BUILT_DOCKERFILES[@]}"; do
        if [ -f "$RELEASE_ROOT/$file" ]; then
            printf '%s  %s\n' "$(sha256sum "$RELEASE_ROOT/$file" | cut -d' ' -f1)" "$file"
        else
            printf 'absent  %s\n' "$file"
        fi
    done | sha256sum | cut -d' ' -f1
}

rebuild_clone_images() {
    info "Rebuilding the clone images (slow: Swoole is compiled from source)"

    # EVERY service built from this Dockerfile, not just `app`. Compose gives
    # each one its own image — semitexarls-app, semitexarls-phpunit,
    # semitexarls-scheduler — so `build app` leaves the test runner on the old
    # environment, which is precisely the one that matters here. MEASURED: after
    # `build app` succeeded, the phpunit service still answered
    # "sh: node: not found".
    (
        cd "$RELEASE_ROOT"
        build_args=()
        for overlay in \
            docker-compose.yml \
            docker-compose.mysql.yml \
            docker-compose.redis.yml \
            docker-compose.nats.yml \
            docker-compose.ollama.yml \
            docker-compose.worker.yml \
            docker-compose.test.yml
        do
            [ -f "$RELEASE_ROOT/$overlay" ] && build_args+=(-f "$overlay")
        done

        # Forced, not defaulted. BuildKit resolves through the shared local
        # router's DNS and dies there, and a caller that happened to export
        # DOCKER_BUILDKIT=1 would silently opt this rebuild out of the very
        # workaround the line above documents. See release-buildkit-dns.
        DOCKER_BUILDKIT=0 docker compose "${build_args[@]}" build
    ) || fail "Rebuilding the release clone images failed; its checks would otherwise run on the environment this stage just replaced"

    mkdir -p "$RELEASE_ROOT/var/install"
    dockerfile_sha > "$IMAGE_MARKER"

    ok "Release clone images rebuilt from the refreshed Dockerfile"
}

if [ ${#changed[@]} -gt 0 ]; then
    warn "Release clone infrastructure had drifted from the scaffold; refreshed:"
    for file in "${changed[@]}"; do
        printf '          - %s\n' "$file"
    done
fi

current_sha="$(dockerfile_sha || true)"
built_sha=""
[ -f "$IMAGE_MARKER" ] && built_sha="$(cat "$IMAGE_MARKER")"

if [ -n "$current_sha" ] && [ "$current_sha" != "$built_sha" ]; then
    if [ -z "$built_sha" ]; then
        info "No record of which Dockerfile built the clone images — rebuilding rather than assuming they are current"
    else
        info "The clone images were built from a different Dockerfile than the one on disk"
    fi
    rebuild_clone_images
fi

if [ ${#changed[@]} -eq 0 ]; then
    ok "Release clone infrastructure already matches the scaffold"
    exit 0
fi

ok "Release clone infrastructure is in step with what this release ships"
