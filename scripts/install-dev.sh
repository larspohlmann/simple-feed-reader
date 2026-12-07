#!/usr/bin/env bash
set -euo pipefail

# One-line DEV installer for simple-feed-reader -- the full development stack:
# MySQL, the PHP API with xdebug, nginx with a locally trusted certificate,
# Mailpit, and the Angular dev server with live reload.
#
#   curl -fsSL https://raw.githubusercontent.com/larspohlmann/simple-feed-reader/main/scripts/install-dev.sh | bash
#
# To run the app in PRODUCTION, use scripts/install.sh instead -- it sets up
# the production stack (real mail transport, no dev tooling).
#
# It clones the repository, checks out the latest release, and brings the
# stack up. Nothing here deletes data.
#
# Optional: pass a target directory. Default is ./simple-feed-reader.
# Optional: --ref <branch-or-tag> (or SFR_REF) installs that ref instead of the
# latest release. SFR_REPO_URL clones from somewhere else -- a local path is
# how a change to this script is tried before it is pushed.

REPO_URL="${SFR_REPO_URL:-https://github.com/larspohlmann/simple-feed-reader.git}"

# Minimal output helpers for the bootstrap phase, before lib.sh is available.
# Once the repository is cloned we source lib.sh, which defines the full set.
if [ -t 1 ] && [ -z "${NO_COLOR:-}" ]; then
  _b_blue=$'\033[34m' _b_red=$'\033[31m' _b_reset=$'\033[0m'
else
  _b_blue='' _b_red='' _b_reset=''
fi
say() { printf '%s\n' "${_b_blue}==>${_b_reset} $*"; }
die() { printf '%s\n' "${_b_red}error:${_b_reset} $*" >&2; exit 1; }

# Self-contained, like say() and die() above: lib.sh (and its handle_help_request)
# only exists after the clone these arguments decide, so --help is answered here.
usage() {
  cat <<'EOF'
Usage: install-dev.sh [--ref <branch-or-tag>] [target-directory]
       curl -fsSL <url> | bash -s -- [--ref <branch-or-tag>] [target-directory]

Install the full DEVELOPMENT stack: MySQL, the PHP API with xdebug, nginx with
a locally trusted certificate, Mailpit, and the Angular dev server with live
reload. It clones the repository, checks out the latest release, and brings the
stack up. Nothing here deletes data.

Arguments:
  target-directory        Where to clone. Default: ./simple-feed-reader.

Options:
  --ref <branch-or-tag>   Install this ref instead of the latest release.
  -h, --help              Show this help and exit.

Environment:
  SFR_REF                 Same as --ref.
  SFR_REPO_URL            Clone from somewhere else (a local path is how a change
                          to this script is tried before it is pushed).
  NO_COLOR                Disable coloured output.

For the PRODUCTION stack (real mail transport, no dev tooling) use install.sh.
EOF
}

# --- arguments --------------------------------------------------------------
# lib.sh holds the canonical parser (parse_ref_args), but it lives inside the
# clone these very arguments decide, so the loop is repeated here -- the same
# reason say() and die() above are repeated. Keep the two in step.
REF="${SFR_REF:-}"
TARGET_DIR=''
while [ "$#" -gt 0 ]; do
  case "$1" in
    -h | --help) usage ; exit 0 ;;
    --ref)
      [ "$#" -ge 2 ] || die 'Option --ref needs a branch or a tag name.'
      REF=$2
      shift 2
      ;;
    --ref=*) REF=${1#--ref=} ; shift ;;
    -*) die "Unknown option: $1  (usage: install-dev.sh [--ref <branch-or-tag>] [target-directory])" ;;
    *) TARGET_DIR=$1 ; shift ;;
  esac
done
TARGET_DIR=${TARGET_DIR:-simple-feed-reader}

# Ask a yes/no question. Reads from the terminal, not stdin, because stdin is the
# script itself when this runs through `curl | bash`.
confirm() {
  local prompt="$1" answer
  if ! { : </dev/tty; } 2>/dev/null; then
    return 1
  fi
  printf '%s [y/N] ' "${prompt}" >/dev/tty
  read -r answer </dev/tty || return 1
  case "${answer}" in
    [yY] | [yY][eE][sS]) return 0 ;;
    *) return 1 ;;
  esac
}

# --- 1. prerequisites -------------------------------------------------------
say 'Checking prerequisites ...'

command -v git >/dev/null 2>&1 \
  || die 'git is not installed. Install it from https://git-scm.com/downloads and try again.'

command -v docker >/dev/null 2>&1 \
  || die 'Docker is not installed. Install Docker Desktop: https://docs.docker.com/get-docker/'
docker compose version >/dev/null 2>&1 \
  || die 'The Docker Compose plugin is missing. Update Docker Desktop, or install the compose plugin.'
docker info >/dev/null 2>&1 \
  || die 'Docker is installed but not running. Start Docker Desktop (or the Docker daemon) and try again.'

if ! command -v mkcert >/dev/null 2>&1; then
  case "$(uname -s)" in
    Darwin) die 'mkcert is not installed. Install it with:  brew install mkcert' ;;
    Linux)  die 'mkcert is not installed. Install it with your package manager, e.g.  sudo apt install mkcert' ;;
    *)      die 'mkcert is not installed. See https://github.com/FiloSottile/mkcert#installation' ;;
  esac
fi

# --- 2. clone ---------------------------------------------------------------
if [ -e "${TARGET_DIR}" ]; then
  die "The directory '${TARGET_DIR}' already exists. To update an existing install, run:  cd ${TARGET_DIR} && ./scripts/update.sh"
fi

say "Cloning simple-feed-reader into ./${TARGET_DIR} ..."
git clone --quiet "${REPO_URL}" "${TARGET_DIR}"
cd "${TARGET_DIR}"

# From here on the repository is present, so use its shared helpers -- for now
# the ones the clone's default branch carries, because the checkout in step 3
# is what decides which version of everything this install really runs.
# shellcheck source=scripts/lib.sh
source scripts/lib.sh

# --- 3. check out what to install -------------------------------------------
# Plain git, not a lib.sh helper: the ref being installed may well be the
# commit that ADDS the helper, and the file on disk right now is the one the
# clone's default branch carries.
if [ -n "${REF}" ]; then
  say "Checking out ${REF} ..."
  git -C "${REPO_ROOT}" checkout --quiet "${REF}" \
    || die "No branch or tag named '${REF}' in this repository."
else
  release_tag=$(latest_release_tag)
  [ -n "${release_tag}" ] \
    || die 'No release tag (vX.Y.Z) exists on main yet. See docs/releasing.md, then re-run.'

  say "Checking out the latest release: ${release_tag}"
  git -C "${REPO_ROOT}" checkout --quiet "${release_tag}"
fi

# Source again, now that the checkout decided which helpers this install runs:
# installing a ref means running ITS lib.sh, not whichever version the clone's
# default branch happened to carry.
# shellcheck source=scripts/lib.sh
source "${REPO_ROOT}/scripts/lib.sh"

if [ -n "${REF}" ]; then
  note_unreleased_ref "${REF}"
else
  record_installed_release "${release_tag}"
fi

# Collect every warning raised from here on, so the closing block repeats it.
notes_start

# --- 4. local certificate authority -----------------------------------------
# Generating the certificate never touches the system trust store. Installing
# the mkcert CA does, so ask first.
caroot=$(mkcert -CAROOT 2>/dev/null || true)
if [ -n "${caroot}" ] && [ -f "${caroot}/rootCA.pem" ]; then
  ok "mkcert local CA already present (${caroot})."
else
  say 'mkcert can install a local certificate authority into your system trust store.'
  say 'That is what makes your browser trust https://localhost with no warning.'
  if confirm 'Install the mkcert local CA now?'; then
    mkcert -install
  else
    warn 'Skipped. The stack still runs, but your browser will warn about the certificate.'
  fi
fi

say 'Generating the local TLS certificate ...'
generate_certificate

# --- 5. bring the stack up --------------------------------------------------
check_ports_free 4200 8080 8443 8025 \
  || warn 'Free the ports listed above (or stop what is using them); docker will fail otherwise.'

bring_up_stack
record_installed_commit

# --- 6. verify and report ---------------------------------------------------
if wait_for_health "${DEV_HEALTH_URL}"; then
  ok "Installed ${SFR_INSTALLED_REF}."
else
  warn 'The API did not report healthy in time. It may still be starting.'
  warn 'Check the logs with:  docker compose logs -f php nginx'
fi

print_summary
