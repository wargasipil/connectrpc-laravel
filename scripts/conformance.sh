#!/usr/bin/env bash
# Runs Connect's conformance suite against this package's server and client.
#
#   bash scripts/conformance.sh            # both
#   bash scripts/conformance.sh server     # the server only
#   bash scripts/conformance.sh client     # the client only
#
# Needs Go and PHP, and `composer install` done. The runner's version is
# pinned in conformance/go.mod. Both binaries are built into
# $CONFORMANCE_BIN (default build/conformance).
#
# PHP's built-in server handles one request at a time unless
# PHP_CLI_SERVER_WORKERS is set (Linux and macOS only). With workers, also
# raise CONFORMANCE_PARALLEL, the number of calls the runner makes at once.
set -euo pipefail

cd "$(dirname "$0")/.."
BIN="${CONFORMANCE_BIN:-$PWD/build/conformance}"
if command -v cygpath > /dev/null 2>&1; then BIN="$(cygpath -m "$BIN")"; fi
PARALLEL="${CONFORMANCE_PARALLEL:-1}"
EXE=""
case "$(uname -s)" in MINGW* | MSYS* | CYGWIN*) EXE=".exe" ;; esac

mkdir -p "$BIN"
(
  cd conformance
  go build -o "$BIN/connectconformance$EXE" connectrpc.com/conformance/cmd/connectconformance
  go build -o "$BIN/server-launcher$EXE" ./launcher
)

mode="${1:-all}"
status=0
if [ "$mode" = all ] || [ "$mode" = server ]; then
  echo "== server: Connect and gRPC-Web, unary and server streams"
  "$BIN/connectconformance$EXE" --mode server \
    --conf conformance/server-config.yaml \
    --parallel "$PARALLEL" --max-servers 1 \
    -- "$BIN/server-launcher$EXE" < /dev/null || status=1
fi
if [ "$mode" = all ] || [ "$mode" = client ]; then
  echo "== client: Connect, unary and server streams"
  "$BIN/connectconformance$EXE" --mode client \
    --conf conformance/client-config.yaml \
    --known-failing @conformance/client-known-failing.txt \
    -- php conformance/client/client.php < /dev/null || status=1
fi
exit $status
