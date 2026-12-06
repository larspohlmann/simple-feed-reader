#!/usr/bin/env bash
# Runs the SQL performance suite (#2755) against the Docker MySQL.
#
#   composer perf               # skipped unless a query-bearing file changed
#   composer perf -- --force    # run regardless
#   composer perf:update        # run and rewrite tests/Performance/baseline.json
#
# PERF_DIFF_BASE overrides the branch the skip check diffs against (default origin/develop).
# PERF_DATABASE_URL overrides the database; otherwise it is derived from the php container's DATABASE_URL.
set -euo pipefail

BACKEND_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPO_ROOT="$(cd "$BACKEND_DIR/.." && pwd)"
DIFF_BASE="${PERF_DIFF_BASE:-origin/develop}"
PERF_HOST_PORT="127.0.0.1:33306"
PERF_DATABASE_NAME="feedreader_test_perf"
SKIP_PATHS=(
  backend/src/Repository/
  backend/src/Entity/
  backend/src/Enum/
  backend/src/Doctrine/
  backend/src/Pagination/
  backend/migrations/
  backend/config/packages/doctrine.yaml
  backend/tests/Performance/
)

force=0
update=0
for argument in "$@"; do
  case "$argument" in
    --force) force=1 ;;
    --update)
      update=1
      force=1
      ;;
    *)
      echo "Usage: bin/perf.sh [--force] [--update]" >&2
      exit 2
      ;;
  esac
done

assert_diff_base_exists() {
  if ! git -C "$REPO_ROOT" rev-parse --verify --quiet "$DIFF_BASE^{commit}" > /dev/null; then
    echo "composer perf: diff base '$DIFF_BASE' does not resolve — run: git fetch origin develop (or set PERF_DIFF_BASE, or use --force)." >&2
    exit 1
  fi
}

list_changed_files() {
  git -c core.quotePath=false -C "$REPO_ROOT" diff --no-renames --name-only "$DIFF_BASE...HEAD" || return 1
  git -c core.quotePath=false -C "$REPO_ROOT" diff --no-renames --name-only HEAD || return 1
  git -c core.quotePath=false -C "$REPO_ROOT" ls-files --others --exclude-standard || return 1
}

touches_query_bearing_file() {
  local changed file skip
  changed="$(list_changed_files)" || exit 1
  while IFS= read -r file; do
    for skip in "${SKIP_PATHS[@]}"; do
      if [[ "$file" == "$skip"* ]]; then
        return 0
      fi
    done
  done <<< "$changed"
  return 1
}

resolve_database_url() {
  if [ -n "${PERF_DATABASE_URL:-}" ]; then
    printf '%s' "$PERF_DATABASE_URL"
    return
  fi
  local container_url
  container_url="$(docker compose -f "$REPO_ROOT/docker-compose.yml" exec -T php printenv DATABASE_URL | tr -d '\r\n')"
  printf '%s' "$container_url" | sed -E "s#@[^@/]*/[^?]*#@${PERF_HOST_PORT}/${PERF_DATABASE_NAME}#"
}

assert_mysql_reachable() {
  # shellcheck disable=SC2016  # single quotes are the point: this is PHP source, not shell.
  PERF_CHECK_URL="$1" php -r '
    $parts = parse_url(getenv("PERF_CHECK_URL"));
    try {
      new PDO(
        sprintf("mysql:host=%s;port=%d", $parts["host"] ?? "", $parts["port"] ?? 3306),
        urldecode($parts["user"] ?? ""),
        urldecode($parts["pass"] ?? ""),
        [PDO::ATTR_TIMEOUT => 3, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
      );
    } catch (Throwable $exception) {
      exit(1);
    }
  ' 2>/dev/null
}

if [ "$force" -eq 0 ]; then
  assert_diff_base_exists
fi
if [ "$force" -eq 0 ] && ! touches_query_bearing_file; then
  echo "composer perf: no query-bearing file changed since $DIFF_BASE — skipped (use --force to run)."
  exit 0
fi

DATABASE_URL="$(resolve_database_url)"
if ! assert_mysql_reachable "$DATABASE_URL"; then
  echo "Docker MySQL not reachable on $PERF_HOST_PORT — start the stack: docker compose up -d" >&2
  exit 1
fi

cd "$BACKEND_DIR"
unset PERF_UPDATE_BASELINE
if [ "$update" -eq 1 ]; then
  export PERF_UPDATE_BASELINE=1
fi
APP_ENV=test DATABASE_URL="$DATABASE_URL" exec php vendor/bin/phpunit -c phpunit.perf.xml.dist
