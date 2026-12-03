#!/usr/bin/env bash
# Regenerates the committed generated code and test fixtures.
#
# Needs: buf, protoc (with its include/ folder), protoc-gen-go and
# protoc-gen-connect-go on PATH, and `composer install` done.
# Run from the package root: composer generate (or bash scripts/generate.sh)
set -euo pipefail

cd "$(dirname "$0")/.."

# Native Windows programs need C:/... paths, not git-bash's /c/... ones.
native() {
  if command -v cygpath > /dev/null 2>&1; then cygpath -m "$1"; else printf '%s\n' "$1"; fi
}

PROTOC="${PROTOC:-protoc}"
PROTOC_INCLUDE="$(native "${PROTOC_INCLUDE:-$(dirname "$(command -v "$PROTOC")")/../include}")"
TMP="build/generate"
rm -rf "$TMP"
mkdir -p "$TMP/php_out"

echo "== test fixture (PHP messages + services, Go for the interop tests)"
rm -rf tests/Fixtures/gen interop/gen
buf generate tests/proto --template tests/proto/buf.gen.yaml

echo "== plugin test fixtures"
PLUGIN_PROTOS=(naming/v1/library.proto naming/v1/shared.proto naming/list/v1/reserved.proto custom/options.proto root.proto)
"$PROTOC" -I tests/Plugin/proto -I tests/proto -I "$PROTOC_INCLUDE" \
  --include_imports --include_source_info \
  --descriptor_set_out=tests/Plugin/fixtures/descriptors.pb \
  "${PLUGIN_PROTOS[@]}" fixture/v1/fixture.proto
"$PROTOC" -I tests/Plugin/proto -I "$PROTOC_INCLUDE" --php_out="$TMP/php_out" "${PLUGIN_PROTOS[@]}"
(cd "$TMP/php_out" && find . -name '*.php' | sed 's|^\./||' | LC_ALL=C sort) > tests/Plugin/fixtures/protoc-php-files.txt
rm -rf tests/Plugin/golden
UPDATE_GOLDEN=1 php vendor/bin/phpunit --filter PluginTest < /dev/null > /dev/null || true

echo "== example"
rm -rf example/gen
buf generate example/proto --template example/buf.gen.yaml

echo "== conformance service"
rm -rf conformance/gen
buf generate conformance/proto --template conformance/buf.gen.yaml

rm -rf "$TMP"
echo "done"
