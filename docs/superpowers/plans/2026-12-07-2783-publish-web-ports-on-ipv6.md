# Publish the Web Ports on IPv6 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Docker install reached by a `.local` name (or any IPv6-first client) connects over IPv6 instead of paying a ~200 ms IPv6→IPv4 fallback on every new connection.

**Architecture:** Docker publishes a port with no host IP on all IPv4 *and* IPv6 addresses wherever IPv6 exists; an explicit `0.0.0.0` restricts it to IPv4 (Docker docs, "Default host binding address"). The prod compose file forces `${WEB_BIND_ADDRESS:-0.0.0.0}:`. It becomes `${WEB_BIND_ADDRESS:+${WEB_BIND_ADDRESS}:}` — empty means "no host IP, both families"; `127.0.0.1` (reverse proxy on this machine) stays loopback-only. The installer writes empty for direct topologies, and `prod-start.sh` rewrites an existing `0.0.0.0` to empty before `up`, so in-app and shell updates pick it up.

**Tech Stack:** Bash (scripts/lib.sh), Docker Compose (`${VAR:+…}` interpolation, verified on compose 5.3/5.6).

**Spec:** GitHub issue #2783 (measurements, caveats, "done when"). Verified on ganesh (Docker Desktop on macOS, compose 5.6.1), 2026-12-07: a mapping with no host IP publishes `0.0.0.0:3333` and `[::]:3333`; `.local` connect 210 ms → 8.5 ms over IPv6.

## Global Constraints

- Empty `WEB_BIND_ADDRESS` means all interfaces, both families. `127.0.0.1` stays exactly as today (IPv4 loopback; the proxy targets `127.0.0.1`). Any other explicit address stays as written.
- Only the exact value `0.0.0.0` is carried over to empty; nothing else is rewritten.
- The carry-over runs in `prod-start.sh` before the stack's `up` (beside `carry_over_renamed_env_vars`), so `update.sh` — and the in-app updater, which runs it — applies it.
- `WEB_BIND_ADDRESS` is not in `ENV_PROD_REQUIRED`; empty must stay a valid value (check, do not add it).
- Compose interpolation keeps `:-`/`:+` forms only, never `:?`.
- Commits `type(#2783): lower-case summary`, no attribution. Gate cadence per CLAUDE.md "Testing": shell tests + shellcheck per task; this is a scripts/compose/docs-only branch, so no backend or frontend gates.

## Review Focus

1. An install bound to `127.0.0.1` after an update → still `127.0.0.1`, still loopback-only. Test in Task 1.
2. An install with a hand-set non-default address (e.g. `192.168.1.10`) → untouched. Test in Task 1.
3. A fresh `.env.prod` copied from `.env.prod.example` without answering the topology question (headless) → empty value, both families. Test in Task 1.
4. Running the carry-over twice → no change the second time. Test in Task 1.
5. `docker compose config` with empty, `127.0.0.1` and `192.168.1.10` → no host IP / `127.0.0.1` / `192.168.1.10` for web 80, web 443 and Grafana. Verification step in Task 1.

---

### Task 1: Publish without a host IP for all-interfaces installs

**Files:**
- Modify: `docker-compose.prod.yml:185` (grafana), `:270-273` (web ports and their comment)
- Modify: `scripts/lib.sh` — `apply_direct_origin` (~1413: write `''`), `apply_proxy_origin`'s last line (~1437: "…set WEB_BIND_ADDRESS empty…"), new `carry_over_ipv4_only_bind_address` next to `carry_over_renamed_env_vars` (~905)
- Modify: `scripts/prod-start.sh` (call it right after `carry_over_renamed_env_vars`)
- Modify: `.env.prod.example:147-158` (`WEB_BIND_ADDRESS=` empty; the comment says empty = all IPv4 and IPv6 interfaces, `127.0.0.1` = proxy on this machine)
- Modify: `docs/docker-production.md:~222-227` (proxy on another machine: empty, not `0.0.0.0`; one sentence that empty publishes on IPv4 and IPv6)
- Test: `scripts/test/configure-public-url.test.sh` (`:182` expects `''`), `scripts/test/carry-over-renamed-env.test.sh` (new cases), `scripts/test/installer-output.test.sh:69` only if its assertions depend on the value

**Interfaces:**
- Produces: `carry_over_ipv4_only_bind_address` — when `env_prod_get WEB_BIND_ADDRESS` is exactly `0.0.0.0`, `env_prod_set WEB_BIND_ADDRESS ''`; otherwise nothing.

- [ ] **Step 1: Write the failing tests.**
  - `carry-over-renamed-env.test.sh`: `WEB_BIND_ADDRESS=0.0.0.0` → `''` after `carry_over_ipv4_only_bind_address`; `127.0.0.1` → unchanged; `192.168.1.10` → unchanged; absent → still absent (`grep -c '^WEB_BIND_ADDRESS=' = 0`); running twice on `0.0.0.0` → `''`.
  - `configure-public-url.test.sh:182`: the direct (http and tls) topologies assert `WEB_BIND_ADDRESS` `''`; the proxy case keeps `127.0.0.1`; re-asking `current_topology` on an empty value returns `http`/`tls` by scheme (not `proxy`).
- [ ] **Step 2: Run** `scripts/test/carry-over-renamed-env.test.sh` and `scripts/test/configure-public-url.test.sh` → FAIL lines.
- [ ] **Step 3: Implement** the lib.sh, prod-start.sh, compose, `.env.prod.example` and docs changes above. Compose lines: `"${WEB_BIND_ADDRESS:+${WEB_BIND_ADDRESS}:}${WEB_HTTP_PORT:-80}:80"`, the same for `${WEB_TLS_PORT:-443}:443` and `${GRAFANA_PORT:-3000}:3000`.
- [ ] **Step 4: Verify.**
  - The two tests, `scripts/test/installer-output.test.sh` and `scripts/test/configure-package.test.sh` → exit 0.
  - `shellcheck -x scripts/lib.sh scripts/prod-start.sh scripts/test/carry-over-renamed-env.test.sh scripts/test/configure-public-url.test.sh` → clean.
  - For each of `''`, `127.0.0.1` and `192.168.1.10`: a scratch copy of `.env.prod.example` with the secrets filled and that `WEB_BIND_ADDRESS`, then `COMPOSE_PROFILES=grafana docker compose -f docker-compose.prod.yml --env-file <copy> config` → the three published ports show no `host_ip`, `127.0.0.1`, `192.168.1.10` respectively.
- [ ] **Step 5: Commit** `fix(#2783): publish the web ports on ipv6 as well`
