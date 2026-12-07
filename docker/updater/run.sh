#!/usr/bin/env bash
set -euo pipefail

# One update run (#1948), in its own container outside the compose project so
# the stack rebuild update.sh triggers cannot stop it.

# shellcheck source=docker/updater/state.sh
source "${SFR_UPDATER_LIB:-/usr/local/lib/sfr-updater/state.sh}"
request_id=$1
started_at=$(json_field "${OUTBOX_DIR}/status.json" startedAt)

# request.json is world-writable: only these literals pass, anything else is ignored.
kind=$(json_field "${INBOX_DIR}/request.json" kind || true)
redis=$(json_field "${INBOX_DIR}/request.json" redis || true)
case "${redis}" in
  add | decline) export SFR_REDIS_DECISION="${redis}" ;;
esac

script=update.sh
if [ "${kind}" = configure ] && [ -n "${SFR_REDIS_DECISION-}" ] && ! grep -q '^REDIS_ENABLED=' "${SFR_REPO_ROOT}/.env.prod" 2>/dev/null; then
  script=prod-start.sh
fi

exit_code=0
"${SFR_REPO_ROOT}/scripts/${script}" >> "${OUTBOX_DIR}/run.log" 2>&1 || exit_code=$?

phase=succeeded
if [ "${exit_code}" -ne 0 ]; then
  phase=failed
fi
write_status "${request_id}" "${phase}" "${started_at}" "$(now_iso)" "${exit_code}"
