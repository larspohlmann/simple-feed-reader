# Rules in the digest mail, one Email digest page — design (#3233)

## Intent

The digest mail covers saved searches and followed stories. Lars wants the posts his rules label in it too, and one
settings page to pick everything the mail includes.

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
- **Two rules that set the same label on one post.** Only the first is stored as having set it, so the post is missing
  from the mail when that rule is off in the digest and the other is on. Accepting this, versus storing every match,
  which changes how rule labels are kept, moved and removed. **Proposed: accept it.**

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

## Shape

- **Data:** `rule.include_in_digest`, false by default; one migration that adds the column, for MySQL and SQLite.
  Editing a rule keeps the switch; for a mute rule it has no effect.
- **API:** `PATCH /api/me/rules/{id}` with `{"includeInDigest": true}` answers `204`, or `404` for a rule the reader does
  not own. `GET /api/me/rules` carries `includeInDigest`. Bearer auth and plain JSON, so a native iOS client can use both.
- **Mail:** the digest module owns an interface for labelled posts, as it does for its other two sources, and a
  repository implements it.
- **Frontend:** the sections use `<app-disclosure>`, the switches the shared toggle and `PendingDigestChoices`.
- **Texts:** English, German, French and Spanish. `docs/features.md` and `docs/backup.md` follow.

## Left to the builder

- Names, file split and test layout.
- Query cost on MySQL and SQLite with a rule that labelled thousands of posts: the read must stay bound to the time since
  the last mail. The rules list counts matches for every rule; check what that adds to opening this page.

## Framework check

**Installed:** using Doctrine ORM and Migrations for the flag and the read, `#[MapRequestPayload]` for the PATCH body, Twig
and Translation for the mail, Angular signals and router redirects for the page. Schedule, mailer and rate limit of the
digest stay as they are.
**Not installed:** nothing applies. The change adds a flag, a mail section and a merged settings page; no package would
simplify it.
