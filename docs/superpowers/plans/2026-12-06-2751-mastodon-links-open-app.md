# Mastodon links open the Mastodon app (#2751) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On iPhone, Mastodon profile, mention and entry-post links in the reader open in the Mastodon app instead of Safari.

**Architecture:** iOS hands only `<own instance>/@*` paths to the Mastodon app and Ivory (mastodon.social's apple-app-site-association). Profiles and mentions move from `/authorize_interaction?uri=…` to `<instance>/@user@host` in the frontend URL rewrite. The entry's own post moves to `<instance>/@acct/<local status id>`: the viewer request already resolves the post on the reader's instance, so it returns that address as `homeUrl`, the row cache keeps it on `entry.social`, and the article's "open" link prefers it, in the way `discussionHomeUrl` already serves Lemmy posts.

**Tech Stack:** Symfony 8.1 / PHP 8.5 (backend), Angular 20 signals + Jest (frontend).

**Spec:** issue #2751 and its probe comment https://github.com/larspohlmann/simple-feed-reader/issues/2751#issuecomment-7456772303 (iPhone results: every `/@…` link opens the app; a known remote account and a post by its local id show correctly; an unknown account or a wrong id leave the app on its current screen; `authorize_interaction` and `/tags/…` open Safari).

## Global Constraints

- Post links inside the article body keep `authorize_interaction` (one lookup per link is out of scope); tags keep `<instance>/tags/<tag>`.
- An account on the reader's own instance keeps its address unchanged (existing early return `target.origin === instance`).
- `homeUrl` is accepted by the frontend only when its origin is the reader's own Mastodon or Lemmy instance.
- House rules from CLAUDE.md: method-name verbs, no comments unless a reader would get the code wrong, `Response::HTTP_*` in tests, Prettier 100 columns.
- Gate cadence: per task only the tests named here plus `composer cs`/`composer stan` on the changed PHP files; frontend Jest runs in the Docker `frontend` container — but this is a worktree, which the container does not mount, so run `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" <spec>` from `frontend/` after `npm ci` (the worktree path has no `+`). Foreground commands only; no background shells or sleep loops.

## Review Focus

1. A profile path whose name already carries a host (`https://hachyderm.io/@foo@bar.social`) must become `<instance>/@foo@bar.social`, never `@foo@bar.social@hachyderm.io` — Task 1 test.
2. A host with a port (`https://social.example:8443/@ann`) keeps the port in the handle domain (`URL.host`, not `hostname`) — Task 1 test.
3. A `homeUrl` from the viewer on a foreign origin (instance moved, stale answer) is ignored and the post falls back to `authorize_interaction` — Task 3 test.
4. An `acct` the instance answers that could leave the URL path (`a/b`, `a?x`, empty) yields no `homeUrl`, never a broken one — Task 2 test.
5. A Medium-style `/@author` link on a non-Mastodon site without mention text or network stays untouched — existing Task 1 cases keep passing.

---

### Task 1: Profiles and mentions open on the own instance as `/@user@host`

**Files:**
- Modify: `frontend/src/app/reader/own-instance/own-instance-url.ts` (`mastodonTarget`, `pickHomeUrl`)
- Test: `frontend/src/app/reader/own-instance/own-instance-url.spec.ts`

**Interfaces:**
- Produces: `ownInstanceUrl(address, facts, instances)` unchanged in signature; `facts.homeUrl` now accepted when its origin is `instances.mastodon` or `instances.lemmy` (Task 3 relies on this).

- [ ] **Step 1: Write the failing tests** — change the expectations in `CASES` and the two named tests, add the new ones:

```ts
// CASES rows (replace the authorize(...) expectations)
['https://mastodon.social/@alice', { mastodonLinkText: '@alice' }, 'https://m.home/@alice@mastodon.social'],
['https://mastodon.social/@Gargron', { network: 'mastodon' }, 'https://m.home/@Gargron@mastodon.social'],
// new CASES rows
['https://pixel.example/users/bob', { network: 'mastodon' }, 'https://m.home/@bob@pixel.example'],
['https://hachyderm.io/@foo@bar.social', { network: 'mastodon' }, 'https://m.home/@foo@bar.social'],
['https://social.example:8443/@ann', { mastodonLinkText: '@ann' }, 'https://m.home/@ann@social.example:8443'],
['https://mastodon.social/@alice/1234', { network: 'mastodon', homeUrl: 'https://m.home/@alice@mastodon.social/99' }, 'https://m.home/@alice@mastodon.social/99'],
['https://mastodon.social/@alice/1234', { network: 'mastodon', homeUrl: 'https://other.home/@alice/99' }, authorize('https://mastodon.social/@alice/1234')],
```

Rename and re-expect the two standalone tests:
- `'encodes the whole mention href'` → `'drops query and fragment from a mention'`: `https://mastodon.social/@alice?x=1#y` with `@alice` → `https://m.home/@alice@mastodon.social`.
- `'routes a users-path mention through authorize_interaction'` → `'opens a users-path mention as a handle on the own instance'`: → `https://m.home/@bob@pixel.example`.

Statuses (`/@alice/1234`, `/users/bob/statuses/77`) without `homeUrl` keep `authorize(...)`.

- [ ] **Step 2: Run to verify they fail**

Run (from `frontend/`): `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/reader/own-instance/own-instance-url.spec.ts`
Expected: FAIL on the new/changed rows (received `…/authorize_interaction?uri=…`).

- [ ] **Step 3: Implement**

In `mastodonTarget`, test the profile shape before the status/network branch: a path matching `MENTION_PATH` that is either a Mastodon-network link or a mention (`text.startsWith('@')`) returns `${instance}/@${handle}`, where `handle` is the path's user name plus `@` + `target.host`, unless the name already contains `@` (then it is used as is). Extract a `buildProfileHandle(target: URL): string` helper; drop `authorizeInteraction` from the mention branch. Statuses and remaining `network === 'mastodon'` links keep `authorizeInteraction`. `pickHomeUrl(homeUrl, instances: OwnInstances)` accepts a home URL whose origin equals `instances.lemmy` or `instances.mastodon`.

- [ ] **Step 4: Run to verify they pass** — same command, expected PASS, all cases.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/reader/own-instance/own-instance-url.ts frontend/src/app/reader/own-instance/own-instance-url.spec.ts
git commit -m "fix(#2751): open mastodon profiles and mentions as /@user@host on the own instance"
```

### Task 2: The viewer answer names the post's address on the reader's instance

**Files:**
- Modify: `backend/src/Service/Social/Social/Model/PostContextModel.php` (new promoted `public ?string $homeUrl = null`, last parameter, documented in the existing `@param` block as "the post's page on the acting account's own instance; null when unknown")
- Modify: `backend/src/Service/Social/Mastodon/MastodonPostResolver.php` (`buildPostContext` gains the account and status id it needs)
- Modify: `backend/src/Http/SocialViewerJson.php` (`'homeUrl' => $post->postContext->homeUrl`, return shape `homeUrl: string|null`)
- Test: `backend/tests/Service/Social/Mastodon/MastodonPostResolverTest.php`, `backend/tests/Controller/Api/EntrySocialViewerControllerTest.php`

**Interfaces:**
- Produces: `GET /api/entries/{id}/social/viewer` JSON gains `homeUrl: string|null` — for Mastodon `<origin of account serviceUrl>/@<status.account.acct>/<status id>`; null on Bluesky and Lemmy.

- [ ] **Step 1: Write the failing tests**

`MastodonPostResolverTest`:
- `testAPostIsAddressedOnTheAccountsInstanceByItsAcctAndStatusId` — account service URL `https://mastodon.example/`, status `id` `'109'`, `account.acct` `'ann@hachyderm.io'` → `postContext->homeUrl === 'https://mastodon.example/@ann@hachyderm.io/109'`; and a local `acct` `'Alice'` → `'https://mastodon.example/@Alice/109'`.
- `testAnAcctThatCouldLeaveItsPathGivesNoHomeUrl` (data provider: `'a/b'`, `'a?x'`, `'a#b'`, `''`, missing account) → `homeUrl` null, resolution otherwise succeeds.

`EntrySocialViewerControllerTest`: in `testOpeningAPostLikedAndBoostedOnTheNetworkSaysSoAndStoresTheLikeForTheList`, assert the answer's `homeUrl` equals the instance address built from that test's fixture account and status.

- [ ] **Step 2: Run to verify they fail**

Run (from `backend/`): `php bin/phpunit --filter 'MastodonPostResolverTest|EntrySocialViewerControllerTest'`
Expected: FAIL (`homeUrl` undefined / null).

- [ ] **Step 3: Implement** — validate `acct` with `'/^[A-Za-z0-9_.-]+(?:@[A-Za-z0-9.-]+)?$/D'` (a `private const string ACCT`) before building; the origin comes from the account's `getServiceUrl()` reduced to scheme + host (+ port). Keep `MastodonPostResolver` PHPMD-clean.

- [ ] **Step 4: Run to verify they pass** — same command, PASS; then `composer cs` and `composer stan` clean on the changed files.

- [ ] **Step 5: Commit**

```bash
git add backend/src backend/tests
git commit -m "feat(#2751): the viewer answer names the post's address on the reader's instance"
```

### Task 3: The article opens a Mastodon post at its address on the own instance

**Files:**
- Modify: `frontend/src/app/reader/entry-social.ts` (`EntrySocialDto.homeUrl?: string | null`, `SocialViewerDto.homeUrl: string | null`)
- Modify: `frontend/src/app/reader/state/entry-row-cache.ts` (new `adoptPostHomeUrl`)
- Modify: `frontend/src/app/reader/article/social-counts/social-counts.service.ts` (`fetch` adopts `viewer.homeUrl`)
- Modify: `frontend/src/app/reader/own-instance/entry-link-facts.ts` (`entryOpenUrl` passes `homeUrl: entry.social?.homeUrl` for `entry.url`)
- Test: `frontend/src/app/reader/own-instance/entry-link-facts.spec.ts`, `frontend/src/app/reader/state/entries.store.spec.ts` (next to the `adoptLike` tests), `frontend/src/app/reader/article/social-counts/social-counts.service.spec.ts`

**Interfaces:**
- Consumes: Task 1's `homeUrl` acceptance for the Mastodon instance; Task 2's `homeUrl` on the viewer answer.
- Produces: `EntryRowCache.adoptPostHomeUrl(entryId: number, homeUrl: string): void` — sets `social.homeUrl` on every copy of the entry that has `social`; leaves entries without `social` untouched.

- [ ] **Step 1: Write the failing tests**
- `entry-link-facts.spec.ts`: `'opens a Mastodon post at its home address once the viewer named it'` — entry `url: 'https://mastodon.social/@alice/1'`, `social: {…, homeUrl: 'https://m.home/@alice@mastodon.social/9'}` → `'https://m.home/@alice@mastodon.social/9'`. Keep `'opens a Mastodon post through authorize_interaction as before'` (no `homeUrl`).
- `entries.store.spec.ts`: `adoptPostHomeUrl(1, 'https://m.home/@a/9')` → row 1's `social.homeUrl` is that; an entry without `social` stays `social: null`.
- `social-counts.service.spec.ts`: a viewer answer with `homeUrl: 'https://m.home/@a/9'` calls `rows.adoptPostHomeUrl(entryId, 'https://m.home/@a/9')`; a `null` homeUrl does not call it.

- [ ] **Step 2: Run to verify they fail**

Run (from `frontend/`): `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/reader/own-instance src/app/reader/state/entries.store.spec.ts src/app/reader/article/social-counts`
Expected: FAIL on the three new tests.

- [ ] **Step 3: Implement** per the Interfaces block; `adoptPostHomeUrl` reaches every copy by id the way `adoptLike` does. Update every `SocialViewerDto` fixture the type change breaks (`tsc` via `npx tsc -p tsconfig.spec.json --noEmit` from `frontend/`).

- [ ] **Step 4: Run to verify they pass** — same Jest command, PASS; the `tsc` command exits 0.

- [ ] **Step 5: Commit**

```bash
git add frontend/src
git commit -m "fix(#2751): open the article's mastodon post at its address on the own instance"
```
