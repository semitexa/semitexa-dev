# Written by `bin/semitexa make:ci --host=gitlab`. It is yours now: edit it freely.
#
# It runs the two commands you run on your own machine. bin/semitexa runs
# everything in Docker Compose and mounts the project into its containers, so
# the job gets a Docker daemon of its own: a docker:dind service. That needs a
# runner with the docker executor and `privileged = true` (GitLab.com's Linux
# runners have it). GitLab shares the job's /builds with its services, so the
# daemon sees the project's files where the job does. Every Semitexa release
# proves this shape (semitexa-ultimate tools/published-install-dind.sh).
#
# A runner with a shell executor on a host with Docker:
#   bin/semitexa make:ci --host=gitlab --runner=shell
stages:
  - test

semitexa:
  stage: test
  image: docker:29-cli
  services:
    - name: docker:29-dind
      alias: docker
  variables:
    DOCKER_HOST: tcp://docker:2375
    DOCKER_TLS_CERTDIR: ""
    # The app publishes its port on 127.0.0.1 by default: the daemon's own
    # loopback, which the job (another container) never reaches.
    SWOOLE_BIND: 0.0.0.0
  timeout: 1h
  before_script:
    - apk add --no-cache bash curl git
  script:
    - bin/semitexa install
    - bin/semitexa test:run
