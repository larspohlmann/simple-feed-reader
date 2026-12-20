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
- Test: `frontend/src/app/reader/shell/sidebar/sidebar.component.spec.ts`

**Interfaces:**
- Consumes: `untagged()` (now saved-first), `isSavedFeed`.
- Produces: `readonly keepsSavedFirst = (index: number, drag: CdkDrag): boolean` on `SidebarComponent`, bound as `[cdkDropListSortPredicate]="keepsSavedFirst"` on the untagged `.feedlist`. True when the list does not start with a saved feed, or the dragged item is that saved feed and `index === 0`, or the dragged item is another feed and `index > 0`.

- [ ] **Step 1: Write the failing tests**

```ts
it('marks a leading saved feed row as pinned', () => {
  const fixture = mount({ untagged: [{ ...sub(9), sourceFormat: 'saved' }, sub(1)] });
  const rows = fixture.nativeElement.querySelectorAll('.feedlist > .feedrow');
  expect(rows[0].classList).toContain('pinned');
  expect(rows[1].classList).not.toContain('pinned');
});

describe('keepsSavedFirst', () => {
  // saved = { ...sub(9), sourceFormat: 'saved' }; drag(x) = { data: x } as CdkDrag
  it('keeps another feed off index 0 while a saved feed leads', ...);   // (0, drag(sub(1))) → false; (1, drag(sub(1))) → true
  it('keeps the saved feed at index 0', ...);                           // (0, drag(saved)) → true; (1, drag(saved)) → false
  it('allows any index without a saved feed', ...);                     // untagged [sub(1), sub(2)]: (0, drag(sub(2))) → true
});
```

- [ ] **Step 2: Run, expect FAIL** — the worktree Jest command with `src/app/reader/shell/sidebar/sidebar.component.spec.ts`.

- [ ] **Step 3: Implement** — `[class.pinned]="$first && isSavedFeed(subscription)"` on the untagged `.feedrow` (expose `isSavedFeed` as a component field); `keepsSavedFirst` as above; SCSS:

```scss
.feedrow.pinned:not(:last-child) { /* divider below, same rule as the social section's .divider */ }
```

Draw it with `::after` or `border-bottom` + `padding-bottom`, `1px solid var(--border)`, inset like `.divider`; hidden on `.cdk-drag-placeholder`/preview.

- [ ] **Step 4: Run, expect PASS**

- [ ] **Step 5: Commit** — `feat(#3114): divider under pinned saved articles, keep it first on drop`

### Worktree note

The stack's `frontend` container bind-mounts the main checkout, and `docker compose` run from the worktree rebinds it for every session, so never use it here. Run Jest in a throwaway container on the worktree, with its own node_modules volume (first run does `npm ci`):

```bash
docker run --rm -v "$PWD/frontend:/app" -v sfr-3114-node-modules:/app/node_modules -w /app node:26-slim sh -c '[ -d node_modules/.bin ] || npm ci; npx jest <spec path>'
```

Spec paths in the tasks are relative to `frontend/` (`src/app/...`). Foreground commands only.
