#!/usr/bin/env bash
# Collects the coverage Infection reads, running only the tests that reach the src files this branch changes (#3241).
#
#   composer infection:coverage
#
# Which tests those are comes from the map .github/workflows/infection-map.yml builds on develop. Without a map
# (no gh, offline, none built yet) every test runs. INFECTION_DIFF_BASE overrides the branch the changed files are
# diffed against (default origin/develop).
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

DIFF_BASE="${INFECTION_DIFF_BASE:-origin/develop}"
COVERAGE_DIR=var/infection-coverage
MAP_DIR=var/infection-map
RUN_CONFIG=phpunit.infection.xml

require_merge_base() {
  if ! git merge-base "$DIFF_BASE" HEAD; then
    echo "infection:coverage: no merge base with '$DIFF_BASE' — run: git fetch origin develop (or set INFECTION_DIFF_BASE)." >&2
    return 1
  fi
}

list_changed() {
  local diff_filter="$1"
  shift
  git diff --no-renames --name-only --diff-filter="$diff_filter" --relative "$merge_base" -- "$@"
}

fetch_map() {
  local run_id
  rm -rf "$MAP_DIR"
  run_id="$(gh run list --workflow infection-map.yml --branch develop --event push --status success --limit 1 \
    --json databaseId --jq '.[0].databaseId // empty')" || return 1
  [ -n "$run_id" ] && gh run download "$run_id" --name infection-map --dir "$MAP_DIR"
}

# A moved file is on the map under its old path, so deleted paths are looked up too.
list_mapped_tests() {
  list_changed ADM src | awk -F '\t' 'NR == FNR { changed[$1]; next } $1 in changed { print $2 }' - "$MAP_DIR/map.tsv"
}

list_changed_tests() {
  list_changed AM 'tests/*Test.php' ':!tests/E2e' ':!tests/Performance/Scenario'
}

select_tests() {
  { list_mapped_tests && list_changed_tests; } | sort -u | while IFS= read -r test_file; do
    if [ -f "$test_file" ]; then echo "$test_file"; fi
  done
}

wrap_in_file_tags() {
  sed -e 's|.*|<file>&</file>|'
}

write_run_config() {
  SOURCES="$(wrap_in_file_tags <<< "$changed_sources")" TESTS="$([ -z "$1" ] || wrap_in_file_tags <<< "$1")" awk '
    /<\/testsuite>/ || /<\/include>/ { skipping = 0 }
    !skipping
    /<testsuite / && ENVIRON["TESTS"] != "" { print ENVIRON["TESTS"]; skipping = 1 }
    /<include>/ { print ENVIRON["SOURCES"]; skipping = 1 }
  ' phpunit.dist.xml > "$RUN_CONFIG"
}

merge_base="$(require_merge_base)"
changed_sources="$(list_changed AM src)"
if [ -z "$changed_sources" ]; then
  echo "infection:coverage: no src file changed, so there is nothing to mutate."
  exit 0
fi

selected_tests=""
if fetch_map; then
  selected_tests="$(select_tests)"
fi
if [ -n "$selected_tests" ]; then
  echo "Running the $(grep -c '' <<< "$selected_tests") test files that reach the $(grep -c '' <<< "$changed_sources") changed src files."
else
  echo "No test map, or no test on it reaches the changed src files: running every test."
fi
write_run_config "$selected_tests"

# A test may name a class outside the narrowed source as its #[CoversClass] target, which PHPUnit warns about.
exec php -d pcov.enabled=1 vendor/bin/paratest --configuration "$RUN_CONFIG" --do-not-fail-on-phpunit-warning \
  --order-by=random --coverage-xml "$COVERAGE_DIR/coverage-xml" --log-junit "$COVERAGE_DIR/junit.xml" "$@"
