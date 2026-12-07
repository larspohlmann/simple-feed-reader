# can_prompt Needs a Terminal That Opens — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A headless installer run (`ssh host './scripts/update.sh'` without `-t`) records no question defaults, because `can_prompt` reports false when `/dev/tty` cannot actually be opened.

**Architecture:** Without a controlling terminal the `/dev/tty` node still passes `[ -r ]`, but `open()` fails with ENXIO ("Device not configured"). `can_prompt` switches to trying the open itself. `install-dev.sh`'s self-contained `confirm` has the same `[ ! -r /dev/tty ]` guard and gets the same test. A new shell test runs `can_prompt` with no controlling terminal (expect false) and under a pseudo-terminal (expect true).

**Tech Stack:** Bash, `perl -MPOSIX` (`setsid`, present on macOS and the Ubuntu runner), `script(1)` for a pty.

**Spec:** GitHub issue #2785 ("Problem", "Fix", "Done when").

## Global Constraints

- `can_prompt` stays the single place that decides (lib.sh comment at :959). Callers and test stubs (`can_prompt() { return 0; }`) are unchanged.
- The probe never prints. It uses `{ : </dev/tty; } 2>/dev/null` or the equivalent, and it never reads a byte from the terminal.
- `install-dev.sh` stays self-contained: it does not source lib.sh before the clone, so its `confirm` repeats the probe inline.
- Commits use `fix(#2785): lower-case summary` with no attribution. Gates are the shell tests and shellcheck only, since this branch is scripts only.

## Review Focus

1. **No controlling terminal (ssh without `-t`, cron, the updater container):** `can_prompt` is false, so `prompt_with_default` returns the default without writing. The test case runs under `setsid`.
2. **A real terminal (local shell, `ssh -t`):** `can_prompt` is true. The test case runs under `script`.
3. **`curl … | bash` from a terminal:** stdin is the pipe, and the probe must not depend on `[ -t 0 ]`. The pty case runs with stdin redirected from `/dev/null` and still expects true.
4. **An undecided Redis choice in a headless run:** `offer_redis_if_undecided` records nothing. This is already pinned by `configure-redis.test.sh`, which stubs `can_prompt` false. With the new probe, that stub matches reality.
5. **`script(1)` argument order differs between BSD and util-linux.** The test branches on `uname` so it passes locally on macOS and on CI.

---

### Task 1: Probe /dev/tty by opening it

**Files:**
- Modify: `scripts/lib.sh:962-964` (`can_prompt`), `scripts/install-dev.sh:87` (`confirm` guard)
- Create: `scripts/test/can-prompt.test.sh`
- Modify: `.github/workflows/ci.yml`: add a `can-prompt` step next to `carry-over-renamed-env` with a one-line comment naming #2785

**Interfaces:**
- Produces: `can_prompt` returns 0 iff `/dev/tty` opens for reading, and 1 otherwise. Same name, same call sites.

- [ ] **Step 1: Write the failing test** `scripts/test/can-prompt.test.sh` (same header and `fail` as `configure-redis.test.sh`):
  - `without_tty`: runs `bash -c 'source scripts/lib.sh; can_prompt'` under `perl -MPOSIX -e 'if (my $pid = fork) { waitpid($pid,0); exit($? >> 8) } POSIX::setsid(); exec @ARGV'` with `</dev/null`. It expects a non-zero exit, otherwise it fails with `can_prompt true without a controlling terminal`.
  - `with_tty`: runs the same `bash -c` under `script` (Darwin: `script -q /dev/null bash -c …`; Linux: `script -qec "bash -c …" /dev/null`) with `</dev/null`. It expects exit 0, otherwise it fails with `can_prompt false on a terminal`.
  - `install-dev confirm`: the same two cases for `confirm` extracted from `install-dev.sh`. Source a `sed -n '/^confirm() {/,/^}/p'` copy, call `confirm x` without a tty, and expect non-zero, with no prompt text on the captured stderr or stdout.
- [ ] **Step 2: Run** `scripts/test/can-prompt.test.sh` and expect `FAIL: can_prompt true without a controlling terminal`.
- [ ] **Step 3: Implement.** Replace `[ -r /dev/tty ]` with the open probe in `can_prompt` and in `confirm`'s guard. Reword the `can_prompt` comment in one line: a readable node is not enough without a controlling terminal.
- [ ] **Step 4: Verify.** `scripts/test/can-prompt.test.sh`, `configure-redis.test.sh`, `configure-updater.test.sh`, and `installer-output.test.sh` all exit 0. `shellcheck scripts/lib.sh scripts/install-dev.sh scripts/test/can-prompt.test.sh` is clean.
- [ ] **Step 5: Commit** `fix(#2785): ask only when the terminal actually opens`
