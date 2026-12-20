# Pin Saved articles in the Feeds section Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Saved articles leads the sidebar's Feeds section, with a thin divider under it when other feeds follow (#3114).

**Architecture:** `untaggedSubscriptions` orders a saved feed (`isSavedFeed`) before every other untagged feed, which keep their `position` order; the sidebar, Organise and Visibility lists all read it. The sidebar marks the leading saved row `pinned`, draws the divider in CSS, and a CDK sort predicate keeps other feeds from being dropped above it.

**Tech Stack:** Angular 22 standalone components and signals, Angular CDK drag-drop, Jest.

**Spec:** issue #3114 and the variant-D mockup Lars picked (row unchanged, divider below it).

## Global Constraints

- Frontend only; no API or position change on the server.
- Divider matches the social section's `.divider` (`sidebar-social-section.component.scss`): `border-top: 1px solid var(--border)`, spacing from `--space-*` / `--sidebar-label-x` tokens, no px literals or hex.
- Styles live in `sidebar.component.scss`; no inline styles.
- Saved articles alone in the section shows no divider.
- It stays draggable into a tag.

## Review Focus

- A feed dragged from a tag into the Feeds list at index 0 lands below Saved articles, not above it (sort predicate covers entering items too).
- Reordering inside the list computes ids from the displayed order, so a drop at index 1 persists saved first and the dragged feed second.
- No saved feed in the section: ordering, predicate and drops behave exactly as today.
- Organise mode and collapsed/drag force-show render the same pinned row and divider.
- Two saved feeds are impossible untagged (one per user outside networks); ordering among saved feeds falls back to `position` anyway.

---

### Task 1: Pin the saved feed first in `untaggedSubscriptions`

**Files:**
- Modify: `frontend/src/app/reader/state/subscription-derivations.ts:210-214`
- Test: `frontend/src/app/reader/state/subscription-derivations.spec.ts`

**Interfaces:**
- Consumes: `isSavedFeed(subscription: SubscriptionDto): boolean` from `./social-sections`
- Produces: `untaggedSubscriptions(subscriptions: SubscriptionDto[]): SubscriptionDto[]` — unchanged signature; saved feed first, rest by `position`.

- [ ] **Step 1: Write the failing tests** — new `describe('untaggedSubscriptions')`:

```ts
it('puts the saved feed first, the others by position', () => {
  const saved = makeSubscription({ id: 9, sourceFormat: 'saved', position: 5 });
  const first = makeSubscription({ id: 1, position: 0 });
  const second = makeSubscription({ id: 2, position: 7 });
  expect(untaggedSubscriptions([second, saved, first]).map((s) => s.id)).toEqual([9, 1, 2]);
});

it('orders by position when no saved feed is untagged', () => {
  const tagged = makeSubscription({ id: 3, sourceFormat: 'saved', tags: [{ id: 1, name: 'News', position: 0 }] });
  expect(untaggedSubscriptions([makeSubscription({ id: 2, position: 1 }), makeSubscription({ id: 1, position: 0 }), tagged]).map((s) => s.id)).toEqual([1, 2]);
});
```

(Adjust the tag literal to `SubscriptionDto['tags']`'s real shape.)

- [ ] **Step 2: Run, expect FAIL** — the worktree Jest command (Worktree note) with `src/app/reader/state/subscription-derivations.spec.ts`.

- [ ] **Step 3: Implement** — sort comparator: saved before non-saved (`Number(isSavedFeed(right)) - Number(isSavedFeed(left))`), then `position`.

- [ ] **Step 4: Run, expect PASS**, plus `organise.store.spec.ts` and `visibility-tree` specs still green.

- [ ] **Step 5: Commit** — `feat(#3114): list saved articles first among untagged feeds`

### Task 2: Sidebar divider and drop guard

**Files:**
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar.component.ts`, `.html` (untagged `@for`, ~line 176-197), `.scss`
- Modify: `frontend/src/app/reader/state/subscription-derivations.ts` (helper)
- Test: `frontend/src/app/reader/shell/sidebar/sidebar.component.spec.ts`, `frontend/src/app/reader/state/subscription-derivations.spec.ts`

**Interfaces:**
- Consumes: `untagged()` (now saved-first), `isSavedFeed`.
- Produces: in `reader/state/subscription-derivations.ts`, `keepsSavedFirst(untagged: readonly SubscriptionDto[], moving: SubscriptionDto, index: number): boolean` — true when `untagged[0]` is not a saved feed, or `moving` is that saved feed and `index === 0`, or `moving` is another feed and `index > 0`. Task 3 reuses it. The sidebar binds `[cdkDropListSortPredicate]="keepsSavedFirst"` on the untagged `.feedlist`, a component field `(index: number, drag: CdkDrag) => boolean` that calls the helper with `this.untagged()` and `drag.data`.

- [ ] **Step 1: Write the failing tests**

```ts
it('marks a leading saved feed row as pinned', () => {
  const fixture = mount({ untagged: [{ ...sub(9), sourceFormat: 'saved' }, sub(1)] });
  const rows = fixture.nativeElement.querySelectorAll('.feedlist > .feedrow');
  expect(rows[0].classList).toContain('pinned');
  expect(rows[1].classList).not.toContain('pinned');
});

// subscription-derivations.spec.ts, describe('keepsSavedFirst'); saved = makeSubscription({ id: 9, sourceFormat: 'saved' })
it('keeps another feed off index 0 while a saved feed leads', ...);   // ([saved, one], one, 0) → false; (…, one, 1) → true
it('keeps the saved feed at index 0', ...);                           // ([saved, one], saved, 0) → true; (…, saved, 1) → false
it('allows any index without a saved feed', ...);                     // ([one, two], two, 0) → true

// sidebar.component.spec.ts: the component predicate delegates — mount with [saved, sub(1)],
// keepsSavedFirst(0, { data: sub(1) } as CdkDrag) → false
```

- [ ] **Step 2: Run, expect FAIL** — the worktree Jest command with `src/app/reader/shell/sidebar/sidebar.component.spec.ts`.

- [ ] **Step 3: Implement** — `[class.pinned]="$first && isSavedFeed(subscription)"` on the untagged `.feedrow` (expose `isSavedFeed` as a component field); `keepsSavedFirst` as above; SCSS:

```scss
.feedrow.pinned:not(:last-child) { /* divider below, same rule as the social section's .divider */ }
```

Draw it with `::after` or `border-bottom` + `padding-bottom`, `1px solid var(--border)`, inset like `.divider`; hidden on `.cdk-drag-placeholder`/preview.

- [ ] **Step 4: Run, expect PASS**

- [ ] **Step 5: Commit** — `feat(#3114): divider under pinned saved articles, keep it first on drop`

### Task 3: Organise keeps Saved articles first

Settings → Organise lists the untagged group through the same helper and lets feeds be reordered by drag and by up/down arrows; without a guard an arrow or drop above the pinned row persists a position the list then ignores (the move looks dead).

**Files:**
- Modify: `frontend/src/app/settings/organise/organise-tag-group.component.ts`, `.html`
- Test: `frontend/src/app/settings/organise/organise-tag-group.component.spec.ts`

**Interfaces:**
- Consumes: `keepsSavedFirst(untagged, moving, index)` from Task 2.
- Produces: in the untagged group only (`group().tag === null`): `[cdkDropListSortPredicate]` on the `.feeds` list calling the helper with `group().subscriptions`; `canMoveUp`/`canMoveDown` per row false whenever the move would break the helper (the saved row gets neither arrow; the row right below it gets no up arrow). Tag groups unchanged.

- [ ] **Step 1: Failing tests** — untagged group `[saved, one, two]`: saved row `canMoveUp` false and `canMoveDown` false; `one` `canMoveUp` false, `canMoveDown` true; `two` `canMoveUp` true. A tag group holding a saved feed first keeps today's arrows. The sort predicate rejects `one` at index 0.
- [ ] **Step 2: Run, expect FAIL** (worktree Jest command, `src/app/settings/organise/organise-tag-group.component.spec.ts`)
- [ ] **Step 3: Implement** with a component method that answers both arrows from the helper (`index ± 1`); no new state.
- [ ] **Step 4: Run, expect PASS**
- [ ] **Step 5: Commit** — `feat(#3114): organise keeps saved articles first`

### Task 4: Saved articles explains itself in the feed intro

Lars picked option 2: the intro block above the first entry, **the same `app-feed-intro` element every subscription uses** — so it appears where any feed's intro appears (magazine; the intro is magazine-only by design) and nowhere new.

**Files:**
- Modify: `frontend/src/app/reader/shell/list-heading.service.ts` (`feedIntroSubscription`, new `feedIntroDescription`), `frontend/src/app/reader/shell/reader-shell.component.html` (`#feedIntro` template binds the description from the service)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` — key `reader.savedArticlesIntro`, next to `reader.savedFrom`
- Test: `frontend/src/app/reader/shell/list-heading.service.spec.ts`

**Interfaces:**
- Produces: `readonly feedIntroDescription: Signal<string | null>` on `ListHeadingService` — the feed's own `description` when it has one; otherwise, for the Saved articles feed (`isSavedFeed` and `networkOf(...) === null`), `translate('reader.savedArticlesIntro')`; otherwise null. `feedIntroSubscription` counts that explanation as an intro, so Saved articles shows the block even with no image or site URL. "Saved from <network>" feeds unchanged (scope: the named case).

Copy (en, verbatim): `"Web pages you opened here and marked favourite or keep, and the favourite, kept and shared posts of feeds you unsubscribed from."` de/fr/es: real translations following the existing terms in each file for favourite / keep / unsubscribe; French *vous*, Spanish *tú*, German as the file already addresses the reader. Check the glossary `docs/superpowers/plans/2026-11-13-2205-french-spanish-translations.md`.

- [ ] **Step 1: Failing tests** — magazine layout, selected Saved articles feed (`sourceFormat: 'saved'`, no social, description/imageUrl/siteUrl null): `feedIntroSubscription()` is that feed and `feedIntroDescription()` is the en string; a "Saved from Bluesky" feed (saved, social network bluesky) with nothing else → `feedIntroSubscription()` null; an ordinary feed with a description → `feedIntroDescription()` is that description.
- [ ] **Step 2: Run, expect FAIL** (worktree Jest command, `src/app/reader/shell/list-heading.service.spec.ts`)
- [ ] **Step 3: Implement**; template binds `[description]="heading.feedIntroDescription()"`.
- [ ] **Step 4: Run, expect PASS**, plus `feed-intro.component.spec.ts` and the reader-shell spec's intro cases
- [ ] **Step 5: Commit** — `feat(#3114): saved articles explains itself in the feed intro`

### Worktree note

The stack's `frontend` container bind-mounts the main checkout, and `docker compose` run from the worktree rebinds it for every session, so never use it here. Run Jest in a throwaway container on the worktree, with its own node_modules volume (first run does `npm ci`):

```bash
docker run --rm -v "$PWD/frontend:/app" -v sfr-3114-node-modules:/app/node_modules -w /app node:26-slim sh -c '[ -d node_modules/.bin ] || npm ci; npx jest <spec path>'
```

Spec paths in the tasks are relative to `frontend/` (`src/app/...`). Foreground commands only.
