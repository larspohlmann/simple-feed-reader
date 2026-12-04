# One way to render server-sanitized HTML (#2711)

## Intent
Since #2728 the backend sanitizes every HTML field it serves: the entry body, comments, thread replies and the export. The reader article is the exception, because `EntrySanitizer` is the last step of its extraction. Angular's own sanitizer is now redundant, and it is harmful: it strips `data-*` and `loading`. Remove it from the frontend completely, render every server HTML field through one place, and stop new HTML sinks from creeping in.

## Goals
- No Angular HTML sanitization runs anywhere, and no `DomSanitizer` or `bypassSecurityTrust*` code is left.
- The article body (feed and reader article), comments and thread replies all render through one directive.
- A lint guard fails `npm run check` on any new HTML sink outside the allowed places.

## Non-goals
- No backend change.
- No change to how bodies are decorated (`ArticleBody`), and no visual change.

## Anti-goals
- A body that renders but loses its decorations (lightbox, chapters, media players, link rewriting) because the HTML lands later than it does today.
- A guard that the two harmless `innerHTML` uses can only satisfy with scattered `eslint-disable` comments.

## Approaches (Lars picked 1A and 2A)
1. **Rendering**
   - **A. Directive** (chosen): `ServerHtmlDirective` writes the HTML straight onto its element.
   - B. Keep `bypassSecurityTrustHtml`, moved into one directive. Rejected: it leaves a `DomSanitizer`.
2. **Guard**
   - **A. ESLint** (chosen): core `no-restricted-imports` and `no-restricted-syntax` rules on TS and templates. They fail in `npm run check` and point at the line. Verified: the template parser exposes `BoundAttribute[name=innerHTML]` to `no-restricted-syntax`.
   - B. A Jest test that scans the source files. Rejected: slower feedback, and it is not at the line.

## Design
- **`shared/server-html/server-html.directive.ts`:** `ServerHtmlDirective`, selector `[appServerHtml]`, with a required input `appServerHtml: string`.
  - It writes the value to `element.innerHTML` whenever the value changes.
  - It carries the one comment naming the barrier: `ServedHtmlSanitizer`, or `EntrySanitizer` for the reader article.
  - It is the only file allowed to write `innerHTML` with server HTML.
- **Comments and thread replies:** `<div class="body" [appServerHtml]="c.html">` (and `reply.html`).
- **`ArticleContentComponent`:**
  - The `[innerHTML]` host binding and `DomSanitizer` go.
  - It applies the directive as a host directive fed by its `html` input. If Angular refuses to alias a host-directive input onto the host's existing `html` input, the component binds the directive another way that still uses the directive. That is the builder's call.
  - `trusted-body.ts` is deleted.
- **Timing:** the HTML must be in the DOM before `ArticleBody`'s render effects run their microtask, as the `[innerHTML]` binding guarantees today. The existing real-render specs (`data-srcset`, the mention links, the body-audio Listen row) must still pass. Add one spec that a change of `html` re-renders and re-decorates.
- **Guard, in `eslint.config`:**
  - **TS:**
    - `no-restricted-imports` bans `DomSanitizer` from `@angular/platform-browser`.
    - `no-restricted-syntax` bans assignments to `innerHTML`/`outerHTML`, `insertAdjacentHTML` calls, and `[innerHTML]`/`[outerHTML]` keys in `host` metadata.
  - **Templates:** `no-restricted-syntax` on `BoundAttribute[name=/^(innerHTML|outerHTML)$/]`.
  - **Allowed by file** (a `files` override, no inline disables): the directive, `decorators/code-highlight.ts` (renders highlight.js output built from `textContent`) and `post-media/article-post-media.ts` (parses into an inert `<template>`).
  - **Spec files** are exempt from the TS syntax rule (they build DOM fixtures).
- **Tests:**
  - A directive spec: it writes the given HTML, keeps `data-srcset`/`loading`, strips nothing, and updates on change.
  - The comments and replies specs: a `data-*` attribute survives, which Angular's sanitizer used to strip.
  - The guard proved by linting a violation of each kind once, quoting the failure.

## Left to the builder
- The exact host-directive wiring.
- Whether the directive writes through `Renderer2.setProperty` or the element.
- The guard's message wording.
