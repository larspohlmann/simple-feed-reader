#!/usr/bin/env bash
set -euo pipefail

# Unit test for #3080: Meilisearch 1.60 cannot open an index written by 1.13, so
# the start path clears an outdated index and queues its rebuild for the worker.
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
[ "$(meilisearch_minor_version 10.0.0.1:5000/getmeili/meilisearch:v1.60.2)" = '1.60' ] || fail 'a registry port confused the version'
[ -z "$(meilisearch_minor_version 10.0.0.1:5000/getmeili/meilisearch)" ] || fail 'a registry port was read as a version'
[ -z "$(meilisearch_minor_version latest)" ] || fail 'a tag without a version gave a version'

output=$(clear_outdated_search_index compose 2>&1) \
  || fail 'an index of 1.13 under an image of 1.60 was not cleared'
case "${output}" in
  *'Meilisearch 1.13'*'1.60'*) ;;
  *) fail "the message does not name both versions: ${output}" ;;
esac
stop_line=$(grep -n -e '^rm -sf meilisearch' "${calls}" | head -n 1 | cut -d: -f1)
wipe_line=$(grep -n -e '^run .* sh meilisearch -c rm -rf /meili_data/data.ms && touch /meili_data/search-reindex-pending' "${calls}" | head -n 1 | cut -d: -f1)
[ -n "${stop_line}" ] || fail "the service was not stopped: $(cat "${calls}")"
[ -n "${wipe_line}" ] || fail "the index was not removed: $(cat "${calls}")"
[ "${stop_line}" -lt "${wipe_line}" ] || fail 'the index was removed before the service stopped'

: > "${calls}"
stub_index_version='1.60.2'
stub_image='getmeili/meilisearch:v1.60.3'
if clear_outdated_search_index compose; then
  fail 'an index of the same minor version was cleared'
fi
grep -q -e '^rm ' -e 'entrypoint sh ' "${calls}" && fail "a current index was touched: $(cat "${calls}")"

: > "${calls}"
stub_index_version=''
if clear_outdated_search_index compose; then
  fail 'an empty volume was reported as outdated'
fi
grep -q -e '^rm ' -e 'entrypoint sh ' "${calls}" && fail "an empty volume was touched: $(cat "${calls}")"

stub_index_version='1.13.3'
stub_image='getmeili/meilisearch:v1.60.2'
: > "${calls}"
# shellcheck disable=SC2317,SC2329 # the helpers call it by name
compose() {
  printf '%s\n' "$*" >> "${calls}"
  case "$*" in
    'config --images meilisearch') printf '%s\n' "${stub_image}" ;;
    *'--entrypoint cat meilisearch'*) printf '%s' "${stub_index_version}" ;;
    *'--entrypoint sh meilisearch'*) return 1 ;;
    exec*) return 1 ;;
  esac
}
if output=$(clear_outdated_search_index compose 2>&1); then
  fail 'a failed removal was reported as cleared'
fi
case "${output}" in
  *'could not be cleared'*) ;;
  *) fail "no warning after a failed removal: ${output}" ;;
esac

marker_status=0
# shellcheck disable=SC2317,SC2329 # the helpers call it by name
compose() {
  printf '%s\n' "$*" >> "${calls}"
  case "$*" in
    'exec -T meilisearch test -f /meili_data/search-reindex-pending') return "${marker_status}" ;;
    exec*) return "${exec_status}" ;;
  esac
}

: > "${calls}"
marker_status=1
rebuild_pending_search_index compose || fail 'no marker stopped the start'
grep -q -e ' php ' -e ' rm ' "${calls}" && fail "no marker, yet something ran: $(cat "${calls}")"

: > "${calls}"
marker_status=0
exec_status=0
output=$(rebuild_pending_search_index compose -e FOO=bar 2>&1) || fail 'a good rebuild returned non-zero'
case "${output}" in
  *'Queueing the search index rebuild for the worker'*) ;;
  *) fail "the step does not say the worker rebuilds the index: ${output}" ;;
esac
reindex_line=$(grep -n -e '^exec -T -e FOO=bar php bin/console app:search:reindex --in-background$' "${calls}" | head -n 1 | cut -d: -f1)
rm_line=$(grep -n -e '^exec -T meilisearch rm -f /meili_data/search-reindex-pending' "${calls}" | head -n 1 | cut -d: -f1)
[ -n "${reindex_line}" ] && [ -n "${rm_line}" ] || fail "reindex or marker removal missing: $(cat "${calls}")"
[ "${reindex_line}" -lt "${rm_line}" ] || fail 'the marker went before the reindex'

: > "${calls}"
exec_status=1
output=$(rebuild_pending_search_index compose -e FOO=bar 2>&1) \
  || fail 'a failed reindex stopped the start'
grep -q 'rm -f /meili_data/search-reindex-pending' "${calls}" && fail 'a failed reindex removed the marker'
case "${output}" in
  *'app:search:reindex'*) ;;
  *) fail "the warning does not name the command: ${output}" ;;
esac
case "${output}" in
  *'docker compose exec php bin/console app:search:reindex'*) ;;
  *) fail "the dev rerun command is wrong: ${output}" ;;
esac
# shellcheck disable=SC2317,SC2329 # the helpers call it by name
prod_compose() {
  case "$*" in
    'exec -T meilisearch test -f '*) return 0 ;;
    exec*) return 1 ;;
  esac
}
output=$(rebuild_pending_search_index prod_compose -u www-data 2>&1) \
  || fail 'a failed prod reindex stopped the start'
case "${output}" in
  *'-p simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod exec -u www-data php bin/console app:search:reindex'*) ;;
  *) fail "the prod rerun command is wrong: ${output}" ;;
esac

echo 'search-index-rebuild: OK'
