# Muted Terms Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every user keeps a list of muted terms, of two kinds. A **Words** term matches an entry's title and summary.
An **Account** term matches a network post's author handle. An entry that matches is hidden from every browsing
surface and every count, unless the user starred, kept, liked, shared or labelled it. A "N muted" chip on the
entry-list scopes opens a muted page that lists what the chip counts.

**Architecture:**
- A new module, `Service/Library/Mute`, owns the matching rules: one normaliser (`Support/MutedTermText`), the term
  and entry-text models, and the services that write `muted_entry`.
- Matching happens on write, never on read:
  - Arrival goes through a new `Ingestion/Ingest/ArrivedEntries`. It replaces the index-and-inherit pair that
    `IncomingPageStore`, `FirstFetchRecorder` and `RestoredEntryFinisher` each repeat.
  - The share passes re-match the entries they rewrite.
  - A new term is backfilled by a worker message and a maintenance-tick sweep.
  - Removing a term deletes its rows and re-checks those entries.
  - A new subscription runs the user's terms over that feed's existing entries.
- Every read adds one predicate. `Repository/MutedEntryDql` renders "no `muted_entry` row for this user, or the entry
  is exempt", and `Repository/MutedEntrySql` is its native twin for Trending.
- The muted page is a Settings sub-page under Muted terms (`/settings/muted-terms/hidden[/<termId>]`); it replaced a
  first build as an overlay over the list (see Decisions).

**Tech Stack:** Symfony 8.1 / Doctrine ORM (PHP 8.5), one SQLite + MySQL migration, Angular 20 standalone + signals,
Transloco (de/en/fr/es), PHPUnit 12, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-11-29-muted-terms-design.md` (no issue yet; commits say `#2649`).

## Global Constraints

- **Matching** (spec, "Matching rules"). A term is case-insensitive literal text with no operators: `(g+)` means
  those four characters.
  - A Words term matches whole words only when it **starts and ends with a letter or digit**, and anywhere
    otherwise.
  - A Words term is matched against `title` and `summary`, never `content_html`.
  - An Account term matches network feeds only. The handle is derived from `author_url`:
    - Mastodon `https://host/@name` → `name@host`
    - Bluesky `https://bsky.app/profile/name.bsky.social` → `name.bsky.social`; a DID matches nothing
    - Lemmy `https://host/u/name` → `name@host`
  - A leading `@` is dropped. A term with an instance part, or a full Bluesky handle, matches exactly. A bare
    `name` matches that name on any instance, and on Bluesky the handle's first label.
- **One normaliser**: arrival, backfill, re-match, removal and restore all call `MutedTermText`, so they cannot
  disagree.
- **Exempt** (never hidden):
  - `EntryState::isFavorite`, `EntryState::isKept`.
  - Liked, as the Liked view defines it (`EntryLikeDql`): a local `likedAt`, a network like, or a Lemmy up-vote.
  - An `EntryShare` of the user.
  - An `EntryLabel` whose label is the user's.
- **A mute belongs to the copy whose text matched.** Duplicate collapse picks its survivor among unmuted copies.
- **No read-time string scanning**: no `LIKE '%term%'` in any list or count query. The backfill's prefilter `LIKE`
  runs in the background only.
- **Limits:**
  - `term` ≤ **100** characters (`MutedTerm::TERM_MAX_LENGTH`).
  - **100** terms per user (`MutedTermEditor::TERMS_PER_USER`); name this number in the PR.
- **Wire** (iOS-viable; bearer token, JSON, problem+json):
  - `GET/POST /api/me/muted-terms`; `POST` answers 201, 409 `muted_term_taken` or 422.
  - `DELETE /api/me/muted-terms/{id}` answers 204.
  - `GET /api/entries` takes `muted=1`, and its first page carries `mutedCount`.
  - Run architecture.md §6's checklist on both endpoints.
- **Repo rules:**
  - Queries live in `src/Repository` only.
  - Typed exceptions are mapped in `src/Http/Problem/ExceptionProblems/MutedTermProblems.php`.
  - Responses are built by `src/Http/*Json` mappers, and controllers stay thin.
  - Statuses are `Response::HTTP_*`, never a literal.
  - Comments are off by default; method names start with the house verbs.
  - Every `src` file touched is PHPMD-clean before commit, with no count-driven splits (#2025).
  - No edits to `tests/PhpStan/**` and no `@phpstan-ignore`.
  - Datetimes are naive UTC (`NaiveUtcClock`).
- **Module graph:**
  - `Library/Mute` may depend on `Foundation/*` only, and never on `Social/*`, `Library/Search`,
    `Library/Subscription` or `Ingestion/*`.
  - A network's handle rule implements `Mute\AuthorHandleRule\AuthorHandleRuleInterface` in its own module
    (`Social/Mastodon`, `Social/Bluesky`, `Social/Lemmy`), per architecture.md §9 and §10.
  - `Mute → Social/Social` would close a cycle through `Library/Subscription`.
- **Frontend:**
  - Standalone components with signals; styles in a sibling `.scss`.
  - No hex colours, `px` spacing or media-query literals outside `theme/`/`styles/`.
  - Copy in **de, en, fr, es**, exactly as pinned in Tasks 16–17.
  - Follow `docs/design-language.md` §7 (new surface) and §8 (new settings section).
- **Migrations need their own verification.** Quoting CLAUDE.md: "`tests/bootstrap.php` builds the schema from ORM
  metadata, so no test ever executes a migration".
  - Task 3 migrates from empty on a scratch SQLite file and on a scratch MySQL database, never on `feedreader`.
    Each run ends with `doctrine:schema:validate`.
- **Gate cadence** (CLAUDE.md "Testing"):
  - A task runs only its own tests, plus `vendor/bin/phpcs <files>` and
    `vendor/bin/phpstan analyse --memory-limit=512M <files>` on the PHP it changed.
  - Frontend specs run with `docker compose exec -T frontend npx jest <path>`.
  - The full set runs once, before the PR.
- **Shared checkout:** never `checkout`, `stash` or `reset` without looking first. Commit only the task's files.

## Decisions taken while planning (spec left them open)

- **Handle derived per match**, not stored. No `entry` column and no data migration. `AuthorHandles` derives it
  once per entry inside `MutedEntryTextFactory`.
- **Backfill bookkeeping.** `muted_term` gets two columns beside the spec's high-water mark:
  - `backfill_ceiling_entry_id`, the newest entry id when the term was added.
  - `normalized_term`, the unique key.
  - `backfilling` is `matched_up_to_entry_id < backfill_ceiling_entry_id`. Entries above the ceiling are covered
    at arrival. A ceiling that moved with every arrival would flicker "matching…" each minute.
- **Backfill batches**: id slices of `MutedTermBackfill::ID_SPAN = 2000`. The worker budget is 60 s
  (`BackfillMutedTerms`, every minute) and the tick budget is 10 s (`MutedTermsTickSweep`, index `mutedTerms`,
  priority 28, between `savedSearchMemberships` 30 and `yourStream` 25).
- **The prefilter** in the backfill is case-insensitive `LIKE` on the needle's longest run of ASCII characters
  (≥ 2), with `LikePattern::containing()` and `ESCAPE '!'`. With no such run there is no prefilter. SQLite folds case
  for ASCII only, so a needle with `Ü` must not reach `LIKE` whole.
- **`muted=1` is valid where the list hides muted entries**: views `all`, `unread`, `viewed`
  (`EntryView::hidesMutedEntries()`). Elsewhere it is a 422 `validation_error`, `For you` included. Only
  `/api/entries` takes the flag; the other list endpoints ignore unknown query parameters.
- **The frontend chip scopes** are `all`, `tag`, `subscription`, `network`, `group`. The spec's "label" scope lists
  favorites/kept only, and every entry there is exempt, so its count is always 0.
- **Muted terms ride on the backup's `account` line** as `mutedTerms: [{kind, term}]`, after the network switches.
  No new line kind, footer count or reader change is needed.
- **Re-match = delete then match.** `MutedEntryMatcher::rematch()` drops the rows of the rewritten entries and
  matches them again, so a rewrite that removes the matching text unmutes.
- **`applyIds` carries no muted predicate.** The liked count shares it, and liked entries are exempt anyway. The
  search read through ids is muted in the `rowsByIdsForUser` closure instead.
- **`MutedEntryDql::buildNotMuted($entryAlias)` takes no state alias.** The exemptions join their own state rows
  under `exempt…` aliases, so the caller's state join is never needed.
- **The `unread` predicate stays untouched.** Unread is a per-entry state; the muted predicate sits beside it in
  the scope, not inside it.

## Decisions taken during execution

- **Left unfiltered on purpose:**
  - `SubscribedEntryCountRepository`, because it is the restore's storage ceiling and muted entries still take space.
  - Activity statistics (`EntryStateRepository::readCountsByFeed`, `SubscriptionActivityRepository`), because
    they report reading, not what a list shows.
  - `TrendingEntryRepository`, because it is shared clustering input.
- **Mark-read:**
  - The feed, folder and All watermark may mark muted entries read, since a watermark means "everything up to here".
  - Search mark-read and For you mark-all-read skip muted entries, because they act on what the list shows.
- **The viewed history hides muted entries.**
- **The muted page is a Settings sub-page, not a reader overlay** (Lars): `/settings/muted-terms/hidden` for every
  term, `/settings/muted-terms/hidden/<termId>` for one, inside the Settings layout with the Settings menu on the
  left and no reader sidebar, with no slide or other animation. A first build as a full-screen overlay over All items
  (`?view=all&muted=1`) was replaced. It is a plain list of settings rows (title, source and relative date, and the
  term's reason line on the all-terms page), loading more by the API's cursor. The reader shows no count: Settings
  is the only way in, through "Show all muted posts" and each term's hidden count. The page's back link returns to
  the Muted terms section, and browser Back to wherever it was opened from. A row opens its post in the reader
  (`/?entry=<id>-<slug>`), and Back returns to the page. The API accepts `muted=1` on view=all only, and the list
  takes read posts and feeds switched out of All items too, so a term's page holds as many rows as its Settings
  count. A narrowed page names its term at the top (`mutedTerm: {kind, term}`), so its heading needs no row.
- **Row completion** (`POST /api/entries/complete`) reads through `findCompletionRowsForUser`, which neither hides
  muted rows nor collapses copies, so muted favorites and muted-page rows complete.
- **Backup:** terms ride on the account line through a new `AccountLineSource`, which keeps the exporter under
  its parameter limit (Lars). A restore matches every term again; `muted_entry` is never backed up.
- **Subscribing** walks each subscribed feed's own entries by keyset and matches all of the user's terms per
  batch. A single `feed IN (…)` query sorted every remaining row of every feed on each batch. Bulk subscribe walks
  only the feeds that already existed.
- **Removing a term** reads only the matched fields of its former entries, and does no work when no term remains.
- **A text rewrite** (share link cards, Bluesky post enrichment) goes through `RewrittenEntries`, which indexes
  and re-matches the entry in one call. Transcripts are not matched, because the spec leaves them out.

## Review Focus

1. **A muted lowest-id copy beside an unmuted share.** The share must show, not vanish with the collapsed group.
   Pinned in Task 8, `testCollapseKeepsTheUnmutedCopyOfAMutedArticle`.
2. **DQL alias collisions.** `MutedEntryDql` is added to queries that already use `EntryLikeDql::exists()` /
   `EntryShareDql::exists()` on the same entry alias (the For you pool, the viewed history). Doctrine refuses a
   repeated identification variable, so `MutedEntryDql` uses its own `muted…`/`exempt…` aliases. Pinned in Task 10,
   `testThePoolLeavesMutedEntriesOutAlongsideItsLikeAndShareTests`.
3. **Non-ASCII case on SQLite.** A term `über` must mute the title `Über alles` on both engines: the PHP normaliser
   decides, and the prefilter never sends `ü` to `LIKE`. Pinned in Task 5, `testBackfillMutesATitleWhoseCaseDiffersOutsideAscii`.
4. **A new subscription's first fetch.** The unread count `FirstFetchRecorder` returns leaves muted entries out, so
   the sidebar never counts entries the list hides. Pinned in Task 4, `testFirstFetchLeavesMutedEntriesOutOfTheUnreadCount`.
5. **Removing one of two matching terms.** The entry stays muted, now with the other term as its reason. Pinned in
   Task 4, `testRemovingOneOfTwoMatchingTermsKeepsTheEntryMutedByTheOther`.

---

### Task 1: The matching rules (pure)

**Files:**
- Create: `backend/src/Enum/MutedTermKind.php`
- Create: `backend/src/Service/Library/Mute/Support/MutedTermText.php`
- Create: `backend/src/Service/Library/Mute/Model/AuthorHandleModel.php`
- Create: `backend/src/Service/Library/Mute/Model/MutedEntryTextModel.php`
- Create: `backend/src/Service/Library/Mute/Model/MutedTermModel.php`
- Test: `backend/tests/Service/Library/Mute/Support/MutedTermTextTest.php`
- Test: `backend/tests/Service/Library/Mute/Model/MutedTermModelTest.php`

**Interfaces:**
- Produces:
  - `enum MutedTermKind: string { case Words = 'words'; case Account = 'account'; }` in `App\Enum`, because an
    entity uses it.
  - `MutedTermText` (static, `Support/`):
    - `normalizeWords(string $term): string`
    - `normalizeAccount(string $term): string`
    - `buildEntryWords(string $title, ?string $summary): string`
    - `isHandle(string $normalizedAccount): bool`
    - `containsWords(string $entryWords, string $needle): bool`
    - `findAsciiFragment(string $needle): ?string`
  - `final readonly class AuthorHandleModel(public string $full, public string $name)`
  - `final readonly class MutedEntryTextModel(public int $entryId, public int $feedId, public string $words, public ?AuthorHandleModel $handle)`
  - `final readonly class MutedTermModel(public int $id, public int $userId, public MutedTermKind $kind, public string $needle)`,
    with:
    - `static fromTerm(MutedTerm $term): self`. Add it in Task 3; the entity does not exist yet.
    - `matches(MutedEntryTextModel $text): bool`
    - `prefilterFragment(): ?string`

- [ ] **Step 1: Write the failing tests.** `MutedTermTextTest` uses data providers:

```php
#[DataProvider('wordMatches')]
public function testContainsWordsFollowsTheWholeWordRule(string $term, string $title, bool $expected): void
{
    $needle = MutedTermText::normalizeWords($term);
    self::assertSame($expected, MutedTermText::containsWords(MutedTermText::buildEntryWords($title, null), $needle));
}

/** @return iterable<string, array{string, string, bool}> */
public static function wordMatches(): iterable
{
    yield 'punctuated term matches anywhere' => ['(g+)', '(g+) Neues Tablet', true];
    yield 'punctuated term is literal' => ['(g+)', 'g Neues Tablet', false];
    yield 'word term matches the word' => ['Bayern', 'FC Bayern gewinnt', true];
    yield 'word term skips a longer word' => ['Bayern', 'Wetter in Oberbayern', false];
    yield 'case folds beyond ASCII' => ['über', 'Über alles', true];
    yield 'inner whitespace collapses' => ["Elon   Musk", 'Elon Musk sagt', true];
    yield 'digit edges are word edges' => ['5G', 'Netz 5G startet', true];
}
```

  - `testSummaryHtmlIsReadAsText`: `buildEntryWords('Title', '<p>Paid &amp; locked</p>')` contains `paid & locked`.
  - `testNormalizeAccountDropsOneLeadingAtAndLowercases`: `'@Alice@Mastodon.Social'` becomes
    `'alice@mastodon.social'`.
  - `testIsHandle`:
    - accepts `alice`, `alice@mastodon.social`, `alice.bsky.social`;
    - rejects `''`, `did:plc:abc`, `alice bob`, `@` and `alice@`.
  - `testFindAsciiFragment`:
    - `'(g+)'` gives `'(g+)'`, and `'überwachung'` gives `'berwachung'`;
    - `'日本'` and `'ü'` give `null`.

  `MutedTermModelTest` checks:
  - `testABareAccountMatchesTheNameOnAnyInstance`: `alice` matches `new AuthorHandleModel('alice@a.social', 'alice')`
    and `new AuthorHandleModel('alice.bsky.social', 'alice')`, but not `('alicesmith.bsky.social', 'alicesmith')`.
  - `testAQualifiedAccountMatchesExactly`: `alice@a.social` does not match `('alice@b.social', 'alice')`, and
    `alice.bsky.social` does not match `('alice.example.com', 'alice')`.
  - `testAnAccountTermNeverMatchesAnEntryWithoutHandle`: `handle: null` gives false.
  - `testAWordsTermIgnoresTheHandle`.
  - `testPrefilterFragment`:
    - Words `überwachung` gives `'berwachung'`.
    - Account `alice@a.social` gives `'alice'`; a bare one gives itself.

- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Library/Mute`. Expected: FAIL (classes missing).

- [ ] **Step 3: Implement.** The normaliser is the one algorithm the tests do not fully determine:

```php
private const string WORD_CHARACTER = '[\p{L}\p{N}]';

public static function normalizeWords(string $term): string
{
    return mb_strtolower(\Normalizer::normalize(Whitespace::collapse($term), \Normalizer::FORM_C) ?: $term);
}

public static function buildEntryWords(string $title, ?string $summary): string
{
    return self::normalizeWords(trim((PlainText::from($title) ?? '') . "\n" . (PlainText::from($summary) ?? '')));
}

public static function containsWords(string $entryWords, string $needle): bool
{
    if (1 !== preg_match('/^' . self::WORD_CHARACTER . '/u', $needle)
        || 1 !== preg_match('/' . self::WORD_CHARACTER . '$/u', $needle)) {
        return str_contains($entryWords, $needle);
    }
    $pattern = '/(?<!' . self::WORD_CHARACTER . ')' . preg_quote($needle, '/') . '(?!' . self::WORD_CHARACTER . ')/u';

    return 1 === preg_match($pattern, $entryWords);
}
```

  - `normalizeAccount` trims, drops one leading `@` and lowercases.
  - `isHandle` is
    `1 === preg_match('/^[\p{Ll}\p{N}_][\p{Ll}\p{N}_.\-]*(?:@[\p{Ll}\p{N}][\p{Ll}\p{N}.\-]*)?$/u', $value)`.
  - `findAsciiFragment` returns the longest `[\x20-\x7E]{2,}` run, or null.
  - `MutedTermModel::matches()`:
    - Words: `MutedTermText::containsWords($text->words, $this->needle)`.
    - Account: false without a handle. A needle containing `@` or `.` compares to `full`, a bare one to `name`.

- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Library/Mute`, then phpcs/phpstan on the new files. Expected:
  PASS, clean.
- [ ] **Step 5: Commit** `feat(#2649): the muted-term matching rules`

---

### Task 2: Author handles per network

**Files:**
- Create: `backend/src/Service/Library/Mute/AuthorHandleRule/AuthorHandleRuleInterface.php`
- Create: `backend/src/Service/Library/Mute/AuthorHandles.php`
- Create: `backend/src/Service/Social/Mastodon/MastodonAuthorHandleRule.php`
- Create: `backend/src/Service/Social/Bluesky/BlueskyAuthorHandleRule.php`
- Create: `backend/src/Service/Social/Lemmy/LemmyAuthorHandleRule.php`
- Test: `backend/tests/Service/Library/Mute/AuthorHandlesTest.php` (`KernelTestCase`, so the locator wiring is real)

**Interfaces:**
- Consumes: `AuthorHandleModel` (Task 1), `MastodonAuthor::parseProfileIdentity(?string): ?string`.
- Produces:
  - `#[AutoconfigureTag('app.muted_author_handle_rule')] interface AuthorHandleRuleInterface { public function parseHandle(string $authorUrl): ?AuthorHandleModel; }`.
    Each implementation carries `#[AsTaggedItem(index: SocialNetwork::X->value)]`.
  - `AuthorHandles::findHandle(Entry $entry): ?AuthorHandleModel`. It returns null for a feed without a network or
    an entry without `author_url`. It uses `#[AutowireLocator('app.muted_author_handle_rule')]`, as
    `SocialPostAddresses` does.

- [ ] **Step 1: Write the failing test.** A data provider over network and `author_url` gives the expected
  `[full, name]` or null:
  - Mastodon:
    - `https://mastodon.social/@Alice` gives `['alice@mastodon.social', 'alice']`.
    - `https://mastodon.social/users/alice` gives the same.
  - Bluesky:
    - `https://bsky.app/profile/alice.bsky.social` gives `['alice.bsky.social', 'alice']`.
    - `https://bsky.app/profile/did:plc:abc123` gives null.
  - Lemmy: `https://lemmy.world/u/bob` gives `['bob@lemmy.world', 'bob']`.
  - A feed without a network, with any URL, gives null.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Library/Mute/AuthorHandlesTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement the three rules.**
  - Mastodon wraps `MastodonAuthor::parseProfileIdentity()` and splits at `@`.
  - Bluesky matches `~^https://bsky\.app/profile/([^/?#]+)/?$~i`. It returns null when `BlueskyActorKey::isDid()`
    holds; otherwise the lowercased handle, with its name up to the first `.`.
  - Lemmy matches `~^https://([a-z0-9.-]+)/u/([^/?#@]+)/?$~iD` and returns `name@host`.
- [ ] **Step 4: Run** the test, plus phpcs/phpstan on the files. Expected: PASS, and `ServiceModuleCycleRule` stays
  green: the network modules name `Library/Mute`, never the reverse.
- [ ] **Step 5: Commit** `feat(#2649): each network derives an author handle for muting`

---

### Task 3: Tables, migration and repositories

**Files:**
- Create: `backend/src/Entity/MutedTerm.php`
- Create: `backend/src/Entity/MutedEntry.php`
- Create: `backend/migrations/Version20261129210000.php`
- Create: `backend/src/Repository/MutedTermRepository.php`
- Create: `backend/src/Repository/MutedEntryRepository.php`
- Create: `backend/src/Service/Library/Mute/Model/MutedEntryRowModel.php`
- Create: `backend/src/Service/Library/Mute/Model/MutedReasonModel.php`
- Modify: `backend/src/Service/Library/Mute/Model/MutedTermModel.php` (add `fromTerm`)
- Modify: `backend/src/Repository/AccountWipeRepository.php` (`deleteOwnedRows`: `MutedEntry`, then `MutedTerm`)
- Create: `backend/tests/Support/MutesEntries.php`, a trait for `DbTestCase` tests
- Test: `backend/tests/Repository/MutedTermRepositoryTest.php`
- Test: `backend/tests/Repository/MutedEntryRepositoryTest.php`
- Test: `backend/tests/Service/Identity/Account/AccountResetTest.php` (extend)

**Interfaces:**
- Produces:
  - `MutedTerm` (table `muted_term`, `PersistedId`):
    - Columns:
      - `user` (ManyToOne, `onDelete: CASCADE`)
      - `kind` (`length: 16, enumType: MutedTermKind`)
      - `term` (`length: TERM_MAX_LENGTH`)
      - `normalizedTerm` (`normalized_term`, length 100, `options: ['collation' => 'utf8mb4_0900_bin']`)
      - `createdAt` (`DATETIME_IMMUTABLE`)
      - `matchedUpToEntryId` (`matched_up_to_entry_id`, default 0)
      - `backfillCeilingEntryId` (`backfill_ceiling_entry_id`, default 0)
    - Index `idx_muted_term_user (user_id)`; unique `uniq_muted_term_user_kind_term (user_id, kind, normalized_term)`.
    - `public const int TERM_MAX_LENGTH = 100`.
    - Constructor: `__construct(User $user, MutedTermKind $kind, string $term, string $normalizedTerm, \DateTimeImmutable $createdAt)`.
    - Getters `getId`, `getUser`, `getKind`, `getTerm`, `getNormalizedTerm`, `getCreatedAt`, plus
      `matchedUpToEntryId(): int`, `backfillCeilingEntryId(): int` and `isBackfilling(): bool`.
    - `startBackfillUpTo(int $ceilingEntryId): void` sets the ceiling and resets the mark to 0.
    - `advanceMatchedUpTo(int $entryId): void` keeps `max`.
  - `MutedEntry` (table `muted_entry`):
    - Id `user` and id `entry`, both ManyToOne `CASCADE`, with no `nullable` on the id join columns (see
      `EntryShare`).
    - `mutedTerm` (`muted_term_id`, `nullable: false`, `CASCADE`) and `mutedAt` (`muted_at`).
    - Indexes `idx_muted_entry_entry (entry_id)` and `idx_muted_entry_term (muted_term_id)`.
    - Constructor `(User, Entry, MutedTerm, \DateTimeImmutable)`, with getters.
  - `MutedEntryRowModel(public int $userId, public int $entryId, public int $mutedTermId)` and
    `MutedReasonModel(public MutedTermKind $kind, public string $term)`.
  - `MutedTermRepository` (final, `ServiceEntityRepository<MutedTerm>`):
    - `findForUser(int $userId): list<MutedTerm>` (id ascending)
    - `findForUsers(list<int> $userIds): list<MutedTerm>` (id ascending)
    - `countForUser(int $userId): int`
    - `existsForUser(int $userId, MutedTermKind $kind, string $normalizedTerm): bool`
    - `requireOneForUser(int $userId, int $termId): MutedTerm`, which throws `RecordNotFoundException`
    - `findBackfilling(): list<MutedTerm>` (mark below ceiling, id ascending)
  - `MutedEntryRepository` (final, `ServiceEntityRepository<MutedEntry>`):
    - `insertMissing(list<MutedEntryRowModel> $rows, \DateTimeImmutable $mutedAt): int`, one chunked
      `INSERT … IGNORE` through `DatabasePlatform::insertIgnoreClause()`, as `EntryLabelRepository::addMissing`
      does. It returns the rows written.
    - `deleteForEntries(list<int> $entryIds): void`
    - `findEntryIdsForTerm(int $termId): list<int>`
    - `findReasonsForUser(int $userId, list<int> $entryIds): array<int, MutedReasonModel>`, keyed by entry id
  - `MutesEntries` trait:
    - `persistMutedTerm(User $user, MutedTermKind $kind, string $term): MutedTerm` normalises through
      `MutedTermText`.
    - `muteEntry(User $user, Entry $entry, MutedTerm $term): void` persists at `2026-11-29 12:00:00`.

- [ ] **Step 1: Write the failing tests.**
  - `testInsertMissingSkipsARowAlreadyStored`: insert the same `(user, entry)` twice with two terms. The first call
    returns 1 and the second 0, and the stored reason is the first term.
  - `testRowsDieWithTheirEntryAndTheirTerm`: remove the entry and the row is gone; remove the term and its other
    row is gone. Both happen by FK cascade, with `$this->entityManager->clear()` before the count.
  - `testFindReasonsForUserIgnoresAnotherUsersRows`.
  - `testExistsForUserComparesTheNormalizedTermExactly`: `bayern` exists; `bayérn` does not.
  - `testFindBackfillingListsOnlyTermsBelowTheirCeiling`.
  - `AccountResetTest`: after `reset()`, `muted_term` and `muted_entry` hold no row of the user.
- [ ] **Step 2: Run**
  `php bin/phpunit tests/Repository/MutedTermRepositoryTest.php tests/Repository/MutedEntryRepositoryTest.php tests/Service/Identity/Account/AccountResetTest.php`.
  Expected: FAIL.
- [ ] **Step 3: Implement the entities and repositories.** Then write the migration in
  `Version20261127130000`'s shape:
  - `skipIf` the table exists; a MySQL arm and a SQLite arm; a `down()` that drops both tables;
    `isTransactional(): false`.
  - Take each platform's DDL (FK names included) from `bin/console doctrine:schema:update --dump-sql`, run against
    a database migrated to the previous version.
- [ ] **Step 4: Verify the migration from empty on both engines.**

```bash
rm -f var/migrate-check.db
DATABASE_URL="sqlite:///%kernel.project_dir%/var/migrate-check.db" bin/console doctrine:migrations:migrate -n
DATABASE_URL="sqlite:///%kernel.project_dir%/var/migrate-check.db" bin/console doctrine:schema:validate
DATABASE_URL="sqlite:///%kernel.project_dir%/var/migrate-check.db" bin/console doctrine:migrations:migrate prev -n
cd .. && docker compose exec -T -e DATABASE_URL="mysql://feedreader:feedreader@mysql:3306/feedreader_migrate_check?serverVersion=8.4&charset=utf8mb4" php sh -c \
  'bin/console doctrine:database:drop --force --if-exists && bin/console doctrine:database:create && bin/console doctrine:migrations:migrate -n && bin/console doctrine:schema:validate && bin/console doctrine:database:drop --force'
```

  Expected:
  - Each validate prints `[OK] The database schema is in sync with the mapping files.`
  - `prev` runs without error.
  - Nothing touches the `feedreader` database.
- [ ] **Step 5: Run the Step 2 tests**, then phpcs/phpstan on the changed files. Expected: PASS.
- [ ] **Step 6: Commit** `feat(#2649): store muted terms and the entries they mute`

---

### Task 4: Matching on arrival, on term add and on term removal

**Files:**
- Create: `backend/src/Service/Library/Mute/Factory/MutedEntryTextFactory.php`
- Create: `backend/src/Service/Library/Mute/MutedEntryMatcher.php`
- Create: `backend/src/Service/Library/Mute/Factory/MutedTermFactory.php`
- Create: `backend/src/Service/Library/Mute/MutedTermEditor.php`
- Create: `backend/src/Service/Library/Mute/Model/MutedTermDefinitionModel.php`
- Create: `backend/src/Service/Library/Mute/Exception/MutedTermTakenException.php`
- Create: `backend/src/Service/Library/Mute/Exception/MutedTermLimitReachedException.php`
- Create: `backend/src/Service/Library/Mute/Exception/MutedTermNotAHandleException.php`
- Create: `backend/src/Service/Ingestion/Ingest/ArrivedEntries.php`
- Create: `backend/src/Repository/MutedTermCandidateRepository.php` (`findNewestEntryId()` only in this task)
- Modify: `backend/src/Repository/SubscriptionRepository.php`
- Modify: `backend/src/Service/Ingestion/Refresh/IncomingPageStore.php`
- Modify: `backend/src/Service/Library/Subscription/FirstFetchRecorder.php`
- Modify: `backend/src/Service/Operations/Backup/RestoredEntryFinisher.php`
- Modify (tests that `new` these three): `tests/Support/FeedOutcomePersisters.php`,
  `tests/Service/Library/Subscription/FirstFetchRecorderTest.php`,
  `tests/Service/Library/Subscription/SubscriptionServiceTest.php`,
  `tests/Service/Operations/Backup/RestoredEntryFinisherTest.php` and
  `tests/Service/Operations/Backup/EntryPartRestorerTest.php`
- Test: `backend/tests/Service/Library/Mute/MutedEntryMatcherTest.php`
- Test: `backend/tests/Service/Library/Mute/MutedTermEditorTest.php`
- Test: `backend/tests/Service/Ingestion/Ingest/ArrivedEntriesTest.php`
- Test: `FirstFetchRecorderTest` and `RestoredEntryFinisherTest` (extend)

**Interfaces:**
- Consumes: Tasks 1–3.
- Produces:
  - `MutedEntryTextFactory::fromEntry(Entry $entry): MutedEntryTextModel`, through `MutedTermText::buildEntryWords`
    and `AuthorHandles::findHandle`.
  - `SubscriptionRepository::findSubscriberIdsByFeedIds(list<int> $feedIds): array<int, list<int>>`, feed id to
    user ids.
  - `MutedEntryMatcher`:
    - `matchArrived(list<Entry> $entries): list<int>` writes the rows of every subscriber of each entry's feed. Each
      text is built once per entry, and a row takes the user's lowest-id matching term. It returns the entry ids
      muted for anyone.
    - `rematch(list<Entry> $entries): void` calls `deleteForEntries`, then `matchArrived`.
    - `matchForUser(int $userId, list<Entry> $entries): int`
    - `matchTerm(MutedTermModel $term, list<Entry> $entries): int`
  - `MutedTermDefinitionModel(public MutedTermKind $kind, public string $term)`.
  - `MutedTermFactory::create(User $user, MutedTermDefinitionModel $definition, int $backfillCeilingEntryId): MutedTerm`.
    It throws `MutedTermNotAHandleException` for an Account term that fails `isHandle`.
  - `MutedTermEditor`:
    - `public const int TERMS_PER_USER = 100;`
    - `add(User $user, MutedTermDefinitionModel $definition): MutedTerm` checks the limit (throws
      `MutedTermLimitReachedException`), then the duplicate (throws `MutedTermTakenException`). It persists and
      flushes, with the ceiling from `MutedTermCandidateRepository::findNewestEntryId()`.
    - `remove(MutedTerm $term): void` collects `findEntryIdsForTerm`, removes the term, flushes, reloads those
      entries (`EntryRepository::findAllByIds`) and calls `matchForUser`.
  - `ArrivedEntries::settle(list<Entry> $created): int` (in `Ingestion/Ingest`) runs `EntryIndexer::index`,
    `CopyReadStatePropagator::inheritRead` and `MutedEntryMatcher::matchArrived`. It returns
    `min(count, readInherited + muted)`, the created entries that do not count as unread. An entry that is both is
    subtracted twice; the next counts poll corrects that.
  - Wiring:
    - `IncomingPageStore` swaps `EntryIndexer` and `CopyReadStatePropagator` for `ArrivedEntries`, going from 10
      constructor parameters to 9.
    - `FirstFetchRecorder` returns `count($created) - $this->arrived->settle($created)`.
    - `RestoredEntryFinisher` calls `settle()` inside its `DbalException` try, after `linkClaimed` and the flush.

- [ ] **Step 1: Write the failing tests.** `MutedEntryMatcherTest` uses `DbTestCase` + `MutesEntries`:
  - `testArrivalMutesForEachSubscriberByTheirOwnTerms`: Alice mutes `(g+)` and Bob mutes nothing, both subscribed.
    Matching `(g+) Neues` writes exactly one row, for Alice.
  - `testArrivalTakesTheLowestIdMatchingTermAsTheReason`.
  - `testAnAccountTermMutesAMastodonPostByItsAuthor`: a Mastodon feed whose entry has
    `author_url https://mastodon.social/@troll`, muted by `@troll`.
  - `testAnAccountTermNeverMutesAnRssEntry`.
  - `testRematchUnmutesAnEntryWhoseTextNoLongerMatches`.
  - `ArrivedEntriesTest`:
    - `testSettleIndexesInheritsAndMutes`, with recording doubles from `tests/Support/EntryIndexers.php` and
      `CopyReadStatePropagators.php`.
    - `testSettleCountsMutedEntriesAsNotUnread`.
  - `FirstFetchRecorderTest::testFirstFetchLeavesMutedEntriesOutOfTheUnreadCount`: two parsed entries, one titled
    `(g+) x`, and the subscriber mutes `(g+)`. Then `self::assertSame(1, $recorder->record($feed, $discovered))`.
  - `RestoredEntryFinisherTest::testRestoredEntriesAreMatchedAgainstTheRestoredTerms`.
  - `MutedTermEditorTest`:
    - `testAddStoresTheNormalizedTermAndAWaitingBackfill`: `isBackfilling()` is true and the ceiling is the newest
      entry id.
    - `testAddRefusesADuplicateWhateverItsCase`: `Bayern` then `bayern` throws `MutedTermTakenException`.
    - `testAddRefusesTheHundredAndFirstTerm`: throws `MutedTermLimitReachedException`.
    - `testAddRefusesAnAccountTermThatIsNoHandle`: `did:plc:x` throws `MutedTermNotAHandleException`.
    - `testRemovingOneOfTwoMatchingTermsKeepsTheEntryMutedByTheOther`: terms `(g+)` and `tablet` both match. Remove
      `(g+)`; the entry stays muted, with `tablet` as its reason.
    - `testRemovingTheOnlyTermUnmutes`.
- [ ] **Step 2: Run**
  `php bin/phpunit tests/Service/Library/Mute tests/Service/Ingestion/Ingest/ArrivedEntriesTest.php tests/Service/Library/Subscription tests/Service/Operations/Backup/RestoredEntryFinisherTest.php`.
  Expected: FAIL.
- [ ] **Step 3: Implement.** Then update the five test files that construct the three changed services.
- [ ] **Step 4: Run** the Step 2 tests, plus `tests/Service/Ingestion/Refresh` and
  `tests/Service/Operations/Backup/EntryPartRestorerTest.php`. Then run phpcs/phpstan on the changed files, and
  `vendor/bin/phpmd analyze src/Service/Ingestion src/Service/Library/Subscription src/Service/Library/Mute src/Service/Operations/Backup --no-progress`.
  Expected: PASS, with no PHPMD output.
- [ ] **Step 5: Commit** `feat(#2649): mute matching entries as they arrive`

---

### Task 5: Backfill a new term in the background

**Files:**
- Create: `backend/src/Service/Library/Mute/MutedTermBackfill.php`
- Create: `backend/src/Service/Library/Mute/Model/MutedTermSliceModel.php`
- Create: `backend/src/Service/Library/Mute/Model/MutedTermBackfillReportModel.php`
- Modify: `backend/src/Repository/MutedTermCandidateRepository.php` (add `findCandidates`)
- Create: `backend/src/Service/Operations/Worker/Message/BackfillMutedTerms.php`
- Create: `backend/src/Service/Operations/Worker/Handler/BackfillMutedTermsHandler.php`
- Modify: `backend/src/Service/Operations/Worker/WorkerSchedule.php` (append last, `every('1 minute', …)`)
- Create: `backend/src/Service/Operations/Maintenance/MaintenanceSweep/MutedTermsTickSweep.php`
- Create: `backend/src/Http/SweepReportJson/MutedTermBackfillJson.php`
- Test: `backend/tests/Service/Library/Mute/MutedTermBackfillTest.php`
- Test: `backend/tests/Service/Operations/Worker/BackfillMutedTermsHandlerTest.php`
- Modify (tests):
  - `tests/Service/Operations/Worker/WorkerScheduleWiringTest.php`: 20 entries, `BackfillMutedTerms` last,
    `'every 1 minute'`.
  - `tests/Service/Operations/Maintenance/MaintenanceSweep/MaintenanceSweepWiringTest.php`: `'mutedTerms'` after
    `'savedSearchMemberships'`.
  - `tests/Http/MaintenanceTickJsonTest.php` and `tests/Controller/MaintenanceControllerTest.php`: the
    `mutedTerms` key in the same place.

**Interfaces:**
- Consumes: `MutedEntryMatcher::matchTerm`, `MutedTermRepository::findBackfilling`.
- Produces:
  - `MutedTermSliceModel(public MutedTermModel $term, public int $afterEntryId, public int $upToEntryId, public ?array $feedIds)`,
    where `$feedIds` is a `list<int>|null`.
  - `MutedTermCandidateRepository::findCandidates(MutedTermSliceModel $slice): list<Entry>`, the feed fetch-joined.
    It returns the user's subscribed entries with ids in `(after, upTo]`, from the feeds when given.
    - Words: `title LIKE :fragment ESCAPE '!' OR summary LIKE :fragment ESCAPE '!'`, only when
      `prefilterFragment()` is not null.
    - Account: network feeds only, plus `author_url LIKE`.
  - `MutedTermBackfill`:
    - `public const int ID_SPAN = 2000;`
    - `sweep(\DateTimeImmutable $deadline): MutedTermBackfillReportModel` walks each backfilling term, oldest first,
      in slices of `(mark, min(mark + ID_SPAN, ceiling)]`. After each slice it advances the mark, flushes and
      clears, and it stops at the deadline.
    - Its slice walk is a private method that Task 6's `matchFeedsForUser` reuses.
  - `MutedTermBackfillReportModel(int $termsSwept, int $entriesScanned, int $entriesMuted, bool $caughtUp)`, with
    `none()` and `toLogContext(): array`.
  - The tick and worker sweeps:
    - `MutedTermsTickSweep` (`#[AsTaggedItem(index: 'mutedTerms', priority: 28)]`, `BUDGET_SECONDS = 10`).
    - `BackfillMutedTermsHandler` (`BUDGET_SECONDS = 60`).
    - `MutedTermBackfillJson::figures()` gives `{termsSwept, entriesScanned, entriesMuted, caughtUp}`.

- [ ] **Step 1: Write the failing tests.**
  - `testBackfillMutesExistingEntriesAndFinishes`: 3 subscribed entries, one titled `(g+) x`. After
    `sweep(+60 s)`, one row is written, `isBackfilling()` is false and the report is `caughtUp`.
  - `testBackfillSkipsEntriesOfFeedsTheUserDoesNotFollow`.
  - `testBackfillMutesATitleWhoseCaseDiffersOutsideAscii`: the term `über` and the title `Über alles`.
  - `testBackfillStopsAtTheDeadlineAndResumesFromItsMark`: this needs a ceiling above `ID_SPAN`. Give the term a
    ceiling of `5000` with `startBackfillUpTo()`; no 5000 rows are needed. A deadline already past still runs one
    slice, so the mark lands on `2000`. A second sweep reaches the ceiling.
  - `testAnEntryAboveTheCeilingIsLeftToArrival`.
  - `BackfillMutedTermsHandlerTest`: the handler logs `'Worker muted-term backfill finished.'` with the report's
    log context.
- [ ] **Step 2: Run**
  `php bin/phpunit tests/Service/Library/Mute/MutedTermBackfillTest.php tests/Service/Operations/Worker tests/Service/Operations/Maintenance tests/Http/MaintenanceTickJsonTest.php tests/Controller/MaintenanceControllerTest.php`.
  Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same tests, then phpcs/phpstan on the changed files. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2649): backfill a new muted term on the worker and the tick`

---

### Task 6: A new subscription takes the user's terms

**Files:**
- Modify: `backend/src/Service/Library/Subscription/SubscriptionCreator.php` (8 constructor parameters)
- Modify: `backend/src/Service/Library/Subscription/BulkSubscriber.php` (10, PHPMD's maximum)
- Modify: `backend/src/Service/Library/Subscription/Pass/BulkSubscribeBatch.php`
- Modify: `backend/src/Service/Library/Mute/MutedTermBackfill.php` (`matchFeedsForUser`)
- Test: `backend/tests/Service/Library/Subscription/SubscriptionCreatorTest.php`
- Test: `backend/tests/Service/Library/Subscription/BulkSubscriberTest.php` (extend)

**Interfaces:**
- Consumes: `MutedTermBackfill::matchFeedsForUser(int $userId, list<int> $feedIds): void`. It runs the user's terms
  over those feeds' entries up to `findNewestEntryId()`, in the same slices. No mark moves, and it returns at once
  for a user with no terms.
- Produces:
  - `BulkSubscribeBatch::recordExistingFeed(int $feedId): void` and `existingFeedIds(): list<int>`.
  - `SubscriptionCreator::create()` calls `matchFeedsForUser` after its final flush, only when the feed already
    existed.
  - `BulkSubscriber` calls it once after the batch's flush, with `existingFeedIds()`.

- [ ] **Step 1: Write the failing tests.**
  - `testSubscribingToAFeedWithMatchingEntriesMutesThem`: Bob's feed already holds `(g+) x`, and Alice mutes
    `(g+)`. After `create($alice, $url, 'xml', [])`, Alice has the row.
  - `testBulkSubscribeMutesMatchingEntriesOfFeedsThatExisted`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Library/Subscription`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests, phpcs/phpstan and
  `vendor/bin/phpmd analyze src/Service/Library/Subscription --no-progress`. Expected: PASS, no PHPMD output.
- [ ] **Step 5: Commit** `feat(#2649): a new subscription mutes what the user's terms match`

---

### Task 7: Re-match the entries the share passes rewrite

**Files:**
- Modify: `backend/src/Service/Content/LinkCard/ShareLinkCards.php` (`store()`)
- Modify: `backend/src/Service/Social/BlueskyPost/PostEnricher.php` (`claimAndSettle()`)
- Test: `backend/tests/Service/Content/LinkCard/ShareLinkCardsTest.php` (extend)
- Test: `backend/tests/Service/Social/BlueskyPost/PostEnricherTest.php` (extend)
- Modify, if they `new` these services: `tests/Support/ShareLinkCardsWiring.php`, `tests/Support/PostEnrichers.php`

**Interfaces:**
- Consumes: `MutedEntryMatcher::rematch(list<Entry>): void`, called right after each one's existing
  `EntryIndexer::index()` call, on the same list.
- Not touched: `EntryShareClassifier` and `KnownShareSettler`. Both run inside `ShareEnrichmentQueue` before the
  arrival flush, so Task 4's `settle()` already sees their text.

- [ ] **Step 1: Write the failing tests.**
  - `ShareLinkCardsTest::testACardThatRewritesTheSummaryReMatchesMutes`: a Mastodon post whose RE: line rewrite
    leaves the summary without `(g+)` is unmuted after `complete()`.
  - `PostEnricherTest::testAFilledPostIsReMatched`: an AppView fill whose text gains the muted word mutes it.
- [ ] **Step 2: Run**
  `php bin/phpunit tests/Service/Content/LinkCard/ShareLinkCardsTest.php tests/Service/Social/BlueskyPost/PostEnricherTest.php`.
  Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests, phpcs/phpstan, and PHPMD on both files. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2649): re-match muted terms after a share pass rewrites an entry`

---

### Task 8: The read predicate; entry lists, search and collapse

**Files:**
- Create: `backend/src/Repository/MutedEntryDql.php`
- Modify: `backend/src/Enum/EntryView.php`
- Modify: `backend/src/Repository/EntryQuery.php`
- Modify: `backend/src/Repository/EntryScopePredicates.php`
- Modify: `backend/src/Repository/EntryListRepository.php` (the `rowsByIdsForUser` closure only)
- Test: `backend/tests/Repository/MutedEntryListReadsTest.php`
- Test: `backend/tests/Enum/EntryViewTest.php` (extend or create)

**Interfaces:**
- Produces:
  - `MutedEntryDql` (final, static, private constructor; the caller binds `:user`):
    - `notMuted(string $entryAlias): string` renders
      `(NOT EXISTS (muted_entry of :user and the entry) OR <exempt>)`.
    - `mutedOnly(string $entryAlias): string` renders `(EXISTS (…) AND NOT <exempt>)`.
    - `<exempt>` ORs four subqueries:
      - a state with `isFavorite = true OR isKept = true OR likedAt IS NOT NULL`;
      - a network like or a Lemmy up-vote on the entry's `canonicalItem`, built with
        `EntryLikeDql::buildUpvoteCondition()`;
      - an `EntryShare` of `:user`;
      - an `EntryLabel` whose label belongs to `:user`.
    - Every alias is its own, prefixed and suffixed `ucfirst($entryAlias)`: `mutedRow…`, `exemptState…`,
      `exemptLike…`, `exemptUpvote…`, `exemptShare…`, `exemptLabel…`, `exemptLabelOwner…`. It never calls
      `EntryLikeDql::exists()` or `EntryShareDql::exists()`, whose aliases would collide.
  - `EntryView::hidesMutedEntries(): bool`, true for `All`, `Unread` and `Viewed`.
  - `EntryView::requireMutedListing(): self` returns `$this`, or throws
    `ValidationException(['muted' => ['muted=1 needs view=all, unread or viewed.']])`.
  - `EntryQuery::$mutedOnly` (bool, false in the constructor) and `#[\NoDiscard] withMutedOnly(): self`.
  - `EntryScopePredicates::notMuted(QueryBuilder $qb, EntryAliases $aliases): void`, called from:
    - `applyList` when `$query->view->hidesMutedEntries()`; `MutedEntryDql::mutedOnly` replaces it when
      `$query->mutedOnly`.
    - `applySearch` and `inSavedSearches`.
    - The `rowsByIdsForUser` scope closure. Not `applyIds`, which `countLikedForUser` shares, and whose rows are all
      exempt.

- [ ] **Step 1: Write the failing tests.** `MutedEntryListReadsTest` (`DbTestCase`, `MutesEntries`, `StateMarks`)
  builds one subscribed feed with entries A (muted), B (muted, starred), C (plain) and D (muted, labelled). Assert
  on `EntryListRepository` with entry ids:
  - `testTheListHidesMutedEntriesButKeepsExemptOnes`: `listForUser(new EntryQuery($userId))` gives `[D, C, B]`.
    The same holds for `view: Unread`, and for a tag scope and a feed-group scope.
  - `testEachExemptionKeepsAMutedEntry`: one case per exemption — kept, local like, network like (`SocialLike` on
    the canonical item), shared, labelled. A label of **another** user does not exempt.
  - `testTheFavoritesViewIsUntouched`: `view: Favorites` gives `[B]`.
  - `testTheMutedOnlyListShowsExactlyWhatTheListHides`:
    `listForUser((new EntryQuery($userId))->withMutedOnly())` gives `[A]`.
  - `testSearchHidesMutedEntries`: `searchForUser(…)` for a term in all four titles leaves A out.
  - `testRowsByIdsHidesMutedEntries`: `rowsByIdsForUser($userId, [A, B, C])` gives `[C, B]`.
  - `testCollapseKeepsTheUnmutedCopyOfAMutedArticle`: A2 (lower id, muted) and S (higher id, same `urlHash`,
    unmuted) both in scope. The list holds S.
  - `testAnotherUsersMuteDoesNotHideMyEntry`.
  - `EntryViewTest::testRequireMutedListingRefusesExemptViews`: `Favorites` and `ForYou` throw `ValidationException`.
- [ ] **Step 2: Run**
  `php bin/phpunit tests/Repository/MutedEntryListReadsTest.php tests/Enum/EntryViewTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** Move the muting branch of `applyList` into one private method, so PHPMD's complexity
  stays clean.
- [ ] **Step 4: Run** the tests, plus `tests/Repository/EntryListTest.php tests/Repository/DuplicateCollapseTest.php tests/Repository/EntrySearchTest.php tests/Repository/EntryRowsByIdsTest.php`.
  Then phpcs/phpstan and PHPMD on the changed files. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2649): entry lists and search hide muted entries`

---

### Task 9: Saved searches, their digests and Your stream

**Files:**
- Modify: `backend/src/Repository/YourStreamEntryRepository.php` (`applyMembership`)
- Test: `backend/tests/Repository/MutedEntryMembershipReadsTest.php`

**Interfaces:**
- Consumes: `EntryScopePredicates::inSavedSearches` (already muting since Task 8),
  `MutedEntryDql::notMuted`.
- Covers:
  - Saved searches: `listMembers`, `unreadMemberIdsBySavedSearch`, `memberCountsBySavedSearch`,
    `unreadMemberIdsUpTo`, the digest's `unreadMemberIdsForUserSince` and the `savedSearchesByEntry` pills.
  - Your stream: `listMembers`, `findUnreadMemberIdsUpTo` and `countMembersAndUnread`, through `applyMembership`,
    which also feeds its collapse.

- [ ] **Step 1: Write the failing tests.** For each of the reads above, a muted member is absent (and not counted),
  and a starred muted member is present. Seed membership rows with `SavedSearchEntry` and `YourStreamEntry`
  directly.
  - `testSavedSearchListAndCountsHideMutedMembers`.
  - `testTheDigestLeavesMutedMembersOut`.
  - `testYourStreamHidesMutedMembers`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Repository/MutedEntryMembershipReadsTest.php`. Expected: the Your
  stream case FAILS. The saved-search cases may already pass after Task 8; that is expected.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the test, plus `tests/Repository/SavedSearchMembershipReadsTest.php` and the Your stream
  repository tests. Then phpcs/phpstan. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2649): saved searches, digests and Your stream hide muted entries`

---

### Task 10: For you and the reading history

**Files:**
- Modify: `backend/src/Repository/RecommendationItemRepository.php` (`applyForYouCriteria`)
- Modify: `backend/src/Repository/RecommendationCandidateRepository.php` (`poolScope`, `forIds`)
- Modify: `backend/src/Repository/ReadingHistoryRepository.php` (`viewed()` only)
- Test: `backend/tests/Repository/MutedEntryCurationReadsTest.php`

**Interfaces:**
- Consumes: `MutedEntryDql::notMuted`.
- Not touched: `favorites()`, `kept()`, `liked()` and `shared()` of the history, and `findInterestEntryIds`. Every
  entry they read is exempt.

- [ ] **Step 1: Write the failing tests.**
  - `testForYouHidesAMutedRecommendationButKeepsAStarredOne`: through `RecommendationItemRepository`'s page and its
    count.
  - `testThePoolLeavesMutedEntriesOutAlongsideItsLikeAndShareTests`: `newestPool()` must not return the muted
    entry, and must not throw a duplicate-alias `QueryException`.
  - `testAResumedRunDropsAMutedCandidate`: `forIds()`.
  - `testViewedHistoryLeavesMutedEntriesOut`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Repository/MutedEntryCurationReadsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the test, plus `tests/Repository/RecommendationItemRepositoryTest.php tests/Repository/ReadingHistoryRepositoryTest.php tests/Repository/ForYouExclusionReadsTest.php`.
  Then phpcs/phpstan. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2649): For you and the reading history skip muted entries`

---

### Task 11: Trending

**Files:**
- Create: `backend/src/Repository/MutedEntrySql.php`
- Modify: `backend/src/Repository/TrendingStoryRepository.php` (`visibleStories`)
- Modify: `backend/src/Repository/TrendingStoryEntryListRepository.php` (`applyMembership`, `countSourcesAndShares`)
- Test: `backend/tests/Repository/MutedEntryTrendingReadsTest.php`

**Interfaces:**
- Produces: `MutedEntrySql::notMuted(string $entryAlias, string $userColumn): string`, the native twin of
  `MutedEntryDql::notMuted`.
  - Tables: `muted_entry`, `entry_state` (`is_favorite = 1 OR is_kept = 1 OR liked_at IS NOT NULL`),
    `social_like`/`discussion_vote` on `canonical_item_id` (`score = VoteScore::Up->value`), `entry_share` and
    `entry_label` joined to `label.user_id`.
  - Aliases are prefixed with `$entryAlias`.
  - Trending passes `'story.user_id'`, since a story belongs to one reader.
- Changes:
  - `visibleStories` ANDs `MutedEntrySql::notMuted('member_entry', 'story.user_id')`. A story's outlet count drops
    its muted members, and a story with none left yields no row.
  - `applyMembership` ANDs `MutedEntryDql::notMuted($aliases->entry)`, which covers the list, the tally, mark-read
    and the collapse.
  - `countSourcesAndShares` ANDs the native twin.
- Not touched: `TrendingEntryRepository` (clustering input, shared across users).

- [ ] **Step 1: Write the failing tests.**
  - `testAStoryCountsOnlyUnmutedSources`: three outlets with one muted, and `minimumOutlets: 2`. `rankedForUser`
    gives `outlet_count` 2.
  - `testAStoryWhoseMembersAreAllMutedIsNotShown`.
  - `testAStarredMutedMemberStillCounts`.
  - `testTheStoryListAndTallyHideMutedMembers`: `listMembers` and `countMembersAndUnread`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Repository/MutedEntryTrendingReadsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the test, plus the existing `tests/Repository/TrendingStory*Test.php`. Then phpcs/phpstan.
  Expected: PASS, on SQLite here. MySQL runs in the pre-PR leg; note that MySQL 8.4 refuses a `NOT EXISTS` beside
  the placement semijoin (see `visibleStories`' comment). If the MySQL leg drops rows, use a `LEFT JOIN … IS NULL`
  for the `muted_entry` half.
- [ ] **Step 5: Commit** `feat(#2649): Trending leaves muted entries out of its stories`

---

### Task 12: Sidebar counts and each term's tally

**Files:**
- Modify: `backend/src/Repository/UnreadCountRepository.php` (`perSubscription`)
- Modify: `backend/src/Repository/SubscriptionEntryCountRepository.php` (`forUser`)
- Modify: `backend/src/Repository/MutedEntryRepository.php` (add `countHiddenByTermForUser`)
- Test: `backend/tests/Repository/MutedEntryCountsTest.php`

**Interfaces:**
- Produces: `MutedEntryRepository::countHiddenByTermForUser(int $userId): array<int, int>`, term id to the rows that
  are subscribed and not exempt. It uses `MutedEntryDql`'s `<exempt>`, through `mutedOnly('e')`.
- Covered already:
  - `perTag`, `perNetwork`, `perNetworkProfiles`, `perFeedGroup` and `allItems` sum `perSubscription`.
  - The label tallies count favorites/kept only, all exempt.
- Not touched: `SubscribedEntryCountRepository`. It is the restore's storage ceiling (`EntryPartInspector`), not a
  displayed count, and muted entries still take space.

- [ ] **Step 1: Write the failing tests.**
  - `testUnreadCountsLeaveMutedEntriesOutButCountExemptOnes`: `perSubscription` and `allItems`.
  - `testEntryTotalsLeaveMutedEntriesOut`: `SubscriptionEntryCountRepository::forUser`.
  - `testEachTermCountsOnlyWhatItHides`: one muted plain entry and one muted starred entry give `[$termId => 1]`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Repository/MutedEntryCountsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the test, plus `tests/Repository/UnreadCount*Test.php` (where present) and
  `tests/Service/Library/Subscription`. Then phpcs/phpstan. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2649): counts leave muted entries out`

---

### Task 13: `/api/me/muted-terms`

**Files:**
- Create: `backend/src/Dto/MutedTerm/MutedTermRequest.php`
- Create: `backend/src/Controller/Api/MutedTermController.php`
- Create: `backend/src/Http/MutedTermJson.php`
- Create: `backend/src/Http/Problem/ExceptionProblems/MutedTermProblems.php`
- Test: `backend/tests/Controller/Api/MutedTermControllerTest.php`
- Test: `backend/tests/Http/MutedTermJsonTest.php`

**Interfaces:**
- Consumes: `MutedTermEditor::add/remove`, `MutedTermRepository::findForUser/requireOneForUser`,
  `MutedEntryRepository::countHiddenByTermForUser`.
- Produces:
  - `MutedTermRequest`:
    - `#[Assert\Choice(['words', 'account'])] public string $kind = ''`
    - `#[Assert\NotBlank(normalizer: 'trim')] #[Assert\Length(max: MutedTerm::TERM_MAX_LENGTH, normalizer: 'trim')] public string $term = ''`
    - `toDefinition(): MutedTermDefinitionModel` trims the term.
  - Routes on `#[Route('/api/me/muted-terms')]`:
    - `api_muted_terms_list` (`GET`) answers `{terms: [{id, kind, term, mutedCount, backfilling}]}`, oldest first.
    - `api_muted_terms_create` (`POST`) answers 201 `{term: {…}}`, with a `mutedCount` of 0.
    - `api_muted_terms_delete` (`DELETE /{id}`, `\d+`) answers 204.
  - `MutedTermJson`:
    - `one(MutedTerm $term, int $mutedCount): array`
    - `list(list<MutedTerm> $terms, array<int, int> $mutedCounts): array`
  - `MutedTermProblems`:
    - `MutedTermTakenException` gives `('muted_term_taken', 'Term already muted', Response::HTTP_CONFLICT)`.
    - `MutedTermLimitReachedException` gives
      `('muted_term_limit_reached', 'Too many muted terms', Response::HTTP_UNPROCESSABLE_ENTITY)`.
    - `MutedTermNotAHandleException` gives
      `('muted_term_not_a_handle', 'Not an account handle', Response::HTTP_UNPROCESSABLE_ENTITY)`.

- [ ] **Step 1: Write the failing tests** (`ApiTestCase`, after `LabelControllerTest`).
  - `testAnonymousIsRejected`: `Response::HTTP_UNAUTHORIZED`.
  - `testCreateListAndDelete`:
    - `POST {kind: 'words', term: ' (g+) '}` answers 201 with `term.term === '(g+)'` and `term.backfilling === true`.
    - The `GET` lists it.
    - `DELETE` answers `Response::HTTP_NO_CONTENT`, and the `GET` is empty.
  - `testDuplicateIsAConflict`: `Bayern` then `bayern` gives `Response::HTTP_CONFLICT` and type
    `muted_term_taken`.
  - `testInvalidTermsAreUnprocessable`. Each case below answers `Response::HTTP_UNPROCESSABLE_ENTITY` with the type
    shown:
    - a blank term, `validation_error`;
    - 101 characters, `validation_error`;
    - `kind: 'regex'`, `validation_error`;
    - `{kind: 'account', term: 'did:plc:x'}`, `muted_term_not_a_handle`;
    - the 101st term, `muted_term_limit_reached`.
  - `testAnotherUsersTermIsNotFound`: `DELETE` answers `Response::HTTP_NOT_FOUND`.
  - `testMutedCountCountsHiddenEntries`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Controller/Api/MutedTermControllerTest.php tests/Http/MutedTermJsonTest.php`.
  Expected: FAIL.
- [ ] **Step 3: Implement.** Run architecture.md §6's checklist and note the result in the PR.
- [ ] **Step 4: Run** the tests and phpcs/phpstan (`ThinControllerRule`, `ControllerMutatesNoEntityRule`).
  Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2649): add and remove muted terms over the API`

---

### Task 14: `muted=1` and `mutedCount` on `/api/entries`

**Files:**
- Modify: `backend/src/Controller/Api/EntryController.php` (`list`)
- Modify: `backend/src/Repository/EntryListRepository.php` (add `listMutedForUser`, `countMutedForUser`)
- Modify: `backend/src/Repository/EntryListRow.php` (add `collectEntryIds`)
- Modify: `backend/src/Http/EntryPage.php` (add `fromListing`, `fromMuted`)
- Test: `backend/tests/Controller/Api/EntryControllerMutedTest.php`
- Test: `backend/tests/Http/EntryPageTest.php` (extend or create)

**Interfaces:**
- Consumes: `EntryView::requireMutedListing()`, `EntryQuery::withMutedOnly()`,
  `MutedEntryRepository::findReasonsForUser`.
- Produces:
  - `EntryListRepository::listMutedForUser(EntryQuery $query): list<EntryListRow>`. Pass it
    `$query->withMutedOnly()`. It is a plain keyset page in the query's order, with no collapse, no
    `attachDuplicates` and no `DateOrderedPage`. Feed groups resolve through `feedGroupSubscriptionIds`.
  - `EntryListRepository::countMutedForUser(EntryQuery $query): int` counts what `listForUser($query)` hides: the
    same scope under `withMutedOnly()`, with no collapse and no cursor.
  - `EntryListRow::collectEntryIds(list<EntryListRow> $rows): list<int>`.
  - `EntryPage::fromListing(list<EntryListRow> $rows, int $limit, EntryListSort $sort, ?int $mutedCount): array`
    is `from()`, plus `mutedCount` when not null.
  - `EntryPage::fromMuted(list<EntryListRow> $rows, array<int, MutedReasonModel> $reasons, int $limit, EntryListSort $sort): array`
    is `from()`, with each entry's `mutedBy: {kind, term}`.
  - `EntryController::list` takes `#[MapQueryParameter] bool $muted = false`, its 10th parameter.
    - When `$muted`, it calls `$entryView->requireMutedListing()` before the For you branch.
    - The muted branch returns `fromMuted`. Otherwise `mutedCount` is set only when `$query->cursor === null` and
      `$entryView->hidesMutedEntries()`.

- [ ] **Step 1: Write the failing tests.** `EntryControllerMutedTest` seeds a tag with A (muted, newest), B (muted,
  starred), C (plain) and E (muted, read).
  - `testTheFirstPageCarriesMutedCount`: `GET /api/entries?tag=T` gives `mutedCount: 2` (A, E) and entries
    `[C, B]`.
  - `testTheUnreadPageCountsOnlyUnreadMutes`: `?tag=T&view=unread` gives `mutedCount: 1`.
  - `testALaterPageCarriesNoMutedCount`: with `cursor`, `array_key_exists('mutedCount', $body)` is false.
  - `testTheMutedListShowsWhatTheListHidesWithItsReason`: `?tag=T&muted=1` gives `[A, E]` newest first, and
    `entries[0].mutedBy === ['kind' => 'words', 'term' => '(g+)']`.
  - `testTheMutedListFollowsTheReadFilter`: `?tag=T&view=unread&muted=1` gives `[A]`.
  - `testTheMutedListSkipsCollapse`: two muted copies of one URL are both listed.
  - `testMutedIsRefusedOnExemptViews`: `view=favorites`, `view=liked` and `view=for-you` with `muted=1` each give
    `Response::HTTP_UNPROCESSABLE_ENTITY` and type `validation_error`.
  - `testADeepLinkOpensAMutedEntry`: `GET /api/entries/{A}` answers 200, since `getRowForUser` stays unscoped.
- [ ] **Step 2: Run** `php bin/phpunit tests/Controller/Api/EntryControllerMutedTest.php tests/Http/EntryPageTest.php`.
  Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the tests, plus `tests/Controller/Api/EntryControllerTest.php`. Then phpcs/phpstan, and PHPMD
  on `EntryController.php` and `EntryListRepository.php`. Expected: PASS, no PHPMD output.
- [ ] **Step 5: Commit** `feat(#2649): list what a list's mutes hide`

---

### Task 15: Backup and restore

**Files:**
- Modify: `backend/src/Service/Operations/Backup/Dto/AccountLine.php`
- Modify: `backend/src/Service/Operations/Backup/AccountBackupExporter.php` (see Step 3, a decision for Lars)
- Modify: `backend/src/Service/Operations/Backup/Pass/RestoreLoadPass.php`
- Modify: `backend/tests/Support/BackupFieldDeclarations.php`
- Modify: `backend/tests/Service/Operations/Backup/Support/BackupSchemaCoverageTest.php`
- Modify: `backend/tests/Support/FullyPopulatedAccount.php`
- Modify: `docs/backup.md`
- Test: `backend/tests/Service/Operations/Backup/AccountRestorerTest.php` (extend)
- Test: `backend/tests/Service/Operations/Backup/Dto/AccountLineTest.php` (extend or create)

**Interfaces:**
- Consumes: `MutedTermFactory::create`, `MutedTermCandidateRepository::findNewestEntryId`,
  `MutedTermRepository::findForUser`.
- Produces:
  - `AccountLine::$mutedTerms` (`list<MutedTermDefinitionModel>`), written as
    `'mutedTerms' => [['kind' => 'words', 'term' => '(g+)'], …]`.
  - `fromLine()` drops an entry with an unknown kind, an empty term or a term over 100 characters, and keeps the
    first of a normalised duplicate and the first 100. A file without the key restores none.
  - `RestoreLoadPass::loadAccount` persists each term through `MutedTermFactory`, with the newest entry id as its
    ceiling. It skips one that throws `MutedTermNotAHandleException`.
  - The restored entries are matched by Task 4's finisher. The shared feeds' existing entries are matched by the
    background backfill.
  - Coverage declarations:
    - `BACKED_UP[MutedTerm::class] = ['kind' => 'mutedTerms', 'term' => 'mutedTerms']`, with
      `KIND_OF[MutedTerm::class] = BackupSchema::KIND_ACCOUNT`.
    - `NOT_BACKED_UP[MutedTerm::class]`:
      - `user` is `OWNER_IS_THE_RESTORING_ACCOUNT`.
      - `normalizedTerm`: "Derived from term on restore."
      - `createdAt`: "The restore's own time."
      - `matchedUpToEntryId` and `backfillCeilingEntryId`: "Backfill bookkeeping; a restored term is matched
        again."
    - `ACCOUNT_SCOPED_WHOLLY_DROPPED[MutedEntry::class]`: "Which articles a muted term hides. A derived row: a
      restore matches every restored term again, so it carries none."
  - `docs/backup.md`:
    - §5 `account` row: "the terms you muted (`mutedTerms`, each a `kind`, `words` or `account`, and its `term`; a
      file without it restores none, and an entry the app could not have saved is dropped)".
    - §6.2: a `MutedEntry` row.
    - §6.3: rows for the `MutedTerm` fields above.

- [ ] **Step 1: Write the failing tests.**
  - `FullyPopulatedAccount` gains one Words and one Account term, which makes `BackupSchemaCoverageTest` fail until
    the declarations and the doc land.
  - `AccountRestorerTest::testMutedTermsRoundTripAndRematch`: export, wipe and restore an account with `(g+)` and a
    muted entry. Afterwards the term is back with `isBackfilling() === true`, and the restored entry is muted
    again.
  - `AccountLineTest::testMutedTermsDropWhatCouldNotBeSaved`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Operations/Backup`. Expected: FAIL.
- [ ] **Step 3: Decision for Lars: do not resolve this alone.** `AccountBackupExporter`'s constructor already takes
  10 parameters, PHPMD's `ExcessiveParameterList` maximum. Adding `MutedTermRepository` makes 11 and fails
  `composer md`. CLAUDE.md (#2025) forbids moving parameters into a new class just to get under the count, and the
  `.claude/hooks/phpmd-gate.sh` hook will ask for "approve classes". Put the finding and these options to Lars.
  - (a) An `AccountLineSource` service in `Service/Operations/Backup`:
    - Its one method, `buildAccountLine(User $user): string`, takes over `AccountLine::fromAccount` and
      `loadNetworkSwitches`.
    - It owns `AccountSettings`, both network repositories and `MutedTermRepository`.
    - The exporter loses three parameters and gains one.
  - (b) Another shape Lars names.

  Wait for his answer before implementing the exporter half. The restore half and the declarations do not depend
  on it.
- [ ] **Step 4: Implement** the chosen option.
- [ ] **Step 5: Run** `php bin/phpunit tests/Service/Operations/Backup tests/Controller/Api/AccountBackupControllerTest.php`.
  Then phpcs/phpstan and `vendor/bin/phpmd analyze src/Service/Operations/Backup --no-progress`. Expected: PASS,
  no PHPMD output.
- [ ] **Step 6: Commit** `feat(#2649): back up muted terms and match them again on restore`

---

### Task 16: Settings → Muted terms (frontend)

**Files:**
- Create: `frontend/src/app/settings/muted-terms/muted-terms-api.ts`
- Create: `frontend/src/app/settings/muted-terms/muted-terms-section.component.{ts,html,scss}`
- Modify: `frontend/src/app/settings/settings-sections.ts` (after `visibility`:
  `{ path: 'muted-terms', icon: 'visibility_off', labelKey: 'settings.mutedTerms.title', group: 'general' }`)
- Modify: `frontend/src/app/settings/settings.routes.ts` (lazy `muted-terms` route,
  `title: sectionLabelKey('muted-terms')`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `frontend/src/app/settings/muted-terms/muted-terms-api.spec.ts`
- Test: `frontend/src/app/settings/muted-terms/muted-terms-section.component.spec.ts`
- Test: `frontend/src/app/settings/settings-sections.spec.ts` and `settings.routes.spec.ts` (extend)

**Interfaces:**
- Produces:
  - `export type MutedTermKind = 'words' | 'account'`
  - `export interface MutedTermDto { id: number; kind: MutedTermKind; term: string; mutedCount: number; backfilling: boolean }`
  - `MutedTermsApi` (`providedIn: 'root'`):
    - `list(): Observable<{ terms: MutedTermDto[] }>`
    - `add(kind: MutedTermKind, term: string): Observable<{ term: MutedTermDto }>`
    - `remove(id: number): Observable<void>`
  - The section:
    - One `<app-settings-group>` with an `<app-segmented-choice>` for Words/Account, an `<app-field>` text input and
      an `<app-button>` Mute.
    - Then one `<app-settings-row>` per term: the term, a kind badge, the hidden count or "matching…", and a remove
      `<app-button>`.
    - A `muted_term_taken`, `muted_term_limit_reached` or `muted_term_not_a_handle` problem shows its pinned copy
      inline.
    - After each add or remove it calls `EntriesStore.reload()` and `SubscriptionsStore.reloadCountsQuietly()`.
    - While any term is backfilling it re-lists every 5 s, and stops when none is.
- **Copy (pinned).** Each key gives en / de / fr / es:
  - `settings.mutedTerms.title`: "Muted terms" / "Stummgeschaltete Begriffe" / "Termes masqués" / "Términos
    silenciados".
  - `settings.mutedTerms.caption`:
    - en: "Posts that mention one of these words, or come from one of these accounts, are hidden from every list.
      Favorites, kept, liked, shared and labelled posts always stay."
    - de: "Beiträge, die eines dieser Wörter enthalten oder von einem dieser Accounts stammen, werden in allen
      Listen ausgeblendet. Favoriten sowie gemerkte, gelikte, geteilte und mit Label versehene Beiträge bleiben
      immer sichtbar."
    - fr: "Les publications qui contiennent l'un de ces mots, ou qui viennent de l'un de ces comptes, sont masquées
      dans toutes les listes. Les favoris et les publications mises de côté, aimées, partagées ou avec un label
      restent toujours visibles."
    - es: "Las publicaciones que contienen una de estas palabras, o que vienen de una de estas cuentas, se ocultan
      en todas las listas. Los favoritos y las publicaciones conservadas, que te gustan, compartidas o con etiqueta
      siempre se quedan."
  - `settings.mutedTerms.kindWords`: "Words" / "Wörter" / "Mots" / "Palabras".
  - `settings.mutedTerms.kindAccount`: "Account" / "Account" / "Compte" / "Cuenta".
  - `settings.mutedTerms.placeholderWords`: "e.g. (g+)" / "z. B. (g+)" / "par ex. (g+)" / "p. ej. (g+)".
  - `settings.mutedTerms.placeholderAccount`: "e.g. name@mastodon.social" / "z. B. name@mastodon.social" /
    "par ex. nom@mastodon.social" / "p. ej. nombre@mastodon.social".
  - `settings.mutedTerms.add`: "Mute" / "Stummschalten" / "Masquer" / "Silenciar".
  - `settings.mutedTerms.remove`: "Remove" / "Entfernen" / "Retirer" / "Quitar".
  - `settings.mutedTerms.hiddenCount`: "{{count}} hidden" / "Ausgeblendet: {{count}}" / "Masqués : {{count}}" /
    "Ocultos: {{count}}".
  - `settings.mutedTerms.matching`: "Matching…" / "Wird abgeglichen…" / "Recherche en cours…" / "Buscando…".
  - `settings.mutedTerms.empty`: "No muted terms yet." / "Noch keine stummgeschalteten Begriffe." / "Aucun terme
    masqué pour l'instant." / "Aún no hay términos silenciados."
  - `settings.mutedTerms.errorTaken`: "That term is already muted." / "Dieser Begriff ist schon stummgeschaltet." /
    "Ce terme est déjà masqué." / "Ese término ya está silenciado."
  - `settings.mutedTerms.errorLimit`: "You can mute up to 100 terms." / "Du kannst bis zu 100 Begriffe
    stummschalten." / "Vous pouvez masquer jusqu'à 100 termes." / "Puedes silenciar hasta 100 términos."
  - `settings.mutedTerms.errorHandle`: "That is not an account handle, like name@mastodon.social." / "Das ist kein
    Account-Handle wie name@mastodon.social." / "Ce n'est pas un identifiant de compte, comme nom@mastodon.social."
    / "Eso no es un identificador de cuenta, como nombre@mastodon.social."

- [ ] **Step 1: Write the failing specs.**
  - The API spec: `add('words', '(g+)')` POSTs `{kind: 'words', term: '(g+)'}` to `/api/me/muted-terms`, and
    `remove(7)` DELETEs `/api/me/muted-terms/7`.
  - The section spec:
    - it lists the terms with `Matching…` for a backfilling one;
    - a 409 shows `settings.mutedTerms.errorTaken`;
    - removing calls `remove` and then `EntriesStore.reload`;
    - the input's placeholder follows the chosen kind.
  - `settings-sections.spec.ts`: `muted-terms` follows `visibility`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/settings/muted-terms src/app/settings/settings-sections.spec.ts src/app/settings/settings.routes.spec.ts`.
  Expected: FAIL.
- [ ] **Step 3: Implement**, composing only `shared/settings/` primitives (design-language §8).
- [ ] **Step 4: Run** the specs again, then
  `docker compose exec -T frontend npx eslint src/app/settings/muted-terms` and
  `docker compose exec -T frontend npx stylelint "src/app/settings/muted-terms/*.scss"`. Expected: PASS, clean.
- [ ] **Step 5: Commit** `feat(#2649): manage muted terms in Settings`

---

### Task 17: The "N muted" chip and the muted page (frontend)

**Files:**
- Modify: `frontend/src/app/reader/models.ts`:
  - `EntriesPage.mutedCount?: number`
  - `EntryDto.mutedBy?: { kind: 'words' | 'account'; term: string }`
- Modify: `frontend/src/app/reader/reader-api.ts`:
  - `listPageOf` carries `mutedCount`.
  - Add `mutedEntries(query: EntryQuery, cursor?: string | null): Observable<EntriesPage>`, which adds `muted=1`.
- Modify: `frontend/src/app/reader/state/entries.store.ts`: `mutedCount = accountSignal<number>(0)`, set by
  `load()` and left alone by `loadMore()`.
- Modify: `frontend/src/app/reader/query/query.ts`:
  - `export function offersMutedChip(selection: Selection): boolean` is true for `all`, `tag`, `subscription`,
    `network` and `group`.
  - `ParsedRoute.muted: boolean`, read from `muted === '1'`. It is not a selection param: the list beneath must
    not reload.
- Modify: `frontend/src/app/reader/query/reader-matcher.ts` (every `ParsedRoute` literal sets `muted`)
- Modify: `frontend/src/app/reader/shell/reader-route-state.service.ts`: `readonly mutedOpen = computed(() => this.parsed().muted)`
- Create: `frontend/src/app/reader/shell/muted-overlay.service.ts`, modelled on `StoryOverlay`:
  - `open`
  - `close()`, which navigates `['/']` with `queryParams: { muted: null }` and `queryParamsHandling: 'merge'`
- Create: `frontend/src/app/reader/muted/muted-entries.store.ts` (component-provided; `load(query)`, `loadMore()`,
  `entries`, `nextCursor`, `loading`)
- Create: `frontend/src/app/reader/muted/muted-layer.component.{ts,html,scss}`
- Modify: `frontend/src/app/reader/shell/reader-shell.component.{ts,html}`:
  - A `#mutedPane` beside `#storyPane`, in the same `article-overlay` wrapper with `appPageLayer`.
  - Pass `[mutedCount]="routeList.entries.mutedCount()"` to `<app-entry-list>`.
- Modify: `frontend/src/app/reader/list/entry-list/entry-list.component.ts` (input `mutedCount`, passed through)
- Modify: `frontend/src/app/reader/list/list-header/list-header.component.{ts,html,scss}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`
- Test:
  - `reader-api.spec.ts`, `state/entries.store.spec.ts` and `query/query.spec.ts`
  - `list/list-header/list-header.component.spec.ts`
  - `muted/muted-layer.component.spec.ts` and `shell/muted-overlay.service.spec.ts`

**Interfaces:**
- The chip:
  - `ListHeaderComponent` gets `readonly mutedCount = input(0)` and a computed `showMutedChip`, which needs
    `offersMutedChip(selection)` and `mutedCount() > 0`.
  - It renders as `<a class="muted-chip count-pill" routerLink="/" [queryParams]="{ muted: 1 }" queryParamsHandling="merge">`
    beside the title count, with the text `reader.muted.chip`.
- The muted layer:
  - It loads `queryFromSelection(listSelection)` through `ReaderApi.mutedEntries`.
  - It renders a plain column of `<app-entry-row>`, with no magazine planner and no layout switch.
  - Each row has a reason line, `reader.muted.reasonWords` or `reader.muted.reasonAccount`.
  - A row opens the entry with `entryParam(id, title)`, merging the query params and keeping `muted=1`, so Back
    returns to the layer.
  - The heading is `reader.muted.title` with `{list: ListHeading.title()}`.
  - It ends with an `<a routerLink="/settings/muted-terms">` link, text `reader.muted.manage`.
  - With no rows, it shows `reader.muted.empty`.
- **Copy (pinned).** Each key gives en / de / fr / es:
  - `reader.muted.chip`: "{{count}} muted" / "Stummgeschaltet: {{count}}" / "Masqués : {{count}}" / "Silenciados:
    {{count}}".
  - `reader.muted.title`: "Muted in {{list}}" / "Stummgeschaltet in {{list}}" / "Masqués dans {{list}}" /
    "Silenciados en {{list}}".
  - `reader.muted.reasonWords`: "Muted for “{{term}}”" / "Stummgeschaltet wegen „{{term}}“" / "Masqué pour
    « {{term}} »" / "Silenciado por «{{term}}»".
  - `reader.muted.reasonAccount`: "Muted account {{term}}" / "Stummgeschalteter Account {{term}}" / "Compte masqué
    {{term}}" / "Cuenta silenciada {{term}}".
  - `reader.muted.manage`: "Manage muted terms" / "Stummgeschaltete Begriffe verwalten" / "Gérer les termes
    masqués" / "Gestionar términos silenciados".
  - `reader.muted.empty`: "Nothing is muted here any more." / "Hier ist nichts mehr stummgeschaltet." / "Plus rien
    n'est masqué ici." / "Aquí ya no hay nada silenciado."

- [ ] **Step 1: Write the failing specs.**
  - `list-header.component.spec.ts`:
    - `'shows the muted chip on a tag list with mutes'`: with `{kind: 'tag', id: 3, unread: false}` and
      `mutedCount: 2`, `.muted-chip` reads `2 muted`, and its `href` contains `muted=1`.
    - `'hides the chip at zero and on favorites'`.
  - `entries.store.spec.ts`: `mutedCount` takes the first page's value, and `loadMore` keeps it.
  - `query.spec.ts`:
    - `selectionFromParams` with `muted=1` gives `muted: true` and an unchanged selection.
    - `offersMutedChip` holds for the five kinds only.
  - `muted-layer.component.spec.ts`:
    - It requests `/api/entries` with `tag=3&muted=1` and `view=unread` when the list is unread-only.
    - It renders one `app-entry-row` per entry, with the reason text.
    - It renders no `app-magazine`.
    - The manage link points at `/settings/muted-terms`.
  - `muted-overlay.service.spec.ts`: `close()` drops `muted` and keeps `tag`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/reader/list/list-header src/app/reader/state/entries.store.spec.ts src/app/reader/query/query.spec.ts src/app/reader/muted src/app/reader/shell/muted-overlay.service.spec.ts src/app/reader/reader-api.spec.ts`.
  Expected: FAIL.
- [ ] **Step 3: Implement.** Use the `count-pill` look and tokens only (design-language §1, §7); no new hex or px.
  `app-entry-row` injects reader-shell context (`injectStory()`), so the layer lives inside the shell, never on a
  route of its own.
- [ ] **Step 4: Run** the specs again, then `docker compose exec -T frontend npx ng build`. It catches template
  errors that `npm run check` misses (memory). Expected: PASS, build OK.
- [ ] **Step 5: Commit** `feat(#2649): show what a list's mutes hide`

---

### Task 18: e2e smoke and the feature list

**Files:**
- Create: `frontend/e2e/muted-terms.spec.ts`
- Modify: `docs/features.md` ("Reading": one bullet on muted terms, with exemptions and the muted page)

**Interfaces:**
- Consumes: `signInAsAdmin`, `entryWire` (`frontend/e2e/support`).
- The spec owns its data, as `frontend/e2e/magazine-kicker-one-line.spec.ts` does:
  - It stubs `GET /api/entries`, matched on the pathname. Without `muted` it fulfils two entries with
    `mutedCount: 1`. With `muted=1` it fulfils one entry with `mutedBy`.
  - It stubs `/api/me/muted-terms`.
  - It leaves the account's real data untouched.

- [ ] **Step 1: Write the smoke.**
  - `'the chip opens the muted page and back returns to the list'`:
    - Sign in and open `/?view=all`.
    - Expect `getByRole('link', { name: '1 muted' })`, then click it.
    - Expect the heading `Muted in All items` and the reason `Muted for “(g+)”`.
    - `page.goBack()`; the two list rows are still visible.
  - `'settings adds a muted term'`: open `/settings/muted-terms`, type `(g+)`, press Mute, and expect the stubbed
    POST body `{kind: 'words', term: '(g+)'}` and the `Matching…` row.
- [ ] **Step 2: Run** `cd frontend && npm run e2e -- muted-terms.spec.ts`, from the checkout that runs the Docker
  stack (CLAUDE.md, #615). Expected: PASS. If it fails, fix it, whether or not the fault looks "pre-existing"
  (memory).
- [ ] **Step 3: Commit** `test(#2649): smoke the muted chip, page and settings` and `docs(#2649): list muted terms among
  the features`.

---

## Before the PR (once, after the final review and `/simplify`)

These start concurrently, but Jest never runs alongside the test legs:
- Backend: `composer cs`, `composer stan`, `composer md`, `composer tramp`, `php bin/phpunit`,
  `docker compose exec php composer test:parallel`, and `composer infection:diff`.
- PhpStorm lint on the changed PHP.
- Frontend: `docker compose exec -T frontend npm run check` and `npm run build`.
- The Task 3 migration check on both engines, if the migration changed since.
- Scan today's dev log: `ls -t backend/var/log/dev-*.log | head -1 | xargs tail -n 200 | jq .`.

## PR notes (copy into the PR body)

- The limit: 100 terms per user, and 100 characters per term.
- Not filtered: `SubscribedEntryCountRepository`, the restore's storage ceiling, because muted entries still take
  space. `TrendingEntryRepository` is shared clustering input.
- The deviations from the spec's file list, each with its reason: see the plan's "Decisions taken while planning".
