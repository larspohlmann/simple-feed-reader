# One way to render server-sanitized HTML Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remove Angular's HTML sanitizer from the frontend. Comments, thread replies and the article body render through one directive, and ESLint fails on any new HTML sink.

**Architecture:** `ServerHtmlDirective` (`[appServerHtml]`) writes server HTML straight to its element. The comments and thread-replies templates use it. `ArticleContentComponent` uses it in place of its `[innerHTML]` host binding, so `trusted-body.ts` and every `DomSanitizer` go away. Core ESLint rules (`no-restricted-imports`, `no-restricted-syntax`) guard TS and templates, and three files are allowed by name.

**Tech Stack:** Angular 20 (standalone, signals), Jest (run in the Docker `frontend` container), ESLint 9 flat config with angular-eslint.

**Spec:** `docs/superpowers/specs/2026-12-04-server-html-design.md`

## Global Constraints

- Afterwards there is no `DomSanitizer` import and no `bypassSecurityTrust*` call anywhere in `frontend/src`.
- The only HTML sinks are:
  - the directive;
  - `reader/article/decorators/code-highlight.ts` (highlight.js output built from `textContent`);
  - `reader/article/post-media/article-post-media.ts` (an inert `<template>`).
- The allowed files are named in `eslint.config` `files` overrides, never in inline `eslint-disable` comments.
- The one comment naming the barrier sits in the directive: `ServedHtmlSanitizer` serves the entry body, comments and replies; `EntrySanitizer` is the reader article's last extraction step.
- No backend change and no visual change.
- `ArticleBody`'s decorations (lightbox, chapters, media, link rewriting) still apply. The HTML must be in the DOM before its render microtask runs.
- Component styles stay in `.scss`; no hex colours outside the theme (frontend conventions in `CLAUDE.md`).
- Jest runs only in the container: `docker compose exec -T frontend npx jest <path>` from the repo root. Lint runs natively: `npx eslint <path>` from `frontend/`.

## Review Focus

1. **The same HTML string set twice** (a Reader/Original toggle back to identical HTML). The body must still show, and decorations must re-run once the element re-renders. The existing #101 behaviour keys off the container; pinned in Task 2's re-render spec.
2. **Empty-string HTML.** The element must end up empty, with no leftover previous body. Pinned in Task 1.
3. **A comment list re-rendered by `@for` with the same items.** No duplicate or stale markup. Pinned in Task 2's comments spec by rendering twice.
4. **A future `[outerHTML]` or `bind-innerHTML` template form.** The template rule must catch both spellings. Pinned in Task 3.
5. **A component's `host: {'[innerHTML]': …}` metadata,** the exact pattern this branch removes. The TS rule must catch it. Pinned in Task 3.

---

### Task 1: ServerHtmlDirective

**Files:**
- Create: `frontend/src/app/shared/server-html/server-html.directive.ts`
- Test: `frontend/src/app/shared/server-html/server-html.directive.spec.ts`

**Interfaces:**
- Produces: `export class ServerHtmlDirective`, selector `[appServerHtml]`, standalone, `readonly html = input.required<string>({ alias: 'appServerHtml' })`. Whenever the value changes, it writes the value to the host element's `innerHTML` through `Renderer2.setProperty(host, 'innerHTML', value)` inside an `effect`.

- [ ] **Step 1: Write the failing specs** in `server-html.directive.spec.ts`, using a test host component `<div [appServerHtml]="html()"></div>` with `html = signal(...)`:
  - `it('writes the server html as is, keeping data-srcset and loading')`: html `'<p><img src="https://x.test/a.jpg" data-srcset="https://x.test/a-1600.jpg 1600w" loading="lazy" alt=""></p>'`. The img keeps `data-srcset` `'https://x.test/a-1600.jpg 1600w'` and `loading` `'lazy'`.
  - `it('strips nothing itself: the backend sanitizer is the barrier')`: `'<p onclick="void 0">x</p>'` keeps `onclick` `'void 0'`.
  - `it('replaces the html when it changes')`: set `'<p>one</p>'`, then `'<p>two</p>'`. `innerHTML` is `'<p>two</p>'`.
  - `it('empties the element for an empty string')`: set `'<p>one</p>'`, then `''`. `innerHTML` is `''`.
- [ ] **Step 2:** Run `docker compose exec -T frontend npx jest src/app/shared/server-html`. Expected: FAIL, because the module is not found.
- [ ] **Step 3:** Implement the directive per the Interfaces block. Add one comment line above the write: the HTML is trusted because the backend sanitizes it (`ServedHtmlSanitizer`, and `EntrySanitizer` for the reader article), which is the XSS barrier.
- [ ] **Step 4:** Run the same command. Expected: PASS, 4 tests.
- [ ] **Step 5: Commit** with `feat(#2711): render server html through one directive`.

### Task 2: Use the directive for comments, replies and the article body

**Files:**
- Modify: `frontend/src/app/reader/article/entry-comments/entry-comments.component.html:97` and its `.ts` (imports)
- Modify: `frontend/src/app/reader/article/thread-replies/thread-replies.component.html:4` and its `.ts` (imports)
- Modify: `frontend/src/app/reader/article/article-content/article-content.component.ts`
- Delete: `frontend/src/app/reader/article/article-content/trusted-body.ts`
- Test: `entry-comments.component.spec.ts`, `thread-replies.component.spec.ts`, `article-content.component.spec.ts`

**Interfaces:**
- Consumes: `ServerHtmlDirective` (input alias `appServerHtml`) from Task 1.

- [ ] **Step 1: Write the failing specs:**
  - `thread-replies.component.spec.ts`, `it("keeps a reply's data-* attribute, which Angular's sanitizer stripped")`: a thread post whose html is `'<p data-mark="m">r</p>'` renders a `p` with `data-mark` `'m'`.
  - `entry-comments.component.spec.ts`, `it("keeps a comment's data-* attribute, which Angular's sanitizer stripped")`: a comment whose html is `'<p data-mark="m">c</p>'` renders with `data-mark` `'m'`. Run change detection twice and assert exactly one `.body p`. Use the spec file's existing comment fixtures and the way it loads comments.
  - `article-content.component.spec.ts`, `it('re-renders and re-decorates when the html changes')`: render `'<p>one</p>'`, then set `'<p>two <a href="https://bsky.app/hashtag/rust">#rust</a></p>'`. The content shows `two`, and the link's `href` went through the same link rewriting as the existing mention test asserts. Reuse that test's host and the same awaits (`whenStable`, then `Promise.resolve()`).
  - Rename the existing describe `'rendering without a frontend sanitizer (EntrySanitizer is the only barrier)'` to `'rendering without a frontend sanitizer (the backend sanitizer is the barrier)'`. Keep its two tests.
- [ ] **Step 2:** Run `docker compose exec -T frontend npx jest src/app/reader/article/thread-replies src/app/reader/article/entry-comments src/app/reader/article/article-content`. Expected: the two `data-*` tests FAIL, because Angular strips `data-mark`. The re-render test may already pass; note whether it does.
- [ ] **Step 3:** Implement:
  - The two templates use `[appServerHtml]="c.html"` and `[appServerHtml]="reply.html"`.
  - `ArticleContentComponent`:
    - Drop the `[innerHTML]` host binding, `DomSanitizer` and `body`.
    - Add `hostDirectives: [{ directive: ServerHtmlDirective, inputs: ['appServerHtml: html'] }]`, so the host's `html` binding feeds the directive.
    - If Angular rejects that alias because the component already declares an `html` input, keep the component's `html` input and feed the directive through the host-directive input under its own name (`inputs: ['appServerHtml']`). Update the single call site in `article-page.component.html` to bind both, or pick a simpler wiring that still uses the directive. Report which one you used and why.
  - Delete `trusted-body.ts`.
- [ ] **Step 4:** Run the same command plus `src/app/reader/article/article-page`. Expected: PASS, including every existing article-content spec (`data-srcset`, the mention links, the body-audio Listen row). Then run `npx ng build` from `frontend/`. Template errors escape `npm run check`, so this must succeed.
- [ ] **Step 5:** Run `grep -rn "DomSanitizer\|bypassSecurityTrust\|\[innerHTML\]" frontend/src`. Expected: no output. One hit in a `.scss` comment is fine: in `article-content.component.scss:13`, reword `[innerHTML]-injected` to `injected as server HTML`.
- [ ] **Step 6: Commit** with `feat(#2711): render comments, replies and the article body without angular's sanitizer`.

### Task 3: ESLint guard against new HTML sinks

**Files:**
- Modify: `frontend/eslint.config.*` (the repo's flat config)

**Interfaces:**
- Consumes: the file paths from Tasks 1–2 for the allow-list.

- [ ] **Step 1: Write the guard.** In the `**/*.ts` block:
  - `no-restricted-imports` bans `DomSanitizer` from `@angular/platform-browser`, with a message naming `[appServerHtml]`. The `src/app/**/*.component.ts` / `*.store.ts` block already sets `no-restricted-imports` for `HttpClient`. Flat config replaces rule options per block, so that block must carry the `DomSanitizer` path too.
  - `no-restricted-syntax`, with three selectors and messages:
    - `AssignmentExpression > MemberExpression.left[property.name=/^(innerHTML|outerHTML)$/]`
    - `CallExpression[callee.property.name='insertAdjacentHTML']`
    - `Property[key.value=/^\\[(innerHTML|outerHTML)\\]$/]`, which covers `host` metadata.

  In the `**/*.html` block, `no-restricted-syntax` on `BoundAttribute[name=/^(innerHTML|outerHTML)$/]`. Check that `bind-innerHTML` also produces a `BoundAttribute` named `innerHTML`; if not, add its selector.

  Add a later block that turns `no-restricted-syntax` off for exactly these three files:
  - `src/app/shared/server-html/server-html.directive.ts`
  - `src/app/reader/article/decorators/code-highlight.ts`
  - `src/app/reader/article/post-media/article-post-media.ts`

  Spec files build DOM fixtures, so the `**/*.spec.ts` block also turns `no-restricted-syntax` off.
- [ ] **Step 2: Prove each selector fails.** Create throwaway files under `frontend/src/app/guard-probe/`:
  - a `.ts` file with an `innerHTML =` assignment, an `outerHTML =` assignment, an `insertAdjacentHTML` call, a `host: { '[innerHTML]': 'x' }` component and a `DomSanitizer` import;
  - a `.html` file with `[innerHTML]`, `[outerHTML]` and `bind-innerHTML`.

  Run `npx eslint src/app/guard-probe`. Quote the output: every probe line must report an error. Delete `guard-probe/`.
- [ ] **Step 3:** Run `npx eslint src` from `frontend/`. Expected: 0 errors, which proves the three allowed files pass and nothing else in the tree trips the guard.
- [ ] **Step 4: Commit** with `feat(#2711): fail lint on new html sinks outside the server-html directive`.
