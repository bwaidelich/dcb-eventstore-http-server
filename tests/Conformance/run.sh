#!/usr/bin/env bash
# Runs the conformance tests of the DCB HTTP API against a Doctrine event store.
#
# Usage: DCB_TEST_DSN=<dsn> tests/Conformance/run.sh <path to dcb-http-api>
set -euo pipefail
repository=$(realpath "$1")
cd "$(dirname "$0")"
export DCB_TEST_DSN="${DCB_TEST_DSN:-pdo-sqlite:///$(mktemp -d)/events.sqlite}"
php server.php # creates the event table
PHP_CLI_SERVER_WORKERS=12 php -S 127.0.0.1:8099 server.php 2> server.log &
trap 'kill $!' EXIT
sleep 1
node run.mjs "$repository" http://127.0.0.1:8099
