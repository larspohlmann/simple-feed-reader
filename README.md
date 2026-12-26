# simple-feed-reader

[![CI](https://github.com/larspohlmann/simple-feed-reader/actions/workflows/ci.yml/badge.svg?branch=develop)](https://github.com/larspohlmann/simple-feed-reader/actions/workflows/ci.yml)

A web-based RSS/Atom feed reader you run yourself — for you alone or for
several users. Free and open source (MIT).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/magazine-dark.webp">
  <img src="docs/screenshots/magazine-light.webp" alt="The magazine layout: one reading column of varied cards, with the sidebar of feeds, tags and saved searches">
</picture>

Three ways to read: the airy magazine, the two-pane view with the article
beside the list, and the compact list.

<p>
  <img src="docs/screenshots/magazine-airy-dark.webp" alt="The airy magazine style, dark theme" width="32%">
  <img src="docs/screenshots/pane-light.webp" alt="Two-pane view with the reader pane" width="32%">
  <img src="docs/screenshots/list-light.webp" alt="The compact list" width="32%">
</p>

Two themes, each in light and dark: Graphite, and Classic with ivory paper and
serif type.

<p>
  <img src="docs/screenshots/magazine-classic-light.webp" alt="The magazine in the Classic theme" width="74%">
  <img src="docs/screenshots/mobile-magazine-classic-dark.webp" alt="The Classic theme on a phone, dark" width="24%">
</p>

The same reader on a phone: the magazine, an article, the sidebar drawer, and
"For you".

<p>
  <img src="docs/screenshots/mobile-magazine-light.webp" alt="The magazine on a phone" width="24%">
  <img src="docs/screenshots/mobile-reader-dark.webp" alt="Reader view on a phone, dark theme" width="24%">
  <img src="docs/screenshots/mobile-sidebar-light.webp" alt="The sidebar drawer on a phone" width="24%">
  <img src="docs/screenshots/mobile-for-you-light.webp" alt="For you on a phone" width="24%">
</p>

An AI model of your choice ranks your unread articles into "For you"; without
any AI, Your stream picks new articles that match what you favorite, keep and
share. A curated catalog gets a new account started.

<p>
  <img src="docs/screenshots/for-you-light.webp" alt="The For you recommendations" width="49%">
  <img src="docs/screenshots/your-stream-light.webp" alt="Your stream" width="49%">
</p>

<p>
  <img src="docs/screenshots/favorites-labels-light.webp" alt="Favorites narrowed to one label, with the label folders in the sidebar" width="49%">
  <img src="docs/screenshots/onboarding-light.webp" alt="Guided feed discovery from the curated catalog" width="49%">
</p>

Podcasts, SoundCloud feeds and Mixcloud shows play in a playlist, seekable like
any episode: episode artwork, previous and next, and a panel to reorder the
queue. A podcast can also be added by pasting its share link from Apple
Podcasts.

<p>
  <img src="docs/screenshots/mobile-podcast-player-light.webp" alt="The full-size audio player on a phone" width="24%">
  <img src="docs/screenshots/mobile-podcast-playlist-light.webp" alt="The audio playlist panel on a phone, above the player bar" width="24%">
</p>

Connect a Bluesky, Mastodon or Lemmy account and its home timeline, lists,
custom feeds, follows and communities arrive as feeds; a post shows what it
embeds, and its likes and replies stay in the reader.

<p>
  <img src="docs/screenshots/bluesky-light.webp" alt="The Bluesky section: home timeline, a custom feed and followed accounts, with posts in the magazine" width="74%">
  <img src="docs/screenshots/mobile-bluesky-post-dark.webp" alt="A Bluesky post in the reader on a phone, dark theme" width="24%">
</p>

More in the [screenshot gallery](docs/screenshots.md).


## Features

- **Three layouts** — magazine, compact list, and a two-pane view — with a
  reader view that extracts the full article, images, audio and video inline.
- **Full-text search** with saved searches in the sidebar, each with its own
  unread count, and optional daily or weekly email digests of saved searches,
  followed stories and the posts your rules label.
- **Podcasts, SoundCloud, Mixcloud and YouTube** — paste a profile, show or
  channel link and subscribe; audio plays in a persistent playlist.
- **Bluesky, Mastodon and Lemmy** — connect an account and its timelines,
  lists, follows and communities arrive as feeds; save a search and its new
  matches arrive as a feed too. Like, vote, reply, repost and quote from the
  reader, and see each network's notifications.
- **Feed discovery** from a website's address or a directory of about 50,000
  news sites and podcasts, feed previews before you subscribe, OPML import and
  export, tags with colors and icons.
- **Trending** — the stories several of your feeds are covering, from the last
  24 hours or the last 7 days, ranked by how many sources ran them. Follow or
  hide a story; an LLM, if you connect one, writes its headline and synopsis.
- **"For you" (optional)** — an AI model of your choice, local or hosted, ranks
  your unread articles, with a cost overview per run.
- **Accounts** — email and password, Google, Apple or a passkey; several users
  with optional approval, trials and feed limits; full account backup.
- **Mobile first-class** — swipe gestures, pull-to-refresh, light and dark
  themes.
- **Four languages** — English, German, French and Spanish, for the interface
  and the emails.

The full list is in [docs/features.md](docs/features.md).

## Install

You need [Docker](https://docs.docker.com/get-docker/) (running) and
[git](https://git-scm.com/downloads). Then:

```bash
curl -fsSL https://raw.githubusercontent.com/larspohlmann/simple-feed-reader/main/scripts/install.sh | bash
```

Press return at the first question for a personal instance on
`http://localhost:3333`. The packages, TLS, reverse proxies, mail, updates and
backups are in [docs/docker-production.md](docs/docker-production.md); then
[create the first admin](docs/first-run-setup.md).

> **Read before you pipe to bash.** You can inspect exactly what runs at
> [scripts/install.sh](scripts/install.sh). The installer never deletes data.

## Documentation

Everything else — developing, architecture, releasing — is indexed in
[docs/README.md](docs/README.md). [Contributing](CONTRIBUTING.md) ·
[Changelog](CHANGELOG.md) · [MIT license](LICENSE)
