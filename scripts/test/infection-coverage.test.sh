#!/usr/bin/env bash
set -euo pipefail

# The coverage run selects tests from a map and records the changed src files only (#3241). Infection skips what is
# left out, so a wrong selection would weaken the gate unnoticed.

_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
_backend="${_dir}/../../backend"

fail() { printf 'FAIL: %s\n' "$1" >&2; exit 1; }

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

backend="${work}/backend"
mkdir -p "${backend}/bin" "${backend}/vendor/bin" "${backend}/src" "${backend}/tests/E2e" "${work}/path"
cp "${_backend}/bin/infection-coverage.sh" "${backend}/bin/"
cp "${_backend}/phpunit.dist.xml" "${backend}/"
cd "${backend}"

# Stands in for ParaTest: prints the src files and tests of the config it was handed.
cat > vendor/bin/paratest <<'PHP'
<?php
$config = simplexml_load_file($argv[array_search('--configuration', $argv, true) + 1]);
echo 'src:', implode(',', (array) $config->source->include->file), "\n";
echo 'tests:', implode(',', [...(array) $config->testsuites->testsuite->directory, ...(array) $config->testsuites->testsuite->file]), "\n";
PHP

# Stands in for gh: hands out map.tsv, or fails like a missing sign-in while there is none.
cat > "${work}/path/gh" <<GH
#!/usr/bin/env bash
[ -f "${work}/map.tsv" ] || exit 1
[ "\$2" = list ] && { echo 1; exit; }
mkdir -p "\${@: -1}" && cp "${work}/map.tsv" "\${@: -1}/"
GH
chmod +x "${work}/path/gh"
export PATH="${work}/path:${PATH}" INFECTION_DIFF_BASE=base

commit() { git add -A && git -c user.name=test -c user.email=test@example.com commit -qm "$1"; }
expect() {
  local actual
  actual=$(bin/infection-coverage.sh | sed -n "s/^$1://p")
  [ "${actual}" = "$2" ] || fail "$3 (got '${actual}')"
}

git init -q
for name in Feed FeedList Moved; do echo "<?php // ${name}" > "src/${name}.php"; echo '<?php' > "tests/${name}Test.php"; done
commit base
git branch base

bin/infection-coverage.sh | grep -q 'nothing to mutate' || fail 'a branch without src changes runs no test'

echo '<?php // changed' > src/Feed.php
git mv src/Moved.php src/Renamed.php
echo '<?php' > src/Added.php
echo '<?php' > tests/AddedTest.php
echo '<?php' > tests/E2e/BrowserTest.php
commit change
expect src 'src/Added.php,src/Feed.php,src/Renamed.php' 'the config covers the changed, added and moved files only'
expect tests 'tests' 'without a map every test runs'

printf 'src/%s.php\ttests/%sTest.php\n' Feed Feed Feed Gone FeedList FeedList Moved Moved > "${work}/map.tsv"
expect tests 'tests/AddedTest.php,tests/FeedTest.php,tests/MovedTest.php' \
  'the tests on the map and the changed tests run, without deleted, unrelated and e2e ones'

printf 'src/FeedList.php\ttests/FeedListTest.php\n' > "${work}/map.tsv"
git rm -q tests/AddedTest.php
expect tests 'tests' 'a selection without a single test runs every test'

if INFECTION_DIFF_BASE=missing bin/infection-coverage.sh > /dev/null 2>&1; then
  fail 'an unknown diff base must fail'
fi

echo 'infection-coverage: ok'
