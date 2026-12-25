# Digest rows and collapsed folders in organise mode Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The sidebar's organise mode lists saved searches and followed stories with their digest switch, and starts with every folder collapsed.

**Architecture:** `OrganiseFolders`, a small service provided on the sidebar, holds which folders are open in organise mode; the sidebar empties it each time the mode starts, and every folder reads it instead of its own toggle while organising. The saved-search and followed-story components stay mounted in both modes and draw plain rows whose ⋯ opens one shared action sheet.

**Tech Stack:** Angular 22 (standalone, signals), Angular CDK drag-drop, Transloco, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-25-3257-organise-digest-rows-design.md`

## Global Constraints

- Frontend only. Nothing outside organise mode changes, except that a folder left open in the drawer is still open after Done.
- Every start of organise mode begins with everything collapsed, also the folder of the list that is open.
- No new i18n key: use `reader.manage` (`{ name }`) for a ⋯, `reader.digest.include`, `reader.removeSavedSearch`, `reader.unfollowStory`, `reader.followedStoryFallback` and the existing `reader.toggle…` labels.
- No new dependency. No nested `cdkDropList`.
- Styles in the sibling `.scss`; no hex colour, ad-hoc `px` or media-query literal.
- Names in full words; default to no comment; commits are `type(#3257): lower-case summary` without attribution.
- All paths below are under `frontend/src/app/reader/shell/sidebar/` unless they start with another folder.
- Jest runs in Docker, from the repo root: `docker compose exec -T frontend npx jest <path below frontend/>`. During a task run only the specs named in it; no `npm run check`.
- Foreground commands only: no background shells, no `sleep` or `until` loops. Do not stop, restart or recreate a container.

## Review Focus

- Folders left open in the drawer (saved searches, followed stories, a label folder closed by its chevron while one of its labels is showing) are unchanged after organise mode and Done.
- A feed dragged out of an open tag while Feeds is collapsed still lands in Feeds.
- A story without a headline: its row, its ⋯ label and its sheet title read "Followed story".
- The digest check in an open sheet follows the live row, so a second tap undoes the first.
- Offline, the new lists are inert in organise mode as they are in the drawer.

---

### Task 1: Tags, Feeds and the collections start collapsed

**Files:**
- Create: `organise-folders.service.ts`, `organise-folders.service.spec.ts`
- Modify: `sidebar.component.{ts,html,scss,spec.ts}`, `sidebar-tag-tree.component.{html,scss}`, `sidebar-collection.component.{ts,html,scss,spec.ts}`, `_sidebar-row.scss`, `sidebar-followed-stories.component.scss`

**Interfaces:**
- Consumes: `toggled(set, value)` from `core/toggled-set`; `FeedGroupName`, `LabelCollection`, `SocialNetworkName`, `NetworkFeedKind`.
- Produces:

```ts
export type OrganiseFolder =
  | FeedGroupName                                   // 'tags' | 'feeds'
  | LabelCollection                                 // 'favorites' | 'kept' | 'labeled'
  | 'saved-searches'
  | 'followed-stories'
  | SocialNetworkName
  | `${SocialNetworkName}-${NetworkFeedKind}`;

@Injectable()
export class OrganiseFolders {
  readonly openTags: Signal<ReadonlySet<number>>;
  isOpen(folder: OrganiseFolder): boolean;          // reads a signal, so it is reactive in templates
  toggle(folder: OrganiseFolder): void;
  setOpenTags(tagIds: ReadonlySet<number>): void;
  closeAll(): void;                                 // folders and tags
}
```

  and the mixin `toggle-button($button)` in `_sidebar-row.scss`: the button reset `.followed-toggle` has today (`padding: 0; border: 0; background: none; font: inherit; text-align: left; cursor: pointer`), which `sidebar-followed-stories.component.scss` then includes instead of its own copy.

- [ ] **Step 1: Write the failing service spec**

```ts
it('starts with every folder closed')            // isOpen('tags') === false, openTags().size === 0
it('opens and closes one folder on its own')     // toggle('tags') → isOpen('tags') true, isOpen('feeds') false; again → false
it('closes folders and tags together')           // toggle('kept'); setOpenTags(new Set([1])); closeAll() → false, size 0
```

- [ ] **Step 2: Run it, expect FAIL (module not found)**

Run: `docker compose exec -T frontend npx jest src/app/reader/shell/sidebar/organise-folders.service.spec.ts`

- [ ] **Step 3: Implement `OrganiseFolders`; run again, expect PASS**

- [ ] **Step 4: Write the failing sidebar and collection specs**

In `describe('organise mode')` of `sidebar.component.spec.ts`:

```ts
it('starts organising with Tags, Feeds and every tag collapsed, whatever the drawer has open')
//   mount({ coarse: true, tagTree: tree, untagged: [sub(9)] }); componentInstance.expanded.set(new Set([1]));
//   organising → true: no '.taghead', no '.feedlist .feedrow'; '.tags-head .section-chevron' aria-expanded 'false'.
//   click '.tags-head .section-chevron' → '.taghead' is there, its '.chevzone' aria-expanded is 'false'.
it('opens Tags from the title too')
//   click '.tags-head button.section-link' → '.taghead' is there; a second click → gone.
it('opens a tag from its name')
//   Tags open; click '.tag button.rowbody' → '.tagfeeds' is there; Router.url stays '/'.
it('collapses everything again on the next start, and leaves the drawer as it was')
//   drawer: Tags open (default), expanded {1}. Organise, open Tags and Feeds, Done (organising → false):
//   '.tagfeeds' is there and localStorage 'sfr.tags.collapsed' is still null. Organise again → no '.taghead'.
it('shows the untagged feeds while a feed is dragged with Feeds collapsed')
//   organising, untagged [sub(9)]; componentInstance.onFeedDragStart() → '.feedlist .feedrow' is there; onDragEnd() → gone.
```

In `sidebar-collection.component.spec.ts` (provide a real `OrganiseFolders` in `mount`):

```ts
it('starts with its labels folded while organising, and opens from the title or the chevron')
//   organise('favorites') with one label: rowNames [] and '.chevzone' aria-expanded 'false';
//   click '.collection-head button.section-link' → ['Home', 'Unlabeled']; toggle() → [].
it('has no chevron and a plain title while organising without label folders')
//   labels []: no '.chevzone'; '.collection-head .section-link' is a SPAN; dotsIn(fixture) === 1.
it('does not open the folder of the label that is showing while organising')
//   selection { kind: 'favorites', label: 2 }: rowNames [].
it('keeps a folder closed by its chevron closed after organising')
//   selection { kind: 'favorites', label: 2 }, not organising: open by selection; toggle() closes it;
//   organising true, then false: rowNames [].
```

- [ ] **Step 5: Run both specs, expect the new tests to FAIL**

Run: `docker compose exec -T frontend npx jest src/app/reader/shell/sidebar/sidebar.component.spec.ts src/app/reader/shell/sidebar/sidebar-collection.component.spec.ts`

- [ ] **Step 6: Implement**

- `SidebarComponent` provides `OrganiseFolders` and calls `closeAll()` in an effect when `organising()` becomes true (`untracked`, like `exitOrganiseOnFinePointer`).
- `tagsOpen`, `feedsOpen`: computed signals that read `folders.isOpen('tags' | 'feeds')` while organising, else `tagsExpanded()` / `feedsExpanded()`. They replace `tagsExpanded() || organising()` and `feedsExpanded() || dragging() || organising()` (→ `feedsOpen() || dragging()`).
- The tag tree gets `[expanded]="openTags()"` and `(expandedChange)="setOpenTags($event)"`: organising reads and writes `folders.openTags`, else the existing `expanded` signal. `SidebarTagTreeComponent`'s class does not change.
- The `#sectionHead` template, organising: `<button type="button" class="section-link" [aria-expanded]>` with icon and label, then the actions, then the same `.section-chevron` as in the drawer, both toggling `head.group` in `folders`. No count, no link.
- A tag row's `.rowbody` becomes a `<button type="button" [aria-expanded]>` that calls `toggle(node.tag.id)`. Handle, ⋯ and chevron stay as they are, in this order: handle, rowbody, dots, chevzone.
- `SidebarCollectionComponent`: `shown` is `hasFolders && (organising() ? folders.isOpen(collection()) : folder.expanded())`. Organising with folders, the head's title is a `button.section-link`, and the chevron follows the ⋯; without folders the title stays a span and the chevron column stays empty, so the ⋯ of all three heads line up. `toggleFolder()` toggles `folders` while organising and never the stored state.
- `sidebar.component.html`: one collections card for both modes instead of two copies, so the collections stay mounted: `app-sidebar-views section="all-items"` is `@if (!organising())`, the three collections take `[organising]="organising()"`, and the card carries `collections-card` while organising and `views-group` otherwise. The Organise hint and the drawer head stay above it.
- Styles: `toggle-button` for the new buttons. In organise mode an open section head stays flat: the band of `.section-head:has(> [aria-expanded='true'])` (margin, padding, border, background, `::before`) must not apply there, in the boxed and the airy style.

- [ ] **Step 7: Bring the older organise tests along**

Tests that reach tag, feed or label rows while organising open the folder first (a helper `openFolder(fixture, selector)`); their other assertions stay. Three change on purpose: "leaves out saved searches and keeps the tags open under a plain head" now expects Tags collapsed under a button title with a chevron (its saved-search line stays until Task 3); `.rowbody` is a `BUTTON`; "lists the labels without a toggle, a link or a count" opens first and drops only the toggle claim.

- [ ] **Step 8: Run the three specs and `sidebar-inert-dimming.spec.ts`, expect PASS; commit**

```bash
git add frontend/src && git commit -m "feat(#3257): organise mode starts with tags, feeds and collections collapsed"
```

---

### Task 2: The networks start collapsed

**Files:**
- Modify: `sidebar-social-section.component.{ts,html,scss,spec.ts}`, `sidebar-group-row.component.{ts,html,scss,spec.ts}`

**Interfaces:**
- Consumes: `OrganiseFolders` and `toggle-button` from Task 1.
- Produces: `SidebarGroupRowComponent.organising = input(false)`: its title is a button that emits `toggled` instead of a link.

- [ ] **Step 1: Write the failing specs** (provide a real `OrganiseFolders` in the social `mount`)

```ts
// sidebar-social-section.component.spec.ts
it('starts collapsed while organising, and opens from the title or the chevron')
//   ONE_ACCOUNT, organising: no 'app-sidebar-feed-row'; '.section-chevron' aria-expanded 'false';
//   click '.section-head button.section-link' → 2 rows; click '.section-chevron' → 0.
it('leaves the stored state of the network and its groups alone while organising')
//   WITH_PROFILES, organising: open the network and its Feeds group, then organising false:
//   localStorage 'sfr.bluesky.collapsed' and 'sfr.bluesky.profiles.collapsed' are null, the Feeds group is closed.
it('opens a feed group from its title while organising, without a link')
//   network open: '[data-testid="sidebar-social-feeds"] a' is null; click its 'button.nav' → its feed rows show.
// sidebar-group-row.component.spec.ts
it('is a button that toggles while organising')
//   no 'a'; click 'button.nav' → `toggled` emitted once.
```

- [ ] **Step 2: Run both specs, expect the new tests to FAIL**

Run: `docker compose exec -T frontend npx jest src/app/reader/shell/sidebar/sidebar-social-section.component.spec.ts src/app/reader/shell/sidebar/sidebar-group-row.component.spec.ts`

- [ ] **Step 3: Implement**

- The section reads `folders.isOpen(network)` while organising instead of `expanded() || organising()`, and `folders.isOpen(`${network}-${kind}`)` for a feed group; the toggles write there too. The stored toggles are not touched.
- The organising head: `button.section-link` with logo and label, ⋯, `.section-chevron`. It stays flat when open, as the heads in Task 1.
- The group row keeps one template for the title's content and wraps it in `a.nav` or `button.nav`.

- [ ] **Step 4: Bring older organise tests along as in Task 1; run both specs, expect PASS; commit**

```bash
git add frontend/src && git commit -m "feat(#3257): networks and their feed groups start collapsed in organise mode"
```

---

### Task 3: Saved searches and followed stories in organise mode

**Files:**
- Create: `sidebar-saved-searches.component.spec.ts`
- Modify: `sidebar-row-actions.service.{ts,spec.ts}`, `sidebar-followed-stories.component.{ts,html,scss,spec.ts}`, `sidebar-saved-searches.component.{ts,html,scss}`, `sidebar.component.{html,scss,spec.ts}`

**Interfaces:**
- Consumes: `OrganiseFolders` (`'saved-searches'`, `'followed-stories'`) and `toggle-button` from Task 1; `cappedRows({ showAll })`.
- Produces:

```ts
/** A saved search or followed story, as its organise sheet needs it. */
export interface DigestRow {
  title: string;
  digestOn: boolean;
  isIncluded: () => boolean;                        // reads the live row
  setIncluded: (included: boolean) => void;
  removeLabel: string;                              // already translated
  remove: () => void;
}
SidebarRowActions.openDigestRowSheet(row: DigestRow): void
```

  and `organising = input(false)` on both components.

- [ ] **Step 1: Write the failing sheet specs** in `sidebar-row-actions.service.spec.ts`

```ts
it('offers the digest switch, then the removal')
//   open called with { title: 'climate', actions: [
//     expect.objectContaining({ id: 'includeInDigest', label: 'Include in digest' }),
//     ACTION_SHEET_DIVIDER,
//     { id: 'remove', label: 'Remove saved search', danger: true } ] }
it('offers only the removal with the digest off')   // actions: [{ id: 'remove', … }]
it('flips from the live row, so a second tap undoes the first')
//   isIncluded reads a signal that setIncluded writes: toggle(), toggle() → setIncluded called with true, then false
it('removes only when the removal is chosen')       // of('remove') → remove called once; of(undefined) → not called
```

- [ ] **Step 2: Write the failing component specs**, in both component specs, `organising` true and digest on

```ts
it('starts collapsed under a button title while organising')
//   no rows; '.section-link' is a BUTTON; click it → rows; click '.chevzone' → none
it('lists every row, with no link, count, bubble, highlight or Show more while organising')
//   8 rows with unread (stories: also newCount) and one of them active: 8 rows; no 'a', '.count', '.section-count',
//   '.badge', '.active', '.current', 'app-sidebar-show-more .hidden rows link', 'app-sidebar-row-menu'
it('marks the included rows with the envelope while organising, and none with the digest off')
it('opens the sheet of a row from its ⋯')
//   aria-label 'Manage <name>'; openDigestRowSheet called with title, digestOn true, removeLabel;
//   its setIncluded(true) → store.setIncludeInDigest(id, true); isIncluded() follows a changed input;
//   its remove() → followed.unfollow(id) / the removeSavedSearch output with the id
it('keeps the drawer folder as it was after organising')
//   opened in the drawer, organising true → collapsed, false → open; and the other way round
// followed stories only:
it('names a story without a headline "Followed story" in its row, ⋯ and sheet')
```

- [ ] **Step 3: Write the failing sidebar specs**

```ts
it('puts saved searches and followed stories in one card between the collections and Tags while organising')
//   heads in order: 'Saved searches', 'Followed stories'; no '.for-you', no Trending view in that card
it('forwards the removal of a saved search while organising')   // `removeSavedSearch` emits the id
it('keeps the digest rows inert offline while organising')       // the card carries `inert`
it('keeps saved searches open in the drawer after organising')
```

- [ ] **Step 4: Run the four specs, expect the new tests to FAIL**

Run: `docker compose exec -T frontend npx jest src/app/reader/shell/sidebar/sidebar-row-actions.service.spec.ts src/app/reader/shell/sidebar/sidebar-followed-stories.component.spec.ts src/app/reader/shell/sidebar/sidebar-saved-searches.component.spec.ts src/app/reader/shell/sidebar/sidebar.component.spec.ts`

- [ ] **Step 5: Implement**

- `openDigestRowSheet` follows `openFeedSheet`: `takeUntilDestroyed`, `checked: computed(isIncluded)`, `toggle: () => setIncluded(!isIncluded())`.
- Both components: `showAll: this.organising`; an `open` computed from `folders` or their own signal; the row's content (icon, name, W/P pills or "quiet" badge, envelope) is one template inside `a.nav` or `span.nav`. The ⋯ is a `button.dots` (`more_horiz`, `size="md"`, `aria-haspopup="dialog"`) in the chevron column, as on label rows.
- The bell takes `newCount` 0 while organising, on the head and the rows.
- `sidebar.component.html`: the second card moves out of the `@if`, so both components stay mounted; For you and Trending are `@if (!organising())`, and `[organising]="organising()"` goes to both lists. While organising the card pads like `.collections-card`. With both lists empty the existing `.views-group:not(:has(…))` rule hides it.
- Sublist rows align with the label rows of the card above.

- [ ] **Step 6: Drop the saved-search claim from "leaves out saved searches…" (rename the test); run the four specs, expect PASS; commit**

```bash
git add frontend/src && git commit -m "feat(#3257): saved searches and followed stories in organise mode, with their digest switch"
```

---

### Task 4: The phone smoke and the docs

**Files:**
- Modify: `frontend/e2e/sidebar-mobile.spec.ts`, `docs/design-language.md`

- [ ] **Step 1: Extend 'drawer navigation, organise mode and the action sheet stay on-screen'**

Stub `GET **/api/me/trending/followed` (confirm the path in `trending-api.ts`) with one `aFollowedStoryWire({ headline: 'Harbour bridge' })`, keeping the spec independent of the account's data. After the Organise switch: `Manage News` is hidden; a click on `Toggle tags` shows it, and `The Verge` stays hidden although News was open in the drawer. A click on `Show or hide followed stories` shows `Manage Harbour bridge`; its sheet has the menuitem `Unfollow story`. After Organise is switched off, `The Verge` is visible again. The rest of the test stays.

- [ ] **Step 2: Run it from the repo root's `frontend/`**

Run: `npx playwright test e2e/sidebar-mobile.spec.ts --trace off`
Expected: PASS. If the login is unavailable the test skips: report that, do not count it as passed.

- [ ] **Step 3: Update `docs/design-language.md`** where it describes the old behaviour: "The right edge is columns", "The view groups", "Collection blocks" (labels always shown), "Digest rows" and "Phone" ("It leaves Saved searches out"). State: every folder collapsed at each start, title or chevron toggles, the drawer's folders untouched, the new card and its sheet, heads flat when open. Edit the sentences in place; no new section.

- [ ] **Step 4: Commit**

```bash
git add frontend/e2e docs && git commit -m "docs(#3257): organise mode's folders and digest rows; phone smoke covers them"
```

---

## Before the PR (controller)

1. Real render at phone size (coarse pointer), boxed and airy, light and dark: ⋯ and chevrons in line across all heads, open heads flat, story rows, the sheet. Send Lars screenshots.
2. Real drag on that render: a feed out of an open tag onto collapsed Feeds; a feed from Feeds onto a collapsed tag.
3. Whole-branch review, `/simplify`, then `npm run check` (alone) and `npm run build`. No backend gates: the branch is frontend and docs only.
