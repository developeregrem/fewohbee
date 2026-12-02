#!/usr/bin/env sh
# Runs the tests on a freshly prepared test database.
#
#   bin/run-tests.sh                   PHPUnit, then the JavaScript tests, then the browser tests
#   bin/run-tests.sh <phpunit args>    PHPUnit only, with these arguments (a file, --filter, …)
#   bin/run-tests.sh --js              the JavaScript tests only (no database needed)
#   bin/run-tests.sh --browser [files] the browser tests only, all of them or the files given
#
# The JavaScript tests need Node.js, the browser tests Node.js 22 or newer and Chromium or Chrome
# (found on the PATH, or set CHROME_BIN). In a full run a stage whose tools are missing is skipped
# with a notice; asked for on its own, it fails.
set -euo pipefail

APP_ENV="${APP_ENV:-test}"
PHP_BIN="${PHP_BIN:-php}"
CONSOLE="$PHP_BIN bin/console"
PHPUNIT_BIN="${PHPUNIT_BIN:-./bin/phpunit}"

FIRST_RUN_USERNAME="${FIRST_RUN_USERNAME:-test-admin}"
FIRST_RUN_PASSWORD="${FIRST_RUN_PASSWORD:-ChangeMe123!}"
FIRST_RUN_FIRSTNAME="${FIRST_RUN_FIRSTNAME:-Test}"
FIRST_RUN_LASTNAME="${FIRST_RUN_LASTNAME:-Admin}"
FIRST_RUN_EMAIL="${FIRST_RUN_EMAIL:-test-admin@example.com}"
FIRST_RUN_ACCOMMODATION="${FIRST_RUN_ACCOMMODATION:-FewohBee Test Suite}"

MODE=all
case "${1:-}" in
    --js) MODE=js; shift ;;
    --browser) MODE=browser; shift ;;
    "") ;;
    *) MODE=phpunit ;;
esac

STATUS=0
SUMMARY=""

run_console() {
    echo "→ $CONSOLE $*"
    APP_ENV="$APP_ENV" $CONSOLE "$@"
}

# Records how a stage ended, for the summary at the end
stage() {
    SUMMARY="${SUMMARY}  $1: $2
"
}

# Prints why a stage cannot run; fails when the stage was asked for on its own
unavailable() {
    stage "$1" "skipped ($2)"
    echo "==> $1 skipped: $2"
    if [ "$MODE" != all ]; then
        STATUS=1
    fi
}

reset_database() {
    echo "==> Resetting database for env '$APP_ENV'"
    run_console doctrine:database:drop --force --if-exists --no-interaction || true
    run_console doctrine:database:create --if-not-exists --no-interaction
    run_console doctrine:migrations:migrate --no-interaction

    run_console app:first-run \
        --username="$FIRST_RUN_USERNAME" \
        --password="$FIRST_RUN_PASSWORD" \
        --first-name="$FIRST_RUN_FIRSTNAME" \
        --last-name="$FIRST_RUN_LASTNAME" \
        --email="$FIRST_RUN_EMAIL" \
        --accommodation-name="$FIRST_RUN_ACCOMMODATION" \
        --load-sample-data \
        --no-interaction
}

node_major() {
    if command -v node >/dev/null 2>&1; then
        node -p 'process.versions.node.split(".")[0]'
    else
        echo 0
    fi
}

find_chrome() {
    if [ -n "${CHROME_BIN:-}" ]; then
        echo "$CHROME_BIN"
        return 0
    fi
    for candidate in chromium chromium-browser google-chrome google-chrome-stable; do
        if command -v "$candidate" >/dev/null 2>&1; then
            command -v "$candidate"
            return 0
        fi
    done
    mac_chrome="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
    if [ -x "$mac_chrome" ]; then
        echo "$mac_chrome"
    fi
    return 0
}

run_phpunit() {
    echo "==> PHPUnit"
    if APP_ENV="$APP_ENV" $PHPUNIT_BIN "$@"; then
        stage PHPUnit passed
    else
        STATUS=1
        stage PHPUnit FAILED
    fi
}

run_javascript_tests() {
    if [ "$(node_major)" -lt 18 ]; then
        unavailable "JavaScript tests" "Node.js 18 or newer not found"
        return 0
    fi
    echo "==> JavaScript tests"
    if node --test tests/JavaScript/*.test.mjs; then
        stage "JavaScript tests" passed
    else
        STATUS=1
        stage "JavaScript tests" FAILED
    fi
}

SERVER_PID=""
stop_server() {
    if [ -n "$SERVER_PID" ]; then
        kill "$SERVER_PID" 2>/dev/null || true
        SERVER_PID=""
    fi
}
trap stop_server EXIT
trap 'exit 130' INT TERM

# The browser tests drive a Chromium against the app on the prepared test database, served by
# PHP's built-in server on a free port (APP_DEBUG=1: AssetMapper serves the assets itself).
run_browser_tests() {
    if [ "$(node_major)" -lt 22 ]; then
        unavailable "Browser tests" "Node.js 22 or newer not found"
        return 0
    fi
    chrome="$(find_chrome)"
    if [ -z "$chrome" ]; then
        unavailable "Browser tests" "no Chromium or Chrome found, set CHROME_BIN"
        return 0
    fi
    echo "==> Browser tests ($chrome)"

    # Calendar imports left by other tests point to unreachable addresses and would hold up
    # every page while they are synchronised.
    run_console dbal:run-sql "UPDATE calendar_sync_import SET is_active = 0" >/dev/null

    port="$($PHP_BIN -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1);')"
    mkdir -p var/log
    APP_ENV="$APP_ENV" APP_DEBUG=1 PHP_CLI_SERVER_WORKERS=4 \
        $PHP_BIN -S "127.0.0.1:$port" -t public >var/log/browser-tests-server.log 2>&1 &
    SERVER_PID=$!
    # Up and answering, with the cache warmed by a first page
    if ! $PHP_BIN -r '
        for ($i = 0; $i < 100; $i++) {
            if (false !== @file_get_contents("http://127.0.0.1:" . $argv[1] . "/login")) {
                exit(0);
            }
            usleep(200000);
        }
        exit(1);' "$port"; then
        stop_server
        STATUS=1
        stage "Browser tests" "FAILED (the server did not start, see var/log/browser-tests-server.log)"
        return 0
    fi

    if [ "$#" -eq 0 ]; then
        set -- tests/Browser/*.test.mjs
    fi
    if BROWSER_TEST_URL="http://127.0.0.1:$port" CHROME_BIN="$chrome" \
        node --test --test-concurrency=1 "$@"; then
        stage "Browser tests" passed
    else
        STATUS=1
        stage "Browser tests" "FAILED (screenshots in var/browser-tests/)"
    fi
    stop_server
}

case "$MODE" in
    phpunit)
        reset_database
        run_phpunit "$@"
        ;;
    js)
        run_javascript_tests
        ;;
    browser)
        reset_database
        run_browser_tests "$@"
        ;;
    all)
        reset_database
        run_phpunit
        run_javascript_tests
        run_browser_tests
        ;;
esac

if [ "$MODE" != phpunit ]; then
    echo
    echo "==> Summary"
    printf '%s' "$SUMMARY"
fi

exit "$STATUS"
