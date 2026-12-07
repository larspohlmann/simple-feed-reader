#!/usr/bin/env bash
set -euo pipefail

# Whether the installer asks: only when /dev/tty opens, not when the node is
# merely readable, which it is without a controlling terminal too (#2785).

_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
scripts="${_dir}/.."

fail() { printf 'FAIL: %s\n' "$1" >&2; exit 1; }

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

without_tty() {
  perl -MPOSIX -e 'if (my $pid = fork) { waitpid($pid, 0); exit($? >> 8) } POSIX::setsid(); exec @ARGV' \
    "$@" </dev/null
}

with_tty() {
  if [ "$(uname)" = Darwin ]; then
    script -q /dev/null "$@" </dev/null >/dev/null
  else
    script -qec "$(printf '%q ' "$@")" /dev/null </dev/null >/dev/null
  fi
}

printf 'source %q\ncan_prompt\n' "${scripts}/lib.sh" > "${work}/can-prompt.sh"

if without_tty bash "${work}/can-prompt.sh"; then
  fail 'can_prompt true without a controlling terminal'
fi
with_tty bash "${work}/can-prompt.sh" || fail 'can_prompt false on a terminal'

{
  sed -n '/^confirm() {/,/^}/p' "${scripts}/install-dev.sh"
  printf 'confirm question\n'
} > "${work}/confirm.sh"
grep -q '^confirm() {' "${work}/confirm.sh" || fail 'confirm() not found in install-dev.sh'

if without_tty bash "${work}/confirm.sh" >"${work}/confirm.out" 2>&1; then
  fail 'install-dev confirm said yes without a controlling terminal'
fi
[ ! -s "${work}/confirm.out" ] \
  || fail "install-dev confirm printed without a terminal: $(cat "${work}/confirm.out")"

mkdir -p "${work}/install" "${work}/bin"
cp -R "${scripts}" "${work}/install/scripts"
: > "${work}/install/.env.prod"
printf '#!/bin/sh\nexit 0\n' > "${work}/bin/docker"
chmod +x "${work}/bin/docker"
if PATH="${work}/bin:${PATH}" without_tty bash "${work}/install/scripts/prod-configure.sh" \
  >"${work}/configure.out" 2>&1; then
  fail 'prod-configure.sh ran without a controlling terminal'
fi
grep -q 'needs a terminal' "${work}/configure.out" \
  || fail "prod-configure.sh did not refuse for want of a terminal: $(cat "${work}/configure.out")"

printf 'ok\n'
