# Sidebar Tag Tree Split Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Move the sidebar's tag tree into its own component, so that every sidebar stylesheet compiles under the 10 kB `anyComponentStyle` warning budget and the render does not change (#3116).

**Architecture:** A new standalone `SidebarTagTreeComponent` (`app-sidebar-tag-tree`) takes the place of the `<div class="tags" #tagList>` inside the Tags card. Its host element carries the class `tags`. It renders:
- the tag branches
- the tag heads, with their drop lists and cues
- the child boxes
- the tag feed lists
- the Organise-mode tag row

It also takes over the styles and the tag-drag code for these parts. The Tags card and its section head stay in the sidebar. `expanded` stays in the sidebar and is two-way bound to the tree, so open tags survive collapsing the Tags section. A feed drop, feed drag start and feed drag end go back to the sidebar through outputs. The sidebar's existing `onDrop` handles them for both lists. Feed rows appear in both components, so their drag visuals (preview, placeholder, settle animation) become one mixin in `_sidebar-row.scss`.

**Tech Stack:** Angular 22 standalone components with signals (`input`, `model`, `output`), the Angular CDK drag-drop module, SCSS with Angular's emulated encapsulation, and Jest.

**Spec:** GitHub issue #3116, plus the design the user agreed in the session: a tag-tree component, with the Tags card and its head kept in the sidebar.

## Global Constraints

- Do not change the `anyComponentStyle` budget in `frontend/angular.json` (warning 10 kB, error 14 kB).
- Done means `npx ng build` prints no budget line for any file in `reader/shell/sidebar/`. The targets are about 9 kB for the sidebar and about 7 kB for the tag tree.
- The render must be pixel-identical in the default and airy sidebars, on desktop and on phone. The drag/drop and Organise-mode behaviour must stay as it is.
- Never nest `cdkDropList`s. The tree's drop lists stay siblings of the Feeds list under the sidebar's `cdkDropListGroup`. The group reaches them through DI across the component boundary.
- Under emulated encapsulation, a selector in the tree's stylesheet cannot see the sidebar's markup. An ancestor class from the sidebar becomes `:host-context(…)`: `.organising X` → `:host-context(.organising) X`. Selectors under `:host-context(.sidebar-airy)` stay as they are.
- Frontend conventions (CLAUDE.md): standalone components with signals; `styleUrl` pointing to a sibling `.scss`; no hex colours, ad-hoc `px` spacing or media-query literals.
- Comments: none by default. Move an existing comment only if it still meets the bar, and keep it to one line where possible.
- Run Jest only in a throwaway container from the worktree root, never with `docker compose`:
  `docker run --rm -v "$PWD/frontend:/app" -v sfr-3114-node-modules:/app/node_modules -w /app node:26-slim npx jest <spec>`
- Commit format: `refactor(#3116): lower-case summary`. No Claude attribution.

## Review Focus

1. **Organise-mode tag rows.** The handle, glyph, name, ⋯ and chevron with its subtag badge keep their size and alignment. Their rules used to rely on the sidebar's `.organising` ancestor and now need `:host-context(.organising)`. The test for this is in Task 1, Step 1.
2. **Output wiring.** A feed dropped into a tag's feed list must still reorder or move it. The existing specs call the sidebar's `onDrop` directly and so never test this path. The test is in Task 1, Step 1.
3. **Feeds section during a drag.** A feed drag that starts inside a tag must still show the collapsed Feeds section as a drop target (the sidebar's `dragging`). The test is in Task 1, Step 1.
4. **Open tags survive a collapse.** Tags that were open must still be open after the Tags section is collapsed and reopened, because the tree is unmounted while the section is collapsed. The test is in Task 1, Step 1.
5. **Drag previews.** The preview of a feed dragged out of a tag is a clone appended to `<body>`. It keeps the tree's content attribute, so the tree has to carry the feed-row drag visuals too. This is checked in the live render (Task 2).

---

### Task 1: Extract `SidebarTagTreeComponent`

**Files:**
- Create: `frontend/src/app/reader/shell/sidebar/sidebar-drops.ts`
- Create: `frontend/src/app/reader/shell/sidebar/sidebar-tag-tree.component.{ts,html,scss}`
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar.component.{ts,html,scss}`
- Modify: `frontend/src/app/reader/shell/sidebar/_sidebar-row.scss` (new mixin `feed-drag`)
- Test: `frontend/src/app/reader/shell/sidebar/sidebar.component.spec.ts`

**Interfaces:**
- **`sidebar-drops.ts` exports:** the `DropData` type, moved unchanged out of `sidebar.component.ts`; `feedMove(source: DropData, target: DropData, position: number | null): MoveFeedToTag`, also moved; and `isFeedDrag(drag: CdkDrag): boolean`, which is `isSubscriptionDrag(drag.data)`. `tagIdOf` stays private to that file.
- **`SidebarTagTreeComponent`:**
  - selector `app-sidebar-tag-tree`; `host: { class: 'tags' }`
  - inputs: `tagTree = input.required<TagNode[]>()`, `selection = input.required<Selection>()`, `organising = input(false)`, `dragLocked = input(false)`, `dragDelay = input(0)`
  - two-way: `expanded = model.required<ReadonlySet<number>>()`
  - outputs: `feedDropped = output<CdkDragDrop<DropData>>()`, `feedDragStarted = output<void>()`, `feedDragEnded = output<void>()`
  - public members: `tagGroups` (computed `TagBranchView[]`; the interface moves here), `dropHover`, `toggle(tagId)`, `startTagDrag(tag)`, `moveTagDrag(clientY)`, `endTagDrag()`, `onTagHeadDrop(event)`
  - `startTagDrag` uses the host element (`inject(ElementRef)`) as the list end and origin, where the sidebar used `#tagList`.
  - A feed drop in a tag feed list sets `dropHover` to null and emits `feedDropped`. A feed drag end sets `dropHover` to null and emits `feedDragEnded`.
- **The sidebar keeps:** `expanded`, the `revealActiveTag` effect, `tagNodeById`, `onDrop`, `dragging`, `onFeedDragStart` and `onDragEnd`. It drops `dropHover`, `tagGroups`, `toggle`, the tag-drag methods, `tagList`/`tagHeadRows`, `TagBranchView`, and the imports only the tree uses. The template binds the tree like this:
  `<app-sidebar-tag-tree [tagTree]="tagTree()" [selection]="selection()" [organising]="organising()" [dragLocked]="dragLocked()" [dragDelay]="dragDelay()" [(expanded)]="expanded" (feedDropped)="onDrop($event)" (feedDragStarted)="onFeedDragStart()" (feedDragEnded)="onDragEnd()" />`
- **Mixin `feed-drag($organising: '.organising')` in `_sidebar-row.scss`:**
  - moves in the sidebar's current rules: `.feedrow.cdk-drag` (`cursor: grab`), the `.cdk-drag-preview` block (`drag-preview('.rowmenu, .dots, .chevzone')`), `.feedrow.cdk-drag-preview`, `.feedrow.cdk-drag-preview.leaf-preview`, `.feedrow.cdk-drag-placeholder`, `.cdk-drag-animating`, and `#{$organising} .feedrow.cdk-drag-placeholder`, each with its declarations unchanged
  - the sidebar includes `row.feed-drag`; the tree includes `row.feed-drag(':host-context(.organising)')`
- **The tree's stylesheet** takes the sidebar's `@include row.dots`, `row.drag-handle`, `row.group` and `row.row-parts`, plus `row.chevron('.chevzone')`. It also takes every rule whose selector names `.tags`, `.tagfeeds`, `.tag-child`, `.taghead`, `.tag-group`, `.tag`, `.drop-before`/`.drop-after`, `.drop-active` or `.rowbody`, with declarations unchanged. `.tags` becomes `:host`, and the `.organising` prefixes are rewritten as above.
- **Rules that mix the Feeds list with tree selectors are split, with declarations unchanged:**
  - `.tags, .feedlist, .tagfeeds, .tag-child`
  - `.feedlist, .tag-group > .tagfeeds, .tag-child`
  - `.taghead, .feedlist, .tag-child`
  - `.organising .feedlist, .organising .tagfeeds, .organising .tag-child`
  - the `.feedrow.cdk-drag, .tag.cdk-drag` cursor rule

  The `.feedlist` part stays in the sidebar; the rest moves.
- **What the sidebar keeps:** `.organising .tags-head`, `@include row.chevron('.section-chevron')` and `row.row-parts` (for `.slot`). It drops its `dots`, `drag-handle` and `group` includes.

- [ ] **Step 1: Write the failing tests**

  First, in `sidebar.component.spec.ts`, add `const tree = (fixture) => fixture.debugElement.query(By.directive(SidebarTagTreeComponent)).componentInstance as SidebarTagTreeComponent;`. Point every existing call to `toggle`, `startTagDrag`, `moveTagDrag`, `endTagDrag` and `onTagHeadDrop` at `tree(fixture)`. `expanded`, `onDrop` and `dragging` stay on `fixture.componentInstance`. Import `DropData` from `./sidebar-drops`.

  Then add these tests, in a new `describe('the tag tree (#3116)')`:
  - `it('renders the tree as the Tags card's .tags list')`: with a `tagTree` of one node, `fixture.nativeElement.querySelector('.card > app-sidebar-tag-tree.tags')` is not null, and `.tags .taghead` has a length of 1.
  - `it('hands a feed dropped in a tag list to the sidebar')`: build a reorder event with the spec's existing `reorder({ kind: 'tag', tag: tagNode(10).tag }, 0, 2)` helper and call `tree(fixture).feedDropped.emit(event)`. Expect `manageActions.reorderTagFeeds` to have been called with the same arguments as the existing `onDrop` reorder test.
  - `it('shows the Feeds drop target while a feed drags out of a tag')`: call `tree(fixture).feedDragStarted.emit()` and run `detectChanges`. Expect `fixture.componentInstance.dragging()` to be `true`, and the `.feedlist` to be mounted while `untagged` is empty. Then call `tree(fixture).feedDragEnded.emit()` and expect `dragging()` to be `false`.
  - `it('keeps open tags across collapsing the Tags section')`: call `tree(fixture).toggle(10)`, collapse the section through its `.tags-head .section-chevron` click, then reopen it. Expect `[...fixture.componentInstance.expanded()]` to equal `[10]`, and a `.tag-child` to be rendered.
  - `it('lays the Organise tag row out with handle, glyph, name, ⋯ and chevron')`: mount with `coarse: true` and set `organising` to `true`. Expect the first `.tags .tag` to have the child classes `['handle', 'rowbody', 'dots', 'chevzone']`, in order.

- [ ] **Step 2: Run the tests and confirm they fail**

  Run: `docker run --rm -v "$PWD/frontend:/app" -v sfr-3114-node-modules:/app/node_modules -w /app node:26-slim npx jest src/app/reader/shell/sidebar/sidebar.component.spec.ts`
  Expected: FAIL. `SidebarTagTreeComponent` cannot be resolved yet (`Cannot find module './sidebar-tag-tree.component'`).

- [ ] **Step 3: Implement**
  1. Create `sidebar-drops.ts`.
  2. Create the tree component. Its template is the sidebar's `#tagBranch`, `#tagHead` and `#tagFeeds` templates moved unchanged, plus the `@for (group of tagGroups())` loop that used to sit inside `<div class="tags">`.
  3. Move the styles and add the `feed-drag` mixin, as set out in the Interfaces block above.
  4. Replace `<div class="tags" #tagList>…</div>` in the sidebar template with the binding shown in the Interfaces block.

- [ ] **Step 4: Run the tests and confirm they pass**

  Run the same command as Step 2. Expected: PASS, all tests.
  Also run `docker run --rm -v "$PWD/frontend:/app" -v sfr-3114-node-modules:/app/node_modules -w /app node:26-slim npx jest src/app/reader/shell/sidebar`. Expected: PASS.

- [ ] **Step 5: Check the budget**

  Run from `frontend/`: `./node_modules/.bin/ng build 2>&1 | grep -i "budget\|sidebar"`
  Expected: no line names `sidebar.component.scss` or `sidebar-tag-tree.component.scss`. Quote the output in the report.

- [ ] **Step 6: Lint the changed files**

  Run in the container: `npx eslint <changed ts/html> && npx prettier --check <changed files> && npx stylelint <changed scss>`
  Expected: clean.

- [ ] **Step 7: Commit**

  ```bash
  git add frontend/src/app/reader/shell/sidebar
  git commit -m "refactor(#3116): move the sidebar tag tree into its own component"
  ```

### Task 2: Live render check (controller)

The controller does this task, not an implementer.

Before Task 1 starts, take "before" screenshots on `develop` code: serve the worktree with `ng serve --port 4201` and the proxy to `https://localhost:8443`, and use the built-in browser. The set is:
- the default and airy sidebars, on desktop and on phone
- an open tag with a child tag
- Organise mode, on a phone viewport (coarse)

After Task 1, take the same shots again and compare them pixel by pixel. Then drag a feed out of a tag into Feeds, reorder within a tag, and drag a tag (following the CDK drag live-check recipe). Send the before/after pairs to the user.
