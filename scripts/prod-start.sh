#!/usr/bin/env bash
set -euo pipefail

# Pull or build and start the PRODUCTION stack (docker-compose.prod.yml): MySQL,
# the prod PHP image, and nginx serving the built SPA with /api same-origin.
# Configuration comes from .env.prod -- see .env.prod.example and
# docs/docker-production.md.
#
# Idempotent and safe to re-run: it rebuilds what changed, re-applies
# migrations, and never deletes data (the search index, rebuilt from the
# database when Meilisearch changes version, is the one exception).
# Re-running it is also the update step
# after checking out a newer release, and the way to switch to TLS after
# dropping certificates into docker/certs-prod/.

_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
# shellcheck source=scripts/lib.sh
source "${_dir}/lib.sh"

usage() {
  cat <<'EOF'
Usage: prod-start.sh

Pull or build and start the PRODUCTION stack (docker-compose.prod.yml): MySQL,
the production PHP image, and nginx serving the built app. Reads configuration
from .env.prod. Idempotent and safe to re-run: it rebuilds what changed,
re-applies migrations, and never deletes data -- except the search index, which
is rebuilt from the database when Meilisearch changes version. Re-running it is
the update step after a new release, and the way to switch to TLS after dropping certificates
into docker/certs-prod/.

Options:
  -h, --help              Show this help and exit.
EOF
}
handle_help_request "$@"

# Collect warnings for the closing block. A no-op when a caller (the installer,
# prod-configure.sh) already opened the collection -- the file is inherited.
notes_start

ensure_docker

if [ ! -f "${ENV_PROD_FILE}" ]; then
  die "No .env.prod found. Copy .env.prod.example to .env.prod and fill it in -- see docs/docker-production.md. (scripts/install.sh does this for you.)"
fi

missing=$(env_prod_missing)
if [ -n "${missing}" ]; then
  warn 'These required values in .env.prod are still empty:'
  while IFS= read -r name; do
    printf '    %s\n' "${name}" >&2
  done <<< "${missing}"
  die 'Fill them in: run ./scripts/prod-configure.sh, or edit .env.prod (see .env.prod.example), then re-run.'
fi

# The browser-based first-admin setup needs a secret only the operator holds;
# generate one when it is still empty so a fresh install can be finished
# without a shell round-trip. The summary prints it while no admin exists.
ensure_admin_setup_secret
carry_over_renamed_env_vars
carry_over_ipv4_only_bind_address
ensure_ai_key_secret

mode=$(prod_web_mode)
if [ "${mode}" = tls ]; then
  if prod_certs_present; then
    say 'TLS mode: certificates found in docker/certs-prod/.'
  else
    warn 'WEB_MODE=tls but no certificates in docker/certs-prod/ -- nginx will refuse to start.'
    warn 'Add fullchain.pem and privkey.pem to docker/certs-prod/, or set WEB_MODE=auto/http.'
  fi
else
  say 'HTTP mode: serving plain HTTP.'
  if ! prod_certs_present; then
    say 'Either put a TLS reverse proxy in front, or add fullchain.pem and'
    say 'privkey.pem to docker/certs-prod/ and re-run this script.'
  fi
fi

warn_if_prod_ports_busy

offer_updater_if_undecided
offer_redis_if_undecided
ensure_update_state_directory

# Stamp the real release version into the images this build produces, so the
# sidebar and /api/version report it instead of the 'dev' placeholder (#500).
export_build_version_args
prepare_prod_images

# After the pull, before the up that would start the new Meilisearch on the old
# index. A failed clearing only warns; the marker it leaves drives the rebuild
# after the migrations, even on a rerun.
if prod_uses_search_engine; then
  clear_outdated_search_index prod_compose || true
fi

# --remove-orphans drops containers of services this file no longer defines;
# a service only switched off by profile is kept.
run_step 'Starting the production stack (a build takes a few minutes)' \
  up_holding_worker prod_compose "${PROD_BUILD_OPTION}" --remove-orphans

# Runs on every start so a service the operator just declined loses its
# container -- see remove_containers_unless_enabled in lib.sh.
stop_disabled_search_engine_container
stop_disabled_grafana_containers
stop_disabled_updater_container
stop_disabled_redis_container

# The web entrypoint picks HTTP or TLS mode by checking docker/certs-prod/
# once, at container start. That directory is a bind mount, so dropping
# certificates in (or removing them) changes the host files but not the
# compose service definition -- `up -d` above sees nothing to
# recreate and leaves the container serving whatever mode it already picked.
# A restart re-runs /docker-entrypoint.d/ (including the mode-selection
# script) exactly like a recreate would, without destroying and rebuilding
# the container object on every routine run -- the lighter primitive so this
# script is really "the way to switch to TLS" the comment at the top of this
# file promises.
prod_compose restart web >/dev/null

# A not-ready result here is a warning, not a stop (#842): the migration below
# must run even when the readiness probe missed a slow-but-healthy container,
# or the new code that is already live serves 500s against the old schema.
wait_for_php_ready || true

run_step 'Ensuring JWT signing keys exist' \
  prod_compose exec -T -u www-data php bin/console lexik:jwt:generate-keypair --skip-if-exists

run_step 'Applying database migrations' \
  prod_compose exec -T -u www-data php bin/console doctrine:migrations:migrate --no-interaction

# The invariant a deploy must keep: never leave newer code running against an
# un-migrated schema (#842). If the migration above did not converge the schema
# -- a partial run, a readiness race -- this names the pending migration and
# stops loudly, instead of letting the stack look healthy at /api/health while
# every schema-dependent route 500s. Re-running this script is the fix; it is
# idempotent and forward-only.
run_step 'Verifying the database schema is up to date' \
  prod_compose exec -T -u www-data php bin/console doctrine:migrations:up-to-date \
  || die 'The database schema is behind the running code -- a migration did not apply. Re-run ./scripts/prod-start.sh (safe, idempotent). If it recurs, check:  docker compose -p simple-feed-reader-prod logs php'

if prod_uses_search_engine; then
  rebuild_pending_search_index prod_compose -u www-data
fi

# The command already succeeds when the store is unreachable; the || covers a crash, since a cache never stops a start.
run_step 'Warming the list cache' \
  prod_compose exec -T -u www-data php bin/console app:list-cache:warm \
  || warn 'The list cache was not warmed; lists are built from the database on first open.'

run_step 'Starting the worker' start_worker prod_compose "${PROD_BUILD_OPTION}"

warn_if_redis_unreachable

if ! wait_for_health "$(prod_base_url)/api/health"; then
  warn 'The API did not report healthy in time. It may still be starting.'
  warn 'Check the logs with:  docker compose -p simple-feed-reader-prod logs -f php web worker'
fi

# A caller that still has work to do (the installer seeds the catalog and
# offers the mail check, prod-configure.sh asks its questions) sets
# SFR_DEFER_SUMMARY and prints the block itself, at the very end. Run on its
# own, this script is the end of the run and prints it here.
if [ -z "${SFR_DEFER_SUMMARY:-}" ]; then
  print_prod_summary
fi
