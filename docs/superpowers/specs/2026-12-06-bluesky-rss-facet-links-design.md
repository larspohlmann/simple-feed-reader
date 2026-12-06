# Bluesky RSS posts: link hashtags and mentions (#2749)

## Intent

In the article view, a post from a Bluesky profile RSS feed shows its hashtags and @mentions as plain
text (entry 982315), while the same post from Mastodon's RSS, or from a connected Bluesky account, is
linked. Lars wants them linked.

## Goals, non-goals

- Goal: every RSS Bluesky post the AppView enrichment fills gets its link, mention and tag facets
  linked, on the text path and the embed path alike.
- Non-goal: a backfill of entries already stored (it would refetch every post from the AppView).
- Non-goal: Mastodon — its RSS and API bodies are already linked.
- Anti-goal: guessing tags and mentions from plain text; the facets are the source of truth.

## Approaches

- **A. Link from the facets during the AppView enrichment (picked).** `EntryEmbedWriter` builds the
  body with `BlueskyRichText` whenever any facet resolves to a link; same destinations as
  account-sourced posts (`bsky.app/hashtag/…`, bsky.app profile). Exact, one place.
- B. Regex-link tags and mentions in the frontend at render time. Covers old entries, but guesses
  (`#6` in "Adventskalender 2026 #6"), cannot resolve mention handles reliably, and puts the link rule
  in a second place.

## Design

- `EntryEmbedWriter::buildTextBody` uses the facet-linked HTML when any facet resolves to a link
  (`BlueskyRichText` gains a check for that, replacing or joining `linksAWebPage`), otherwise the RSS
  body as today.
- The embed path (`fill` → `sharedBody`) starts from that same body instead of the raw RSS HTML.
- A post that shares no web page still returns `FillOutcome::Unfilled` (share kind null), but its
  body is saved with the linked facets.
- Tests: text-only post with a tag and a mention, an embed post with tags, a post with no facets
  left unchanged.

## Left to the builder

Method names and how the "shares nothing but has facets" body write is placed in `fillFromText`.
