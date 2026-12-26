# Digest envelope in the story header Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A third button in the story header switches a followed story in and out of the digest mail.

**Architecture:** A root service `StoryDigest` combines `FollowedStoriesStore` and `DigestAvailabilityService` into one answer: `true`, `false`, or `null` for "no switch". Both providers of `STORY_ACTIONS` pass it on, and `StoryActionsComponent` renders the button from it.

**Tech Stack:** Angular 22 signals, Transloco, Jest.

**Spec:** `docs/superpowers/specs/2026-12-26-3275-story-digest-envelope-design.md`

## Global Constraints

- Frontend only. No new dependency, no new translation key, no new SCSS unless the render needs it.
- The envelope is the outlined `mail` glyph in both states: never filled, never struck through.
- On `--accent`, off `--text-muted`: both come from `[appFlagToggle]`.
- It is the third button, after the bell. Hide and the bell do not change.
- No envelope on a story that is not followed, before its followed row is loaded, or while `DigestAvailabilityService.digestOn()` is false.
- Default to no comment. Names reveal intent; no truncated words.
- Commits: `type(#3275): lower-case summary`, no Claude attribution.
- Per task run only the named specs, from the repository root: `docker compose exec -T frontend npx jest <spec paths>`. Never stop, restart or recreate a container.

## Review Focus

- Unfollow while the request is still out: the envelope goes at once, though the row is still in the store (Task 1).
- Follow just clicked: no envelope until the followed row has arrived, as a click before that would be lost (Task 1).
- The sidebar's switch flips while the header is open: the header's envelope follows (Task 1).
- The click on a Trending card must not open the story (Task 1).
- The digest or mail is off: the row is exactly today's two buttons (Task 1).

---

### Task 1: The envelope

**Files:**
- Create: `frontend/src/app/reader/trending/story-digest.ts`, `frontend/src/app/reader/trending/story-digest.spec.ts`
- Modify: `frontend/src/app/reader/trending/story-actions/story-actions.ts`, `story-actions.component.ts`, `story-actions.component.html` and both specs there
- Modify: `frontend/src/app/reader/shell/story-layer/story-layer-actions.ts`, `story-layer.component.spec.ts`
- Modify: `frontend/src/testing/story-actions-testing.ts`
- Modify: `docs/features.md`, `docs/design-language.md`

**Interfaces:**
- Consumes: `FollowedStoriesStore.isFollowed(story)`, `.byId(id): FollowedStoryDto | null`, `.setIncludeInDigest(id, value)`; `DigestAvailabilityService.digestOn()`.
- Produces:

```ts
@Injectable({ providedIn: 'root' })
export class StoryDigest {
  /** Null while the story has no digest switch: not followed, or no digest to be in. */
  inclusion(story: StoryRef): boolean | null;
  toggle(story: StoryRef): void; // does nothing while inclusion() is null
}

export interface StoryActions {
  follow(story: StoryRef): void;
  hide(story: StoryRef): void;
  isFollowed(story: StoryRef): boolean;
  digestInclusion(story: StoryRef): boolean | null;
  toggleDigest(story: StoryRef): void;
}
```

- [ ] **Step 1: Write the failing service spec** with the real `FollowedStoriesStore` over a stubbed `TrendingApi` (as `followed-stories.store.spec.ts` does) and a stubbed `DigestAvailabilityService` whose `digestOn` is a signal. Stories come from `aFollowedStoryWire`.

  - `has no switch on a story the reader does not follow`: `inclusion({ id: 9, followed: false })` is `null`.
  - `has no switch while the digest is off, and gets it back with the digest`: `digestOn` false gives `null`, true gives `false`.
  - `says whether a followed story is in the digest`: `false` for `includeInDigest: false`, `true` for `true`.
  - `has no switch until the followed row has arrived`: before `load()` answers, `inclusion({ id: 3, followed: true })` is `null`.
  - `loses the switch as soon as the story is unfollowed`: with `unfollow` still pending on a `Subject`, `inclusion` is `null`.
  - `switches the story in and out`: `toggle` calls `setStoryInDigest` with `(3, true)`, `inclusion` is `true` before the request answers; a second `toggle` after the answer sends `(3, false)`.
  - `sends nothing for a story without a switch`: `setStoryInDigest` is not called.

- [ ] **Step 2: Extend the component spec and the two provider specs**

  Component (`story-actions.component.spec.ts`, `digestInclusion` and `toggleDigest` as mocks):
  - `offers no digest switch while the story has none`: labels are `['Hide story', 'Unfollow story']` for `null`.
  - `puts the digest switch third, after Hide and the bell`: labels are `['Hide story', 'Unfollow story', 'Include in digest']`.
  - `shows a story outside the digest with an unpressed envelope`: glyph text `mail`, no `filled` class, `aria-pressed` `false`, title `Include in digest`.
  - `shows a story in the digest with a pressed envelope, still outlined`: glyph text `mail`, no `filled` class, `aria-pressed` `true`, class `on`, title `In the digest`, `aria-label` still `Include in digest`.
  - The existing test that no click reaches the card covers the third button too, and `toggleDigest` is called with the story.

  Providers: on Trending and on the story layer, `digestInclusion` and `toggleDigest` reach `StoryDigest` with the story. In the story layer spec the open story's foot shows `['Hide story', 'Unfollow story', 'Include in digest']` when it is followed and has the switch.

- [ ] **Step 3: Run the specs, see them fail**

  Run: `docker compose exec -T frontend npx jest src/app/reader/trending/story-digest.spec.ts src/app/reader/trending/story-actions src/app/reader/shell/story-layer`
  Expected: FAIL, `story-digest` not found and no third button.

- [ ] **Step 4: Implement** the service, the two interface members in both providers and in `provideStoryActions()` (default `digestInclusion` returns `null`), and the button: same classes, `$event.stopPropagation()` handlers and icon size as the bell, `[appFlagToggle]` bound to the inclusion, `<app-icon name="mail" size="sm" />` without `[fill]`.

- [ ] **Step 5: Run the specs, see them pass.** The same command, plus `src/app/reader/trending/story-title`. Expected: PASS. Then ESLint, Prettier and `tsc` on the changed files in the container.

- [ ] **Step 6: Docs**
  - `docs/features.md`, the "Follow a story" bullet: name the envelope on a followed story, which switches it in and out of the digest mail.
  - `docs/design-language.md`: "Follow and Hide are bare" names the envelope too; the *Digest rows* paragraph says that a followed story's header has the switch as a third button, the outlined `mail` glyph, accent when included and muted when not, and that it is gone with mail or the digest off; the `<app-digest-marker>` "Not for" line names the header's switch beside the row menu's.

- [ ] **Step 7: Commit** `feat(#3275): switch a followed story in and out of the digest from its header`
