# Written by `bin/semitexa make:ci --host=gitlab --runner=shell`. It is yours now: edit it freely.
#
# It runs the two commands you run on your own machine. bin/semitexa runs
# everything in Docker Compose and mounts the project into its containers, so
# the job needs a runner whose shell reaches a Docker daemon (with Compose v2)
# that sees the same files: a shell executor on a host with Docker. Put that
# runner's tag under `tags`. For the docker executor, with a docker:dind
# service: bin/semitexa make:ci --host=gitlab
stages:
  - test

semitexa:
  stage: test
  # tags: [your-shell-runner-tag]
  timeout: 1h
  script:
    - bin/semitexa install
    - bin/semitexa test:run
