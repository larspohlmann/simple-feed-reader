# Organise Network Groups Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Settings › Organise groups Bluesky, Mastodon and Lemmy feeds by network instead of listing them under Untagged.

**Architecture:** `OrganiseStore.groups()` gains network groups between the tags and Untagged, derived with the sidebar's `buildSocialSections`. The panel component renders them with its own markup and closes them for drops and sorting. The backend's drop position on the untagged list ignores network feeds.

**Tech Stack:** Angular 22 signals, CDK drag-drop, Jest; Symfony 8.1, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-28-3311-organise-network-groups-design.md`

## Global Constraints

- Code style is `CLAUDE.md`: names reveal intent, no single-letter names, no comment unless a reader would get the code wrong without it, one line each.
- No new i18n keys: every label exists (`settings.organise.untagged`, `reader.socialSearches`, `reader.socialFeeds`, `reader.lemmyCommunities`).
- Component styles only in the sibling `.scss`; no hex colours, no ad-hoc `px`.
- Jest runs in Docker, never natively. From the worktree root: `docker run --rm -v "$PWD/frontend:/app" -v simple-feed-reader_frontend-node-modules:/app/node_modules:ro -w /app <image of the frontend service> npx jest <paths>`.
- Per task: only the tests that cover the change, plus lint on the changed files. No full gates.
- Commits: `type(#3311): lower-case summary`, no attribution lines.

## Review Focus

- A user whose only feed of a network is an empty "Saved from …" feed: it must stay listed, in a network group (Task 2).
- A filter that matches only a feed in a subgroup: network and subgroup both show, the other subgroup does not (Task 2).
- Moving a row of a network group must never call `reorderUntagged`, which would write network ids into the Feeds order (Task 3).
- A tagged network feed dragged from its network onto a second tag keeps the first tag (Task 3).
- Expanded keys saved in `localStorage` before this change still open their tags (Task 2).

---

### Task 1: Drop position on the untagged list ignores network feeds

**Files:**
- Modify: `backend/src/Service/Library/Subscription/FeedTagMove.php` (`untaggedFeedsExcept`)
- Test: `backend/tests/Service/Library/Subscription/FeedTagMoveTest.php`

**Interfaces:** none for other tasks.

- [ ] **Step 1: Write the failing test** `testADropOnTheUntaggedListIsPlacedAmongTheFeedsWithoutANetwork`, in the style of its neighbours: untagged feeds at positions 0 (plain A), 1 (Bluesky, `classifyAs(SocialNetwork::Bluesky)`), 2 (plain B), 3 (plain C); a tagged plain feed moves from its tag to null at position 2. Assert the plain feeds in position order are A, B, moved, C.
- [ ] **Step 2: Run it**, `php bin/phpunit tests/Service/Library/Subscription/FeedTagMoveTest.php`. Expected: FAIL, the moved feed stands before B.
- [ ] **Step 3: Implement**: the `array_filter` in `untaggedFeedsExcept` also requires `null === $feed->getFeed()->getNetwork()`; the docblock says "untagged feeds on no network".
- [ ] **Step 4: Run it again** with `tests/Controller/Api/MoveFeedToTagTest.php`, then `composer cs` and `composer stan` on the two files. Expected: PASS.
- [ ] **Step 5: Commit** `fix(#3311): place a drop on Feeds among the feeds it shows`.

### Task 2: Network groups in the store

**Files:**
- Create: `frontend/src/app/settings/organise/network-feeds.ts`, `frontend/src/app/settings/organise/network-feeds.spec.ts`
- Modify: `frontend/src/app/settings/organise/organise.store.ts`, `organise.store.spec.ts`
- Modify: `frontend/src/app/reader/state/subscription-derivations.ts` (new `untaggedOutsideNetworks`), used in `frontend/src/app/settings/visibility/visibility-tree.ts` and the store
- Modify: `frontend/src/app/settings/organise/organise-tag-group.component.spec.ts` (fixtures get the new fields)

**Interfaces:**
- Consumes: `buildSocialSections`, `isSavedFeed`, `networkOf`, `NETWORK_FEED_KINDS_IN_ORDER` from `reader/state/social-sections.ts`; `NO_UNREAD_TOTALS` from `reader/state/unread-totals.ts`.
- Produces, in `network-feeds.ts`:

```ts
export type NetworkGroupKey = SocialNetworkName | `${SocialNetworkName}/${NetworkFeedKind}`;

/** A network, or one kind of its feeds. */
export interface OrganiseNetwork {
  readonly name: SocialNetworkName;
  readonly feedKind: NetworkFeedKind | null;
}

export interface NetworkFeeds {
  readonly key: NetworkGroupKey;
  readonly parentKey: SocialNetworkName | null;
  readonly network: OrganiseNetwork;
  /** The feeds listed right under the head. */
  readonly subscriptions: SubscriptionDto[];
  /** Those and the feeds of its subgroups. */
  readonly members: SubscriptionDto[];
}

/** Each network that holds a feed, followed by its feed kinds that hold one. */
export function networkFeeds(subscriptions: readonly SubscriptionDto[]): NetworkFeeds[];
```

- Produces, in `organise.store.ts`: `GroupKey = number | 'untagged' | NetworkGroupKey`; `OrganiseGroup` gains `network: OrganiseNetwork | null` (null for a tag and Untagged), `parentKey: GroupKey | null` and `members: SubscriptionDto[]` (equal to `subscriptions` for a tag and Untagged); `OrganiseStore.networks: Signal<SocialNetworkName[]>`, the networks with a feed, before any filter.
- Produces, in `subscription-derivations.ts`: `untaggedOutsideNetworks(subscriptions: readonly SubscriptionDto[]): SubscriptionDto[]`.

- [ ] **Step 1: Write the failing tests.** In `network-feeds.spec.ts`:
  - `lists a network, then its searches, then its profiles`: Bluesky home, search and profile plus a Lemmy profile give keys `['bluesky', 'bluesky/search', 'bluesky/profile', 'lemmy', 'lemmy/profile']`; the `bluesky` entry has `subscriptions` = home only and `members` = all three.
  - `keeps an empty saved feed, also as the only feed of its network`: `makeNetworkSavedFeed('mastodon')` alone gives one entry `mastodon` holding it.
  - `leaves feeds of no network out`: a plain feed gives `[]`.

  In `organise.store.spec.ts`:
  - `puts the networks between the tags and untagged`: keys `[1, 2, 'bluesky', 'bluesky/profile', 'untagged']`, and the untagged group holds only the plain feed.
  - `shows a tagged network feed under its tag and in its network`.
  - `nests the feed kinds under their network in the group tree`: shape `['bluesky', [['bluesky/profile', []]]]`.
  - `counts and selects every feed of a network from its head`: `totalCount` 2 for home and profile; `setGroupSelected(bluesky, true)` selects both; `groupState` is `'some'` after `toggleFeed(profile)`, `'all'` after both.
  - `keeps a network that matches a filter only in a subgroup`: title filter on the profile's title gives keys `['bluesky', 'bluesky/profile']`.
  - `filters by network`: `tagFilter` `new Set(['bluesky'])` leaves the Bluesky feeds in `listRows()`, tagged ones included; `new Set(['untagged'])` leaves no network feed.
  - `offers the networks that hold a feed`: `networks()` is `['bluesky']`, also while a filter hides it.
  - `opens and closes the networks with everything else`: after `expandAll()`, `isExpanded('bluesky/profile')`; after `collapseAll()`, not.
  - `still opens the tags remembered before networks had groups`: `localStorage` holds `[1]`; `isExpanded(1)` is true. `make()` clears storage first, so seed after `clear()`.
- [ ] **Step 2: Run them.** Expected: FAIL, module `network-feeds` not found.
- [ ] **Step 3: Implement `network-feeds.ts`.** Order comes from `buildSocialSections(subscriptions, [], NO_UNREAD_TOTALS)`: account feeds and the two kinds. It drops an empty saved feed, so take the saved feeds from `subscriptions` with `isSavedFeed` and `networkOf`, after the account feeds, and walk `SOCIAL_NETWORKS`, not the sections.
- [ ] **Step 4: Implement the store.** `groupTree` walks `parentKey` instead of `tag.parentId`; `groupState`, `setGroupSelected` and the filter's empty-group test read `members`; `totalCounts` and `allGroupKeys` include the network keys, from the unfiltered feeds.
- [ ] **Step 5: Run** the two specs, `organise-tag-group.component.spec.ts`, `organise-section.component.spec.ts`, `subscription-derivations.spec.ts` and `visibility-tree.spec.ts`; then ESLint, Prettier and `tsc` on the changes. Expected: PASS.
- [ ] **Step 6: Commit** `feat(#3311): group the organise page's feeds by network`.

### Task 3: Network panels, drag rules and the filter

**Files:**
- Modify: `frontend/src/app/settings/organise/organise-tag-group.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/settings/organise/organise-section.component.{html,ts,spec.ts}`

**Interfaces:**
- Consumes: `OrganiseGroup.network`, `.members`, `OrganiseStore.networks` (Task 2); `NETWORK_FEED_KIND_DESCRIPTORS`, `networkFeedKindLabels`, `networkOf` from `social-sections.ts`; `SOCIAL_NETWORK_NAMES` from `core/social-network.ts`; `NetworkLogoComponent`.

- [ ] **Step 1: Write the failing tests.** In `organise-tag-group.component.spec.ts`, `describe('network groups')`:
  - `leads a network with its logo and name, a feed kind with its glyph`: `.name` is `Bluesky` with an `app-network-logo`; for `lemmy/profile` it is `Communities` and no logo.
  - `names the network in a feed kind's controls`: the toggle's `aria-label` is `Show or hide Bluesky – Searches`, the checkbox's `Select every feed in Bluesky – Searches`.
  - `shows no arrows on the head or the rows`: no `[data-test="tag-up"]`; each row's `reorderable()` is false and `sortable()` true.
  - `takes no feed`: both lists' `enterPredicate` is false for a plain and for a Bluesky feed.
  - `writes nothing when a row is dropped in its own list or told to move`: `onFeedDropped` with the same container and indexes 0 and 1, then `moveDown.emit()`; none of `reorderUntagged`, `reorderTagFeeds`, `moveFeedToTag` is called.
  - `shows no empty note while its feeds are all in subgroups`: `subscriptions: []`, one member, expanded: no `.empty`.

  In the same spec: `keeps a network feed out of untagged` (`enterPredicate` false for a Bluesky feed, true for a plain one, on `UNTAGGED_GROUP`), and `tags a network feed dropped on a tag and takes no tag from it` (from a Bluesky group onto `THIRD_GROUP`: `moveFeedToTag` with `fromTagId: null, toTagId: 6`). Delete `leaves a network saved feed below Saved articles free to move`: that list no longer holds one.

  In `organise-section.component.spec.ts`: `lists the networks in the tags filter, after untagged and before the tags`; checking one sets `store.tagFilter()` to that network.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** One `computed` says whether the group has its own order (`network === null`); arrows, sorting (`cdkDropListSortingDisabled`), `canMoveFeed` and `persistOrder` read it. `acceptsFeeds` refuses everything on a network and a network feed on Untagged. `label` stays reactive to the language; a second computed gives the controls' name.
- [ ] **Step 4: Run** both specs, then ESLint, Prettier, Stylelint, `tsc` and `ng build` on the changes. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3311): show network groups on the organise page`.

### Task 4: Live check, review and gates (controller)

- [ ] Serve the worktree on :4201 and check with the real account: counts, subgroups, a drag onto a tag, a refused drop on Untagged, the filter, desktop and phone width.
- [ ] Whole-branch review, `/simplify`, then the pre-PR gates of `CLAUDE.md`, both sides.
