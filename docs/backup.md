# Account backup and restore

This page tells you what an account backup holds, what it does not hold, and
what a restore does to the account you are signed in to.

Read section 3 before you restore. A restore replaces the account. It does not
merge.

**Contents:**
[1 What a backup is](#1-what-a-backup-is) ·
[2 How to make a backup](#2-how-to-make-a-backup) ·
[3 What a restore does](#3-what-a-restore-does) ·
[4 When a restore fails](#4-when-a-restore-fails) ·
[5 What a backup carries](#5-what-a-backup-carries) ·
[6 What a backup does not carry](#6-what-a-backup-does-not-carry) ·
[7 Fields a restore must never write](#7-fields-a-restore-must-never-write) ·
[8 For developers: the format and its guards](#8-for-developers-the-format-and-its-guards)

---

## 1. What a backup is

A backup is one zip archive. The archive holds the reading data of one
account: the tags, the saved searches, the feeds, the subscriptions, the
articles, the read marks and the settings.

The archive holds one or more parts. Each part is a gzip-compressed NDJSON
document. Each line of a part is one JSON object. Each object has a `kind`
field that tells you what the line is: `header`, `account`, `tag`, `label`,
`savedSearch`, `feed`, `subscription`, `entry`, `entryState`, `entryShare` or
`footer`. One part carries the account, the tags, the labels, the saved
searches, the feeds and the subscriptions. The other parts carry the articles,
the read marks and the shares, split across as many parts as the account
needs.

A backup holds no database identifiers. A restore makes new identifiers.
Therefore you can restore a backup into a different account, and into a
different instance.

A backup holds no credentials. Section 6 and section 7 tell you what stays
behind, and why.

## 2. How to make a backup

1. Open **Settings**.
2. Go to **Import & export**.
3. Under **Account backup**, click **Download backup**.

The browser downloads a file with a name such as
`simplefeedreader-0_7_0-ada-at-example-20260823.zip`. The name holds the
application version, the account address and the export date.

A client can also request the file directly:

```
GET /api/account/backup
```

The request needs the account's bearer token. The response is a stream, so a
large account does not have to fit into memory.

Keep the file safe. The file holds everything you read and everything you
marked.

## 3. What a restore does

A restore is destructive. It runs in your browser, part by part, and sends one
request per part. The browser does these steps, in this order:

1. It opens the archive and checks it, without sending anything to the server:
   the foundation part is present, the entry parts are named in order with no
   gap, every part passes its checksum, and every part's header names the same
   backup and matches its own place in the sequence. The browser refuses the
   archive on the first check it fails.
2. It sends the foundation part to the server for a preview. The server
   refuses the part if the part is not a valid backup, or if the part is too
   large for the account. The application shows what a restore would delete
   and what the file holds.
3. You type `REPLACE` in the confirmation field and click **Replace this
   account**. The confirmation word is mandatory. The application starts no
   restore without it.
4. The browser sends the foundation part again, this time to start the
   restore. The server deletes the account's tags, saved searches,
   subscriptions, read marks, "For you" runs and "For you" settings, sets the
   scrape fallback preference back to off, and loads the foundation part.
   Your labels stay, but come off every article; the file puts back the labels
   it holds, in its order.
5. The browser sends each entry part in turn, one request at a time, and adds
   up what each request loaded. Section 4 tells you what happens when one of
   these requests fails.

To start a restore:

1. Open **Settings**.
2. Go to **Import & export**.
3. Under **Account backup**, choose the backup file.
4. Download the OPML safety net if you want a copy of the current
   subscriptions.
5. Type `REPLACE` in the confirmation field.
6. Click **Replace this account**.

You can use other pages while the restore runs. A small pill shows how far it
is, tells you how it ended, and takes you back to the backup page, which shows
the running restore instead of the file picker. Only one restore runs at a
time. Do not close or reload the tab: the browser holds the file, so the
restore ends with it, and the browser warns you first. Signing out also ends
the restore.

The account address of the backup does not have to agree with the address of
the account you are signed in to. You can restore your own file into a new
account on another instance.

An old backup file loses articles. The first refresh after a restore prunes the
articles that are older than the retention window.

A file with the old, single-file format (`.json.gz`) is not readable. Version 2
backups cannot be restored. Export the account again to get a file this
version can read.

## 4. When a restore fails

There are three failure groups. The difference between them is important,
because the three groups leave the account in different states.

**The browser refuses the archive. Nothing is sent, nothing is deleted.** The
check in step 1 of section 3 fails: a part is missing, the entry parts are not
in order, a part fails its checksum, or a part's header does not match its
place in the archive. The application shows a plain reason and sends no
request. Export the account again, or check that the file is a whole,
unmodified download.

**The server refuses the preview or the start. Nothing is deleted.** This is
the foundation part, checked before the account is touched. The server answers
with `invalid_backup` or with `backup_does_not_fit`. The first answer means
the part is not an acceptable backup: not gzip, not NDJSON, a missing line, a
line in the wrong order, a format version this instance cannot read, a
repeated tag name, or a reference to a row the same part never declares. The
second answer means the file holds more subscriptions than the account
allows, more lines of one kind than the format permits, or the file's own
totals already exceed the account's article ceiling. **A refused foundation
part costs the account nothing.** Correct the export and try again.

**A request fails after the account was replaced. The account holds part of
the file, or none of it yet.** Once the server accepts the start request, the
account's old data is gone before that same request returns.

If the start request itself fails, even after it has deleted the old data —
for example with `backup_load_failed`, because it could not load the
foundation it had just deleted for — the run stops with no **Continue**
button, because no entry part has loaded yet. Choose the file again and run
the whole restore again from the start.

If a later entry part fails, the browser first retries it, up to three times
with a growing wait, but only when the failure looks temporary: the network
dropped, or the server answered "too many requests" or "took too long". A
part the server refuses outright — `invalid_backup` (for example, a reference
to a feed the account does not subscribe to), `backup_does_not_fit` (the
account's article count would go past its ceiling), or `backup_load_failed`
(the database rejected a value, or the file refers to a row it never
declares) — is not retried, because sending the same bytes again would fail
the same way. Either way, once an entry part cannot be loaded, the run stops
and the application shows a **Continue** button. Continue resumes at the part
that failed, using the same open file, and does not resend the parts that
already loaded: entry parts are additive, so a resend of an already-loaded
part adds nothing a second time. If you reload the page before pressing
Continue, the application forgets where the run stopped; choose the file
again and run the whole restore again from the start. Loading the same parts
again is safe for the same reason: an entry or a read mark the account
already holds is never duplicated.

The restore is not one transaction. This is deliberate. If the load stops
partway through the entry parts, the account holds the parts that loaded
before the failure. The remedy is Continue, or a full re-run with the same
file.

## 5. What a backup carries

| Line | What the line holds |
|---|---|
| `header` | The format version, the export date, the address of the instance the file came from, and the account address the file came from. See the header field table below. |
| `account` | Your language (`locale`), the scrape fallback setting (`scrapeFallbackEnabled`), the magazine style (`magazineStyle`), the sidebar style (`sidebarStyle`, `boxed` or `airy`; a file without it, or with another value, restores `boxed`), the theme (`theme`, `graphite` or `classic`; a file without it, or with another value, restores `graphite`), which corner the floating buttons sit in on a touch screen (`handedness`, `right` or `left`; a file without it, or with another value, restores `right`), how wide an article runs (`readingWidth`, `standard`, `wide` or `full`; a file without it, or with another value, restores `standard`), whether sharing is switched on (`sharingEnabled`; a file without it keeps sharing on), the share targets you hid (`hiddenShareTargets`; an id that is malformed or repeated is dropped, and only the first 64 ids are kept), whether shared articles are remembered (`rememberShares`; a file without it keeps remembering), whether Trending is shown (`trendingEnabled`; a file without it shows Trending), whether marking read asks first (`confirmMarkRead`; a file without it asks), whether links in articles and comments can open in the reader (`articleLinkMenu`; a file without it keeps it off), which kinds of entry are hidden in lists (`hiddenTraits`, a list of names, `youtube_short` for YouTube Shorts; a file without it hides none, and a name the app does not know is dropped), the countries and languages the feed directory shows (`feedDirectoryScope`, an object of `countries` and `languages`; a file without it, or with only one of the two filled, restores no scope), the social networks whose feeds count in your saved searches (`savedSearchIncludedNetworks`; a network not listed is left out), the social networks you keep out of For you (`forYouExcludedNetworks`; a network not listed is included), the social networks you keep out of All items (`allItemsExcludedNetworks`; a network not listed is included, and a file without it excludes none), the social networks you keep out of Trending (`trendingExcludedNetworks`; likewise), and your rules (`rules`, each a `kind`, `words`, `account`, `title` or `category`, its `term` and its `action`, `mute` or `label`; a file without it restores none, a rule the app could not have saved is dropped, and only the first 100 are kept). A rule that adds a label also carries `label`, the label's name: a restore gives it to the label you have of that name, whatever its upper and lower case, and creates a label you lack at the end of your list. A rule for chosen feeds also carries `feeds`, the addresses of those feeds. A rule without `feeds` applies to all feeds; an empty list means that no chosen feed is left, so the rule does nothing until you choose feeds again. The list never names a connected account's private timeline, lists and custom feeds, and a restore drops an address whose subscription it does not bring back. An older file holds `mutedTerms` instead, the same items without `action` and `label`, and restores each one as a rule that mutes; a file with both uses `rules`. A version of the app from before `rules` ignores it and restores no rule. |
| `tag` | Each tag: `name`, `color`, `icon`, `position` and `parent` (the parent tag's name, or null for a root), and whether its feeds show in All items (`includeInAllItems`), in "For you" (`includeInForYou`), in saved searches (`includeInSavedSearches`) and in Trending (`includeInTrending`); a file without a switch keeps the tag's feeds in. Roots are written before their children. |
| `label` | Each label: `name`, `position` (its place under Labels), `favoritesPosition` and `keptPosition` (its place under Favorites and under Kept), `color` and `icon`. A restore keeps all three orders and gives each label its colour and icon again. A file without `favoritesPosition` and `keptPosition` puts each label under Favorites and Kept in the place it has under Labels. A file from before labels had a colour and icon has neither key, and restores the labels unstyled. It gives a line to the label you already have of that name, whatever its upper and lower case, and creates the labels you lack; a name listed twice keeps the places of the one that comes first under Labels. The labels you have that the file does not list come after, in alphabetical order, in all three. A `name` that is empty or longer than 60 characters refuses the file. A file without `label` lines keeps the labels you have and lists them alphabetically in all three. |
| `savedSearch` | Each saved search: `term`, `wholeWord`, `phrase` and `position`. |
| `feed` | Each feed you subscribe to: `url`, `siteUrl`, `title`, `description`, `faviconUrl`, `imageUrl`, `sourceFormat` and `language`, the language its articles are in (`de`, `en`, `fr` or `es`, guessed or set by a subscriber; a file without it, with another value, or on a Saved from … or social feed restores none, and the first refresh guesses it again). A feed this instance already has keeps its own language. Your Saved from … feeds are included and come back as your own. |
| `subscription` | Each subscription, with the address of its feed: `customTitle`, `position`, `markedReadUntil`, `createdAt` (the date the subscription started), whether its articles show in All items (`includeInAllItems`), in "For you" (`includeInForYou`), in saved searches (`includeInSavedSearches`) and in Trending (`includeInTrending`), and the tags on the subscription with their order. |
| `entry` | Each article, with the address of the feed it came from: `guid`, `guidHash`, `url`, `title`, `titleDerived` (the title was taken from the text, the feed gave none), `author`, the author's profile and picture (`authorUrl`, `authorAvatarUrl`; a restore drops one that is not an http(s) address or is longer than 2048 characters), `summary`, `contentHtml`, the language a social post or its saved copy is in (`language`, `de`, `en`, `fr` or `es`; every other article stores none, and a file without it, or with another value, restores none), the image (`imageUrl`, `imageWidth`, `imageHeight`, and its renditions at other widths, `imageRenditions`), its embedded media and attachments (`media`, `attachments`), its podcast chapters (`chapters`: each with `startSeconds` and `title`) and the address of a chapters file still to fetch (`chaptersUrl`), the preview cards of the links a post shares, in order (`linkCards`: each with `url`, `title`, `description`, `imageUrl` and `siteName`), its origin when it is an article saved from a feed you left (`origin`: `title`, `faviconUrl`), `publishedAt`, `createdAt` (the date this instance first saw the article), `effectiveDate`, its discussion (`discussionUrl`, `commentsFeedUrl`, `commentsLoad`), and what it shares (`shareKind`, `link`, `media` or `quote`, and `shareUrl`, its target; for a quote the post it quotes as one `quote` object: `url`, `authorName`, `authorHandle`, `authorAvatarUrl`, `postedAt`, `text`, `media`, `nestedQuote`, the post that one quotes in turn, with its `url` and `handle`, and `linkCard`, the quoted post's link card with the same fields as a `linkCards` entry (a restore drops a card no card may hold, and keeps the quote); a restore drops a quote whose address is not an http(s) address or is longer than 2048 characters, and a quote share left without one comes back as a `link`). It also carries the categories the feed declared on the article (`categories`, each a `label` and a `scheme`; a file without it restores none). A restore writes them only for articles it creates, trims and de-duplicates them like a feed refresh does, and keeps the first 30. |
| `entryState` | Each article mark: `isHidden`, `isViewed`, `hiddenAt`, `viewedAt` and a `marks` object of `favoritedAt`, `keptAt` and `likedAt` (a favourite, kept or liked article is the one with a date), and the labels you added to the article by hand (`datedLabels`), each with its `name` and `labeledAt`, the date you added it. A label that a rule added is not in the file, because a restore matches every rule again. An article that you labelled but never marked has a line too, which says whether it is read. Each mark names its article by feed and by article identifier. A restore gives a name to the label you already have of that name, whatever its upper and lower case, creates the labels you lack, and drops a name that is empty or longer than 60 characters; a label the restore creates here, one no `label` line lists, goes to the end of your list; a file without `datedLabels` or the older `labels` restores the marks with no labels, and a file without `marks` or without a date in it restores no such mark. An older file holds `likedAt` and, from before the dates, `isFavorite` and `isKept` flags flat on the line, and still reads: a `true` flag restores the article favourited or kept at its own date, a date in the file wins over a flag, a flag that is not a boolean refuses the file, and a file now writes neither flag. A file from before label dates lists only the label names, in `labels`: such a label, or one whose `labeledAt` is null or missing, takes the later of the favourite and kept dates, the one of them that is set, or the article's own date when neither is. A backup written by this version loses its likes, favourites and kept marks when an older version restores it, because that version reads them only flat on the line, and the favourites and kept marks only as flags. A version from before label dates restores no labels on articles from it, because it reads only `labels`. |
| `entryShare` | Each article you shared to a social network: `sharedAt`, when you last shared it. Each share names its article by feed and by article identifier, like a mark. A file without these lines restores no shares, and a share you already hold keeps its own date. |
| `footer` | The number of lines of each kind, counting the lines of that part only. The restore uses these numbers to show you what the part holds. |

Every part carries its own `header` line. The header holds these fields in
addition to the format version and the export date:

| Field | Where it appears | Meaning |
|---|---|---|
| `backupId` | Every part | A random identifier. Every part of the same export carries the same one. It is how the browser confirms that every part belongs to this archive before the restore begins; the server does not read it. |
| `part` | Every part | `0` for the foundation part, `1` and up for each entry part, in the order the parts load. |
| `parts` | The foundation part only | The total number of parts in the archive, foundation included. |
| `totals` | The foundation part only | The number of articles and the number of article marks across the whole export. |

## 6. What a backup does not carry

### 6.1 Data that belongs to the instance, not to your account

These rows are the same for every account on the instance. An operator sets
them, or the instance makes them. A backup carries none of them, and a restore
writes none of them.

| Data | Why the file leaves it out |
|---|---|
| `InstanceSetting` | Instance-wide configuration. It is the same for every account on the instance. |
| `ProxyServerSettings` | The network egress configuration of the instance. An operator sets it. |
| `MailServerSettings` | The instance's outgoing-mail transport and identity. An operator sets it. |
| `GrafanaSettings` | The instance's Grafana/Loki wiring. An operator sets it. |
| `RetentionSetting` | How many days refresh keeps feed entries and social posts. An operator sets it. |
| `CatalogCategory` | The shared discovery catalog. Each instance holds its own copy. |
| `CatalogFeed` | The shared discovery catalog. Each instance holds its own copy. |
| `WorkerHeartbeat` | The liveness record of the processes that drive "For you" runs: the worker, a drainer and the cron sweep. It is a machine record, not your data. |
| `MailSendFailure` | The record of automated e-mails the instance failed to send. It is a machine record, not your data. |
| `PlannedTaskRun` | When each planned task last ran, kept up, missed or failed. It is a machine record, not your data. |
| `ShareEnrichment` | The queue of entries whose embed or link cards are still to come. It is a machine record, not your data. |
| `EntryTranscript` | An episode's transcript, fetched from the URL its feed declares. A restored episode has no transcript, since a backup carries no transcript declaration. |
| `CanonicalItem` | The one row every feed's copy of a social post shares, with the post's score and counts. A restore, like ingest, finds or creates it again for each copy it writes, so restored copies of one post still show as one. |
| `LemmyPost` | A Lemmy post's community label, derived from its instance and re-read while its feed lists the post. A restored older post shows no community. |
| `TrendingSnapshot` | When a Trending window was last grouped and what the grouping cost. The next rebuild writes it again. |
| `TrendingStory` | A Trending story and when its members joined. The next rebuild groups the restored entries again. |
| `TrendingStoryEntry` | Which entries belong to a Trending story. The next rebuild groups the restored entries again. |
| `TrendingStoryPlacement` | Which story each Trending window shows an entry in. The next rebuild places the restored entries again. |
| `TrendingEntryAnalysis` | Each entry's headline analysis, shared by every reader's Trending build. The next build analyses the restored entries again. |
| `Category` | A category a feed declared, one row for every account that sees it. Each entry line carries the category's label and scheme, and a restore finds the stored category or creates it from them. |
| `SharedLink` | A linked article, stored once for every post that shares it. Each card in an entry line carries the article's preview, and a restore finds the stored article or creates it from that preview. |
| `SharedLinkResolution` | Where a short link lands. A restore queues every short link it creates, and the worker follows it again. |

### 6.2 Account data that the file drops in full

These rows belong to your account. A backup drops each of them completely.

| Data | Why the file leaves it out |
|---|---|
| `AiProviderSettings` | Your AI providers and models: the address, the API key and the model's settings. A backup is a file you handle, store and send. A key must not travel in such a file. They stay in the account, and a restore does not touch them. |
| `SocialAccount` | Your connected Bluesky and Mastodon accounts and their credentials. A backup is a file that leaves the server, and a credential is bound to this instance's key. A restore does not touch your connected accounts; reconnect them there. |
| `SocialFeed` | Which of your feeds are the private timeline, lists and custom feeds of a connected Bluesky or Mastodon account. They belong to that account, which the file leaves out, so the export also leaves out their feeds, subscriptions and posts. Your Saved from … feeds are not among them: they are yours and travel in the file. After a restore, reconnect the account and add them again in the import picker. |
| `SocialLike` | Your likes of Bluesky and Mastodon posts, given through a connected account. They belong to that account, which the file leaves out. The likes themselves stay on the networks. |
| `DiscussionVote` | Your votes on Lemmy posts, cast through a connected account. They belong to that account, which the file leaves out. The votes themselves stay on Lemmy. |
| `SocialNotification` | The notifications of a connected account: likes, reposts, replies, mentions, quotes, follows and ended polls (#2240). They belong to that account, which the file leaves out. The network keeps them, and the next poll refills them. |
| `SocialNotificationPoll` | When a connected account's notifications were last checked (#2240). It is that account's own telemetry, and the file leaves the account out. |
| `KnownSocialCollection` | The lists and custom feeds the hourly sync has seen for a connected account, which it uses to tell a feed you dropped from a new one. They belong to that account, which the file leaves out. A restore clears them, so that the sync adds the account's lists and feeds back (see below). |
| `PrivateFeedSyncChange` | The recent automatic changes the hourly sync made to a connected account's lists and feeds. They are that account's own log, and the file leaves the account out. A restore clears the log. |
| `SubscriptionDay` | The daily counts of new and read articles for each of your subscriptions. They are statistics derived from your articles, so the file leaves them out. After a restore the next maintenance run rebuilds the last 30 days as far as the articles you still have reach. |
| `UserIdentity` | Your links to Google and Apple sign-in. A restore writes what the file says, and the file comes from you. See section 7. |
| `ActionToken` | Short-lived tokens for address verification and password reset. Each token lives for minutes and works once. |
| `RecommendationSettings` | Your "For you" settings: the guidance prompt, the learned profile, the caps and limits, and the batch size. They are quick to set again after a restore, and not worth carrying in a file you handle and send. |
| `StorySettings` | Which AI model writes your Trending story text, and whether stories get their own titles. The model is one the file leaves out, and the switch is quick to set again after a restore. |
| `SummarySettings` | Whether articles get AI summaries, and which AI model writes them. The model is one the file leaves out, and the switch is quick to set again after a restore. |
| `ArticleSummary` | The AI summaries you had written for articles and for pages opened in the link reader. It is regenerable AI output, so the file leaves it out. Summarise again after a restore. |
| `OpenedPage` | The web pages you opened by their address: the address, the title and when the server last loaded it. A row goes 30 days after that, a reopen out of the browser's cache does not count, and it only holds the page's summary, which the file leaves out too. Your AI call log keeps its own copy of the title, text and summary until newer runs push it out; the file does not carry that log either. An address can carry a private token, and a backup is a file you handle and send. Open the page again after a restore. |
| `EpubExport` | Your EPUB exports: the books you queued or built. A book is made from your articles and can be exported again after a restore. |
| `EpubExportArticle` | The articles picked for an export that is not finished yet. They have no meaning without the export, and a book can be exported again. |
| `StoryAiRun` | The calls and costs of the AI tasks that write your Trending stories. It is history, and has no meaning once the restore replaces the stories. |
| `SummaryRun` | The calls and costs of the AI summaries you asked for. It is history, and has no meaning once the restore replaces the articles. |
| `DigestSettings` | Your email digest settings: on or off, how often, the format, where its images come from, the address linked images load from, the hour and the weekday, and when the last digest went out. The backup format does not carry them yet. A restored "last sent" date would only delay the next send. |
| `RecommendationRun` | The history of your "For you" runs. Run the engine again to get new results. The history is large, and it points at articles the restore has replaced. |
| `ProfileRun` | The history of your interest-profile generations. Run it again to get a new profile. It has no meaning without the entries it was built from, which the restore replaces. |
| `YourStreamSettings` | Whether "Your stream" is on, and how selective it is. They are quick to set again after a restore, as with your "For you" settings. |
| `YourStreamWord` | The words "Your stream" matches articles on. They are derived from the articles you favourite, keep, like or share and from your saved searches, so the file leaves them out, and the next hourly check rebuilds them from what you restored. |
| `YourStreamState` | How far "Your stream" has matched articles, and what its words were last built from. It is derived, and a restore leaves it out: the first check after a restore starts its mark at the newest article, so restored articles are not matched back. |
| `YourStreamEntry` | The articles "Your stream" matched for you. It is derived, and it points at articles the restore replaces. The stream starts empty and fills with articles that arrive after the restore. |
| `RecommendationRunLog` | The diagnostic log of one run. It has no meaning without the run, and the run is not restored. |
| `RecommendationItem` | The picks of one run. They have no meaning without the run, and the run is not restored. |
| `UserPasskey` | Your passkeys. A passkey is tied to one device and to this instance's identity. A credential restored onto another account, or onto another device, could never sign you in. Carrying credential ids and keys in the file would only make a stolen backup more dangerous. |
| `SavedSearchEntry` | Which articles match one of your saved searches. A derived row: the sweep that matches searches against articles rebuilds it, so a restore leaves it to be rebuilt rather than carrying it. |
| `TrendingStoryFollow` | The Trending stories you follow. A story's id does not survive a restore, which groups Trending again from the restored articles, so the file leaves your follows out and you follow a story again after a restore. |
| `TrendingStoryHide` | The Trending stories you hid. A story's id does not survive a restore, which groups Trending again from the restored articles, so the file leaves your hides out and a story you hid may show again after a restore. |
| `MutedEntry` | Which articles a rule hides. A derived row: a restore matches every restored rule again, so it carries none. |
| `EntryLabelRule` | Which rules set a label on an article. A derived row: a restore matches every restored rule again, so it carries none. |
| `EntryLabelRemoval` | The labels you took off an article. A restore does not know them, so a rule can set such a label again. |
| `UserChange` | A per-reader log of recent changes, which the caches read to stay fresh (#2808). The caches rebuild from scratch, so a restore never needs it. |

Your "For you" **settings** and **results** are both dropped. A restore leaves
the settings at their defaults; set them again once, and run the engine.

A restore also removes the subscriptions to a connected account's private lists
and custom feeds. It also clears what the hourly sync remembers about that account
and its log of recent changes, but it keeps the time of the account's last complete
check. The next complete check therefore adds back every list and custom feed the
account has on the network, and logs each one. A list or feed you had dropped before
the backup comes back too, because the file does not record that you dropped it.
Untick it again. An account whose sync has never completed a check gets its first
check as usual: that check adds nothing, so add those lists and feeds in the import
picker.

### 6.3 Fields the file drops

**On the account.**

| Field | Why the file leaves it out |
|---|---|
| `status` | The state of the account: waiting for approval, active, or blocked. The sign-up flow and the administrator decide it. You restore into an account that is already active. |
| `createdAt` | The date this instance opened the account. A restore fills an account that already exists. It does not make one. Therefore the age of the account is not the file's to set. |
| `approvedAt` | The date an administrator approved the account on this instance. It is a decision of the instance, not your reading data. |
| `lastLoginAt` | The date of your last sign-in. The next sign-in writes it again, so a restored value is old before you see it. |
| `emailVerifiedAt` | The date this instance proved you control your address. Written by the verify-email and sign-in-with-provider flows, never by you. A restore runs against an account this instance already verified or did not. |
| `accountLimits.trialEndsAt` | The end of the trial period this instance gave the account. The instance decides its own terms. |
| `accountLimits.maxSubscriptions` | The subscription limit an administrator gave the account. If the file carried it, you could write your own limit. |
| `activeAiProviderSettings` | The pointer to the AI model in use. It points at data that section 6.2 drops in full. |
| `recommendationSettings` | The pointer to your "For you" settings row. It points at data that section 6.2 drops in full. |
| `passkeyOfferAnsweredAt` | Whether you have already been offered a passkey. It records that the app showed you the offer, not a setting you chose. A restore into a fresh account should let that account see the offer. |

**On each row you own.** The reading settings, the sharing settings, the digest settings, each tag, each subscription, each
article mark, each label, each included social network, each social network kept out of For you and each rule all hold one pointer to their owner.

| Field | Why the file leaves it out |
|---|---|
| `user` | The pointer to the account that owns the row. A restore writes into the account you are signed in to, so no line names an owner. It could not: an owner read from the file would be an owner you chose for yourself. |
| `includeInDigest` | Whether a saved search feeds the email digest. The backup format does not carry it yet. |
| `matchedUpToEntryId` | The membership sweep's high-water mark for a saved search: the id of the last article checked against its terms. A restored search starts at 0 and is checked against every article again. |
| `slug` | The web address of a saved search: its id, then a short form of its search term. A restore gives the search a new id, so a carried-over slug would be stale; the restore pass regenerates it with `SavedSearchSlug`, as `SavedSearchEditor` does for a new search, once the flush that assigns the id has run. |

**On a rule.**

| Field | Why the file leaves it out |
|---|---|
| `normalizedTerm` | Derived from term on restore. |
| `createdAt` | The restore's own time. |
| `matchedUpToEntryId` | Backfill bookkeeping; a restored rule is matched again. |
| `backfillCeilingEntryId` | Backfill bookkeeping; a restored rule is matched again. |
| `actionTargetId` | The id of the label the rule adds. The file names the label instead. |
| `includeInDigest` | Whether the posts of a rule feed the email digest. The backup format does not carry it yet. |

**On a label of an article.**

| Field | Why the file leaves it out |
|---|---|
| `byHand` | Whether you set the label by hand. The file holds only labels you set by hand, so a restore knows it. |

**On a feed.**

| Field | Why the file leaves it out |
|---|---|
| `status` | The live fetch state of the feed on this instance. A restored feed starts clean. |
| `etag` | The HTTP validator for the last feed body this instance fetched. The new instance has no such body. If it kept the old validator, the first refresh would get "not modified" for a feed it has never read. |
| `lastModified` | The second half of the same pair of conditional-request values as `etag`. It is left out for the same reason. |
| `imageCheckedAt` | When this instance last asked a Bluesky profile for its picture. Left unset, the new instance asks at once. |
| `network` | Which social network the feed belongs to. It follows from the feed's address and format, and the new instance works it out again when it saves the restored feed. |
| `traits.platform` | Which publishing platform the feed runs on. The feed's own `<generator>` names it on every fetch, so the new instance learns it again on the first refresh. |
| `fetchSchedule.lastFetchedAt` | Fetch bookkeeping of the instance. A restored feed has never been fetched by the new instance. |
| `fetchSchedule.lastSuccessfulFetchAt` | The same bookkeeping. If it were carried, the new instance would report the feed as healthy before it had reached the feed once. |
| `fetchSchedule.lastNewEntryAt` | The same bookkeeping: when the instance last saw new entries. A restored feed has seen none yet, so it stays empty. |
| `fetchSchedule.nextFetchAt` | The date the scheduler must fetch the feed again. It stays empty, so a restored feed is due immediately. That is what you want after a restore. |
| `fetchSchedule.fetchIntervalMinutes` | The interval between two fetches. A restored feed gets a new schedule and is refreshed immediately, as an OPML import is. |
| `fetchSchedule.consecutiveFailures` | The count of failures in sequence against one network. If it were carried, the new instance would apply the backoff of another host to a feed it has never tried. |
| `fetchSchedule.lastErrorMessage` | The message behind that count of failures. It has no meaning when the count itself is not carried. |

**On a tag reference in a subscription.**

| Field | Why the file leaves it out |
|---|---|
| `subscription` | The pointer from a tag reference back to its subscription. Each `subscription` line holds its own tag references, so a reference never has to name the subscription above it. |

**On an article.**

| Field | Why the file leaves it out |
|---|---|
| `location.urlHash` | A value the application calculates from the article address, which the file already carries. The restore calculates it again for each article. Therefore it is never old, and the format never has to drop it later. |
| `location.traits.bits` | The traits the application reads from the article address, for example that it is a YouTube Short. The file already carries the address, and the restore calculates the traits again for each article. |
| `location.articleHash` | The article an entry is about: an outlet article's own address, or for a post, where its first link card lands. The restore calculates it again from the restored articles and their cards. |
| `image.urlHash` | A value the application calculates from the image address, which the file already carries. The restore calculates it again for each article, so it is never old. |
| `image.checkedAt` | The time at which this instance judged the image. A restored image was not judged here, so the field stays empty. An empty field does not put the image into the check queue. |
| `image.verifyAttempts` | The queue marker and failure count of this instance's check. A restored image is not put into the queue. The instance shows it as the old instance did. |
| `discussion.commentCount` | A Lemmy post's comment count, rewritten on every fetch while its feed still lists the post; a restored one would be stale before the reader saw it. |
| `discussion.homeUrl` | A Lemmy post's address on the instance of the account that fetched it; the next timeline refresh writes it again. |
| `discussion.selfReplyCount` | How many replies the author continued the post with. Those replies are continuation entries, which stay out of the file, so a restored article shows its root post alone. |
| `canonicalItem` | The shared row of a social post's copies, which the file does not carry. A restore links each restored copy to it again. |
| `parent` | The entry a self-thread continuation hangs from. A continuation stays out of the file; a restored article shows its root post alone. |

## 7. Fields a restore must never write

The fields in the table below are a security boundary. They are not a product
decision. No backup carries them, and no restore writes them.

A restore writes what the file says. The file comes from you. You can open the
file, edit one line and upload it again. Therefore each of these fields must
stay outside the format.

| Field | What a restorable field would permit |
|---|---|
| `roles` | Any account holder could edit one line, write the administrator role into the file, restore the file, and become an administrator. |
| `email` | An account holder could move the account to an address that they do not control, or to the address of another person. |
| `passwordHash` | Credential material. It must never travel in a file that a user handles. |
| `passwordChangedAt` | This value is the token revocation control. The application refuses each sign-in token that is older than this date, and that is how a password reset kills the tokens an attacker already holds. If a user could write this date from a file, the user could undo a revocation and make a dead token live again. |

The same rule applies to your Google and Apple sign-in links (`UserIdentity` in
section 6.2). If a restore wrote them, a user could attach the identity of
another person to their own account.

Your sign-in, your password, your roles and your AI providers and models stay in the
account through a restore. The restore does not delete them, and it does not
change them.

## 8. For developers: the format and its guards

### 8.1 The container

The download is a zip archive, built with the **store** method: no member is
compressed by the zip layer itself. Each member is already a gzip-compressed
NDJSON document, so the client posts a member's bytes to the restore
endpoints exactly as they sit in the archive.

Members:

- `000-foundation.ndjson.gz` — the account, the tags, the saved searches, the
  feeds and the subscriptions. Written **last** by the exporter, because the
  exporter streams the entry parts first and only then knows the total part
  count and the entry totals that the foundation's header carries (section 5).
- `001-entries.ndjson.gz` … `NNN-entries.ndjson.gz` — the articles and their
  marks, in export order. Written first. The zip's own member order carries
  no meaning; a reader finds the foundation by name, not by position.

Two budgets bound a part, on the write side:

- An entry part closes once it holds 2,000 `entry` lines, or 8 MiB of
  inflated line bytes, whichever comes first.
- `POST /api/account/restore/entries` (section 8.2) enforces its own,
  looser ceiling on the read side, independent of how the part was written:
  at most 5,000 `entry` lines and 64 MiB of inflated bytes per part
  (`BackupReader::MAX_ENTRIES_PER_PART`, `BackupReader::MAX_INFLATED_BYTES`).
  A part that fails this ceiling is refused before any row is written.

### 8.2 The endpoints

All four routes sit under `/api/account`, take the account's bearer token, and
answer JSON, with `application/problem+json` on failure.

| Route | Body | What it does |
|---|---|---|
| `GET /backup` | — | Streams the zip archive. |
| `POST /restore/preview` | The foundation part | Validates the part and checks it fits the account. Deletes nothing. Returns the file's provenance and what a restore would load and delete. |
| `POST /restore/start?confirm=REPLACE` | The foundation part | Validates and fit-checks the part again, wipes the account, and loads the foundation. |
| `POST /restore/entries` | One entry part | Loads the part additively. No confirmation phrase. |

There is no restore session on the server and no finish call: each request
carries everything the server needs, and the server keeps nothing between
requests.

`POST /restore/entries` runs two passes over its part, and every rule below is
a guard test:

- **Inspect, writing nothing:** the part's grammar and footer must check out;
  its header must name a part number of 1 or higher (a part 0 is refused);
  every `feedUrl` it names must be a feed the account subscribes to, checked
  against the database; and the account's current entry count across its
  subscribed feeds, plus the entries this part would add (an entry the feed
  already holds does not count), must not pass 500,000.
- **Load:** an entry whose `(feed, guidHash)` already exists is skipped —
  this is what makes a retried part safe, and it also covers the refresh
  worker fetching the same feed while the restore is still running. A feed
  another account also subscribes to, with new entries switched off for this
  one, gets none of the part's entries. An article mark attaches to its
  article whether this request created the article or found it already
  there; if the account already holds a mark for that article, the file's
  mark is dropped and the existing one is left as is — a retried part, or a
  mark you set while the restore was running, is never overwritten. Every
  article this request creates reaches the search index before the request
  ends.

### 8.3 The guard tests

Read these before you change a backed-up entity or the restore endpoints.

- `backend/tests/Service/Operations/Backup/Support/BackupSchemaCoverageTest.php` reads the ORM
  mapping and demands a decision for each persisted field of each backed-up
  entity. A new column on a backed-up table makes this test red. The test also
  asserts that this page names each dropped entity and each dropped field, so
  the dropped-field tables above (6.2, 6.3, 7) cannot fall behind the code. It
  also proves that a fully populated account never exports a backed-up field
  as null, so a field cannot pass this test merely because its test fixture
  left it empty.
- `backend/tests/Service/Operations/Backup/AccountRestorerTest.php::testEveryBackedUpFieldSurvivesTheRestoreRoundTrip`
  guards the other direction. It exports a fully populated account to parts,
  restores the foundation part with `AccountRestorer::start`, restores each
  entry part with `EntryPartRestorer::load`, and then compares source and
  target row by row. `BackupSchemaCoverageTest` proves that the exporter
  writes each backed-up field; it does not prove that a restore reads that
  field back. A field can pass the write-direction test and still get lost:
  the exporter writes it, but no Line DTO reads it back on restore. This test
  closes that gap. Both tests read the same field list, from
  `backend/tests/Support/BackupFieldDeclarations.php`. A field added to that
  list gets both tests for free.
- `backend/tests/Service/Operations/Backup/AccountBackupExporterTest.php` guards what the
  exporter writes.
- `backend/tests/Service/Operations/Backup/GoldenBackupRestoreTest.php` restores two
  frozen fixture directories on each run, `backend/tests/Fixtures/backup/current/`
  and `backend/tests/Fixtures/backup/oldest-supported/`, each holding a
  `000-foundation.ndjson` and a `001-entries.ndjson`. They guard what the
  reader still accepts. `oldest-supported/` is frozen the moment it is
  created; only `current/` moves when the format changes, and an additive
  field adds nothing to either fixture.
- `backend/tests/Service/Operations/Backup/EntryPartRestorerTest.php` guards the rules in
  section 8.2 directly, including
  `testARetriedPartCreatesNothingAndFailsNothing` (a resent part is a no-op)
  and `testAnExistingStateRowIsLeftUntouched` (a mark set during the restore
  always wins over the file).

Section 5 is different: no test couples it to the code. A field that stays
`BACKED_UP` never has to change section 5, so nothing forces a red test when a
new carried field is missing its row there. Keep it accurate by hand when you
add a row under "Where a new decision goes" below.

**The rule for an additive field.** When you add a field to the format, add
nothing to the golden corpus in `backend/tests/Fixtures/backup/`. The
`oldest-supported/` directory does not hold the new field already, and that
absence is the test: it proves that an older backup still restores. Add a
third directory only when support for something is dropped for the first
time.

**Where a new decision goes.** Put a new field in one of these lists in
`BackupSchemaCoverageTest`:

| List | Meaning |
|---|---|
| `BACKED_UP` | The file carries the field. Add the row to section 5 of this page. |
| `NOT_BACKED_UP` | The file drops the field. Add a row to section 6.3 with a reason a reader understands. |
| `NEVER_BACKED_UP` | A security boundary. Add a row to section 7. Moving a field out of this list is never the answer to a red test. |
| `ACCOUNT_SCOPED_WHOLLY_DROPPED` | A whole entity that belongs to the account and is dropped. Add a row to section 6.2. |
| `INSTANCE_SCOPED` | A whole entity that belongs to the instance. Add a row to section 6.1. |
