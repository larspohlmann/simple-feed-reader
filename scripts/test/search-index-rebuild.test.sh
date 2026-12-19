#!/usr/bin/env bash
set -euo pipefail

# Unit test for #3080: Meilisearch 1.60 cannot open an index written by 1.13, so
# the start path clears an outdated index and rebuilds it from the database.
# compose is stubbed: it records every call and answers the two questions.

_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
# shellcheck source=scripts/lib.sh
source "${_dir}/../lib.sh"

fail() { printf 'FAIL: %s\n' "$1" >&2; exit 1; }

calls=$(mktemp)
trap 'rm -f "${calls}"' EXIT

stub_image='getmeili/meilisearch:v1.60.2'
stub_index_version='1.13.3'
exec_status=0

# shellcheck disable=SC2317,SC2329 # the helpers call it by name
compose() {
  printf '%s\n' "$*" >> "${calls}"
  case "$*" in
    'config --images meilisearch') printf '%s\n' "${stub_image}" ;;
    *'--entrypoint cat meilisearch'*)
      [ -n "${stub_index_version}" ] || return 1
      printf '%s' "${stub_index_version}"
      ;;
    exec*) return "${exec_status}" ;;
  esac
}

[ "$(meilisearch_minor_version 1.13.3)" = '1.13' ] || fail 'bare version not reduced to major.minor'
[ "$(meilisearch_minor_version getmeili/meilisearch:v1.60.2)" = '1.60' ] || fail 'image tag not reduced to major.minor'
[ -z "$(meilisearch_minor_version latest)" ] || fail 'a tag without a version gave a version'

clear_outdated_search_index compose \
  || fail 'an index of 1.13 under an image of 1.60 was not cleared'
stop_line=$(grep -n -e '^rm -sf meilisearch' "${calls}" | head -n 1 | cut -d: -f1)
wipe_line=$(grep -n -e '^run .* rm meilisearch -rf /meili_data/data.ms' "${calls}" | head -n 1 | cut -d: -f1)
[ -n "${stop_line}" ] || fail "the service was not stopped: $(cat "${calls}")"
[ -n "${wipe_line}" ] || fail "the index was not removed: $(cat "${calls}")"
[ "${stop_line}" -lt "${wipe_line}" ] || fail 'the index was removed before the service stopped'

: > "${calls}"
stub_index_version='1.60.2'
stub_image='getmeili/meilisearch:v1.60.3'
if clear_outdated_search_index compose; then
  fail 'an index of the same minor version was cleared'
fi
grep -q -e '^rm ' -e 'entrypoint rm ' "${calls}" && fail "a current index was touched: $(cat "${calls}")"

: > "${calls}"
stub_index_version=''
if clear_outdated_search_index compose; then
  fail 'an empty volume was reported as outdated'
fi
grep -q -e '^rm ' -e 'entrypoint rm ' "${calls}" && fail "an empty volume was touched: $(cat "${calls}")"

exec_status=1
output=$(rebuild_search_index compose -e FOO=bar 2>&1) \
  || fail 'a failed reindex stopped the start'
case "${output}" in
  *'app:search:reindex'*) ;;
  *) fail "the warning does not name the command: ${output}" ;;
esac
grep -q -e '^exec -T -e FOO=bar php bin/console app:search:reindex' "${calls}" \
  || fail "the reindex did not run through exec: $(cat "${calls}")"

echo 'search-index-rebuild: OK'
