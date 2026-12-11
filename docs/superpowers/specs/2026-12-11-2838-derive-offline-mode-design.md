# #2838 Derive the offline mode in ConnectivityService

## Intent

`ConnectivityService` (`frontend/src/app/offline/connectivity.service.ts`) repeats the rule "mode On
wins" in about six entry points, switches into and out of forced states with `forceOffline` /
`leaveOfflineForGood`, and retargets an in-flight probe by swapping its answer callback. A new entry
point can forget the On rule. Lars approved the rewrite below: the machine tracks the real connection
only, and the mode is applied once, where the public signals are derived. A refactor: callers and the
public API stay as they are.

## Goals

- **One writable fact.** `failing` and `offlineState` become one private signal
  `link: 'up' | 'failing' | 'down'`, written only by one private transition method.
- **Derived outputs.**
  - `unreachable = computed(() => mode() === 'on' || link() !== 'up')`
  - `offline = computed(() => mode() === 'on' || (mode() === 'automatic' && link() === 'down'))`
- **One probe answer handler, one staleness rule.** A failed probe counts unless a request succeeded
  after the probe was sent (a success counter captured at send time). A mode switch is not a success,
  so a probe in flight when switching to Automatic still counts as the recheck. The callback swap
  (`probeAnswer` holding different handlers) goes.
- **One On guard.** A single private predicate stops probes from being scheduled or started while On
  (spec #2836: On runs no health probes).
- **`applySettings`** sets the mode; to Automatic it first resets the link to `up` (fresh threshold)
  and probes at once; to Off it probes at once; to On it clears the probe timer.
- **Probe interval** reads the derived `offline()`: `PROBE_WHILE_OFFLINE_MS` only while offline is
  shown, so Off keeps probing every `PROBE_EVERY_MS` as today.
- **Specs share their setup.** `connectivity.service.spec.ts` and `connectivity-modes.spec.ts` share
  one helper for the TestBed setup, `failOpenProbes` and `advance`.

## Behaviour changes (approved)

- **Off right after On** probes at once instead of reporting unreachable until a probe 5 s later; the
  link state carried through On decides `unreachable` until that answer.
- **During On the offline timer may run** in the background (never shown). The spec "a late failed
  probe in on leaves no timer behind" becomes "…issues no probe afterwards".
- `goOffline`, `noteFailure`, `noteSuccess` lose their mode guards; their effect in On/Off is hidden by
  the derived signals.

## Non-goals

No change to `OfflineSettings`, the settings bridge (`connectivity-settings.ts`), the interceptor,
the pill dialog, or any caller.

## Constraints

- `ConnectivityService` stays out of the HTTP interceptor's dependency cycle: no settings or storage
  injection.
- Switching to Automatic probes at once, also with a probe in flight (no second request).
- The Playwright smoke "switching to on in settings, then back, shows the kept list offline" stays
  green.

## Approaches

- **Derived signals over one link state (chosen).** Removes the guards and forced-state helpers; the
  staleness rule replaces the callback swap.
- **Two booleans kept, one transition writer.** What the issue sketched; keeps impossible combinations
  (`offline` without `failing`) representable.
- **Leave as is.** Rejected in #2836's review: every new entry point must remember the On rule.

## Framework check

**Installed:** Angular signals (`signal`, `computed`) and RxJS already carry the service; nothing in
Angular or the CDK models connection state. Using `computed` for the derivation.

**Not installed:** no package considered; a connectivity library would bring its own probing and
could not share the interceptor's evidence.
