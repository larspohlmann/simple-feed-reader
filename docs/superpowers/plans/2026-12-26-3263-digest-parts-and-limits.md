# Digest parts, each article once, 60 articles — Implementation Plan (#3263)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The digest mail names its three parts, holds each article once, and shows up to 60 articles, 20 per section.

**Architecture:** The composer reads the copy keys of every found entry, numbers the articles they stand for, and deals
the places out in turn in one pass. The HTML and the text renderer show that one result, so the page factory and its two
models go. Each section carries the translation key of its part, and the model groups sections by it.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine ORM, Twig, Symfony Translation, PHPUnit.

**Spec:** [2026-12-26-3263-digest-parts-and-limits-design.md](../specs/2026-12-26-3263-digest-parts-and-limits-design.md)

## Global Constraints

- Limits: 60 articles per mail, 20 per section, in both formats. No setting for them.
- "The same article" is what lists fold: same entry, url hash, canonical item or cross-post hash
  (`CollapseKeyDql::buildKeys()`). `articleHash` is not a key: a social post linking to an article stays its own post.
- Part order and words: Saved searches, Followed stories, Rules / Gespeicherte Suchen, Gefolgte Stories, Regeln /
  Recherches enregistrées, Sujets suivis, Règles / Búsquedas guardadas, Noticias seguidas, Reglas.
- `Outbound/Mail` names no source. No migration, no frontend change, no change to what a section finds.
- `CLAUDE.md` rules the code: method verbs, no abbreviations, no comment by default, PHPMD-clean files, one role per folder.
- Per task run only the named tests, plus `composer cs` and `composer stan` on the changed files. The full gates run once,
  before the PR. Commands run in the foreground, from `backend/`.
- Commits: `type(#3263): lower-case summary`, without any Claude attribution. Do not push.

## Review Focus

1. A weekly mail that finds more entries than one key query takes: copies on both sides of a chunk border still count as
   one article (Task 1).
2. A story whose only new article is far down in a busy saved search: the story keeps it (Task 2).
3. An entry deleted between finding and loading: it is left out, and a section that held only that one is gone (Task 2).
4. Two copies of an article inside one section: shown once, counted once (Task 2).
5. A mail with only one kind of source: exactly that part is named, no empty heading (Task 3).

## Files

| File | Change |
|---|---|
| `src/Repository/EntryCopyRepository.php` | reads the copy keys of many entries |
| `src/Service/Outbound/Mail/Digest/Support/ArticleNumbers.php` | new: entries that are copies get one number |
| `src/Service/Outbound/Mail/Digest/Pass/DigestDealing.php` | new: both limits, duplicates and counts |
| `src/Service/Outbound/Mail/Digest/Model/DealtSectionModel.php` | new: a section with what the mail shows of it |
| `src/Service/Outbound/Mail/Digest/Model/DigestPartModel.php` | new: a part's heading and its sections |
| `src/Service/Outbound/Mail/Digest/DigestComposer.php` | uses the above; loads only shown entries |
| `Factory/DigestPageFactory.php`, `Model/DigestPageModel.php`, `Model/DigestPageGroupModel.php` | deleted |
| both renderers, the image embedder and its interface, `DigestMailFactory.php` | take `DigestModel` |
| the three `*DigestSource.php`, `Model/DigestSectionModel.php` | name the part |
| `templates/emails/digest/`, `translations/emails.*.yaml` | part heading |

---

### Task 1: Tell which entries are the same article

**Files:**
- Modify: `src/Repository/EntryCopyRepository.php`
- Create: `src/Service/Outbound/Mail/Digest/Support/ArticleNumbers.php`
- Test: `tests/Repository/EntryCopyRepositoryTest.php`, `tests/Service/Outbound/Mail/Digest/Support/ArticleNumbersTest.php`

**Interfaces:**
- Consumes: `CollapseKeyDql::project(QueryBuilder)`, `CollapseKeyDql::buildKeys(?string, int|string|null, ?string)`.
- Produces:
  - `EntryCopyRepository::findCopyKeysByEntry(list<int> $entryIds): array<int, list<string>>`: every entry that exists has
    a key, with `[]` when it has no copy key; one that is gone is absent.
  - `ArticleNumbers::assign(array<int, list<string>> $copyKeysByEntry): array<int, int>`, static: by entry id, the lowest
    entry id among the entries it shares a key with, directly or through others.

- [ ] **Step 1: Write the failing tests**

`EntryCopyRepositoryTest`, with the class's own fixtures and `PersistsEntryCopies`:
- `testCopyKeysOfEntriesInTwoFeedsWithOneUrlMatch`: both lists contain the same `url:<hash>` key.
- `testCopyKeysOfCrossPostsMatch`: both contain the same `crossPost:<hash>` key.
- `testAnEntryWithoutAUrlHasNoCopyKeyAndAGoneOneIsAbsent`: `[$plain->requireId() => []]` for `[$plainId, 999999]`.
- `testCopyKeysAreReadAcrossChunks`: ids `[$first, ...range(900000, 900600), $second]` return the keys of both.
- `testNoEntriesGiveNoCopyKeys`: `[]` for `[]`.

`ArticleNumbersTest`:

```php
self::assertSame([5 => 5, 7 => 7], ArticleNumbers::assign([5 => [], 7 => []]));
self::assertSame([7 => 5, 5 => 5], ArticleNumbers::assign([7 => ['url:a'], 5 => ['url:a']]));
self::assertSame([1 => 1, 2 => 1, 3 => 1], ArticleNumbers::assign([1 => ['url:a'], 2 => ['item:b'], 3 => ['url:a', 'item:b']]));
self::assertSame([1 => 1, 2 => 2], ArticleNumbers::assign([1 => ['url:7'], 2 => ['item:7']]));
```

- [ ] **Step 2: Run them and see them fail**

Run: `php bin/phpunit tests/Repository/EntryCopyRepositoryTest.php tests/Service/Outbound/Mail/Digest/Support`
Expected: errors for the undefined method and class.

- [ ] **Step 3: Implement both**

The repository reads 500 ids per query and selects only `CollapseKeyDql`'s columns, never the entity. `ArticleNumbers`
joins groups that turn out to share a key, so the third assertion holds in any order of the entries.

- [ ] **Step 4: Run them again.** Expected: PASS.

- [ ] **Step 5: Commit** `feat(#3263): read which found entries are the same article`

---

### Task 2: Deal the places out once for both formats

**Files:**
- Create: `Pass/DigestDealing.php`, `Model/DealtSectionModel.php` (under `src/Service/Outbound/Mail/Digest/`)
- Modify: `DigestComposer.php`, `Model/DigestGroupModel.php`, `DigestTextRenderer.php`, `DigestHtmlRenderer.php`,
  `DigestImageEmbedder/DigestImageEmbedder.php`, `DigestImageEmbedder/DigestImageEmbedderInterface.php`,
  `Factory/DigestMailFactory.php`
- Delete: `Factory/DigestPageFactory.php`, `Model/DigestPageModel.php`, `Model/DigestPageGroupModel.php`,
  `tests/Service/Outbound/Mail/Digest/Factory/DigestPageFactoryTest.php`
- Test: create `tests/Service/Outbound/Mail/Digest/Pass/DigestDealingTest.php`; adapt every test that
  `grep -rlE 'DigestPage|new DigestGroupModel|new DigestComposer\(' tests --include='*.php'` names

**Interfaces:**
- Consumes: `EntryCopyRepository::findCopyKeysByEntry()`, `ArticleNumbers::assign()` from Task 1.
- Produces:
  - `DigestDealing` with `public const int PER_MAIL = 60`, `public const int PER_SECTION = 20`,
    `__construct(list<DigestSectionModel> $sections, array<int, int> $articleByEntry)` and
    `deal(): list<DealtSectionModel>`, in the order of `$sections`.
  - `DealtSectionModel(DigestSectionModel $section, list<int> $shownIds, int $totalCount)`.
  - `DigestGroupModel(string $title, int $totalCount, list<DigestEntryModel> $entries, string $moreUrl)` with
    `countRemaining(): int` (total less entries); `hasMore` goes.
  - `DigestHtmlRenderer::render(DigestModel, DigestImageSetModel, string $locale)`,
    `DigestImageEmbedderInterface::embed(DigestModel)`.
  - `DigestComposer::__construct(iterable $sources, EntryListRepository $entries, EntryCopyRepository $copies,
    DigestLinkBuilder $links)`; `PER_SECTION` leaves the composer.

Rules of the deal: in rounds, each section below 20 takes its next entry whose article no section has taken, until 60 are
taken or a round takes nothing. An entry without an article number is gone and is skipped. `totalCount` is the number of
different articles in the section, less those another section shows. A section with a `totalCount` of 0 is left out; one
that got no place but has articles left stays, with no `shownIds`.

- [ ] **Step 1: Write the failing `DigestDealingTest`**

Plain unit test. Without a map given, a helper numbers each id as its own article. Expected values as
`title => [shownIds, totalCount]` or as counts:

| Test | Sections | Expected |
|---|---|---|
| `testASectionShowsAtMostTwentyAndCountsAll` | A = 1..25 | A shows 1..20, total 25 |
| `testTheMailShowsAtMostSixtyDealtInTurn` | four of 20 | 15 each, totals 20 |
| `testAShortSectionLeavesItsPlacesToTheOthers` | 20, 20, 5, 20 | shows 19, 18, 5, 18 |
| `testASectionBeyondTheLastPlaceKeepsItsCount` | 61 of one each | the last shows none, total 1 |
| `testAnArticleOfTwoSectionsGoesToTheOneWhoseTurnReachesItFirst` | A = 1..9, B = 9 | A 1..8 total 8; B 9 total 1 |
| `testTheOtherSectionMovesUpItsNextArticle` | A = 1, 2; B = 1, 3 | A 1, 2 total 2; B 3 total 1 |
| `testASectionWhoseArticlesStandElsewhereIsLeftOut` | A = 1; B = 1 | only A |
| `testACopyCountsAsTheSameArticle` | A = 10; B = 20, 30; 10 and 20 one article | A 10; B 30 total 1 |
| `testTwoCopiesInOneSectionShowAndCountOnce` | A = 10, 20, one article | A 10 total 1 |
| `testASharedArticleThatIsNotShownCountsInBothSections` | A = 1..25; B = 101..120, 25 | totals 25 and 21 |
| `testAnEntryThatIsGoneTakesNoPlace` | A = 1, 2; 1 without a number | A 2 total 1 |

- [ ] **Step 2: Run it and see it fail.** Run: `php bin/phpunit tests/Service/Outbound/Mail/Digest/Pass`. Expected: class
  not found.

- [ ] **Step 3: Implement `DigestDealing` and `DealtSectionModel`, run the test.** Expected: PASS.

- [ ] **Step 4: Write the failing composer and renderer tests**

In `DigestComposerTest`:
- `testASectionShowsTenPostsAndCountsAll` becomes twenty of 22; the exact-fit test uses 20 and asserts
  `countRemaining()` is 0; the capped-search test creates 22 members and asserts 20 entries.
- `testSectionsFollowTheOrderOfTheSources` expects `Alpha: Third, Beta: First, Gamma: Second` and `totalCount` 3.
- The overview tests give each section a post of its own.
- `testOneQueryLoadsOnlyThePostsTheSectionsShow`: 22 posts in Alpha, two in Beta, Gamma repeats one. Exactly two queries
  select from `entry`: the copy keys, with 24 ids, and the rows, with 22.
- New `testACopyFromAnotherFeedIsShownOnce`: two entries in two feeds with one url, in two sections: one section stays and
  `totalCount` is 1.
- New `testACrossPostIsShownOnce`: the same with `PersistsEntryCopies`' cross-posts.
- New `testAStoryKeepsAnArticleThatIsFarDownInASavedSearch`: Alpha has nine posts, Beta only the ninth: Beta shows it,
  Alpha shows the other eight, `totalCount` is 9.

In `DigestHtmlRendererTest`, `DigestImageEmbedderTest`, `DigestMailFactoryTest`, `DigestMailerTest`, `SendTestDigestTest`
and `DigestTextRendererTest`: build `DigestModel` and `DigestGroupModel`; "+7 more" now follows from total and entries.
New in `DigestMailFactoryTest`: `testBothFormatsShowTheSameArticles`: with 12 entries, every entry url is in the HTML body
and in the text body.

- [ ] **Step 5: Run them and see them fail.** Run: `php bin/phpunit tests/Service/Outbound/Mail`.

- [ ] **Step 6: Implement**

`compose()` collects the sections, reads the copy keys of all their distinct ids, numbers the articles, deals, loads the
rows of all shown ids in one call and builds the groups. The mail's `totalCount` is the number of different article
numbers. A group that shows nothing because its rows went missing meanwhile is left out; one that got no place stays. The
overview link comes from the first section that is in the mail and names one. Null when no group is left.

- [ ] **Step 7: Run** `php bin/phpunit tests/Service/Outbound/Mail tests/Service/Operations/Worker tests/Service/Curation/Trending/DigestSource tests/Service/Library`.
  Expected: PASS. Then `composer cs`, `composer stan`, `composer md` on the changed files, and
  `grep -rn 'DigestPage' src tests --include='*.php'` finds nothing.

- [ ] **Step 8: Commit** `feat(#3263): each article once in the digest, up to 60 with 20 per section`

---

### Task 3: Name the parts

**Files:**
- Create: `src/Service/Outbound/Mail/Digest/Model/DigestPartModel.php`, `templates/emails/digest/_part.html.twig`
- Modify: `Model/DigestSectionModel.php`, `Model/DigestModel.php`, `DigestComposer.php`, `DigestTextRenderer.php`,
  `DigestHtmlRenderer.php`, `DigestImageEmbedder/DigestImageEmbedder.php`,
  `src/Service/Library/Search/DigestSource/SavedSearchDigestSource.php`,
  `src/Service/Curation/Trending/DigestSource/FollowedStoryDigestSource.php`,
  `src/Service/Library/Label/DigestSource/LabelDigestSource.php`, `templates/emails/digest/digest.html.twig`,
  `translations/emails.{en,de,fr,es}.yaml`, `docs/features.md`, `docs/architecture.md`
- Test: the tests of the three sources, `DigestComposerTest`, both renderer tests, and those that build a `DigestModel`

**Interfaces:**
- Consumes: Task 2's `DigestGroupModel`, `DealtSectionModel`.
- Produces:
  - `DigestSectionModel(string $partTitleKey, string $title, string $morePath, array $entryIds, ?string $overviewPath = null)`;
    `$partTitleKey` is a key of the `emails` translations.
  - `DigestPartModel(string $titleKey, non-empty-list<DigestGroupModel> $groups)`.
  - `DigestModel(list<DigestPartModel> $parts, int $totalCount, string $openReaderUrl)`; `$groups` goes.
  - Keys, under `digest:` in all four files: `part_saved_searches`, `part_followed_stories`, `part_rules`, with the words
    from Global Constraints.

- [ ] **Step 1: Write the failing tests**

- Each source's test expects its key: `digest.part_saved_searches`, `digest.part_followed_stories`, `digest.part_rules`.
- `DigestComposerTest::testTheContainerOrdersTheSources` asserts the three part keys in that order, with the groups `rust`,
  `Alpha leads` and `Work` in them. New `testSectionsOfOneKindShareAPart`: two searches give one part with two groups. New
  `testAMailOfOneKindHasOnePart`: labels alone give exactly `['digest.part_rules']`.
- `DigestTextRendererTest::testNamesEachPartInEveryLanguage` (data provider, four locales): the body contains
  `"\n\n" . $heading . "\n\n" . 'rust (5)'`, the heading in capitals, such as `SAVED SEARCHES` and
  `RECHERCHES ENREGISTRÉES`.
- `DigestHtmlRendererTest::testNamesEachPartAboveItsSections`: "Saved searches" in an element of class `part-heading`
  stands before "Thailand (10)", "Rules" after it. `testAPartWithoutSectionsIsNotNamed`: with one part of rules, no
  `part-heading` holds "Saved searches" or "Followed stories".
- `DigestHtmlRendererTest::testAFullMailStaysBelowGmailsClip`: 60 entries in 15 groups of three parts, each with a
  90-character title, a 200-character description, an image and an icon with cids, and entry ids of seven digits; the
  HTML has fewer than `102 * 1024` bytes.

- [ ] **Step 2: Run them and see them fail.** Run:
  `php bin/phpunit tests/Service/Outbound/Mail tests/Service/Library tests/Service/Curation/Trending/DigestSource tests/Translation`

- [ ] **Step 3: Implement**

The composer groups the dealt sections by `partTitleKey`, in the order they first appear. The text renderer prints the
translated heading with `mb_strtoupper()`, a blank line, then the part's groups. `_part.html.twig` is a table row with the
heading, then `_group.html.twig` for each group. Style in `digest.html.twig`, with the mail's own colours, larger than the
14px group heading: `.part { padding: 28px 16px 0; }` and
`.part-heading { font-size: 18px; font-weight: 600; color: #2a2a2a; }`.

- [ ] **Step 4: Run the tests of Step 2 again.** Expected: PASS. If the size test fails, shorten the markup of the card or
  heading, never the test or the limit.

- [ ] **Step 5: Update the docs**

`docs/features.md`, email digests: the mail names the three parts, lists each article once and holds up to 60, 20 per
section. `docs/architecture.md`, "A digest source lives with its data": a source also names its part by a translation key,
and `Outbound/Mail` deals the places and drops copies. In both older specs nothing changes.

- [ ] **Step 6: Run** `composer cs`, `composer stan`, `composer md` on the changed files. Expected: clean.

- [ ] **Step 7: Commit** `feat(#3263): the digest names saved searches, followed stories and rules`

---

### Before the PR (controller)

- [ ] Render a mail with all three parts, a duplicate and a full 60, look at it at 375 px and 700 px, and show Lars the
  picture. No mail is sent and none of his digest switches change.
- [ ] Final whole-branch review, `/simplify`, then the backend gates once, as `CLAUDE.md` lists them. `composer perf` runs,
  as a query is new.
- [ ] PR into `develop` with `Closes #3263`.
