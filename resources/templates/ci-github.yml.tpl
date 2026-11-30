# Written by `bin/semitexa make:ci --host=github`. It is yours now: edit it freely.
#
# It runs the two commands you run on your own machine. bin/semitexa runs
# everything in Docker Compose, so the runner needs Docker with Compose v2 and
# nothing else: no PHP, no Composer. GitHub's ubuntu-latest runner has both.
name: Semitexa

on:
  push:
    branches: [main, master]
  pull_request:

permissions:
  contents: read

jobs:
  test:
    runs-on: ubuntu-latest
    timeout-minutes: 60
    steps:
      - uses: actions/checkout@11d5960a326750d5838078e36cf38b85af677262 # v4
        with:
          # Nothing below pushes, so no installed package or test reads the token from .git/config.
          persist-credentials: false
      - name: Install the Composer packages
        run: bin/semitexa install
      - name: PHPUnit, then the E2E specs
        run: bin/semitexa test:run
