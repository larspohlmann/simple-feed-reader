# Inline Links in the Reader Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An opt-in preference that lets a reader open any link in an article's text or its comments in the app's reader: hold it on touch, point at it with a mouse.

**Architecture:** A directive marks each server-HTML text as a link region and reports to one `ArticleLinkMenu` per article page, which owns the hold, the action sheet and the state of one hover bubble. Opening goes through `UrlOpener` and the existing `POST /api/reader/open`. The preference is one more account-level boolean beside `confirmMarkRead`.

**Tech Stack:** Symfony 8.1 / Doctrine, Angular 22 signals, CDK Overlay and Dialog (both installed), Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-21-3137-inline-links-in-reader-design.md`

## Global Constraints

- Preference key `articleLinkMenu`, **default false**. Off means no listener, no style and no change to any link.
- A plain tap or click always keeps opening the original.
- No new endpoint, no new dependency.
- Regions: article body, comment text, thread posts. Not lists, summaries, quoted posts, link cards, or a comment's author and time links.
- Links: `http(s)` only; not links with a picture in them, not in-page jumps. Hashtags and mentions (text starting `#` or `@`) get the sheet without "Open in reader" and no bubble.
- The article's own address, not the one rewritten to the user's instance, everywhere except "Open original".
- Hold: 500 ms. Sheet order: Open in reader, Open original, Copy link, Share (only where `navigator.share` exists). Offline: no "Open in reader", no bubble.
- UI copy in en, de, fr, es: the spec's table, verbatim. Reuse the keys `reader.openInReader`, `reader.openOriginal`, `reader.share.copyLink`, `reader.share.copied`, `reader.share.copyFailed`, `reader.share.system`, `reader.share.failed`.
- Styles in sibling `.scss`, tokens only. No commit, PR or comment carries Claude attribution. Commits: `type(#3137): lower-case summary`.
- Per task run only the tests named in it plus cs/stan or lint on changed files; foreground commands only. Jest runs in the container: `docker compose exec -T frontend npx jest <path>`.

## Review Focus

- The reader closes or changes the article while the address is still being looked up: nothing opens afterwards (Task 3).
- A finger lifts after a hold: the link must not also open in a new tab, and the next ordinary tap must work (Task 4).
- The finger slides sideways after the sheet appeared: the article beneath must not swipe away (Task 4).
- A link wrapped over two lines, or one that scrolls away or is re-rendered: the bubble follows the hovered line and never floats over nothing (Task 5).
- Comments reloaded, or the preference switched on or off with an article open: links work, or stop working, without reopening the article (Task 4).

## File Structure

| File | Responsibility |
|---|---|
| `frontend/src/app/reader/article/link-menu/inline-link.ts` | Which link, if any, an event is on |
| `…/link-menu/link-hold.ts` | Touch gesture on one region: hold, cancel, swallowed click |
| `…/link-menu/link-region.directive.ts` | `[appLinkRegion]`: listeners on a region while the preference is on |
| `…/link-menu/article-link-menu.service.ts` | Per article page: sheet, pointed link, opening |
| `…/link-menu/link-bubble.component.{ts,html,scss}` | The hover and focus bubble |
| `frontend/src/styles/_link-region.scss` | Suppresses the phone's own link menu inside a region |
| `frontend/src/app/reader/shell/url-opener.service.ts` | Gains `openFromArticle()` |

---

### Task 1: iPhone probe (throwaway, needs Lars)

Nothing here is committed. **This is a gate: no other task starts before Lars has judged the hold.**

**Produces:** the variant for `_link-region.scss` and the order of `pointerup`, `click` and `pointercancel` after a hold, both recorded in the spec's "Risk" section.

- [x] **Step 1: Build the page** in the session scratchpad: long text with single-line, wrapped and comment-style links, inside an ancestor with a non-passive `touchmove` listener like `ArticleGestures`. A 500 ms hold on a link opens a fake bottom sheet. Pointer and touch events and clicks go by `navigator.sendBeacon` to a logging `python3 -I` server. A counter in `localStorage` picks the variant per reload:
  - A: `-webkit-touch-callout: none` on links
  - B: A plus `-webkit-user-drag: none`
  - C: B plus `user-select: none` on the link only from `pointerdown` until the pointer ends
  - D: B plus `user-select: none` on links permanently
- [x] **Step 2: Try it in the iOS simulator and the Android emulator**, only after asking Lars whether they are free. This finds page bugs; it decides nothing.
- [x] **Step 3: Lars tests on the iPhone**: per variant, hold a link, tap a link, scroll starting on a link, swipe sideways from a link, select text across a link.
- [x] **Step 4: Pick the first variant** in the order A–D with no Safari callout, no text selection, no link drag, and working scroll, tap and selection. If none passes, or Lars dislikes the hold, **stop and ask**; the spec's fallback is a tap that asks.
- [x] **Step 5: Record variant and event order in the spec and commit** `docs(#3137): record the iphone hold probe`. If a click arrives later than the task after `pointerup`, adjust Task 4's release rule in this plan in the same commit.

---

### Task 2: The preference, end to end

**Files:**
- Create: `backend/migrations/Version20261221120000.php`
- Modify: `backend/src/Entity/ReadingSettings.php`, `backend/src/Entity/ReadingSettingsChange.php`, `backend/src/Dto/Me/UpdatePreferencesRequest.php`, `backend/src/Http/MeJson.php`, `backend/src/Service/Operations/Backup/{AccountLineNormalizer,Model/ReadingSettingsLineModel,Pass/RestoreLoadPass}.php`, `docs/backup.md` (the `account` row)
- Modify: `frontend/src/app/core/preferences/{preferences-writer,preferences.service}.ts`, `frontend/src/app/core/auth/auth.service.ts`, `frontend/src/app/settings/preferences/preferences-section.component.html`, `frontend/public/i18n/{en,de,fr,es}.json`, `frontend/e2e/support/auth.ts`, and the typed profile fixtures that already name `confirmMarkRead`
- Test: every `backend/tests` file that names `confirmMarkRead` or `setConfirmingMarkRead`; `preferences.service.spec.ts`; `preferences-section.component.spec.ts`

**Interfaces — Produces:**
- `ReadingSettings::isArticleLinkMenuEnabled(): bool`, `setArticleLinkMenuEnabled(bool $enabled): void`; property `$articleLinkMenuEnabled`, column `article_link_menu`
- JSON key `articleLinkMenu`, always directly after `confirmMarkRead`
- `PreferencesService.articleLinkMenu: Signal<boolean>`, `articleLinkMenuSaveFailed: WritableSignal<boolean>`, `setArticleLinkMenu(enabled: boolean): void`

- [ ] **Step 1: Write the failing backend tests**, beside each `confirmMarkRead` counterpart:
  - `ReadingSettingsTest`: a new entity answers `false`; `apply(new ReadingSettingsChange(articleLinkMenu: true))` makes it `true`; an empty change leaves it.
  - `ReaderPreferencesControllerTest`: default `'articleLinkMenu' => false`; provider rows `'article link menu' => ['articleLinkMenu', true]` and `'a string for the article link menu' => ['{"articleLinkMenu":"true"}']`.
  - `MeControllerTest`, `AccountLineSourceTest`, `BackupLineGoldenTest`: the key after `confirmMarkRead`, `true` where the fixture sets it, `false` in the defaults row.
  - `AccountLineNormalizerTest`: a line without the key reads `false`; `'articleLinkMenu' => true` reads `true`.
  - `FullyPopulatedAccount` sets it `true`; `BackupFieldDeclarations` gets `'articleLinkMenuEnabled' => 'articleLinkMenu'`.
- [ ] **Step 2: Run** `cd backend && php bin/phpunit --filter 'ReadingSettings|ReaderPreferences|MeController|AccountLine|BackupLineGolden|BackupSchemaCoverage'`. Expected: FAIL, unknown named parameter `articleLinkMenu`.
- [ ] **Step 3: Implement**, mirroring `confirmMarkRead` in every file listed, with `false` as the default everywhere. The migration copies `Version20261207120000` with column `article_link_menu`, `DEFAULT 0 NOT NULL` and the description `Let an account open links in articles and comments in the reader (#3137).`
- [ ] **Step 4: Run** the filter again (PASS), then `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` and `docker compose exec php bin/console doctrine:schema:validate` (in sync). On a scratch SQLite file, migrate from empty and validate: in sync.
- [ ] **Step 5: Write the failing frontend tests**
  - `preferences.service.spec.ts`: starts `false`; `setArticleLinkMenu(true)` applies at once and writes `[{ articleLinkMenu: true }]`; a failed write keeps `true` and sets `articleLinkMenuSaveFailed`; `adopt` takes the account's value and reads a missing key as `false`; `reset` returns both to `false`.
  - `preferences-section.component.spec.ts`: toggle ids equal `['confirm-mark-read-toggle', 'article-link-menu-toggle', 'list-autoplay-toggle', 'scrape-fallback-toggle']`; the toggle starts unchecked; clicking writes `{ articleLinkMenu: true }`; the row shows `en.settings.articleLinkMenuHint`; a failed write shows `en.settings.articleLinkMenuSaveFailed`.
- [ ] **Step 6: Run** both specs: FAIL. **Implement** the service members like `confirmMarkRead`'s and the settings row after it. Keys `settings.articleLinkMenu` and `settings.articleLinkMenuHint` take the spec's titles and descriptions. `settings.articleLinkMenuSaveFailed`:
  - en: `The link setting changed on this device, but could not be saved to your account.`
  - de: `Die Link-Einstellung wurde auf diesem Gerät geändert, konnte aber nicht in deinem Konto gespeichert werden.`
  - fr: `Le paramètre des liens a été changé sur cet appareil, mais n'a pas pu être enregistré dans votre compte.`
  - es: `El ajuste de enlaces cambió en este dispositivo, pero no se pudo guardar en tu cuenta.`
- [ ] **Step 7: Run** both specs and `i18n-dictionaries.spec.ts`: PASS. In `backend/`: `composer cs`, `composer stan`, `composer md`: clean.
- [ ] **Step 8: Commit** `feat(#3137): a preference for opening article links in the reader`

---

### Task 3: Open an address from inside an article

**Files:**
- Modify: `frontend/src/app/reader/shell/url-opener.service.ts`
- Test: `frontend/src/app/reader/shell/url-opener.service.spec.ts`

**Interfaces:**
- Consumes: `RelatedTrail.chain()`, `RelatedTrail.record()`
- Produces: `UrlOpener.openFromArticle(url: string): Observable<void>`. It completes in every case, a refusal included (shown as a toast), and never errors.

Rules, once the answer is in:

| Answer | Page on top | Navigation |
|---|---|---|
| any, a refusal included | not the stop that was on top when asked, or the reader was left | none, and no toast |
| `entryId` of the article on top (ids compared, the address may carry a slug) | that article | none |
| the same | a link page over that article | `{ link: null }` merged, no `record()`: back to the article |
| `link` | an article without a link page | `{ link }` merged, `entry` kept: a layer over the article |
| `link` | a link page | `trail.record()`, then `{ entry: null, link }` |
| another `entryId` | any | `trail.record()`, then `{ entry, link: null }` |

`record()` runs right before `navigate`, never before the request: a route change in between would use it up.

- [ ] **Step 1: Write the failing tests**, with `RelatedTrail` added to the stub component's providers:
  - `lays a page over the open article`: from `/?entry=5` with `LINK_ANSWER`, the URL has `entry=5` and `link=LINK_PARAM`; `trail.chain()` has length 1.
  - `opens the user's own article as the next stop`: from `/?entry=5` with `ENTRY_ANSWER`, the URL has `entry=12` and no `link`; the chain is `[{ entry: '5', link: null }, { entry: '12', link: null }]`.
  - `follows a link page onward and steps back to it`: from `/?entry=5&link=<other>` with `LINK_ANSWER`, the chain keeps the first stop; after `trail.stepBack()` the URL names `entry=5` and `<other>` again.
  - `opens nothing once another article is open`: navigate to `/?entry=6` before answering; the URL stays `entry=6`. The same for `/`.
  - `shows a refused address as a toast and completes`: a 422 answer calls `showProblem` with `REFUSED`, the observable completes, the URL is unchanged.
  - `stays silent once signed out`: no toast, no navigation, completes.
- [ ] **Step 2: Run** `npx jest src/app/reader/shell/url-opener.service.spec.ts`: FAIL, `openFromArticle` is not a function.
- [ ] **Step 3: Implement**, reusing `fetchOpenedUrl`, `paramsOpening` and `navigate`.
- [ ] **Step 4: Run** it and `article-layers.service.spec.ts`: PASS.
- [ ] **Step 5: Commit** `feat(#3137): open an address from inside an article`

---

### Task 4: Hold a link on touch

**Files:**
- Create: `inline-link.ts`, `link-hold.ts`, `link-region.directive.ts`, `article-link-menu.service.ts` in `frontend/src/app/reader/article/link-menu/`, each with a `.spec.ts`; `frontend/src/styles/_link-region.scss`
- Modify: `frontend/src/styles.scss`; `article-page.component.{ts,html}`; `entry-comments.component.{ts,html}` (`.body`); `thread-replies.component.{ts,html}` (`.body`); `frontend/src/testing/article-page-testing.ts` (inert `UrlOpener` stub)

**Interfaces:**
- Consumes: `PreferencesService.articleLinkMenu`, `UrlOpener.openFromArticle`, `ActionSheet.open`, `CopyConfirmation.copy`, `openExternal`, `parseHttpUrl`, `hostOf`, `isInIsland`, `injectOffline`
- Produces:
  - `findInlineLink(target: EventTarget | null, region: HTMLElement): HTMLAnchorElement | null`
  - `const LINK_HOLD_MS = 500; const HOLD_SLOP_PX = 10; const SELECTION_BLOCK_MS = 300;`
  - `class LinkHold { constructor(region: HTMLElement, onHeld: (link: HTMLAnchorElement) => void); release(): void }`, which adds its listeners on construction and removes them in `release()`
  - `ArticleLinkMenu` (provided by `ArticlePageComponent`): `readonly enabled: Signal<boolean>`, `readonly opening: Signal<boolean>`, `openSheet(link: HTMLAnchorElement): void`, `openInReader(url: string): void`
  - `[appLinkRegion]`, no inputs; injects `ArticleLinkMenu` optionally and does nothing without it

- [ ] **Step 1: Write the failing `inline-link.spec.ts`**: a table of HTML and expected result.
  - Found: `<a href="https://a.test/x">text</a>`; the same with the event on a nested `<em>` or `<code>`.
  - Null: `#part`, `mailto:a@b.test`, `tel:1`, `javascript:void 0`; text `#rust`, `@alice`, ` @alice@m.test `; `<a href="https://a.test"><img></a>`; a link inside an island; plain text; a link outside the region; a `null` target.
- [ ] **Step 2: Run it (FAIL), implement, run it (PASS).** Read `getAttribute('href')`, so `#part` is not resolved against the app's own address.
- [ ] **Step 3: Write the failing `link-hold.spec.ts`** with fake timers and dispatched pointer events:
  - `reports a link held for 500 ms`: not at 499 ms, once at 500 ms.
  - `ignores a mouse`: `pointerType: 'mouse'` never reports.
  - `gives up when the finger moves more than 10 px`, `… when the browser takes the touch for a scroll` (`pointercancel`), `… on a second finger`, `… when lifted early`.
  - `swallows the click that ends a hold`: `defaultPrevented`, and a listener on the region's parent is not called.
  - `lets the next tap through`: a click in a task after `pointerup` is not prevented.
  - `keeps the rest of a held touch from the article's swipe`: `touchmove` after the hold does not reach a parent listener; before the hold it does.
  - `prevents the touch context menu on a link and leaves a mouse's alone`.
  - `stops all text selection while a link is held`: `document.documentElement` has the class `link-held` from the hold until 300 ms after `pointerup` or `pointercancel`, and not after a plain tap.
  - `releases its listeners and its timer`: after `release()` nothing reports and `link-held` is gone.
- [ ] **Step 4: Run it (FAIL), implement, run it (PASS).** The click is caught at `document` in the capture phase, from the hold until a `setTimeout(0)` after `pointerup` or `pointercancel` (the rule `SelectionShareComponent.release()` uses). Register `touchmove` as non-passive.
- [ ] **Step 5: Write the failing `article-link-menu.service.spec.ts`:**
  - The sheet's title is the host without `www.`; action ids are `['reader', 'original', 'copy', 'share']`, with symbols `chrome_reader_mode`, `open_in_new`, `link` and `SHARE_GLYPH`.
  - Without `navigator.share` there is no `share`; offline there is no `reader`.
  - `reader` calls `openFromArticle` with the href, and `opening()` is true until it completes. `original` calls `openExternal`. `copy` calls `CopyConfirmation.copy(href, { copied: 'reader.share.copied', failed: 'reader.share.copyFailed' })`. `share` calls `navigator.share({ url })`; an `AbortError` is silent, any other error toasts `reader.share.failed`. Dismissing does nothing.
  - `openInReader` while one is running does nothing.
- [ ] **Step 6: Run it (FAIL), implement, run it (PASS).**
- [ ] **Step 7: Write the failing `link-region.directive.spec.ts`:** with the preference off the host has no `link-region` class and a hold opens nothing; switching it on makes a hold open the sheet; switching it off releases it; replaced `innerHTML` still works; destroying the host releases it; the host has the class `selecting` while `ArticleSelection.offer()` is set; without `ArticleLinkMenu` nothing throws.
- [ ] **Step 8: Run it (FAIL), then implement and wire it up:**
  - the directive toggles the host class `link-region` and holds a `LinkHold` while `enabled()`;
  - `appLinkRegion` on `<app-article-content>` and on both `.body` elements; `ArticleLinkMenu` in `ArticlePageComponent`'s providers;
  - the article page's `aria-busy` and `<app-loading-overlay [shown]>` also cover `linkMenu.opening()`;
  - `_link-region.scss`, inside `@media (pointer: coarse)`: `.link-region a[href]` gets `-webkit-touch-callout: none` and `-webkit-user-drag: none`; `.link-region:not(.selecting) a[href]` also `user-select: none` (with `-webkit-`), so links stay in copied text. Outside the media query, `html.link-held` and everything in it gets `user-select: none !important`. One comment names why: iOS selects the nearest text 150 ms after the sheet opens.
- [ ] **Step 9: Run** `npx jest src/app/reader/article`: PASS. Then `npm run build`, which catches template errors the specs miss.
- [ ] **Step 10: Commit** `feat(#3137): hold a link in an article or comment for its menu`

---

### Task 5: Point at a link with a mouse or the keyboard

**Files:**
- Create: `link-bubble.component.{ts,html,scss,spec.ts}` in `link-menu/`
- Modify: `article-link-menu.service.ts`, `link-region.directive.ts` and their specs; `article-page.component.{ts,html}` (one `<app-link-bubble articleDock />` beside `<app-selection-share>`, outside its `@if`); `docs/design-language.md` (a section after "Selection share")

**Interfaces:**
- Consumes: Task 4's names, among them `leadsToReadablePage(link)` (no bubble when false) and `originalHrefOf(link)` (what the bubble opens), `ArticleSelection.offer`, `injectCovered`, `MENU_VIEWPORT_MARGIN`
- Produces on `ArticleLinkMenu`: `readonly pointed: Signal<PointedLink | null>`, `point(link: HTMLAnchorElement, line: DOMRect): void`, `leave(): void`, `stay(): void`, `dismiss(): void`; `interface PointedLink { readonly link: HTMLAnchorElement; readonly line: DOMRect }`; `const BUBBLE_SHOW_MS = 300; const BUBBLE_HIDE_MS = 200;`

- [ ] **Step 1: Write the failing service tests** (fake timers):
  - `point` shows after 300 ms, not at 299; `leave` before that shows nothing.
  - `leave` hides after 200 ms; `stay` within that time keeps it; pointing at another link moves it.
  - `pointed()` is null while `ArticleSelection.offer()` is set, while the page is covered, offline, and with the preference off.
  - A document `scroll` (capture) dismisses it, and so does another `source.key()`.
  - A link no longer connected to the document when its timer fires is not shown.
- [ ] **Step 2: Run (FAIL), implement, run (PASS).**
- [ ] **Step 3: Write the failing directive tests:** `pointerover` by a mouse points with the `getClientRects()` line under the pointer (the second of two for a wrapped link); by touch it does nothing; `pointerout` leaves; `focusin` on a `:focus-visible` link points with its last line; `focusout` leaves.
- [ ] **Step 4: Run (FAIL), implement, run (PASS).** Mock `getClientRects` and `matches(':focus-visible')`, which jsdom does not lay out.
- [ ] **Step 5: Write the failing `link-bubble.component.spec.ts`:**
  - Renders one button, `reader.openInReader`, while `pointed()` is set, and nothing otherwise.
  - Clicking it calls `openInReader(originalHrefOf(link))` and dismisses; a hashtag or mention never shows a bubble.
  - The pointer over the bubble calls `stay()`, off it `leave()`.
  - Keyboard: Tab on the pointed link focuses the button; Tab, Shift+Tab or Escape on the button returns focus to the link and dismisses; Escape on the link dismisses. Each of these is `defaultPrevented` and does not reach the article's own Escape. With no bubble open, Tab and Escape are untouched.
- [ ] **Step 6: Run (FAIL), implement, run (PASS).** Use `cdkConnectedOverlay` with `line` as its origin rectangle, above the line's end and flipping below, viewport margin `MENU_VIEWPORT_MARGIN`. Style it like `.selection-bubble` (glass rim on `--surface-2`, `--radius-pill`, `--panel-shadow`), with icon `chrome_reader_mode`.
- [ ] **Step 7: Document** in `docs/design-language.md`, "Link menu in article text (#3137)": regions, which links qualify, sheet and bubble, preference off by default, not for lists or cards.
- [ ] **Step 8: Run** `npx jest src/app/reader/article`: PASS; `npm run build`: succeeds.
- [ ] **Step 9: Commit** `feat(#3137): point at a link for an open in reader bubble`

---

### Task 6: End to end and live

**Files:** Create `frontend/e2e/inline-link-reader.spec.ts`

- [ ] **Step 1: Write the spec.** Stub everything the way `link-card-reader.spec.ts` does; also stub `POST /api/reader/open`, the comments route (30 comments, the link in the last one), a long body, and `stubMePreferences` with `articleLinkMenu`. Tests:
  - Desktop: hover a body link, click "Open in reader", the link page shows; "Back to article" returns with the scroll position within 2 px.
  - Desktop: the same from the last comment; it is in the viewport again after back.
  - Desktop: with the preference off, hovering for 600 ms shows no bubble.
  - Touch context (`hasTouch`, 390×844): dispatch a held touch through CDP `Input.dispatchTouchEvent` for 600 ms; the sheet lists its actions and "Open in reader" opens the page; no new tab opens.
- [ ] **Step 2: Run** `npx playwright test e2e/inline-link-reader.spec.ts` from `frontend/`: PASS. Break one assertion's cause (drop `appLinkRegion` from the comment body) and see that test fail; restore it.
- [ ] **Step 3: Commit** `test(#3137): open inline links in the reader end to end`
- [ ] **Step 4: Live check.** `localhost:4200` on desktop in a feed article, a link page, comments and a thread, in a light and a dark theme; the Android emulator (ask Lars first); Lars's iPhone in portrait, in Brave and Safari, for the final sign-off: hold, tap, scroll, swipe right starting on a link, and copy a sentence that contains a link (the link's words must be in the copied text).
- [ ] **Step 5: Before the PR:** whole-branch review, `/simplify`, then the full gate set once, as CLAUDE.md's "Gate cadence" describes. The PR body says `Closes #3137`.
