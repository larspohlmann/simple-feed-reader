#!/usr/bin/env bash
# Runs every test and writes the map bin/infection-coverage.sh selects tests from (#3241): one line per src file and
# test file that reaches it, tab-separated.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

MAP_DIR=var/infection-map
COVERAGE_XML_DIR="$MAP_DIR/coverage-xml"

rm -rf "$MAP_DIR"
php -d pcov.enabled=1 vendor/bin/paratest --order-by=random --coverage-xml "$COVERAGE_XML_DIR"

# Turns `Entity/Label.php.xml:by="App\Tests\Entity\LabelTest` into both paths.
(cd "$COVERAGE_XML_DIR" && LC_ALL=C grep -roE 'by="[^":]+' --include='*.php.xml' .) \
  | LC_ALL=C awk '!seen[$0]++' \
  | sed -e 's|^\./||' -e 's|^|src/|' -e 's|\.xml:by="App\\Tests\\|	tests/|' -e 's|\\|/|g' -e 's|$|.php|' \
  > "$MAP_DIR/map.tsv"
echo "Mapped $(grep -c '' "$MAP_DIR/map.tsv") pairs of src file and test file."
