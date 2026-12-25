# Rules in the digest mail, one Email digest page — design (#3233)

## Intent

The digest mail covers saved searches and followed stories. Lars wants the posts his rules label in it too, and one
settings page to pick everything the mail includes. He asked for a good architecture without quick fixes, and allows a
large refactoring for it.

## Goals

- New, unread posts that a rule labelled can go into the digest mail; each rule has its own switch, off by default.
- One page, "Email digest", replaces Settings → Email and Settings → Saved searches.

## Non-goals

- Mute rules in the digest: they hide posts.
- A digest switch in the rule dialog or on the Rules page.
- A cadence or format of its own for rules.
- Carrying digest switches in backups: they leave out those of saved searches already.

## Approaches

- **Page.** One page with schedule, sources and test mail, versus "Email" and "Email digest" side by side. **Picked by
  Lars: one page**; everything on the Email page is about the digest.
- **Mail sections.** One per label, versus one per rule or a single "Rules" section. **Proposed: one per label.** Several
  rules often feed one label, and "+N more" needs a place to open: a label has a folder, a rule that labels has none.
- **Two rules that set the same label on one post.** Today only the first is stored as having set it. If that one is off in
  the digest and the other is on, the post is missing from the mail.
  - Accept it: no work, but the switch of the second rule is wrong without a sign.
  - **Proposed: a label remembers every rule that set it.** It fixes the switch and the count of the second rule on the
    Rules page, and removing a rule no longer has to match its posts again to hand their labels over. No stable release has
    rules yet, so changing the storage is cheap now and dear later.
  - One shared table of matches for all actions, mutes included: the same gain for mutes, but it rewrites how muting is
    stored, which has shipped, and this feature needs nothing from it.
- **How the digest gets its sources.** A third pair of finder and interface in `DigestComposer`, which knows each source by
  name today, versus **proposed: one source interface**, implemented by the module that owns each source.

## The page

Decided by Lars: the name, the three kinds of switches, each in its own section, collapsed by default, with a counter.

```
Email digest
  Send a digest email  [on]
  Frequency · Format · Send at · (Send on)

  > Saved searches      3 of 13
  > Followed stories    0 of 11
  > Rules               1 of 23

  Send a test email
```

My calls:

- It lives at `/settings/email-digest`, in the menu where Email was, with the envelope icon. `/settings/email` and
  `/settings/saved-searches` redirect to it, as links in mails already sent use the first.
- The counter reads "included of all". It changes as a switch flips and appears once the list has loaded.
- Sections start collapsed on every visit; the page does not remember open ones.
- The rules section lists and counts only rules that add a label. A row shows the term, then the kind and the label.
- An empty section says so when opened. With Trending switched off, the followed stories section is hidden, as the
  mail leaves them out.
- The sections show while mail works and the address is verified, also with the digest off, so a reader can pick first.
  Otherwise today's notices stand in their place.
- A switch flips at once; a failed save puts the server's value back, as the existing switches do.
- The "nothing is included" notice counts rules too and points to the sections above it, not to another page.
- The ⋯ menus in the sidebar keep their "Include in digest", and both places show the same state.

## The mail

My calls:

- Label sections come after the saved searches and followed stories, in the reader's own label order.
- A section holds the unread posts that included rules labelled, published since the last mail: the window saved
  searches use. So a new rule does not send its old matches.
- Newest first, at most 10, with the label's name as heading and "+N more" to the label's folder.
- A label set by hand does not bring a post into the mail. Muted posts stay out, and copies of an article count once.
- A post that also matches a saved search or story appears in both sections, as it does today.
- The intro line names rules, and the footer points to Settings → Email digest.

## Architecture

**A label remembers its rules**

- `entry_label` stays one row per label and post, so the lists, folders and counts that read it keep their shape. It says
  whether the reader set the label by hand instead of naming one rule.
- A new table, owned by the Label module, holds every rule that sets its label on a post.
- A label stays on a post while it was set by hand or at least one rule sets it. Removing or changing a rule takes away its
  own rows, then the labels nothing holds any more.
- A match is recorded beside a hand label too, whichever came first, and also when labels move between copies. So the post
  counts for the rule and can reach the mail; removing the rule leaves the hand label (call).
- Taking a label off clears the rules' rows on the post and on all its copies, and keeps it off. A copy the reader
  labelled by hand keeps its hand label, as today (call).
- On the Rules page a label rule now counts every post it matches that carries its label, also one that another rule or
  the reader labelled first.
- Handing posts over to another rule stays for mutes only, as `muted_entry` keeps naming one rule. An edited rule of either
  action still matches the posts it just gave up at once, so its labels do not vanish until the next background pass.
- The migration carries existing rule labels over (only development installs have any) and lets label rules match older
  posts again in the background, to find the matches not recorded so far. Until that ends they show "Matching".

**Each source owns its part of the digest**

- The digest owns one interface: given a reader and the time of the last mail, a source returns its sections, each with a
  heading, its newest posts, the full count and the link to the rest.
- Saved searches implement it in `Library/Search`, followed stories in `Curation/Trending`, labels in `Library/Label`. The
  sources are tagged services in a fixed order, as rule actions and feed parsers are found today.
- `DigestComposer` then only collects sections and turns posts into mail entries. It names no source, and the mail module
  no longer depends on Trending. The limit of 10 posts and the total live in one place, not in each finder.
- A section may also name a page for the whole mail. "Open in the reader" uses the first one a section in the mail names,
  else the start page. Only the sections of saved searches name one, so today's links stay and a mail with only labels
  opens the start page (call).
- This closes no module cycle: `Outbound/Mail` reaches none of the three modules.

**The rule and its switch**

- `rule.include_in_digest`, false by default. Editing a rule keeps it; for a mute rule it has no effect.
- `PATCH /api/me/rules/{id}` with `{"includeInDigest": true}` answers `204`, or `404` for a rule the reader does not own.
  `GET /api/me/rules` carries `includeInDigest`. Bearer auth and plain JSON, so a native iOS client can use both.
- Saved searches and stories keep their own endpoints. One endpoint for all digest switches would take them from the
  modules that own the rows.

**Frontend**

- A `RulesStore` holds the rules, their loading and the wait for matching, which live inside the Rules page component
  today. The Rules page and the digest page both read it, so they cannot disagree. It keeps the rules between visits, as
  the stores of saved searches and followed stories do.
- The digest page is composed of three parts: the schedule, one source section component used three times, and the test
  mail. The section knows only a title, rows and switches. `EmailSectionComponent` and `SavedSearchesSectionComponent` go.
- The switches use `PendingDigestChoices`, as in the two existing stores, and the sections `<app-disclosure>`.

**Texts and docs:** English, German, French and Spanish; `docs/features.md`, `docs/backup.md` and `docs/architecture.md`.

## Delivery

Two pull requests, each fit to ship.

1. **Refactoring.** Labels remember every rule, and the digest reads tagged sources. The mail and all pages stay as they
   are, except for the higher counts of label rules and their "Matching" until the pass after the update is done. The
   tests that pin the old rule of one rule per label change with it; all others prove the rest.
2. **Feature.** The switch on a rule, the label sections in the mail, `RulesStore` and the Email digest page.

## Left to the builder

- Names, file split and test layout.
- Query cost on MySQL and SQLite with a rule that labelled thousands of posts: the read starts from the label's posts, so
  it grows with the label and not only with the time since the last mail; with 5,000 posts it took 12 ms on MySQL and
  7 ms on SQLite, and starting from the date was slower on MySQL. The label counts, the labelled list and the clean-up
  must not get slower. The rules list counts matches for every rule; check what that adds to opening the digest page.
- Locking and order of writes when a rule, a hand label and an arriving post meet on one post.

## Framework check

**Installed:** using Symfony's tagged services with `#[AutowireIterator]` for the digest sources, Doctrine ORM and Migrations
for the tables, `#[MapRequestPayload]` for the PATCH body, Twig and Translation for the mail, Angular signals and router
redirects for the page. Schedule, mailer and rate limit of the digest stay as they are.
**Not installed:** `symfony/notifier` does not fit because the digest is one composed mail on a schedule, not a message per
event. `@ngrx/signals` does not fit because the app's stores are plain signal services and one more needs no library.
