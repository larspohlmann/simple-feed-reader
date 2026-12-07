#!/usr/bin/env bash
set -euo pipefail

# The installer's tri-state Redis question in lib.sh (#2777).

_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
# shellcheck source=scripts/lib.sh
source "${_dir}/../lib.sh"

fail() { printf 'FAIL: %s\n' "$1" >&2; exit 1; }

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT
ENV_PROD_FILE="${work}/.env.prod"

queue="${work}/answers"

prompt_with_default() {
  local default=$2 answer=''
  printf '%s\n' "$1" >&2
  if [ -s "${queue}" ]; then
    answer=$(head -n 1 "${queue}")
    tail -n +2 "${queue}" > "${queue}.rest"
    mv "${queue}.rest" "${queue}"
  fi
  printf '%s' "${answer:-${default}}"
}

# shellcheck disable=SC2329 # called by lib.sh
can_prompt() { return 0; }

# shellcheck disable=SC2329 # called by lib.sh
tell() { printf '%s\n' "$*"; }

assert_env() {
  local key=$1 want=$2 got
  got=$(env_prod_get "${key}")
  [ "${got}" = "${want}" ] || fail "${key}: want '${want}', got '${got}'"
}

assert_profiles() {
  local want=$1 got
  got=$(prod_compose_profiles)
  [ "${got}" = "${want}" ] || fail "compose profiles: want '${want}', got '${got}'"
}

assert_choice() {
  local want=$1 got
  got=$(current_redis_choice)
  [ "${got}" = "${want}" ] || fail "current_redis_choice: want '${want}', got '${got}'"
}

ask_redis_with() {
  local default=$1
  shift
  printf '%s\n' "$@" > "${queue}"
  configure_redis "${default}" > /dev/null 2>&1
}

ask_redis_output() {
  local default=$1
  shift
  printf '%s\n' "$@" > "${queue}"
  configure_redis "${default}" 2>&1
}

# --- 1. a fresh install defaults to on when return is pressed ---------------
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
ask_redis_with 'y' ''
assert_env REDIS_ENABLED 1
assert_env REDIS_URL 'redis://redis:6379'
prod_uses_redis || fail 'a default of yes must enable redis'

# --- 2. the memory ceiling follows the database -----------------------------
printf 'DATABASE_URL=sqlite:///%%kernel.project_dir%%/var/data.db\n' > "${ENV_PROD_FILE}"
ask_redis_with 'y' ''
assert_env REDIS_MAXMEMORY '64mb'

printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
ask_redis_with 'y' ''
assert_env REDIS_MAXMEMORY '256mb'

# --- 3. declining writes an explicit 0, not an empty value ------------------
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
ask_redis_with 'y' n
assert_env REDIS_ENABLED 0
assert_env REDIS_URL ''
if prod_uses_redis; then
  fail 'answering no must not enable redis'
fi
grep -qE '^REDIS_ENABLED=0$' "${ENV_PROD_FILE}" || fail 'a declined redis must be recorded as REDIS_ENABLED=0'

# --- 4. current_redis_choice: only an explicit 0 reads as no ----------------
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
assert_choice y
printf 'DATABASE_URL=\nREDIS_ENABLED=1\n' > "${ENV_PROD_FILE}"
assert_choice y
printf 'DATABASE_URL=\nREDIS_ENABLED=0\n' > "${ENV_PROD_FILE}"
assert_choice n
printf 'DATABASE_URL=\nREDIS_ENABLED=\n' > "${ENV_PROD_FILE}"
assert_choice y

# --- 5. redis_choice_recorded ------------------------------------------------
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
if redis_choice_recorded; then
  fail 'a fresh file has no redis decision on record'
fi
ask_redis_with 'y' y
redis_choice_recorded || fail 'a yes must be recorded'
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
ask_redis_with 'y' n
redis_choice_recorded || fail 'a no must be recorded'

# --- 6. without a terminal the default is applied ---------------------------
# shellcheck disable=SC2329 # called by lib.sh
can_prompt() { return 1; }
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
configure_redis 'y' > /dev/null 2>&1
assert_env REDIS_ENABLED 1
prod_uses_redis || fail 'a headless default of yes must enable redis'
# shellcheck disable=SC2329 # called by lib.sh
can_prompt() { return 0; }

# --- 6b. the prompt warns that list caching is experimental ----------------
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
prompted=$(ask_redis_output 'y' '')
warning_first="  Experimental: list caching is new. You can turn it off later in the"
warning_second="  admin settings, without reinstalling."
printf '%s\n' "${prompted}" | grep -qxF "${warning_first}" || fail 'the prompt must carry the first experimental line'
printf '%s\n' "${prompted}" | grep -qxF "${warning_second}" || fail 'the prompt must carry the second experimental line'
line_of() { printf '%s\n' "${prompted}" | grep -nF -- "$1" | head -n 1 | cut -d: -f1; }
[ "$(line_of 'Run Redis?')" -lt "$(line_of 'Experimental: list caching')" ] || fail 'the warning must come after Run Redis?'
[ "$(line_of 'Experimental: list caching')" -lt "$(line_of 'Enable Redis?')" ] || fail 'the warning must come before Enable Redis?'

# shellcheck disable=SC2329 # called by lib.sh
can_prompt() { return 1; }
headless=$(configure_redis 'y' 2>&1)
case "${headless}" in
  *Experimental*) fail 'a headless run must print no warning' ;;
esac
# shellcheck disable=SC2329 # called by lib.sh
can_prompt() { return 0; }

# --- 7. the profile list ----------------------------------------------------
printf 'DATABASE_URL=\nREDIS_ENABLED=1\n' > "${ENV_PROD_FILE}"
assert_profiles 'mysql,redis'

printf 'DATABASE_URL=\nMEILISEARCH_URL=http://meilisearch:7700\nGRAFANA_LOKI_PUSH_URL=http://loki:3100/loki/api/v1/push\nUPDATER_ENABLED=1\nREDIS_ENABLED=1\n' > "${ENV_PROD_FILE}"
assert_profiles 'mysql,meilisearch,grafana,updater,redis'

printf 'DATABASE_URL=\nREDIS_ENABLED=0\n' > "${ENV_PROD_FILE}"
assert_profiles 'mysql'

printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
assert_profiles 'mysql'

printf 'DATABASE_URL=sqlite:///x.db\nREDIS_ENABLED=1\n' > "${ENV_PROD_FILE}"
assert_profiles 'redis'

# --- 8. offer_redis_if_undecided --------------------------------------------
offer_undecided() {
  (unset SFR_REDIS_DECISION; offer_redis_if_undecided) > /dev/null 2>&1
}
can_prompt() { return 1; }
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
offer_undecided
if grep -q '^REDIS_ENABLED' "${ENV_PROD_FILE}"; then
  fail 'a headless offer on an undecided install must record nothing'
fi
printf 'DATABASE_URL=\nREDIS_ENABLED=1\n' > "${ENV_PROD_FILE}"
SFR_REDIS_DECISION=decline offer_redis_if_undecided > /dev/null 2>&1
assert_env REDIS_ENABLED 1
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
SFR_REDIS_DECISION=decline offer_redis_if_undecided > /dev/null 2>&1
assert_env REDIS_ENABLED 0
printf 'DATABASE_URL=\nREDIS_ENABLED=0\n' > "${ENV_PROD_FILE}"
SFR_REDIS_DECISION=add offer_redis_if_undecided > /dev/null 2>&1
assert_env REDIS_ENABLED 0
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
SFR_REDIS_DECISION=add offer_redis_if_undecided > /dev/null 2>&1
assert_env REDIS_ENABLED 1
printf 'DATABASE_URL=\nREDIS_ENABLED=0\n' > "${ENV_PROD_FILE}"
offer_undecided
assert_env REDIS_ENABLED 0
can_prompt() { return 0; }
offer_undecided
assert_env REDIS_ENABLED 0
printf 'DATABASE_URL=\n' > "${ENV_PROD_FILE}"
printf '\n' > "${queue}"
offer_redis_if_undecided > /dev/null 2>&1
assert_env REDIS_ENABLED 1

printf 'ok: configure_redis\n'
