# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Version sections below are generated automatically when a release tag is pushed;
see [docs/releasing.md](docs/releasing.md). History before the first release
lives in the git log and the merged pull requests.

## [Unreleased]

## [v1.18.7] - 2026-12-29

## What's Changed
* Poll feeds more politely: slower for quiet feeds, and heed max-age, ttl and Retry-After by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3346


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.18.6...v1.18.7

## [v1.18.6] - 2026-12-29

## What's Changed
* fix(#3337): a summary covers the whole article, not mainly its opening by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3338
* feat(#3339): the rules page as collapsed cards per kind by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3340
* feat(#3341): the tick runs further refresh passes while feeds stay due by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3343
* Warn admins about stuck background tasks by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3344


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.18.5...v1.18.6

## [v1.18.5] - 2026-12-28

## What's Changed
* New posts pill: scroll up with the back-to-top animation, posts ready on arrival by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3329
* New posts in a network's list: part them from the earlier ones by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3331
* New posts pill: load link card pictures ahead too by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3333
* New posts in a network's list: all of them above the divider by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3335


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.18.4...v1.18.5

## [v1.18.4] - 2026-12-28

## What's Changed
* Story page: show the flame and the new sources of a rising story, and mark its newest posts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3307
* The new posts pill is slightly see-through glass (#3308) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3309
* Find feeds for an article's site from its header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3313
* Poll the main social timelines more often (#3312) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3314
* Organise page: a group per network for Bluesky, Mastodon and Lemmy feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3316
* Show the feed search and its answer clearly in the Add a feed dialog by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3317
* fix(#3318): editing the address in the add-feed dialog starts the search over by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3319
* feat(#3320): discovery finds the unadvertised news feed of a TYPO3 site by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3322
* feat(#3321): the magazine keeps the order of a list of network feeds only by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3323
* fix(#3324): the newest post of one fetch lists first by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3325
* feat(#3326): network lists sort by publish time by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3327


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.18.3...v1.18.4

## [v1.18.3] - 2026-12-27

### Highlights

This release adds a notice for new posts that arrive in the list you have open.

**New posts in an open list.** A pill under the list's header says how many posts arrived since you opened it, and the browser tab's icon shows an amber dot. Tap the pill to put them on top, or close it and read on.

## What's Changed
* List: a pill offers the new posts that arrived while the list is open by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3296
* New posts pill: posts of feeds at their 2,000-post cap count too by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3298
* New posts go above the open list, and the tab icon says when some are waiting by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3301
* A tab in the background keeps checking every 30 seconds for its first 30 minutes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3303
* docs(#3304): highlights for v1.18.3 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3305


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.18.2...v1.18.3

## [v1.18.2] - 2026-12-27

## What's Changed
* EPUB export: articles carry their own language, every image has an alt, and the book declares its accessibility by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3293
* Rules: a rule on all feeds matches within seconds and shows its progress by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3294


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.18.1...v1.18.2

## [v1.18.1] - 2026-12-27

### Highlights

This release adds a switch to hide YouTube Shorts, improvements to the email digest, and clearer stories in Trending.

**Hide YouTube Shorts.** A new switch in Settings → Preferences hides Shorts everywhere, including search, Trending and the email digest.

**Email digest.** Images can load from your server instead of being sent inside the mail. Each article appears only once.

**Trending.** Stories are easier to read: you see why a story is rising, and long headlines take less room.

## What's Changed
* docs(#3261): the v1.17.0 changelog no longer says labels stop the clean-up by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3262
* docs(#3264): the homepage says what Favorites, Kept, labels and Export do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3265
* Digest mail: named parts, each article once, up to 60 articles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3267
* Rule dialog: include the rule in the digest, shown in the rules overview by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3268
* Rules: a filter switch and a sort menu in place of the chips (#3270) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3271
* fix(#3272): hovering a card's own links no longer underlines its title by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3273
* Email digest: load images from the server instead of embedding them (#3269) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3274
* Story header: switch a followed story in and out of the digest by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3276
* Story header: the digest envelope appears with the bell by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3278
* Story header: following keeps the icons on their line, and a rising story wears a flame by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3280
* A new search keeps its placeholders until its first result, however it is typed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3282
* Hide YouTube Shorts in every list, with a switch in Preferences by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3284
* Entry traits: one general column behind "hide this" preferences by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3286
* Trending keeps its order, says why a story is rising, and long titles shrink by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3288
* docs(#3289): highlights for v1.18.1 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3290


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.18.0...v1.18.1

## [v1.18.0] - 2026-12-26

### Highlights

This release adds EPUB export, to read your saved articles on an e-reader with full text and images.

**EPUB export.** Export Favorites, Kept or a label as an EPUB for your e-reader, with full text and images. You choose how old the articles may be and how many go in. The book is made in the background; download it from Settings → EPUB exports.

## What's Changed
* Removing a label rule asks whether its labels stay; only favorites and kept are safe from the clean-up by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3251
* Export a label, Favorites or Kept as an EPUB with full text and images by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3252
* EPUB export: open at the contents, no empty page per source by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3254
* EPUB export: any age is the default by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3256
* feat(#3257): saved searches and followed stories in organise mode, folders start collapsed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3258
* docs(#3259): highlights for v1.18.0, and an EPUB export card on the homepage by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3260


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.17.0...v1.18.0

## [v1.17.0] - 2026-12-25

### Highlights

This release adds rules that mute or label posts, labels on any article, and rules in the email digest.

**Rules that mute or label posts.** Rules replace muted terms: a rule hides the posts it matches or gives them a label. It looks for words, a title, a social account or a category, in all feeds or only the ones you choose, and covers older posts too. Your muted terms become rules.

**Labels on any article.** You can now label every article, not only favorites and kept ones. The new Labels entry in the sidebar has a folder per label with its unread count.

**Rules in the email digest.** New posts that a rule labels can now go into the digest mail. One page, Settings → Email digest, sets when the mail goes out and which saved searches, followed stories and rules it includes. No rule is included until you switch it on.

## What's Changed
* A swipe goes back to the article a search started from by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3213
* fix(#3216): keep the back slide for long articles where the pointer is not touch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3217
* Trending: show a story's total number of posts in its header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3218
* Label any article, and a Labels entry in the sidebar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3220
* Rules, part 1: muted terms become rules in the backend (#3219) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3221
* Rules: mute or label matching posts (#3219) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3223
* CI: give the coverage merge of the mutation job 4G (#3224) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3225
* A new label in a menu has a button that adds it (#3226) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3227
* Label lists: the unread switch, Mark all read and unread counters by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3229
* Sort the labels in Favorites, Kept and Labels independently (#3230) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3231
* fix(#3232): a category ending in a no-break space no longer aborts the refresh by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3234
* Trending: show a story's posts without an article on its card (#3237) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3239
* fix(#3238): a post whose link card arrives after it joined counts as sharing its article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3240
* ci(#3241): run only the tests that reach the changed files before Infection by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3242
* Labels remember every rule that set them, and digest sources own their sections (#3233, part 1) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3243
* ci(#3244): share the coverage map through the repository by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3245
* feat(#3233): rules in the digest mail, one Email digest page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3246
* docs(#3222): the homepage shows rules, and rules in the digest by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3247
* docs(#3248): highlights for v1.17.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3249


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.16.1...v1.17.0

## [v1.16.1] - 2026-12-23

## What's Changed
* Muted terms: match a term on chosen feeds when it is saved (#3210) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3211


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.16.0...v1.16.1

## [v1.16.0] - 2026-12-23

### Highlights

This release adds followed Trending stories to the digest mail, and muted terms that apply only to the feeds you choose.

**Followed stories in the digest mail.** A Trending story you follow can now have its own section in the digest, with the unread articles that joined it since the last mail. With the digest on, include a story from its new ⋯ menu in the sidebar.

**Muted terms for chosen feeds.** A muted term can now apply only to the feeds you pick instead of all of them. You can change existing terms too: take a feed off a term, and the posts it hid there come back at once.

**Trending stories in your lists.** An article that belongs to a Trending story now shows a pill with the number of articles in that story. Click it to open the story. If you hide a story in Trending by mistake, you have six seconds to undo it.

## What's Changed
* fix(#3190): let the redis extension take 6.3.x updates by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3191
* Trending: undo a hidden story, and Hide before Follow on its card (#3192) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3193
* fix(#3196): links from article text name their site in the bubble and on the opened page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3197
* One shared pill style for every pill in the app (#2877) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3199
* feat(#3195): mute a term only in chosen feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3201
* fix(#3202): a found feed you already have opens instead of failing to subscribe by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3204
* Fix the e2e rot: short lists drop the mark-read column again by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3203
* feat(#3200): followed stories in the digest mail, one ⋯ menu for them and saved searches by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3206
* feat(#3205): list entries show the story they are part of by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3207
* docs(#3208): highlights for v1.16.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3209


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.15.4...v1.16.0

## [v1.15.4] - 2026-12-23

## What's Changed
* fix(#3188): pin the redis extension to 6.3.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3189


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.15.3...v1.15.4

## [v1.15.3] - 2026-12-22

## What's Changed
* fix(#3174): make the overlay of full-image magazine cards pure black by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3175
* feat(#3176): guided AI setup with providers, models and one-click switching by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3177
* fix(#3178): keep a configuration without a model unseen beside a model by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3179
* fix(#3180): make the overlay of full-image magazine cards a neutral near-black by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3181
* fix(#3182): soften the text on full-image magazine cards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3183
* fix(#3184): give full-image magazine cards the theme's text colour by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3185
* fix(#3186): give card text the page background colour in light mode by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3187


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.15.2...v1.15.3

## [v1.15.2] - 2026-12-22

### Highlights

This release adds video to your Bluesky and Mastodon posts, and full-image cards to the magazine view.

**Video in your posts.** Attach, drop or paste one MP4, MOV or WebM video of up to 60 MB into a new post, reply or quote. Unlike with images, location data in the file is not removed. If you run your own reverse proxy, raise its upload limit to 64 MB and its timeout to 240 seconds.

**Full-image magazine cards.** Articles with a large photo can now fill the whole card, with the headline over the picture. Links shared in social posts can get the same look, and large lead articles come up more often.

**One backup restore at a time.** A running restore shows its progress on every page, and leaving the backup page no longer lets you start a second one.

## What's Changed
* fix(#3143): hold the article until the subscriptions name its tags by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3144
* Sidebar: sort followed stories by unread count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3146
* feat(#3147): name the number of found feeds in the discovery headline by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3149
* feat(#3148): full-image cards in the magazine, and more large heroes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3150
* Label button always next to Keep, and in the article header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3153
* feat(#3151): link cards with the text over the picture, and more full-image magazine cards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3154
* Stack the corner buttons on desktop as on touch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3156
* fix(#3157): re-sort unread-first sidebar sections when a count changes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3158
* Load the new version after an in-app update, and let its log follow along by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3161
* fix(#3162): run one backup restore at a time and show its progress on every page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3163
* fix(#3165): Your stream answers at once when it is empty by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3166
* Make an AI connection without a model look unfinished, and say what is missing by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3167
* refactor(#2914): feature counts leave the sidebar counts endpoints by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3169
* feat(#3111): video in social posts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3168
* fix(#3170): update backend dependencies that composer audit flags by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3171
* docs(#3172): highlights for v1.15.2 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3173


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.15.1...v1.15.2

## [v1.15.1] - 2026-12-21

### Highlights

This release adds opening article links in the reader and a settings menu sorted into groups.

**Article links in the reader.** A new experimental switch in Preferences lets you open links in articles and comments without leaving the app: hold the link on a phone, or point at it with a mouse, and choose Open in reader. A plain tap still opens the original page.

**Grouped settings menu.** Settings are sorted into collapsible groups. Appearance, Trending, For you, Sharing, Article summaries and the digest's saved searches each have their own page.

## What's Changed
* Group the settings menu; Appearance, Trending and For you pages (closes #3127) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3128
* Sort Kept, Favorites and Liked by the date added by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3130
* A search started from an article shows a back button to that article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3134
* feat(#3133): show the unread count on the story page's title card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3135
* feat(#3131): give the settings their own places by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3136
* feat(#3137): open article links in the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3138
* feat(#3139): label a page right after keeping it in the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3140
* docs(#3141): highlights for v1.15.1 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3142


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.15.0...v1.15.1

## [v1.15.0] - 2026-12-20

### Highlights

This release lets you attach images and animated GIFs to your Bluesky and Mastodon posts.

**Images and GIFs in your posts.** Attach, drop or paste up to four images into a new post, reply or quote, each with its own alt text. An animated GIF goes out as a real GIF on both networks. Location and camera data are stripped first. Mastodon needs reconnecting with the new write:media permission.

**A quieter sidebar.** A new switch in Preferences hides the unread numbers in the sidebar; the notification bells keep theirs.

## What's Changed
* Settings: hide the unread counts in the sidebar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3109
* test(#3110): read the network head's visible count in the e2e specs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3112
* fix(#3113): post links show short and muted in the list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3115
* Pin Saved articles to the top of the Feeds section and explain it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3117
* Split the sidebar tag tree into its own component (#3116) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3119
* Trending story: one unread count for sidebar, card and header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3120
* Images in new social posts: attach, drop and paste (part of #2475) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3121
* Animated GIFs in new social posts (closes #2475) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3122
* docs(#3124): highlights for v1.15.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3125
* Retake the screenshots and tour videos (closes #3123) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3126


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.14.3...v1.15.0

## [v1.14.3] - 2026-12-19

## What's Changed
* fix(#3100, #3101): the empty state keeps to the magazine column and starts where a full list does by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3102
* Trending: unread count beside the story glyph, and the window the counts cover by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3105
* fix(#3103): e2e rot, two #3104 count regressions, and the centred story synopsis (#3106) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3107


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.14.2...v1.14.3

## [v1.14.2] - 2026-12-19

## What's Changed
* fix(#3098): keep the story header's front when the story page is empty by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3099


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.14.1...v1.14.2

## [v1.14.1] - 2026-12-19

## What's Changed
* fix(#3060): a story opened from the sidebar starts at the top by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3061
* feat(#3062): the AI profile renders its Markdown as HTML by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3063
* Search a selection of 1–10 words from the selection overlay by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3065
* docs(#3066): homepage headline names what the reader collects by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3067
* Phone search field opens for any search; a selection search stops at an apostrophe by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3071
* A long search term keeps its whole length in the phone header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3072
* fix(#3073): muted terms are no longer marked experimental by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3074
* Selection menu on title, quoted posts and discussion; list-shaped placeholders for a new search by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3077
* Trending badge: the 24h tab's story count, opened or not by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3078
* A shared page waits on an article skeleton, not All items (#3079) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3081
* Cache ESLint, Prettier and Stylelint in the frontend static gate by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3084
* Airy magazine: the trending story header as a borderless section front by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3086
* Cap Meilisearch memory, upgrade to v1.60.2, rebuild and compact the index in the worker by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3085
* Upgrade the frontend to Node 26 and Angular 22 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3088
* Move the Eager-pinned components to OnPush by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3090
* feat(#3091): airy story sections — full-width band between them, headline above every article title by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3092
* feat(#3094): give the airy story page the section headline by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3095
* feat(#3096): boxed story header as the centred head of its card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3097


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.14.0...v1.14.1

## [v1.14.0] - 2026-12-18

### Highlights

This release adds opening any web page in the reader, with a bookmarklet and phone sharing to send it there.

**Any web page in the reader.** A button next to Add feed opens any address in the reader view, or pastes it from the clipboard. Keep or favorite an opened page and it works like any article: search, labels, export and offline reading.

**Bookmarklet and phone sharing.** One bookmarklet sends the page you are on to the reader and asks whether to read it or find its feeds. On Android the installed app is in the share sheet; on iPhone and iPad a Shortcut does the same, with illustrated steps in Settings → Send to reader.

## What's Changed
* feat(#2999): open any web page in the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3003
* feat(#3000): keep or favourite any page open in the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3004
* feat(#3007): show the loading overlay as soon as an opened page is being saved by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3009
* fix(#3010): show an opened YouTube video's title, channel, date and description by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3012
* fix(#3013): give a kept video its picture in the lists by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3014
* feat(#3015): play and queue YouTube videos from the list, with their length by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3017
* fix(#3019): give the play button back when Safari blocks a YouTube start by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3021
* fix(#3022): keep the big player's playlist on a phone's first screen by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3023
* fix(#3025): leave a very long article without the slide-out by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3027
* fix(#3028): a refresh that fetched entries no longer leaves the reloaded list on the cached page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3030
* fix(#3026): count only unread members as new in a followed story by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3031
* feat(#3032): slide the lightbox between pictures on next/prev, settling on the panel spring by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3033
* fix(#3018): keep iOS text autosizing off so the mini player title keeps its size by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3036
* Article view: placeholders until the first screen is settled, then fade in by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3037
* Muted terms: kind tabs that filter the saved terms, sortable by name and hidden count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3039
* Reuse the YouTube player so a playlist carries on to the next video in Safari by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3040
* feat(#3001): bookmarklets to open a page or its feeds in the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3041
* Big player: show the YouTube video instead of the artwork (#3024) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3044
* test(#3008): fix the rotted Playwright e2e specs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3042
* feat(#3011): show the publication date of an ordinary web page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3043
* Big player: cinema mode for the YouTube video (#3045) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3046
* feat(#3002): share a web page to the reader from a phone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3047
* fix(#3049): probe the site root's feed paths for a feedless deeper page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3051
* iPhone Shortcut tutorial: steps that match iOS 26, with screenshots by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3050
* One bookmarklet and one iPhone shortcut that ask what to do with the page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3053
* Shortcut tutorial: clearer variable step and a one-minute video by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3055
* docs(#3056): homepage cards for reading any page and for muted terms by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3057
* docs(#3058): highlights for v1.14.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3059


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.8...v1.14.0

## [v1.13.8] - 2026-12-18

## What's Changed
* fix(#3035): pin the PHP images to the 8.5.14 security release by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3038


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.7...v1.13.8

## [v1.13.7] - 2026-12-16

## What's Changed
* fix(#3005): count the worker as running while the For you task is not in use by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/3006


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.6...v1.13.7

## [v1.13.6] - 2026-12-15

## What's Changed
* fix(#2995): check for a new version when the app is resumed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2996
* fix(#2997): show the new frontend after an update installed in the settings by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2998


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.5...v1.13.6

## [v1.13.5] - 2026-12-15

## What's Changed
* fix(#2993): keep lightbox pictures at one height and scroll long captions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2994


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.4...v1.13.5

## [v1.13.4] - 2026-12-15

## What's Changed
* feat(#2982): unread counts and a bubble for new articles on the followed stories by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2983
* fix(#2985): fill the segmented choice's end options to the rim's inner corner by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2986
* fix(#2981): keep button labels whole and give every notification one row layout by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2984
* refactor(#2982): simplify the followed-story counts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2988
* fix(#2987): a new saved search shows its newest matches at once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2989
* fix(#2985): paint the segmented choice's rim over its fill, so no zoom level opens a gap by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2990
* fix(#2991): show Followed stories below Trending in the sidebar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2992


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.3...v1.13.4

## [v1.13.3] - 2026-12-15

## What's Changed
* fix(#2970): run the jump to the top into the landing spring as one motion by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2971
* fix(#2973): centre the lightbox arrows on the picture by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2974
* feat(#2975): follow the story from the related articles header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2976
* fix(#2969): keep the previous article beneath the one opened from it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2977
* fix(#2969): no blank frame on back, and jump to related articles at once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2979
* fix(#2978): keep clipped emoji whole, and postpone a feed the database refuses by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2980


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.2...v1.13.3

## [v1.13.2] - 2026-12-14

## What's Changed
* Article slide on the drawer's spring(700, 40) (#2966) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2967
* fix(#2965): back from related link cards, related section on return, progress rail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2968


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.1...v1.13.2

## [v1.13.1] - 2026-12-14

## What's Changed
* Milder drawer spring; centre the loading card in the visible content area (#2963) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2964


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.13.0...v1.13.1

## [v1.13.0] - 2026-12-14

### Highlights

This release adds related articles, rising stories in Trending and deleting your own Lemmy posts.

**Related articles.** An article that belongs to a Trending story now ends with a Related articles section: every other article on that story, newest first, in your magazine style. It starts collapsed; the Related articles link in the article's meta line opens it.

**Trending: sagas and rising stories.** The 7-day view joins the events of one election, trial or strike into a single saga. Stories rank by how many sites cover them, and a story that gains sources fast is marked rising and listed first. Today now updates every 5 minutes.

**Delete your Lemmy posts.** Your own Lemmy posts and comments get the same Delete action as your Bluesky and Mastodon posts. Deleting a post removes it on Lemmy and from your feeds.

## What's Changed
* Delete your own Lemmy posts and comments by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2904
* Trending: merge at 30 %, created dates from member joins, fresher fallback titles (#2906 step 1) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2907
* Trending: the 7-day view joins events into sagas (#2906 step 2) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2908
* Trending: count sources by site, rank by coverage (#2906 step 3) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2909
* Trending marks rising stories and ranks them first (#2906) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2910
* Discussion links from entry bodies, and the article's own site in article view (#2911) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2912
* Fix the sidebar on MariaDB and give the Trending badge its own endpoint by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2915
* Trending: 5-minute day ticks on stored analyses, rarer full builds (#2906) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2916
* fix(#2917): the refreshing pill follows the collapsing list header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2918
* Related articles from an article's Trending stories (#2919) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2920
* Keep trending stories past the week so related articles reach older articles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2922
* Strato deploy: share one retried SSH login across the job by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2925
* fix(#2926): bump Angular to 20.3.36 and apply npm audit fix by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2928
* Spring easing for entrance and settle animations by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2929
* Spring the landing when scroll-to-top arrives by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2933
* Spring the lightbox zoom by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2936
* Spring the landing of heading and section jumps by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2937
* Spring the sidebar drawer when it slides in by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2931
* Spring the pull-to-refresh return by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2940
* Spring the rows closing the gap when an entry leaves a list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2942
* Admin: show every planned task's cadence beside its backlog (#2923) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2939
* Grow the loading overlay card in on the spring by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2944
* Firmer, quicker spring for the article slide-in by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2946
* Close a leaving row's gap in one smooth, composited motion by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2950
* Background tasks table: status first, sortable columns by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2949
* Worker refresh every minute, entry cleanup in its own 5-minute task by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2954
* refactor(#2953): remove the two real phptramp tramp-data chains by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2955
* fix(#2956): wait overlay on the click, and over notifications' mark all read by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2957
* fix(#2958): update backend dependencies that composer audit flags by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2959
* Run and show only planned tasks whose feature is in use by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2960
* docs(#2961): highlights for v1.13.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2962


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.12.2...v1.13.0

## [v1.12.2] - 2026-12-13

## What's Changed
* docs(#2898): AI article summaries on the homepage by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2899
* fix(#2898): the announcement card carries the homepage's new description by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2900
* fix(#2901): keep the summary's live announcer hidden by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2902


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.12.1...v1.12.2

## [v1.12.1] - 2026-12-13

### Highlights

This release adds AI summaries of articles.

**AI article summaries.** Tap "✦ Summary" in an article, and your AI connection writes a short summary in the article's language. It is saved for your next visit. Turn it on in the AI settings under Summaries.

## What's Changed
* docs(#2884): publish main and the release tag in one atomic push by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2885
* fix(#2887): grey out the sidebar network sections offline by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2888
* Card a federated link post by the page it links to by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2890
* AI article summaries (#2886) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2892
* fix(#2891): run the perf scenarios at the dataset's seed date by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2893
* AI summary: Summary link in the article action row (#2894) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2895
* docs(#2896): highlights for v1.12.1 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2897


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.12.0...v1.12.1

## [v1.12.0] - 2026-12-12

### Highlights

This release adds offline reading for the Kept list and makes the reader installable as an app on your home screen.

**Offline reading (experimental).** Turn it on in Settings → Offline reading, and your Kept list is saved on the device: the posts, their articles and the pages behind link cards. Read them on a flight or underground, with no connection.

**Images offline.** Images can be saved too, as small compressed copies in a cache of up to 1 GB. Online, the app still shows the originals. Settings shows the sync's progress and the time left.

**Install as an app.** The reader can be added to the home screen and opens without a connection. Updates install at a quiet moment, never while an article is open.

## What's Changed
* Offline reading of the Kept list (#2830) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2835
* Offline library: keep image summaries in their own store so startup reads no image bytes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2837
* Offline settings: mode, image cache size, threshold and explanations (#2836) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2839
* Derive the offline mode in ConnectivityService (#2838) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2840
* Offline sync: progress and ETA, own budgets, smaller image caches by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2844
* Offline images: store compressed copies (#2842) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2846
* Offline mode defaults to Off; Sync now works in Off (#2845) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2847
* Offline: store the articles behind link cards (#2843) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2848
* fix(#2849): Sync now stays usable after a dropped request by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2850
* fix(#2851): grey out All items and Favorites in offline mode by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2852
* fix(#2853): leaving settings offline opens Kept by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2854
* fix(#2855): space between the On this device row and the tiles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2856
* fix(#2857): a dead connection no longer reads as a 504 from the server by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2858
* fix(#2859): offline sync stops re-downloading images the proxy has none of by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2860
* feat(#2861): offline sync backs off from images and articles that fail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2862
* fix(#2863): a deploy no longer moves the reader version or the list cache release by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2864
* fix(#2865): the error banner keeps its message readable on a phone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2866
* feat(#2867): offline sync downloads several texts, articles and images at once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2868
* fix(#2869): every offline setting stays changeable in every mode by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2870
* feat(#2871): offer 1 GB as an offline image cache size by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2872
* fix(#2873): offline, a list shows no banner for a lost connection by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2874
* fix(#2875): the offline pill takes the signal colour, an icon and the header chips' size by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2876
* fix(#2878): the home-screen icon is rendered at 1024 px by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2879
* fix(#2880): Switch to offline mode opens Kept, and is offered in off mode with synced posts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2881
* docs(#2882): highlights for v1.12.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2883


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.9...v1.12.0

## [v1.11.9] - 2026-12-11

### Highlights

This release brings the list cache to every install.

**List cache everywhere.** The cache that makes lists open faster now works without Redis too. Admins pick Redis, the filesystem or Off in the instance settings.

## What's Changed
* chore(#2809): framework check before hand-rolling, with a spec gate by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2810
* List cache on symfony/cache with a filesystem store for Strato by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2817
* List cache: every write declares its effect by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2818
* Saved-search entries stay out of For you and Your stream candidates (#2819) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2820
* fix(#2823): the retention over-cap tally walks idx_entry_feed_root by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2824
* fix(#2821): the perf suite refreshes InnoDB statistics on every run by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2822
* fix(#2816): the dev mysql writes no binary logs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2825
* refactor(#2811): worker tasks are #[AsPeriodicTask] classes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2826
* refactor(#2814): problem mappers as a lookup table by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2827
* refactor(#2812): backup lines through the serializer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2828
* refactor(#2813): console commands with #[Option] and #[Argument] by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2829
* fix(#2815): e2e rot — story header in its split column, CI stack races by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2831
* docs(#2832): highlights for v1.11.9 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2833


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.8...v1.11.9

## [v1.11.8] - 2026-12-08

### Highlights

This release adds an optional Redis cache that makes lists open faster, publishes Docker installs on IPv6 and fixes Refresh all on SQLite.

**Faster lists with Redis (experimental).** Docker installs can now run a small Redis container that serves the first page of each list from a cache. The installer asks about it, and installs updated from the app offer "Add Redis" under Settings → About. Admins can turn the cache off.

**IPv6 for Docker installs.** The web ports now listen on IPv6 as well as IPv4. Clients that try IPv6 first, such as those reaching a .local name, no longer wait out a failed connection.

**Refresh all on SQLite.** A refresh no longer fails now and then with "Some feeds could not be fetched." when the worker writes at the same moment.

## What's Changed
* Redis container as an install option (#2777) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2782
* Publish the web ports on IPv6 as well (#2783) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2784
* fix(#2785): ask installer questions only when the terminal opens by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2786
* Per-user entry state loads after the rows (#2779) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2787
* Cache each reader's first list pages in Redis (#2780) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2791
* Admins can turn off the Redis list cache; mark it experimental (#2790) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2792
* Swipe-back no longer replays the story's slide-in (#2788) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2793
* fix(#2789): run the e2e smokes on 3 workers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2794
* fix(#2795): share the change marker between worker and web in the prod Docker stack by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2796
* feat(#2797): a debug line shows where a list came from and how long it took by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2798
* fix(#2799): SQLite transactions take the write lock when they begin by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2800
* fix(#2801): a refresh warms the cached lists when it completes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2802
* fix(#2803): the completing refresh slice rebuilds the cached lists after its response by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2804
* docs(#2805): highlights for v1.11.8 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2806


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.7...v1.11.8

## [v1.11.7] - 2026-12-07

### Highlights

This release adds a setting to skip the Mark all read confirmation and speeds up lists and saved searches.

**Skip the Mark all read confirmation.** Turn it off in Settings →
Preferences, or tick "Don't ask again" in the dialog. It covers Mark
everything above as read too.

**Faster lists and saved searches.** On SQLite installs, lists and
unread counts load much faster on large databases. On MySQL 8.0, saved
search lists, their sidebar counts and marking them read take a
fraction of the time.

## What's Changed
* fix(#2766): the reader keeps an image that shares the repeated title's block by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2767
* Saved searches: membership reads skip idx_entry_feed_root on MySQL 8.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2770
* feat(#2768): let a reader turn off the mark-read confirmation by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2771
* perf(#2772): sqlite partial idx_entry_parent and fresh statistics after migrations by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2773
* docs(#2774): v1.11.7 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2775


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.6...v1.11.7

## [v1.11.6] - 2026-12-07

### Highlights

This release adds muting by category and speeds up Mark all read and several lists.

**Mute by category.** Hide articles by the categories their feed gives
them. `*` and `?` work as wildcards, and account backups now include
categories.

**Faster Mark all read and lists.** The unread badge drops to zero at
once, and unread counts, favourites and search load faster.

**Better social links.** On iPhone, Mastodon links open in the Mastodon
app. Hashtags and mentions in Bluesky RSS posts are now links.

## What's Changed
* Mute by category by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2746
* Account backup carries entry categories by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2750
* Bluesky RSS posts: link hashtags and mentions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2752
* fix(#2751): open Mastodon links in the Mastodon app on iPhone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2754
* Mark all read: counts update at once, counts query 3 s → 0.5 s by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2758
* Delete a saved-feed post on the tap that clears its last flag by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2757
* SQL performance suite: catch query-plan regressions on the hot queries by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2759
* fix(#2761): pane bar hairline spans the full width on mobile by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2762
* fix(#2760): boost attribution line no longer counts as own prose by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2763
* docs(#2764): v1.11.6 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2765


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.5...v1.11.6

## [v1.11.5] - 2026-12-05

### Highlights

This release adds new fonts for the Graphite and Classic themes and wildcards in muted terms.

**New fonts for Graphite and Classic.** Graphite, the default theme,
now sets its text in Inrond Soft instead of the system font, and
Classic moves to Literata. Both fonts are served by your own
installation and look the same on every platform.

**Wildcards in muted terms.** Words and Title terms accept `*` for any
run of characters and `?` for exactly one. Terms you already have keep
matching what they matched before.

## What's Changed
* feat(#2717): show a tag's subtag count as a badge on its chevron by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2718
* feat(#2721): one-line trending story synopsis with more... in the entry list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2722
* fix(#2723): count disc numeral at 8px regular; subtag badge off its chevron by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2724
* fix(#2725): show up to seven lightbox caption lines and a chevron while more scrolls by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2726
* feat(#2719): set Graphite and the homepage in Inrond Soft by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2727
* Sanitize body HTML in the response mappers (#2728) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2729
* Render server HTML through one directive; remove Angular's sanitizer (#2711) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2730
* Settings: Credits section with attribution links by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2732
* refactor(#2696): one reading-focus active signal and one shared binding by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2733
* Classic theme: set text in Literata by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2735
* Wildcards * and ? in Words and Title muted terms by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2737
* Build self-threads from entries' reply parents instead of copied thread posts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2738
* An empty list view reloads itself when its count rises by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2740
* test(#2555): bring the Playwright specs back in step with the app by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2741
* fix(#2692): take a covered page layer out of the render tree by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2742
* docs(#2743): v1.11.5 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2744


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.4...v1.11.5

## [v1.11.4] - 2026-12-02

### Highlights

This release adds an image lightbox to the reader and more icons and colours for tags and labels.

**Image lightbox.** Click a picture in an article to open it full size
over a dimmed backdrop. Zoom in, step through the article's pictures with
the arrows or a swipe, and read the caption below the image. The lightbox
loads the version of the picture that best fits your screen.

**More icons and colours for tags and labels.** "More icons" under the
icon picker opens a searchable set of over 460 icons in 16 groups. The
colour field now offers 20 colours.

## What's Changed
* fix(#2704): a replied-to author's name stays whole on a phone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2705
* fix(#2706): sidebar rail stops above 'Show x more' by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2707
* More icons and colours for tags and labels by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2709
* Reader: open article images in a zoomable lightbox by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2713
* docs(#2714): v1.11.4 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2715


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.3...v1.11.4

## [v1.11.3] - 2026-12-01

## What's Changed
* chore(#2699): keep pdepend's parse cache in memory by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2700
* Your stream: fold posts that share an outlet article under it (#2698) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2701
* A long post in the list shows its whole text, paragraphs and muted hashtags/mentions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2703


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.2...v1.11.3

## [v1.11.2] - 2026-11-30

## What's Changed
* Keep the corner-action fade on its own layer on iPhone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2691
* Reply beside Like, mirrored for left hands by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2694
* fix(#2695): reading focus builds no applier while it is inactive by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2697


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.1...v1.11.2

## [v1.11.1] - 2026-11-30

### Highlights

This release adds muted terms, icons and colours for labels, and keeps social replies out of Home timelines and For you.

**Muted terms (experimental).** Hide articles by words in their title or
summary, by an exact title, or by a Mastodon, Bluesky or Lemmy account.
Settings → Muted terms keeps the list. Starred, kept, liked, shared and
labelled articles are never hidden, and removing a term brings its
articles back.

**Label icons, colours and order.** Give a label its own icon and colour.
Drag labels into the order you want. A label button joins share, keep and
favourite in the article's bottom corner.

**Social replies in context.** Bluesky and Mastodon Home timelines no
longer list replies from other people's conversations as standalone
posts, only replies to you. For you no longer recommends replies.

**Reader fixes.** YouTube or Vimeo links opened in the reader show the
video player.

## What's Changed
* Home timelines list a reply only when it answers you by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2637
* fix(#2638): glass rim ring clips to border-area instead of masking on WebKit by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2639
* Sort labels in Favorites and Kept by drag & drop (#2640) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2641
* Article view: label button among the bottom corner discs (#2643) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2645
* feat(#2642): the unlabeled sidebar row draws the label-off icon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2644
* Labels: own icon and colour (#2646) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2647
* Notifications about my comment in a thread open the thread's entry by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2650
* fix(#2651): the your stream sweep skips disabled accounts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2653
* fix(#2652): lead the list header with the open label's glyph by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2654
* fix(#2655): the list header leads with one slot, and a label glyph boxes its icon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2656
* fix(#2657): for you leaves out replies on social networks by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2659
* Reply-parent migration without the slow backfill (#2660) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2662
* Muted terms: hide posts by words or account (#2649) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2661
* Sidebar and label menu: cap label lists at six rows with Show more by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2665
* Article byline shows the creator's handle, for copying into muted terms by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2666
* Author handle parser moves out of Library/Mute into its own Social/AuthorHandle module by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2668
* Muted terms keep a word edge at each lettered end (#2669) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2670
* Mute posts by exact title (#2671) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2673
* Muted posts page: pin the back link while scrolling (#2674) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2675
* Muted terms: animated pending dots after "Matching" (#2676) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2677
* fix(#2678): reject a return-to interstitial instead of extracting it as the article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2679
* fix(#2680): the link reader opens a video page as its player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2681
* fix(#2682): a posted reply is answered as its full comment by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2683
* Mobile article view: fade the corner actions on scroll by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2686
* feat(#2685): mark the muted terms settings section as experimental by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2687
* docs(#2688): v1.11.1 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2689


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.11.0...v1.11.1

## [v1.11.0] - 2026-11-28

### Highlights

This release adds Your stream, labels and export for Favorites and Kept, and likes on every article.

**Your stream.** New articles that match your interests, gathered next to
For you. It needs no AI: it learns your words from what you favorite,
keep, like and share, and from your saved searches. Settings → Your stream
shows the words and sets how wide the matching is.

**Labels and export for Favorites and Kept.** Sort Favorites and Kept into
labels, shown as subfolders in the sidebar. Every account starts with
"Read later". Download either list or a single label as a bookmarks file
for your browser, or as Google Reader JSON that FreshRSS can import.

**Likes on every article.** Every article now has a thumbs-up. On Bluesky
and Mastodon posts it likes on the network as before. Everywhere else the
like stays in the reader. Every like counts toward For you and Your stream,
and a new Liked view lists everything you liked.

## What's Changed
* fix(#2575): trending synopsis takes the summary line height by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2576
* fix(#2577): drop a body player for the enclosure's file whatever host serves it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2578
* fix(#2579): the listen row wraps instead of breaking the Listen button mid-word by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2580
* refactor(#2583): move language-aware stemming into foundation/stemming by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2584
* Labels for Favorites and Kept, shown as sidebar subfolders by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2586
* For you stream: a constant interest-matched stream next to For you by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2588
* Social sweeps reopen the entity manager through ManagerReopener by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2590
* Thumbs-up on every article, local likes, and a Liked view (#2587) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2591
* Sidebar views regroup under All items; the thumb joins the action cluster by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2595
* For you stream settings: on/off, the generated word list, five-step precision by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2596
* For you stream settings polish: collapsible word list, clearer copy, Narrow/Wide stepper, ON joins by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2598
* The thumbs-up reads the size of the star, bookmark and tick by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2600
* Reading focus is off by default by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2603
* fix(#2604): the phpmd gate judges the checkout a command runs in by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2605
* feat(#2592): article width preference — standard, wide, full by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2606
* feat(#2607): lead the Tags and Feeds heads with an icon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2608
* Export Favorites, Kept and their labels as bookmarks and Google Reader JSON (#2585) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2609
* Label menu: Export above Delete (#2610) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2611
* fix(#2563): put the last icon rows on icon-lead and guard the strut by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2615
* feat(#2601): your stream — the for you stream without ai, with its own settings by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2616
* feat(#2613): centre every Material Symbol by its ink by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2617
* revert(#2613): drop per-glyph ink centring by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2618
* Full reading width keeps a page gutter; sidebar shadow shows beside an open article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2621
* fix(#2622): the label over a picture dims with the picture by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2623
* Admin user page: profile header, limits, account and danger zone; drop tags and feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2626
* feat(#2612, #2614): one trim rule for every icon-lead text, and a guard for alone() slots by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2628
* Admin user detail reads fetch times and a tag count, not every feed's tags by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2629
* Admin users list: triage layout (#2627) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2632
* Refresh the screenshots, tour and homepage: airy, Classic, Your stream, labels, export by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2633
* docs(#2634): v1.11.0 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2635


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.8...v1.11.0

## [v1.10.8] - 2026-11-26

## What's Changed
* fix(#2573): verifying an already active account marks its address verified by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2574


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.7...v1.10.8

## [v1.10.7] - 2026-11-26

### Highlights

This release keeps every episode of podcast feeds and refines the classic theme, icon alignment and dimming.

**Every podcast episode kept.** Some podcast feeds, such as those hosted on
Simplecast, link every episode to the show's page. The reader took them all
for the same item and kept only the first. Each episode is now kept as its
own entry.

**Classic theme typography.** Headlines and text in the classic theme get
more line height and letter spacing, so the serif type reads less cramped.

**Icons line up with their text.** Icons in the sidebar, menus, buttons and
tag pills now sit on the middle of their text's first line, at every font
size.

**Dimming in light mode.** Text now darkens at the same rate as the page
when you dim it, and the Bluesky and Mastodon logos dim along with it.

## What's Changed
* Classic theme: give the type room to breathe by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2557
* Icons sit on the first line, spaced from the font by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2559
* Vote pill arrows stay aligned on touch screens by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2561
* fix(#2562): an item linking to its feed's own site dedupes on GUID alone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2564
* Airy chrome polish: inset rules, sidebar edge, darker dimmed text, airy by default by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2566
* Saved-search icons sit on their row's text by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2568
* Bluesky and Mastodon marks dim with the brightness steps by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2570
* docs(#2571): v1.10.7 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2572


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.6...v1.10.7

## [v1.10.6] - 2026-11-25

### Highlights

This release stops duplicate posts when sharing to Lemmy, Mastodon or Bluesky.

**No duplicate posts on Lemmy.** When a Lemmy instance takes long to answer
a link share, the reader now watches your newest posts for up to 30 seconds
and reports the share as posted once it shows up, instead of saying the
instance could not be reached.

**One share, one post.** A share is no longer sent a second time over another
network route after an error. When the reader cannot tell whether a post went
through, it says so, so you can check before sending it again.

## What's Changed
* fix(#2548): a timed-out social write may have gone through; lemmy watches for the post by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2550
* fix(#2549): failover never sends a write twice by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2552
* docs(#2553): v1.10.6 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2554


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.5...v1.10.6

## [v1.10.5] - 2026-11-25

### Highlights

This release adds an interactive OPML import.

**Interactive OPML import.** See an OPML file's folders and feeds before
anything is subscribed. Tick the feeds you want, put them under a parent tag,
rename folders, and tag single feeds or all ticked ones. Existing tags are
never moved.

## What's Changed
* OPML import: choose the feeds, set a parent tag, tag single feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2535
* fix(#2536): swiping back from a story's article no longer flashes Trending by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2537
* Trending: alike story groups merge when their members link densely (#2540) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2542
* Share menu links to the quote only when asked by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2544
* OPML import dialog: collapsible folders, folder renames, folder pill, bulk tagging, site links, shared drop zone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2545
* docs(#2546): v1.10.5 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2547


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.4...v1.10.5

## [v1.10.4] - 2026-11-24

### Highlights

This release adds a classic theme and a notification dot on the browser tab.

**Classic theme.** A second look for the reader, set in a serif typeface with
warmer, calmer colours, in light and dark. Choose it in Settings → Preferences.

**Notification dot on the tab.** Leave the reader in a background tab and
still see when a Bluesky, Mastodon or Lemmy notification arrives: a dot
appears on its tab icon.

## What's Changed
* Article view: one pane bar with the list header, aligned and frosted (#2509) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2510
* Comment bodies: one renderer for every source, bare URLs linked by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2513
* fix(#2514): no second rule after a list divider in the airy magazine by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2516
* feat(#2515): a dot on the tab's favicon while a social notification is unseen by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2517
* fix(#2518): a story opened from the sidebar is the root, so swiping right opens the drawer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2520
* fix(#2519): a cross-post's "cross-posted from" credit gets no link card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2522
* fix(#2521): the article sits on the list's sheet over the darker page ground by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2523
* docs(#2525): run the full gate set once per branch, not per task by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2526
* fix(#2527): swiping back from a story's article no longer replays the story's slide-in by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2528
* Settings opens on Preferences; header menu drops Admin by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2530
* feat(#2524): a classic theme, and a text-size control that moves the whole content area by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2532
* docs(#2533): v1.10.4 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2534


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.3...v1.10.4

## [v1.10.3] - 2026-11-23

### Highlights

This release adds an airy sidebar design and better-grouped Trending stories.

**Airy sidebar (beta).** A second sidebar design: one sheet with headings and
faint rules instead of boxed cards. Pick it in Settings → Preferences, under
the magazine style.

**Trending stories.** Different angles on one event, such as a live blog,
reactions and an explainer, now join into one story instead of several.

## What's Changed
* List refresh: retry keeps its scope, one-feed refresh skips the sweep lock, failure banner can be closed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2488
* Refresh: a sweep renews its lock while it runs, never past a ceiling by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2491
* Trending: merge story groups whose headline profiles are alike (#2490) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2492
* fix(#2494): a shared quote starts the composer whole, not cut to the network's limit by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2495
* Sidebar: an airy design, picked in Settings next to the magazine style (#2493) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2497
* Links to Lemmy and Mastodon open on the reader's own instance by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2498
* fix(#2499): opening a Lemmy post adopts its live score by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2500
* Notifications: Refresh polls the network for new notifications by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2503
* fix(#2501): an opened Lemmy post links to its home address by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2504
* fix(#2505): mark a followed story's new entries above and below by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2506
* docs(#2507): v1.10.3 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2508


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.2...v1.10.3

## [v1.10.2] - 2026-11-22

## What's Changed
* perf(#2470): recommendation runs load favorites alone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2472
* fix(#2471): VIEWED and LIKED list each post once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2473
* fix(#2477): a Bluesky link card's thumbnail stays off the post's own media by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2478
* fix(#2479): a story link closes the open article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2480
* refactor(#2476): one general publish path for social posts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2481
* feat(#2474): compose a new text post on Bluesky or Mastodon from the sidebar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2482
* fix(#2474): equal spacing between the label, '+' and bell in the sidebar card head by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2483
* fix(#2474): '+' and bell as chevron-style buttons, aligned before a four-digit count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2484
* feat(#2485): pending dots while marking all notifications seen by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2486


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.1...v1.10.2

## [v1.10.1] - 2026-11-22

## What's Changed
* fix(#2457): the entry meta row scales as one with the text size by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2458
* fix(#2459): a page layer the one above covers is not painted by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2461
* fix(#2462): a Mastodon notification keys a status from its page too by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2463
* fix(#2464): a Mastodon post is addressed by its status-shaped address first by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2465
* test(#2460): text-size smoke scales the entry meta row by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2466
* fix(#2453): a story's list closing leaves the page scrollbar hidden by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2467
* feat(#2468): likes and upvotes count for For you by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2469


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.10.0...v1.10.1

## [v1.10.0] - 2026-11-22

### Highlights

This release adds Lemmy, Trending stories with their own headlines and synopses,
and notifications from Bluesky, Mastodon and Lemmy.

**Lemmy and notifications.** Connect a Lemmy account and the communities you
follow arrive as feeds, with scores and threaded comments. Vote and reply from
the reader. Each connected network, Bluesky and Mastodon included, now has a
bell in the sidebar for likes, replies and mentions.

**Trending stories.** Each story is now one card with its sources, when it
started and when its last article joined. Follow it to keep it in the sidebar,
or hide it. With an LLM connected, each story gets its own headline and a short
synopsis.

## What's Changed
* feat(#2221): clamp the feed intro description to two lines by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2222
* Lemmy posts render from the feed, with link cards and threaded comments by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2220
* refactor(#2219): group the service modules into ten navigation folders by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2223
* feat(#2217): show Lemmy post and comment scores by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2224
* Trending: equivalence table for abbreviations and cross-language names, French/Spanish seed stems (#2225) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2228
* feat(#2218): connect a Lemmy account to vote and reply by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2226
* Trending: language-aware stemming, feed and post languages (#2227) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2232
* feat(#2230): split German compounds in Trending by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2233
* feat(#2231): seed Trending from news-independent word lists by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2234
* feat(#2229): trending reads link cards, one row per article with its shares by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2242
* docs(#2235): audit french and spanish trending after #2227 — no rule change by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2244
* feat(#2237): strip tracking parameters from article URLs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2245
* feat(#2239): store each linked article once, as a shared link by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2246
* feat(#2236): resolve short links for Trending's article key by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2247
* feat(#2243): give short posts a language by stopword vote by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2250
* fix(#2248): strip only URL keys that never name content by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2251
* refactor(#2252): simplify across the Trending/link-card run by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2253
* fix(#2254): drop and restore the shared link foreign key around the column change by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2255
* chore(#2257): delete the one-off url, language and short-link commands by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2259
* ci(#2256): run the MySQL legs with ALGORITHM=COPY forced by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2260
* fix(#2262): open a Lemmy post at its post page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2263
* feat(#2238): For you reads social posts' link cards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2266
* Mastodon links open on the reader's own instance (#2261) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2265
* Mastodon: "Boosted by" names the booster by handle (#2267) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2268
* fix(#2269): count a self-reply thread's full length for its n/N pill by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2270
* Stable Trending stories: identity, history, follow, hide by id (#2128) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2274
* fix(#2275): name a short link's card after the site it lands on by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2276
* feat(#2277): Lemmy search subscriptions take the full search syntax by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2278
* docs(#2279): CLAUDE.md prompt-audit cleanup by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2280
* docs(#2281): run npm run check inside the Docker frontend container by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2282
* Trending stories: structural follow-ups from #2128 (#2272) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2283
* fix(#2284): let a Lemmy search wait 25 s for its answer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2285
* feat(#2240): notifications from connected social accounts — backend by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2286
* Notifications from connected social accounts: frontend (#2240) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2288
* Tab title names the notifications' network; shared list frame (#2289, #2290) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2292
* feat(#2291): Trending story counts on the button line, toggle reads "x more" by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2293
* Notifications: bell with count in the network head, magazine-width list (#2294) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2297
* fix(#2298): Lemmy feeds get their instance favicon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2299
* feat(#2296): notification context by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2301
* fix(#2302): name the context migration file after its class by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2303
* Composer: Bluesky and Mastodon pills to crosspost a shared link (#2287) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2305
* fix(#2304): notifications about your comment say so by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2306
* Lemmy link posts and a Lemmy pill in the share composer (#2295) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2307
* refactor(#2300): notification context sources return contexts, not whole rows by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2308
* feat(#2309): one labelled action row for Lemmy, Bluesky and Mastodon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2310
* feat(#2313): every cut-off ellipsis text shows its full text on hover by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2314
* fix(#2273): mark-read sends until at second precision by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2315
* fix(#2317): name Lemmy community feeds community first, then site by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2318
* fix(#2316): Lemmy community and user feeds show their own icon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2319
* refactor(#2320): lemmy pictures come from the lemmy api by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2321
* feat(#2323): magazine link posts hide the link their card shows by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2324
* fix(#2322): a network subscription's run never folds into a group widget by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2325
* fix(#2326): the Trending title names its time window by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2327
* fix(#2330): magazine link posts hide every link, not only the trailing one by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2331
* chore(#2332): infection:diff collects coverage over ParaTest first by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2333
* refactor(#2328): Trending stories per user, story-first API and SPA by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2334
* ci(#2335): skip the mutation run when a PR leaves backend/src alone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2336
* chore(#2338): stop announcing releases on LinkedIn by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2339
* refactor(#2337): Trending story card keeps row and magazine blocks story-agnostic by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2340
* feat(#2342): searchable release root post from a lead sentence in the highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2343
* fix(#2341): retry social lookups after a pause; say whether a post was sent by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2344
* fix(#2345): one Lemmy vote pill for list and article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2346
* feat(#2329): Trending stories get their own title by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2349
* feat(#2347): Lemmy posts name their community; entry_lemmy_post holds Lemmy-only data by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2350
* fix(#2351): the kicker spaces the Lemmy community separator evenly by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2352
* Link-card drain endpoint for installs without the worker (#2354) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2357
* feat(#2348): store Bluesky and Mastodon reply counts as the entry's comment count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2356
* feat(#2353): Trending story synopsis, and the title wraps in bold by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2361
* fix(#2363): story list opens with its synopsis below the header on touch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2364
* fix(#2365): Lemmy link-post title wraps over lines by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2366
* refactor(#2358): per-network facts behind keyed adapters by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2368
* fix(#2370): story title card text two steps larger by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2371
* fix(#2372): story title card icon at md size by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2373
* refactor(#2367): generic social code names no network class by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2374
* refactor(#2359): a module per social network by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2376
* refactor(#2377): social module leftovers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2379
* chore(#2378): sorted use blocks behind a phpcs gate by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2380
* refactor(#2375): social import and link-post leftovers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2381
* refactor(#2369): a network's search is built once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2382
* refactor(#2360): Identity, Sourcing and Outbound methods say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2383
* fix(#2384): keep a story synopsis up to 900 characters by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2385
* refactor(#2360): Foundation, Ingestion and Operations methods say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2386
* refactor(#2360): Library, persistence and command methods say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2387
* refactor(#2360): Http and Content methods say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2389
* refactor(#2360): Curation methods say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2390
* refactor(#2360): Social core methods say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2392
* refactor(#2360): Bluesky methods say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2393
* refactor(#2360): Mastodon and Lemmy methods say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2396
* docs(#2394): naming rule after the Of sweep by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2397
* fix(#2395): story page heads its list with the Trending card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2401
* refactor(#2394): methods with Of in the middle say what they do by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2403
* refactor(#2400): Foundation, Identity, Sourcing, Outbound and Operations methods start with their verb by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2406
* refactor(#2400): Ingestion, Library and persistence methods start with their verb by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2407
* refactor(#2400): Content methods start with their verb by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2408
* refactor(#2400): Curation methods start with their verb by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2409
* refactor(#2400): Social methods start with their verb by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2410
* feat(#2414): the Comments heading shows the comment count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2415
* feat(#2416): a dot between Comments and its count in the heading by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2418
* feat(#2417): sort Lemmy comments by interest by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2419
* Canonical items: one row behind every feed copy of a post (#2404) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2421
* Lemmy cross-posts: one list row per group, counted once in Trending (#2420) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2423
* feat(#2362): Bluesky and Mastodon like counts on social rows by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2424
* fix(#2425): the like button carries the live like count; votes take the live score by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2426
* feat(#2427): pending dots while a like is on the wire; like counts that add up by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2428
* feat(#2429): pending dots on every vote and like control; votes wait for the server's score by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2430
* feat(#2431): the list's like sits before the comment count, like the vote pill by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2432
* fix(#2433): list rows show the comment total of the thread the reader opened by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2434
* Social notifications open the matching reader entry (#2391) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2437
* feat(#2435): Trending story counts and actions sit in its title card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2438
* fix(#2405): a feed's first refresh commits once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2439
* Every AI run in the run history and the debug log (#2355) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2440
* feat(#2442): story page title card with counts, Follow and Hide by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2443
* fix(#2411): the notifications list loads every group's newest rows in a fixed number of queries by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2441
* Story runs name their provider; debug-log picker fits a phone (#2444) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2445
* Fewer Trending story re-titles: after doubling, at most every 6 hours (#2446) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2448
* refactor(#2412): one connection-pick check for both AI settings editors by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2449
* fix(#2413): one home for the media extensions a browser plays by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2450
* feat(#2447): one Trending story card, with when it was created and its last article joined by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2451
* Homepage, README and feature list for v1.10.0, with a full screenshot and tour retake by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2454
* docs(#2455): v1.10.0 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2456


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.9.4...v1.10.0

## [v1.9.4] - 2026-11-13

### Highlights

**French and Spanish.** The app and its emails now also come in French and
Spanish. Change the language in Settings → Preferences.

**Choose what shows where.** Feeds, tags and networks have checkboxes for All
items, For You, saved searches and Trending. Settings → Visibility shows them
all in one table.

**Buttons in thumb reach.** On a phone or tablet, the floating buttons sit
together in one bottom corner, on the side you choose in Settings → Preferences.

## What's Changed
* feat(#2194): a social post's pill names its feed and opens it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2195
* feat(#2196): directory category pills on phones; a category filter narrows a site's feed list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2199
* feat(#2197): the add-feed preview keeps Subscribe in view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2198
* feat(#2200): directory rows grow with their description by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2201
* Inclusion switches as checkboxes, tag/network switches, Settings → Visibility, Trending in every scope by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2206
* feat(#2203): thumb-reach corner buttons with a handedness setting by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2208
* One partial-update PATCH for the reading settings (#2209) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2210
* Homepage: changelog page, updated by the release pipeline (#2207) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2211
* feat(#2204): announce release highlights on LinkedIn by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2212
* feat(#2205): French and Spanish translations by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2213
* docs(#2214): v1.9.4 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2215


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.9.3...v1.9.4

## [v1.9.3] - 2026-11-12

### Highlights

**Feed directory.** Settings has a new Feed directory: about 50,000 news sites
and podcasts from the InfoBubble sources catalog, narrowed to the countries and
languages you choose. Filter by category, article length and language, search
sites and summaries, and subscribe straight from a row.

## What's Changed
* refactor(#2177): split user_preferences into per-category settings tables by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2178
* feat(#2176): feed directory in Settings by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2179
* fix(#2180): prefilled add-feed URL waits for Add by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2181
* fix(#2182): always preview a feed before subscribing by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2186
* Feed directory: Subscribed opens the edit dialog, a category pill filters by its category by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2187
* ci(#2188): collect mutation coverage over ParaTest by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2189
* Feed directory: build the snapshot from the Sources YAML, keyed by ISO codes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2191
* docs(#2192): v1.9.3 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2193


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.9.2...v1.9.3

## [v1.9.2] - 2026-11-11

### Highlights

**Faster sidebar.** Unread counts now come from a single pass over your entries,
so the sidebar and its counts load in about half the time.

**Faster article loading.** The server now runs on PHP 8.5, which extracts
articles several times faster. Articles and feeds are fetched compressed, and
connections stay open between fetches. An unreachable site gives up after
5 seconds instead of 20.

**Links that work.** Relative links and images in articles now resolve the way
browsers do, so links like `?page=2`, `#comments` or `../img/a.jpg` point to the
right place.

**Under the hood.** Upgrades to PHP 8.5 and Symfony 8.1.

## What's Changed
* docs(#2146): list Trending and social search feeds in the README and docs/features.md by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2147
* perf(#2157): fetch compressed, inflate under the size limit by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2160
* Faster local Infection: reusable coverage, lighter sweep test (#2161) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2162
* chore(#2153): upgrade phpmd and pdepend to 3.0 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2163
* PHP 8.5 (#2148) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2164
* Symfony 8.1 and DoctrineBundle 3 (#2155) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2165
* Persistent connections and a pin that holds across reuse (#2155) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2166
* fix(#2149): resolve relative references with the WHATWG URL parser by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2167
* refactor(#2152): read an array's ends with array_first() and array_last() by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2168
* refactor(#2154): drop the #183 parentheses around new in a chain by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2169
* refactor(#2150): withers copy with clone-with by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2170
* feat(#2151): withers carry #[\NoDiscard] by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2171
* perf(#2159): the unread tally scans entries once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2172
* docs(#2156): keep RateLimitGuard; #[RateLimit] does not fit by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2173
* docs(#2174): v1.9.2 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2175


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.9.1...v1.9.2

## [v1.9.1] - 2026-11-10

### Highlights

**Mastodon search with `||`.** A Mastodon search feed can combine up to eight
alternatives in one feed.

**Performance.** Unread and All views load faster, and the server answers faster
under load thanks to class preloading and a larger PHP pool.

**Bug fixes.** Dialogs and the sidebar behave properly again on mobile.

**Under the hood.** Refactoring made the reader and feed-management code smaller
and clearer.

## What's Changed
* feat(#2096): announce releases with highlights on Bluesky and Mastodon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2097
* fix(#2100): dialogs hold the page without shrinking it, so Brave keeps its collapsed bar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2101
* docs(#2102): slim down the README by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2103
* Mastodon search feeds: run || alternatives as one search each (#2104) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2105
* perf(#2112): preload the Symfony class list in the prod PHP image by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2113
* Refresh only never-fetched feeds after a social, OPML or backup import by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2114
* refactor(#2109): name the subscription sets once and fold SubscriptionFeedUrls back by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2116
* refactor(#2108): EntryListRow keeps the reader's marks as one value by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2117
* refactor(#2110): each backup line kind builds and parses itself by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2118
* fix(#2119): clip the sidebar footer's hidden outputs so a short list can't drag the sidebar up by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2120
* refactor(#2111): split ManageActions into feed, tag and bulk actions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2121
* fix(#2123): the reader journey e2e skips scraped candidates by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2124
* fix(#2125): the audio-redirect e2e plays through the Listen row by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2127
* refactor(#2107): Selection becomes a discriminated union by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2122
* fix(#2126): sparse readers skip the join hint on All/Unread by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2132
* fix(#2129): icon glyphs no longer cover neighbouring buttons while the font loads by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2133
* fix(#2130): the onboarding picker shows no favicons; the catalog favicon machinery goes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2135
* fix(#2134): the tag reorder e2e survives parallel specs on the shared admin by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2136
* fix(#2137): a PHP-FPM pool sized for parallel load in dev and prod by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2139
* fix(#2138): the reader learns from /api/me whether the catalog has entries, instead of downloading it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2140
* chore(#2141): drop the test.fixme specs for the not-planned content-anchored restore by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2142
* fix(#2131): caught-up readers with 2k–20k entries try a wide hinted window before the full walk by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2143
* docs(#2144): v1.9.1 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2145


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.9.0...v1.9.1

## [v1.9.0] - 2026-11-08

### Highlights

**Social searches as feeds.** You can now subscribe to a Bluesky or Mastodon search,
and it shows up as a feed of its own under a new Searches group in the sidebar.

## What's Changed
* fix(#2080): an emptied list brings the bars back by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2081
* fix(#2082): tapping the active sidebar entry closes the mobile drawer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2083
* Inline article audio plays in our player and joins the playlist (#2084) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2085
* Subscribe to a Bluesky or Mastodon search (#2086) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2087
* fix(#2088): keep the collapsed address bar collapsed across reader navigation by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2089
* feat(#2093): explain what the Search tab in Manage feeds does by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2094
* ci(#2091): run symfony-lsp from a committed release by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2092
* docs: v1.9.0 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2095


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.8.2...v1.9.0

## [v1.8.2] - 2026-11-06

## What's Changed
* fix(#2061): a pending update request hides the previous run's log; spinner while under way by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2063
* fix(#2064): right-align the more-sources toggle on Trending cards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2065
* Hidden Trending cards animate out; reading focus follows moved rows (#2066) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2067
* docs(#2068): which data is shared between users and which is per-user by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2069
* fix(#2070): digests go only to active accounts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2072
* fix(#2071): background sweeps act only for active accounts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2073
* feat(#2074): probe page handoffs that drift on iPhone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2075
* fix(#2074): hold the page offset across a layer handoff on iOS by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2076
* fix(#2074): the offset hold knows the offset it replaces by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2077
* refactor(#2074): drop the page handoff probe by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2078
* refactor(#2074): simplify the page offset hold by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2079


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.8.1...v1.8.2

## [v1.8.1] - 2026-11-06

## What's Changed
* feat(#2051): sort Bluesky/Mastodon replies by interest by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2052
* fix(#2053): duplicated posts keep their "Also in" pills in the magazine by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2054
* Trending: richer full-width mini cards for a story's other sources (#2055) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2057
* Mini-card thumbnails: renditions and favicon fallback on a broken picture (#2058) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2060
* fix(#2056): an article URL counts as one Trending source by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2059


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.8.0...v1.8.1

## [v1.8.0] - 2026-11-06

### Highlights

**Trending.** A new view above For you shows the stories several of your feeds
are covering, ranked by how many sources ran them. Switch between the last
24 hours and the last 7 days.

## What's Changed
* fix(#2014): leave a <pre> that holds breaks or links out of code highlighting by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2015
* Trending: stories several of your feeds cover (#2017), maintenance sweeps behind one interface (#2018) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2019
* refactor(#2020): drop the unused neighbour body prefetch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2021
* fix(#2022): the 7-day Trending share drops to 2.5 % by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2023
* fix(#2016): the weekly Playwright rot — stub-token sign-outs and three stale specs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2024
* chore(#2025): a commit that brings new src classes during an open PHPMD finding needs Lars's approval by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2026
* fix(#2028): the PHPMD gate names the developer at the keyboard, not Lars by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2029
* refactor(#2027): fold RecommendationWaveConcurrency back into BatchWavePhase by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2030
* refactor(#2027): split FeedOutcomePersister; IncomingPageStore replaces IncomingEntries by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2031
* refactor(#2027): move the lookups out of AiProviderConfigurator by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2032
* refactor(#2027): split AdminUserController into read and moderation controllers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2033
* refactor(#2027): move the mark-read endpoints into EntryMarkReadController by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2034
* refactor(#2027): fold ResponseClassifier into FeedResponseExchange by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2035
* feat(#2036): magazine "x more sources" footer that opens into mini cards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2037
* refactor(#2038): a ScrollHost seam under every reader scroller by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2039
* feat(#2038): the list scrolls the page at every width by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2040
* feat(#2038): a full-screen article scrolls the page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2041
* fix(#2046): a swipe below an empty list opens the drawer again by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2047
* Open original: a Mastodon post opens on the reader's own instance by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2049
* docs: next release highlights and Trending screenshots by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2050


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.7.1...v1.8.0

## [v1.7.1] - 2026-11-03

## What's Changed
* fix(#2002): article corner — 'to top' left of 'back', and 'back' always shown by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2003
* feat(#2004): the sidebar version opens its GitHub release page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2005
* feat(#2006): remove share targets and switch sharing off by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2008
* fix(#2009): lift an expanded section head's ⋯ menu above the rows below by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2010
* feat(#2007): a Shared list of what you share to social networks by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2011
* feat(#2012): homepage phone tour video by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2013


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.7.0...v1.7.1

## [v1.7.0] - 2026-11-02

### Highlights

**Reply, repost and quote on Bluesky and Mastodon.** Answer, repost (boost on
Mastodon) or quote a post or any reply right from the reader, and delete your
own posts and replies again. Posts deleted on their network are removed from
the reader automatically.

**Share to your networks.** The share menu posts a page's link to Bluesky or
Mastodon, and selecting a passage in an article shares it as a quote with a
link that jumps to it.

**Keep a network out of For you.** A network's ⋯ menu now has a For you switch.

## What's Changed
* feat(#1963): repost and boost social posts and replies by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1966
* feat(#1964): reply to Bluesky and Mastodon posts, delete own replies by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1967
* feat(#1965): quote Bluesky and Mastodon posts and replies by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1969
* feat(#1968): post a shared URL to Bluesky or Mastodon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1971
* feat(#1972): delete my own social posts from the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1973
* fix(#1974): a quoted post shows its link card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1976
* fix(#1975): remove an entry whose post was deleted on its network by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1977
* feat(#1970): share a text selection as a quote with the article's link by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1979
* refactor(#1980): simplify pass over the social write-actions series by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1981
* Article views: generic article code leaves reader-view, entry leaks removed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1985
* Article views: one ArticlePage shell renders the reader view and the link reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1986
* Link reader: corner share disc, contents, reading time and scroll restore by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1987
* Article views: simplify the ArticlePage shell series by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1988
* fix(#1989): the back-swipe stands aside while the article holds a text selection by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1990
* fix(#1991): Mark all read stays in the list corner before any scroll by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1992
* fix(#1993): network ⋯ only in Organise mode on mobile by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1994
* fix(#1996): phone dialogs sit lower, within thumb reach by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1998
* fix(#1997): swap the list corner's 'to top' and 'open sidebar' buttons by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1999
* feat(#1995): exclude social networks from For you by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2000
* docs: v1.7.0 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/2001


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.15...v1.7.0

## [v1.6.15] - 2026-11-01

## What's Changed
* Self-update: reload the updating tab once the update succeeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1961
* fix(#1957): send anthropic-version only when the model listing is refused by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1958
* Self-update: fold the finished log, show restarts, check for updates now by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1959


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.14...v1.6.15

## [v1.6.14] - 2026-11-01

## What's Changed
* fix(#1954): collapse a Bluesky post's timeline and RSS copies by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1955


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.13...v1.6.14

## [v1.6.13] - 2026-10-31

## What's Changed
* fix(#1952): let the list's sidebar circle take its own taps by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1953


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.12...v1.6.13

## [v1.6.12] - 2026-10-31

## What's Changed
* docs(#1950): reword the updater opt-in prompt by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1951


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.11...v1.6.12

## [v1.6.11] - 2026-10-31

## What's Changed
* feat(#1943): open-sidebar circle left of the list's to-top button by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1944
* fix(#1945): keep the list's sidebar circle in place when the to-top button goes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1946
* feat(#1947, #1948): split Settings About into Statistics and admin About, add in-app self-update by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1949


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.10...v1.6.11

## [v1.6.10] - 2026-10-31

## What's Changed
* Podcast chapters from episode descriptions; Podigee href chapter links by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1926
* Chapters that start after 0:00 get an Intro chapter by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1928
* fix(#1930): link bare URLs in the article body by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1931
* fix(#1929): keep SoundCloud's no-JS fallback out of the reader body by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1933
* Mixcloud profiles: subscribe, play and seek by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1936
* OPML keeps WordPress REST and Mixcloud feeds; scraped feeds stay out by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1937
* Mixcloud: subscribe from a show or API link; user picture as feed logo by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1938
* feat(#1939): back circle left of the article's to-top button by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1940
* refactor(#1941): one corner-anchor mixin for the floating corner groups by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1942


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.9...v1.6.10

## [v1.6.9] - 2026-10-30

## What's Changed
* feat(#1908): unsubscribe from a feed in the edit dialog by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1909
* feat(#1910): opening a nested tag's list expands its parent tags by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1911
* feat(#1912): list corner buttons gain Mark all read and shrink by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1913
* feat(#1914): Keep and Favourite discs in the article's corner by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1915
* fix(#1916): the active subtag's highlight sits evenly in its box by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1917
* fix(#1918): confirm buttons keep to one line on a phone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1919
* feat(#1922): live search opens on All posts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1923
* fix(#1920): SQLite search ignores case and accents through an FTS5 index by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1921


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.8...v1.6.9

## [v1.6.8] - 2026-10-30

## What's Changed
* Load list videos only near the viewport and release them when they leave by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1905
* fix(#1906): Bluesky avatars load as the CDN's 128 px thumbnail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1907


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.7...v1.6.8

## [v1.6.7] - 2026-10-29

## What's Changed
* fix(#1901): the back-to-top button hides the moment the article leaves by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1902


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.6...v1.6.7

## [v1.6.6] - 2026-10-29

## What's Changed
* fix(#1898): the back-to-top button leaves with the article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1900


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.5...v1.6.6

## [v1.6.5] - 2026-10-29

## What's Changed
* fix(#1898): a pull past the article's end slides the article up, not right by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1899


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.4...v1.6.5

## [v1.6.4] - 2026-10-29

## What's Changed
* feat(#1847): the article slides out on every close by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1849
* fix(#1848): the playlist smokes assert the big player #1829 shipped by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1850
* feat(#1809): podcast transcripts as body, seekable and searchable by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1851
* fix(#1852): magazine variety for small-thumbnail feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1854
* feat(#1855): probe image variants for the magazine planner by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1856
* feat(#1857): never probe image variants for social network feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1858
* feat(#1859): store social-network lead images as declared, never queued for verification by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1860
* fix(#1862): the article leaves on back in production builds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1863
* Admin dashboard: waiting items per background queue (#1861) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1865
* Remember the position of long tracks and offer to continue on Listen by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1867
* fix(#1853): repair the Playwright e2e rot by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1868
* feat(#1869): the podcast transcript sits atop the article body by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1870
* ci(#1871): PHPStan runs beside the lint steps and keeps its result cache by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1872
* refactor(#1864): one shared bearer helper in ApiTestCase by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1873
* test(#1874): MySQL leg under ParaTest, sharded in CI by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1875
* feat(#1876): relax the maintenance tick budgets so image verification and transcripts drain by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1877
* fix(#1878): one prod log file per host by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1879
* fix(#1880): episode chapters and transcript as header panels by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1881
* fix(#1882): interpolate prod file log messages again by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1883
* feat(#1884): drop a URL onto the reader to start subscribing by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1885
* refactor(#1886): mount Angular components into the article body by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1887
* refactor(#1888): mount the player bar as a component by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1890
* refactor(#1889): mount the slideshow controls and narration toggle as components by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1891
* fix(#1893): a tick completes as many link cards as one claim lease holds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1894
* Move the unplayable-video card and the cinema shortcut onto components (#1892) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1895
* Simplify the article body islands series (#1896) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1897


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.3...v1.6.4

## [v1.6.3] - 2026-10-27

## What's Changed
* docs(#1812): homepage copy, social previews, search metadata and the missing features by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1813
* Chapter progress and time left on the playing chapter (#1814) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1816
* fix(#1817): the chapter list opens as a native details by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1818
* feat(#1810): chapters in the audio player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1819
* feat(#1815): listen to a YouTube or SoundCloud embed in the audio player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1820
* fix(#1821): player chapter lists start closed unless the track is queued alone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1822
* Chapters, title and length for embedded YouTube and SoundCloud media (#1824) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1825
* fix(#1823): learn OpenAI's token parameter and output cap per model by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1826
* feat(#1827): capture and show image alt text by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1828
* Audio player: shorter phone bar, looping title, article title and cards in the full player, SoundCloud strip and artwork by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1832
* docs(#1834): retake the audio player screenshots by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1835
* feat(#1833): the debug log shows what a rejected-request fallback adjusted by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1836
* fix(#1837): the big player's controls fit the first screen by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1838
* fix(#1839): big player cards never overlap the controls; excerpt clamps on iPhone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1840
* fix(#1841): More / Less on the big player's excerpt; less space above the scrubber by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1842
* feat(#1843): glassy play/pause button in the big player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1844
* feat(#1845): glossy play buttons in both audio players; expand hint on the footer player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1846


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.2...v1.6.3

## [v1.6.2] - 2026-10-25

## What's Changed
* ci(#1779): gate backend-static on symfony-lsp check by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1780
* fix(#1781): send anthropic-version on the model listing by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1782
* feat(#1784): show a tag's subtag count in a pill after its name by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1785
* style(#1786): shorter sidebar section heads, collapsed matches expanded by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1787
* docs: a project homepage in docs/homepage, deployed as a subfolder of lars-pohlmann.de by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1788
* feat(#1783): daily new-article statistics on the About page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1789
* docs(homepage): lightbox, the app's favicon and brand, and a light/dark switch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1791
* docs: refresh the screenshots; add the full-size audio player on a phone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1792
* docs(homepage): the full-size audio player in the phone strip by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1793
* docs(homepage): an email digest section with the digest screenshots by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1794
* feat(#1790): nest tags two levels deep by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1795
* fix(#1796): stop iOS zooming the page when a text field is focused by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1797
* feat(#1798): pin the organise head above the sidebar scroller, collapse it on scroll by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1799
* fix(#1802): the sidebar subtag pill counts tags at every level below by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1803
* fix(#1801): organise feed rows keep their names at narrow widths by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1804
* fix(#1800): OPML import keeps up to three tag levels by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1806
* fix(#1805): social import locks first; tag names compare accents, not case by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1807
* Chapters for YouTube videos and podcast episodes (#1808, #1496) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1811


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.1...v1.6.2

## [v1.6.1] - 2026-10-24

## What's Changed
* feat(#1762): create tags from the sidebar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1763
* docs: Bluesky in the screenshots; every sidebar shot retaken with a connected account by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1764
* fix(#1766): the show-sidebar button takes the hidden search card's place by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1767
* Drag a tag to nest, un-nest or move it between parents (sidebar + organise) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1768
* test(#1769): fix the two rotted Playwright specs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1770
* feat(sidebar): pin the search card while the sidebar scrolls by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1773
* feat(#1771): tag picker as a combobox with suggestions and a touch sheet by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1774
* fix(#1775): reload quietly after organise and sidebar writes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1776
* Mark an expanded sidebar card's head with a full-bleed band by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1778


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.6.0...v1.6.1

## [v1.6.0] - 2026-10-23

### Highlights

**A redesigned sidebar.** Every section of the sidebar is now its own card:
search and the main actions sit in a card at the top, your smart views, tags,
feeds and social networks follow in their own groups, and the reading settings
(text size, brightness, layout, theme) live in a footer card. Counts line up
along the right edge, feeds you have left out of saved searches are marked
with an eye badge, and on a phone the sidebar opens as a full-height sheet
with roomier rows and Move up / Move down for tags in organise mode.

**Parent tags.** A tag can now sit inside another tag, one level deep.
Selecting the parent lists, counts, marks read and refreshes the feeds of the
parent and of all its children; the sidebar shows the child tags nested
inside their parent, and OPML export and import keep the nesting.

## What's Changed
* docs(#1752): drop the one-time GHCR visibility step by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1757
* feat(#1736): one level of parent tags by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1753
* fix(#1755): prefix the source's layout class so the row card styles stop reaching it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1756
* feat(#1749): sidebar redesign — grouped cards (design B) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1758
* docs: refresh the screenshots after the sidebar redesign; phones in a frame by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1759
* docs: v1.6.0 highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1760


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.5.5...v1.6.0

## [v1.5.5] - 2026-10-23

## What's Changed
* feat(#1752): publish prebuilt release images to GHCR and pull them on install/update by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1754


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.5.4...v1.5.5

## [v1.5.4] - 2026-10-23

## What's Changed
* fix(#1745): pill names survive the audio actions in every entry layout by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1746
* feat(#1747): typed searches follow the selected reading layout by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1748
* fix(#1750): updates pull patched base images before rebuilding by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1751


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.5.3...v1.5.4

## [v1.5.3] - 2026-10-22

## What's Changed
* Exclude feeds and social networks from saved searches by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1743


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.5.2...v1.5.3

## [v1.5.2] - 2026-10-21

## What's Changed
* fix(#1731): an opened post shows the like its network reports by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1732
* test(#1733): brightness e2e expects the #1691 dark media factor by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1734
* feat(#1735): Tags and Feeds headers open a combined list with a count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1738
* feat(#1737): show Substack comments in the article view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1739
* feat(#1740): jump to the in-app comments from the article header, with their count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1741


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.5.1...v1.5.2

## [v1.5.1] - 2026-10-20

## What's Changed
* fix(#1715): recognise the labrador bot challenge; always offer Retry in the reader fallback by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1717
* fix(#1716): the share menu opens the action sheet on coarse pointers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1721
* fix(#1720): the thumb card's meta row spans the card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1722
* fix(#1718): show the list's wait overlay while a search is being saved by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1719
* fix(#1723): a subtle keyboard-only focus ring by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1724
* Open comment link cards in the reader; one signed reader endpoint (#1725) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1726
* refactor(#1728): generic names for the frontend's signed-URL reader layer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1729
* fix(#1727): a timeline post with replies is queued for its self-thread by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1730


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.5.0...v1.5.1

## [v1.5.0] - 2026-10-19

### Highlights

**Bluesky and Mastodon, built in.** Connect your accounts in Settings → Social
Media and manage what you follow from the reader: your home timeline, lists,
custom feeds and the people you follow, with your lists kept in sync
automatically. Posts show their images, videos, quotes and self-reply threads,
along with live like counts and the replies underneath, and a thumbs up goes
straight back to the network.

## What's Changed
* feat(#1497): github repository, youtube playlist and video links subscribe to their feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1498
* feat(#1500): the page title leads with the count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1501
* feat(#1495): title-less posts get a derived title and read as posts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1503
* feat(#1499): Bluesky posts show their embeds from the public AppView by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1504
* feat(#1505): play feed videos inline on iPhone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1506
* feat(#1508): replace a video the browser cannot play with a link to the original page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1509
* fix(#1507): a page video yields when the body already plays one by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1510
* feat(#1502): link cards for the links a post shares by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1511
* fix(#1518): run the magazine page budget on the settled kinds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1519
* perf(#1512): a link card's head read stops once the page's head has ended by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1520
* refactor(#1513): opening an entry writes nothing by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1521
* feat(#1522): bsky-style media card for image, video and Short posts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1523
* feat(#1525): quoted social-media posts get a link card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1526
* fix(#1527): every link a post shares ends with a card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1528
* feat(#1524): link and media cards for shared entries from any feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1529
* fix(#1524): read a page head up to 1 MB so a YouTube link gets its card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1530
* fix(#1517): a settled entry never takes a pending answer again by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1531
* fix(#1516): a link-card placeholder stops pulsing once the poll gives up by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1532
* feat(#1514): link cards drained in the background, one fetch per completion call by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1534
* feat(#1533): a fediverse remote-profile link subscribes the account's home feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1535
* refactor(#1552): declare the entry row shape once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1564
* refactor(#1551): the server declares what a completion may change, the client takes all of it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1565
* refactor(#1539): one target() replaces the embed providers' matches/normalize/poster/label by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1566
* refactor(#1538): youtube url rules get one home, the entry json ships a short's player url by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1567
* refactor(#1544): one shared character clip and html escape in text support by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1568
* refactor(#1543): one namespaced-child api, one home for feed namespaces by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1569
* refactor(#1542): one enclosure reader and one mime-type mapping by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1570
* refactor(#1537): one guarded redirect path, a budget that counts hops by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1571
* refactor(#1536): split the head read out of HtmlPageFetcher by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1573
* refactor(#1572): rename FaviconFetcher to GuardedImageDownloader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1574
* refactor(#1540): a reader service decides whether an entry has a page to read by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1575
* refactor(#1541): carry one headline value from parser to entity by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1576
* refactor(#1548): module seams for share, link card and bluesky; one owner for a post's provisional link by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1577
* refactor(#1546): one url link text rule for own prose and shared links by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1578
* refactor(#1547): drop share_url and take the share out of EntryLocation by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1579
* refactor(#1545): split ShareLinkCards into a queue runner and an entry card writer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1580
* refactor(#1549): enrichment indexes what it changes; PostEnricher stops signalling failure with null by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1581
* refactor(#1550): one enrichment pass replaces the four EntryListRow loaders by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1582
* refactor(#1561): the backend owns the reader-output version by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1583
* refactor(#1554): one shared EntryDto builder for the specs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1584
* refactor(#1563): EntryBodyService cancels superseded fetches instead of keeping three staleness guards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1585
* refactor(#1553): one home for the open entry, so completions and state patches are written once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1586
* refactor(#1557): share for the pinned blocks, post only for titleDerived, one entry-text module by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1587
* refactor(#1556): pin share blocks once; the slot ladder knows only template kinds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1588
* refactor(#1555): one owner for the magazine card shell by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1589
* refactor(#1562): pin the decorator hand-offs in one spec, one host-fixture helper by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1590
* refactor(#1560): reading scope takes its trailing parts as one ordered list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1591
* refactor(#1559): move the article-body DOM wiring into a provided ArticleBody by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1592
* refactor(#1558): reader media gets one home, HLS a host-owned lifetime by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1593
* fix(#1594): YouTube Shorts play inline in the list on iPhone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1595
* feat(#1597): connect Bluesky and Mastodon accounts (Settings → Social Media) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1601
* Social accounts: import picker for followed Bluesky/Mastodon accounts (#1598) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1603
* fix(#1602): raise the phpunit memory limit to 1G by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1605
* feat(#1599): private Bluesky and Mastodon feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1604
* Rename the social import button to "Select feeds…" by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1617
* Keep a disabled app-button inert and looking off by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1618
* Never collapse an aggregated social feed into a magazine group by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1619
* fix(#1289): triple the entry list's bottom tail past the back-to-top button by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1620
* chore: turn off Claude attribution in commits, PRs and comments by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1621
* feat(#1611): social import dialog with tabs and a state filter by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1622
* Skeleton on panels, themed checkboxes, paged import rows by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1628
* feat(#1600): thumbs up sent to the post's origin by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1627
* Persist a feed's social network instead of classifying it on every read (#1606) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1629
* Fetch private social timelines concurrently through one shared request engine (#1607) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1630
* feat(#1608): one engine run across RSS and private feeds, in staleness order by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1631
* Refresh pass: renew Bluesky sessions inside the one engine run; per-kind lanes; typed slots (#1632) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1633
* feat(#1615): live social counts in the article view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1634
* feat(#1612): quoted posts as nested, playable quote cards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1635
* fix(#1636): send social import follows as identities, not feed URLs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1637
* fix(#1639): clamp post and quote text only for outliers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1640
* fix(#1642): drop the greyed-out style on hidden list entries by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1643
* fix(#1644): hold the reading focus from 30% to 50% of the viewport by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1647
* feat(#1646): complete a link card's preview as soon as it is seen by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1648
* feat(#1645): social posts kept 7 days; admin-set retention windows by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1649
* fix(#1638): escape slashes in request bodies past the host's content filter by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1651
* feat(#1625): social import dialog shows real avatars by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1652
* feat(#1641): autoplay list videos muted, with a per-device setting by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1650
* feat(#1613): imported Bluesky profile feeds show their avatars right away by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1653
* List autoplay: sound carries to later videos on iOS; no controls while autoplaying by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1655
* fix(#1657): social sections stay while organising by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1658
* feat(#1616): show a social post's replies in the article view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1660
* feat(#1659): social sidebar Feeds row with a combined profile list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1661
* fix(#1662): the progress rail spans the comments and approximates them before they load by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1663
* feat(#1664): open link cards in the internal reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1665
* feat(#1666): saved feeds keep favourites; private feeds follow the network hourly by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1669
* fix(#1670): a restore lets the private-feed sync add the lists and feeds back by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1672
* feat(#1668): fold an author's self-replies into the entry by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1671
* feat(#1667): subscribe to Bluesky profiles hidden from logged-out readers through the account session by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1673
* fix(#1656): show a post's own photos, videos and gifs in the article view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1674
* Fold an author's self-replies on social timelines (#1675) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1676
* Manage feeds: untick to unsubscribe, open it from the sidebar (#1677) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1678
* fix(#1679): each unread badge counts its own scope by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1680
* refactor(#1681): raw unread counts built from the list's scope rules by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1682
* feat(#1684): label the link card's open-in-reader button on desktop by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1685
* refactor(#1683): unread totals after a read come from the server by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1686
* fix(#1688): link card's open-in-reader label is white and tight by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1689
* refactor(#1687): mark-read badges come from the server recount by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1690
* fix(#1691): stronger picture dimming in dark mode by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1692
* fix(#1693): social like button is green only when liked by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1694
* feat(#1695): like social comments and show their counters by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1696
* fix(#1697): mark everything above as read shows the wait cue at once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1698
* fix(#1701): hide the Discussion link when it repeats Open original by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1702
* fix(#1700): the For You badge follows the server's unread totals by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1703
* feat(#1704): Mastodon followed tags and trending posts as private feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1706
* feat(#1699): share the article link from a json-configured menu by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1709
* refactor(#1705): drop the unread social_account.last_synced_at column by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1710
* fix(#1707): name the tab after the link reader's page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1711
* feat(#1708): open a gap between tags while a tag is dragged on organise by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1712
* docs(#1713): prepare v1.5.0 release highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1714


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.4.1...v1.5.0

## [v1.4.1] - 2026-10-10

## What's Changed
* feat(#1477): stop asking the profile prompt for topics to avoid by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1478
* Cinema mode for landscape videos by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1480
* feat(#1481): embed shape comes from the backend providers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1483
* refactor(#1484): a core-element object holds each dialect's namespace by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1485
* refactor(#1482): one rule owns the article's tail padding by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1486
* fix(#1487): enclosure and category reads stay in the dialect namespace by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1488
* fix(#1489): rss channels are core children of the root by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1490
* fix(#1492): RSS 1.0 root detection checks the RDF namespace by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1493
* fix(#1491): RSS items are entries only where the spec puts them by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1494


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.4.0...v1.4.1

## [v1.4.0] - 2026-10-09

### Highlights

**YouTube channels you can watch.** Paste a channel link such as
`https://www.youtube.com/@ScreenCrush` into "Add feed" and the reader offers
the channel's feed under the channel's name. Each new video plays right in the
reader, with its description beneath. Shorts play in a portrait player and
carry a Short badge in the list.

## What's Changed
* fix(#1458): restore line breaks in text pasted into a paragraph by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1460
* YouTube channels: playable video entries, Shorts in portrait, channel-named discovery by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1465
* fix(#1462): cap Jest workers so the frontend container survives a full run by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1468
* fix(#1464): type-check the app program in npm run check by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1469
* fix(#1467): read RSS core elements in their own namespace so prefixed elements no longer shadow them by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1470
* fix(#1463): promote an image entry out of a text slot instead of hiding its image by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1471
* refactor(#1466): route and crop portrait covers by their real aspect, not by isShort by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1472
* refactor(#1473): parser child lookups through XmlHelper by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1474
* docs(#1475): prepare v1.4.0 release highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1476


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.3.1...v1.4.0

## [v1.3.1] - 2026-10-08

## What's Changed
* docs: podcast and SoundCloud screenshots, Listening section in the README by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1441
* feat(#1444): reader fallback note says why per reason by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1445
* feat(#1442): big player behind the mini bar's artwork by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1446
* fix(#1447): a plain-text feed body keeps its line breaks by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1448
* feat(#1449): show an audio entry's duration left of its play button by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1450
* Add feed: an Apple Podcasts show link subscribes to the show's RSS feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1451
* feat(#1453): Podcasts and Podcasts (DE) catalog categories by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1454
* feat(#1452): parse feeds as a stream, one DOM per entry by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1455
* feat(#1452): a 20 MB feed cap, and a too-large reason instead of unreachable by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1456
* fix(#1442): the big player's bottom row stays under the controls by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1457


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.3.0...v1.3.1

## [v1.3.0] - 2026-10-07

### Highlights

**A full podcast experience.** The audio player now plays a playlist with
episode artwork, previous and next, and a panel to reorder or remove episodes.
The next episode loads ahead of time, so it starts the moment the current one
ends. Play and Add to playlist buttons sit right on each audio entry in the
list, magazine and compact views. Episodes and feeds show the artwork their
podcast declares.

**SoundCloud feeds.** Paste a SoundCloud profile link into "Add feed" and the
reader offers that account's RSS feed.

## What's Changed
* fix(#1423): release the saved-searches in-flight guard when a load fails by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1424
* refactor(#1425): name HTTP statuses with Response::HTTP_* constants by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1426
* feat(#1427): discovery offers a SoundCloud profile's RSS feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1430
* feat(#1428): an audio-first entry whose page holds no article shows no fallback note by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1431
* feat(#1432): podcast artwork is the image of an episode and the fallback of a feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1433
* feat(#1429): audio playlist with artwork, previous/next, reorder and add-to-playlist by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1435
* feat(#1436): play and add to playlist from the list rows by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1437
* feat(#1434): drop the in-body duplicate of the enclosure player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1438
* docs(#1439): prepare v1.3.0 release highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1440


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.2.1...v1.3.0

## [v1.2.1] - 2026-10-06

## What's Changed
* fix(#1419): ramp the worker's refresh batch up after a restart by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1421
* feat(#1420): retry list reads that fail with 502, 503 or 504 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1422


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.2.0...v1.2.1

## [v1.2.0] - 2026-10-06

### Highlights

**More models can score your feed.** For You now works with rerankers and other
scoring models from any provider, not just Jev.

**Pick models by what they do.** The AI settings first ask whether you want a chat
model or a scoring model, then tag each option and explain what its score means.

**A new glass rim look.** Cards, dialogs, settings and the reader all share a
subtle glass rim, with a matching treatment for magazine images and a darker
shade in dark mode.

**Small fixes.** Dropdowns draw their chevron cleanly, fields keep their focus
ring, and the debug logs are easier to read.

## What's Changed
* refactor(#1395): the scoring protocol seam by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1398
* feat(#1396): decision models from any provider and a kind-first model picker by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1399
* feat(#1397): rerankers through the rerank protocol by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1400
* refactor(#1394): review and simplify pass over the scoring-providers series by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1401
* feat(#1402): Liquid Glass rim on bordered surfaces by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1403
* feat(#1404): glass rim on magazine images in airy style by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1405
* feat(#1406): stronger glass rim on airy magazine images by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1407
* feat(#1408): raise the airy image rim strength by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1409
* feat(#1410): soften the airy image rim to 4x by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1411
* feat(#1412): darker dark-mode shade on the airy image rim by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1413
* fix(#1414): airy images get the same rim as boxed cards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1415
* docs: refresh the screenshot collection on a demo account by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1416
* docs(#1417): prepare v1.2.0 release highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1418


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.1.2...v1.2.0

## [v1.1.2] - 2026-10-05

## What's Changed
* feat(#1384): saved-search terms shape the For You profile by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1385
* fix(#1386): a provider's error status carries the provider's reason by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1389
* fix(#1387): a rejected request fails the run at once by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1390
* fix(#1388): a model that refuses suppressed reasoning is retried without it, and remembered by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1391
* feat(#1392): the list shows the progress rail on a phone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1393


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.1.1...v1.1.2

## [v1.1.1] - 2026-10-04

## What's Changed
* fix(#1368): for-you reload after a run keeps the unread filter by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1369
* fix(#1370): for-you stop is a danger-tinted list action by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1371
* fix(#1372): for-you show progress is a list action by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1373
* fix(#1374): report a blank screen with the state that explains it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1376
* fix(#1379): the worker waits for the migrations by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1381
* fix(#1378): update.sh decides from the deployed commit, not the checkout by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1380
* fix(#1375): judge an error event with no error by the event's location by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1377
* feat(#1382): text-size control for lists and articles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1383


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.1.0...v1.1.1

## [v1.1.0] - 2026-10-03

### Highlights

**A second engine for For You.** Recommendations can now come from Jev, a hosted
decision model, as well as from a language model. Jev scores each article
directly; it gives no written reasons. Each Jev connection keeps its own
settings.

**Comments in the reader.** Reddit posts show their discussion below the article.
Other feeds that publish a comments feed get a "Load comments" button, and a
Discussion link appears whenever a feed names one. Reddit posts no longer
trigger a fetch of the linked page.

**Images that load, at the right size.** Images that a site refuses to show on
other websites now load through the server. When a feed offers several sizes of
an image, your browser picks the one that fits the screen, so phones download
less and retina screens look sharp.

**Read oldest first.** Any list can switch between newest first and oldest
first, which suits serials and catching up on a backlog. Each list remembers its
own choice.

## What's Changed
* fix(#1135): start the entry list empty for a new account by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1136
* fix(#1138): step the article reading focus down past the plateau by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1139
* feat(#1140): entry comments feeds, and a Reddit platform rule by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1142
* feat(#1143): per-view newest/oldest-first sort toggle by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1145
* fix(#1146): disable HTTP/2 server push on the HTTP client transport by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1147
* fix(#1150): reading focus over the comments section by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1151
* fix(#1152): unify keep and favourite toggles — grey hollow off, green filled on by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1153
* fix(#1154): make the list count follow the unread switch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1174
* fix(#1173): give the Docker stack its own kernel cache by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1175
* refactor(#1160): one domain-failure → problem+json mapping by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1176
* refactor(#1165): typed failures and outcomes instead of null, bool and magic strings (PR A) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1177
* refactor(#1165): requireId() replaces silent id coercion, guarded by PHPStan by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1178
* refactor(#1170): queries live in src/Repository by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1179
* refactor(#1157): thin controllers — persistence and entity mutation move into services (PR A) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1180
* refactor(#1157): thin controllers, part B — lookups, decisions, response assembly and commands leave controllers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1181
* refactor(#1158): domain code no longer touches Symfony HTTP (part 1 of 2) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1183
* refactor(#1158): services return typed values; controllers map them (part 2 of 2) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1184
* refactor(#1164): intention-revealing methods for Feed, User and EntryState (part A) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1185
* refactor(#1164): intention-revealing entity methods (part B) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1186
* refactor(#1167): flags, string modes and missing value objects by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1187
* refactor(#1167): user-scoped repository methods take the owner first by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1188
* refactor(#1168): shared text, URL, JSON-LD, base64url and header helpers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1189
* refactor(#1168): shared queries, clocks, config, console options and test fixtures by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1190
* refactor(#1159): split the proxy admin service from the runtime proxy by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1191
* refactor(#1159): Grafana and mail settings split into admin and runtime sides by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1192
* refactor(#1182): services take service values, not request DTOs (part A) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1193
* refactor(#1182): response mappers, store serialisers and shared value homes (part B) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1194
* refactor(#1162): the completion transport moves to Service/Ai, Service/Recommendation splits in four by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1195
* refactor(#1162): one tick context, one catch envelope, one wave context by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1196
* refactor(#1162): one answer budget, recorded calls settled without a flag by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1197
* refactor(#1162): run status, call phase and verdict are enums; the debug-log rows carry values by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1200
* refactor(#1163): reading state moves to service/reading behind one read marker by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1201
* refactor(#1163): typed parse failure; the reader body cleaner is an ordered pipeline by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1203
* refactor(#1163): extraction failures are an enum; the extractor is orchestration behind an entry-hints seam by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1204
* refactor(#1166): the refresh runner splits into an outcome persister, a refresh pass and the housekeeping by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1205
* refactor(#1166): entry construction and the catalog import get their own collaborators by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1206
* refactor(#1166): the restore loader loses begin(), bulk subscribe gets a per-batch object by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1207
* refactor(#1161): the Service modules lose their dependency cycles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1208
* refactor(#1161): PHPStan rules keep the service module graph acyclic by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1209
* refactor(#1202): ServiceRoleRule reports every class outside its role, report-only by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1210
* refactor(#1202): interfaces end in Interface and live in a folder with their implementations by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1211
* refactor(#1202): factories live in Factory/, and build-and-save services hand construction to one by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1212
* refactor(#1202): models A to P live in Model/ and take the Model suffix by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1213
* refactor(#1202): models Q to Z live in Model/ and take the Model suffix by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1214
* refactor(#1202): per-call objects live in Pass/, static helpers in Support/ by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1215
* refactor(#1202): services are final readonly; stateful ones reset between messages or say why not by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1216
* refactor(#1202): every event listener ends in Listener; listener and handler names are enforced by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1217
* refactor(#1202): ServiceRoleRule fails the build on every role by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1218
* refactor(#1169): persistence classes are final by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1219
* refactor(#1169): strict types everywhere; stateless classes are final readonly by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1220
* refactor(#1169): collaborators are injected, never defaulted or located by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1221
* refactor(#1169): the reader's policies are injected services by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1222
* refactor(#1169): the remaining policies are injected services by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1225
* Show a mascot on the "You're all caught up" empty state by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1199
* refactor(#1169): test and rule consistency by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1226
* refactor(#1169): one reorder lookup, owner-first ids, typed results by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1228
* refactor(#1169): shared values have ruled homes; the recommendation suppressions go by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1229
* refactor(#1172): the entity manager is $entityManager by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1230
* refactor(#1172): names outside the service layer say what they hold by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1231
* refactor(#1172): the service modules A to M name what they hold by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1233
* refactor(#1172): the service modules N to Z name what they hold; the change marker names its file by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1234
* refactor(#1172): the tests outside tests/Service name what they hold by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1235
* refactor(#1172): the service tests name what they hold; the naming rule is enforced by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1236
* chore(#1171): a guard that caps comment blocks at three lines of prose by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1237
* chore(#1171): OAuth and event-listener comments follow the comment rules by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1238
* chore(#1171): security, auth and passkey comments state invariants by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1239
* chore(#1171): account, admin and settings comments meet the comment rules by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1240
* chore(#1171): mail and worker comments state invariants only by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1241
* chore(#1171): the http layer's comments follow the comment rules by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1242
* chore(#1171): comment sweep G — admin controllers, commands, controller tests by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1243
* chore(#1171): comment sweep H — repositories and their tests by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1244
* chore(#1171): comment sweep i, entities, doctrine, enums and kernel by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1245
* chore(#1171): comment sweep J — test support, e2e suite, root test files by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1246
* chore(#1171): comment sweep k — ai, ingest, image, sanitizer, opml, catalog by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1247
* chore(#1171): comment sweep l, backup and search by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1248
* chore(#1171): comment sweep M, reader support folders by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1249
* chore(#1171): comment sweep N, Reader root by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1250
* chore(#1171): comment sweep O, Reader tests by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1251
* chore(#1171): comment sweep P, fetch, html and scraper by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1252
* chore(#1171): comment sweep Q, Parser and ReaderAudit by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1253
* chore(#1171): comment sweep R, subscription, feed and reading by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1254
* chore(#1171): comment sweep S, discovery, refresh, retention, preview by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1255
* chore(#1171): comment sweep T, recommendation runs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1256
* chore(#1171): comment sweep U, recommendation source, clock by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1257
* chore(#1171): comment sweep V, Recommendation tests by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1259
* chore(#1171): comment sweep W, the PHPStan rules and backend config; the allow-list goes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1260
* docs(#1258): the design spec and the README-linked docs match develop by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1261
* fix(#1263): the OAuth flow cookie always carries Secure by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1272
* refactor(#1269): small src cleanups by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1273
* test(#1266): EntryPrunerTest cap tests bind, a misnamed test, a wrong reason, two notes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1274
* chore(#1270): config cleanups: CastInt ignores, public test services by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1275
* test(#1265): every admin route sits under /api/admin/ and refuses a non-admin by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1277
* chore(#1276): faster backend CI jobs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1278
* fix(#1279): the test bootstrap refuses to run outside APP_ENV=test by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1280
* fix(#1267): a run's views refuse writes once the run ended by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1281
* refactor(#1268): one substantial-prose check, one emptied-wrapper walk, remove() by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1282
* fix(#1262): the e2e rot check boots the stack with tracing off by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1283
* chore(#1232): drop unreachable catch types in FaviconFetcher by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1284
* test(#1224): pin tag parity between the test and prod containers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1285
* fix(#1223): a consolidation the provider keeps cutting degrades to the picks it finished by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1286
* fix(#1287): e2e runs send their mail to Mailpit, never through the saved mail server by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1288
* fix(#1289): list views get a bottom tail clear of the back-to-top button by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1290
* fix(#1291): no article fetch for any Reddit entry by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1292
* feat(#475): proxy article images the browser cannot load by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1293
* Forbid variables acting as class or method names in src by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1295
* fix(#1296): proxy removePassword keeps unsaved typed edits by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1305
* chore(#1297): lint baseline mirroring the backend gates by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1307
* refactor(#1298): each module in the layer that owns it; boundaries rule is an error by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1308
* refactor(#1299): one home for confirm dialogs and failure messages by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1309
* refactor(#1300): HTTP only through api files by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1310
* refactor(#1301): settings endpoints and shapes live in settings by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1311
* refactor(#1302): entry actions reach the shell without forwarding by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1312
* refactor(#1303): split the reader shell into six services by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1313
* refactor(#1304): full names, comment trim; naming rules are errors by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1315
* refactor(#1314): folders by concern for core, settings, admin and reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1316
* refactor(#1317): size and complexity rules become errors by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1318
* test(#1319): admin sign-in wait gets 15 s under parallel load by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1320
* refactor(#1306): comment length is a recommendation, not a PHPStan rule by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1321
* fix(#1322): caught-up list hides the to-top and mark-above-read buttons by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1323
* fix(#1324): list images skip the proxy; images are verified, not trusted by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1325
* chore(#1326): parallel frontend CI and a clean green run by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1327
* refactor(#1328): remove OpenTelemetry tracing and Pyroscope profiling by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1329
* feat(#1330): responsive feed images by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1331
* fix(#1332): article actions take a tap during scroll momentum by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1333
* revert(#1332): the momentum-tap fix did not fix the tap by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1334
* fix(#1332): the article chrome floats outside the scroller by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1335
* fix(#1336): the phone's article scroller leaves the scrollbar to the rail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1337
* test(#1338): e2e specs build entries and sign in through the shared support helpers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1339
* refactor(#1344): recommendation engine seam by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1346
* refactor(#1345): engine prerequisites for jev by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1347
* feat(#1345): jev as a second recommendation engine by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1348
* Each Jev connection keeps its own profile connection (#1349) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1350
* For You profile: generate independently of recommendation runs (#1351) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1352
* Profile settings live on the AI settings page (#1353) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1354
* Profile group on Settings → AI starts collapsed (#1355) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1356
* The profile debug log sits inside the Profile group (#1357) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1358
* Article descriptions in the LLM prompts are a fixed 1,000 characters (#1359) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1360
* fix(#1361): floor the For You bar at the phase-weighted finished share by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1362
* feat(#1363): send the reader's favorites in the Jev state by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1364
* docs(#1366): prepare v1.1.0 release highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1367


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.16...v1.1.0

## [v1.0.16] - 2026-09-23

## What's Changed
* feat(#1109): recover card images via https-upgrade and background verify by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1110
* fix(#1112): name the web server's reply when it is not problem+json by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1113
* Recess an expanded tag's feeds and saved searches onto a sunken surface by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1115
* Persist saved-search membership in a table, filled by an incremental sweep by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1117
* Saved-search slug routing and membership pill (#1118) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1120
* fix(#1119): guard sidebar hover styles behind (hover: hover) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1121
* fix(#1122): restore saved-search list header actions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1123
* test(#1124): fix the combined saved-search e2e after #1118 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1125
* feat(#1126): keep the unread filter in localStorage instead of the URL by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1128
* feat(#1129): one pill list for tags and saved searches by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1130
* fix(#1127): list header adapts to its own width by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1133
* fix(#1132): interpolate the kicker-line container threshold by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1134


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.15...v1.0.16

## [v1.0.15] - 2026-09-20

## What's Changed
* fix(#1088): drop the fragile image side of DuplicateBlockCollapser by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1089
* fix(#1091): drop placeholder-only teaser carousels, recover lazy galleries by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1092
* refactor(#1090): share one raw-page parse across the media sources by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1093
* fix(#1094): mount the reader directory read-only into the php container by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1095
* perf(#1096): narrow the MetaRefreshTarget pre-check to refresh metas by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1097
* perf(#1098): drive attachDuplicates from idx_entry_url_hash via a generalized plan-hint walker by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1103
* perf(#1099): bound the sparse-tag list walk with an unhinted fallback by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1104
* perf(#1101): gzip both Docker stacks, cache-header the prod bundles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1105
* perf(#1102): engine-backed saved-search badges with a database fallback by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1106
* perf(#1100): drop contentHtml from list responses; server excerpt + body on open by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1107


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.14...v1.0.15

## [v1.0.14] - 2026-09-19

## What's Changed
* feat(#1080): mark everything above the scroll position as read by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1082
* fix(#1083): inject the backup byte ceiling so its tests stop building 64 MB fixtures by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1084
* Manual sidebar hide/show toggle for wide layouts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1086
* fix(#1081): restore the reader hero above a leading decorative icon by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1087


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.13...v1.0.14

## [v1.0.13] - 2026-09-18

## What's Changed
* feat(#1069): limit null-coalescing chains by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1070
* Style article FAQ disclosures and expand them by default by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1072
* feat(#1073): split account backups into parts, restore one part per request by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1074
* feat(#1075): add Symfony AI Mate for agent runtime inspection by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1076
* Reading focus: split a screen-tall paragraph into sections (#1077) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1078


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.12...v1.0.13

## [v1.0.12] - 2026-09-16

## What's Changed
* fix(#1061): repair the three rotted e2e specs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1062
* fix(#1063): raise backup upload ceiling to 64M by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1065
* Handle provider 429 during recommendation runs: wait, retry, throttle (#947) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1067
* fix(#1064): stream restore uploads through temporary files by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1068


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.11...v1.0.12

## [v1.0.11] - 2026-09-15

## What's Changed
* fix(#1046): raise the mark-all-read loading cue on confirm by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1047
* Embed a video the source page injects only with client-side script (#1048) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1049
* Render Vimeo embeds: generate the reader allow-list from the embed providers (#1048) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1050
* fix(#1051): keep every in-body embed when their posters share a stem by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1052
* feat(#1053): render Spotify and Dailymotion embeds through extraction by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1054
* Render ZDF inline videos seeded from their player configs (#1055) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1056
* Treat related-content teasers as page chrome (#1058) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1059
* Let a media control keep its own horizontal drag (#1057) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1060


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.10...v1.0.11

## [v1.0.10] - 2026-09-14

## What's Changed
* fix(#967): flag Ghost registration-wall previews as paywalled by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/968
* Restore the last reader location after sign-in, sign-out and settings (#969) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/970
* fix(#971): saved-search result headers match list actions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/972
* feat(#973): rank the combined saved-searches list through Meilisearch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/974
* feat(#496): cross-feed duplicate collapse with provenance footer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/980
* refactor(#975): unify DuplicateCollapseDql on one semi-join by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/981
* Reading-focus dim: observe geometry instead of enumerating triggers (#982) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/985
* feat(#983): Grafana observability — logs to Loki, traces to Tempo by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/986
* feat(#984): frontend error logging to Grafana Loki by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/987
* fix(grafana): keep the provisioned dashboard when its bind mount is empty by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/988
* feat(grafana): full-width frontend and backend error log panels by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/989
* feat(grafana): tracing on by default, trace-link fix, error-log dashboard tweaks by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/992
* fix(#994): strip Webtrekk wt_ tracking params in URL normalizer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/995
* fix(#996): route reader list errors through the shared banner with retry and dismiss by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/997
* feat(#993): continuous and per-request profiling with Pyroscope by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1001
* fix(#1003): SAPI-aware Loki delivery — spool off the request path on cgi-fcgi by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1004
* fix(#1002): drop related-article teaser grids before readability by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1005
* Separate the trailing author bio from the article body by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1007
* fix(#1006): log any client error readably; identity dedupe; no data leak by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1008
* fix(#999): keep "also published in" popover inside the viewport on mobile by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1009
* fix: drop browser-injected errors from client-error reporter by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1010
* feat(#1011): per-route performance dashboard, with method and query spans by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1014
* fix(#1012): cache the grafana_settings row off the request hot path by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1016
* chore: run the Docker test leg with OpenTelemetry off by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1015
* fix(#1013): pin MAILER_FALLBACK_DSN for the Docker/MySQL test leg by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1017
* feat(#998): flag Memberful-gated articles as paywalled previews by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1018
* feat(#1019): mirror the list-view action style in the article header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1020
* fix(#1021): keep in-flight optimistic state across a list reload by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1022
* fix(#501): stop a load-more append from stalling the list mid-scroll by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1023
* fix(#1025): dial fetch concurrency per host and free a crashed tick's lock by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1026
* feat(#953): persist and display feed-declared entry categories by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1027
* refactor(#1028): remove $userId tramp-data warning in SavedSearchEntryRepository by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1029
* fix(#1030): restore reader subheadings and horizontal rules by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1031
* fix(#1032): keep distinct stock images the collapser dropped as duplicates by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1033
* refactor(#1034): share the tag picker across the feed dialogs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1035
* fix(#1024): update list-scroll-reset settings-trip spec for #969 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1036
* fix(#501): drop the resting translateY(0px) from the list scroller by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1037
* fix(#1038): report only same-origin bundle errors, drop navigation aborts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1039
* fix(#1041): make AdminGrafanaControllerTest order-independent by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1043
* fix(#1040): drive the entry list join from entry for the fan-in views by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1042
* feat(#1044): compile opentelemetry+excimer only when observability is on by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/1045


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.9...v1.0.10

## [v1.0.9] - 2026-09-09

## What's Changed
* fix(#955): keep a photo readability strips with its lightbox button by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/956
* Show and sort feed refresh times on Organise (#957) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/958
* fix(#959): drop silent text-to-speech widgets from the reader body by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/960
* fix(#961): recover more slideshows, their captions, and the media-only lede by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/962
* fix(#963): collapse responsive duplicate dek and lead image in the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/964
* fix(#965): promote a bare <img>'s widest srcset rendition over an LQIP src by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/966


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.8...v1.0.9

## [v1.0.8] - 2026-09-08

## What's Changed
* Rebuild inline media teasers the extraction orphans (#948) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/949
* fix(#950): defer hls.js attach to first play so the HLS poster shows no spinner by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/951
* fix(#952): stop a badly shaped poster from collapsing a reader video by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/954


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.7...v1.0.8

## [v1.0.7] - 2026-09-08

## What's Changed
* About page: reading stats with graphics + richer identity content by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/897
* fix(#898): detect the faded-paragraph paywall gate (ZEIT+) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/900
* fix(digest): land "Open in the reader" on the saved searches list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/899
* Strip leading article-head furniture from the reader (#901) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/905
* fix(#903): drop dead narration duplicate, mark and compact the narration player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/909
* fix(#907): keep the page hero above a top-placed narration player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/910
* fix(#908): trust isAccessibleForFree for the paywall verdict by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/911
* Keep feed media: entry media[] + attachments[] (#906) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/912
* feat(#913): rescue a poster-less video with the feed-declared poster by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/917
* feat(#914): trust feed-declared kind/dimensions in the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/918
* Podcast/audio player for entry attachments (#915) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/919
* Dedicated Pictures / Videos / Audios media views (#916) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/920
* Revert #916 media views by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/921
* Strip NPR embed-code widget from reader content (#922) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/924
* Fill the column with substantial reader images (#923) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/925
* Detect slideshows and recreate them as swipeable carousels (#926) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/927
* Fix slideshow swipe conflict + slide transitions (#928) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/929
* Keep each slideshow slide's caption text and link (#930) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/931
* fix(#932): relay recipe-fact blocks to a reader-styled facts figure by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/933
* Reader fallback: retry link and expandable real error detail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/936
* feat(#935): batch-size dropdown, drop recommendation settings from backup by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/937
* fix(#894): recover noscript images and restore the lead image inline with its caption by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/939
* fix(#938): fall back to a direct connection on a proxied refusal status by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/940
* Reader: follow meta-refresh interstitials and reject 200 challenge bodies (#892) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/941
* chore(#770): untrack SDD execution-plan notes committed against .gitignore by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/943
* fix(#904): decode pages whose charset only the HTTP header declares by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/942
* feat(#893): cap concurrent feed requests per host in the refresh sweep by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/944
* fix(#945): unblock e2e gate-pinning and clear PHPUnit stub notices by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/946


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.6...v1.0.7

## [v1.0.6] - 2026-09-06

## What's Changed
* fix(#880): actionable proxy failures, egress IPv4 forcing, in-form pitfalls note by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/881
* feat(#882): automated-email failure pill + recent-error log in admin Mail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/883
* fix(#882): reset stale test result, timestamp failure rows, nav badge for outgoing mail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/884
* fix(#886): make the digest email fluid and readable on iPhone Mail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/887
* refactor(#886): digest email from Twig templates + tighter padding by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/888
* fix(#886): full-bleed digest card (drop the outer side frame) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/889
* fix(#886): digest sheet full-width on Apple Mail (restore width:100%) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/890
* fix(#886): body padding 0 so iPhone Mail drops its reading inset by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/891


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.5...v1.0.6

## [v1.0.5] - 2026-09-06

## What's Changed
* feat(#473): syntax highlight reader code blocks by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/870
* feat(#727): prune stale passkeys from the browser with the WebAuthn Signal API by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/871
* fix(#872): move a feed between tags instead of duplicating it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/873
* feat(#874): a feed moved between tags lands at the drop position by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/875
* Rank and cap saved searches in the sidebar (#876) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/877
* fix(#878): stop leaking the stored proxy password's last characters by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/879


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.4...v1.0.5

## [v1.0.4] - 2026-09-05

## What's Changed
* fix(favicon): match the header mark, theme-aware in dark mode by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/865
* fix(#866): make the mobile drawer and settings menu mutually exclusive by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/867
* fix(#868): drop the add-feed tag picker's nested scroller by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/869


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.3...v1.0.4

## [v1.0.3] - 2026-09-05

## What's Changed
* fix(#842): don't strand new code against an un-migrated schema on prod update by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/844
* Admin mail settings refinements (#845) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/846
* Unhealthy feeds list in user settings (#847) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/848
* feat(#849): expand-in-place health rows and error-first retry modal by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/852
* feat(#853): add warning/danger border role tokens by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/854
* feat(#855): paywall notice at the top, in a shared warning box by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/856
* fix(#857): strip illegal XML control characters before parsing by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/858
* fix(#859): corroborate paywall declaration with the extracted content by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/860
* fix(#861): pin proxied SMTP send to IPv4 for local resolution by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/862
* fix(#501): keep list scroll handling out of the Angular zone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/863


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.2...v1.0.3

## [v1.0.2] - 2026-09-04

## What's Changed
* docs: refresh screenshots and add a gallery page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/835
* feat(#834): admin-configurable outgoing mail by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/836
* refactor(#837): one instance-secret cipher behind the three domain ciphers by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/839
* refactor(#838): share the settings draft service, saved toast and probe styles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/840
* feat(#841): guide Gmail users to an App Password on a failed mail test by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/843


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.1...v1.0.2

## [v1.0.1] - 2026-09-04

## What's Changed
* fix(#814): never let a blocked cache upgrade hold the reader hostage by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/815
* perf(#456, #455): batch the restore's feed lookup and post-insert id read-back by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/817
* fix(#816): quiet the search indexer when no engine is configured by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/818
* fix(#819): read media and density when picking a <picture> source by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/820
* fix(#821): size the saved-search pill to its term, not to fixed bounds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/822
* fix(#823): use the selected layout for saved searches by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/824
* refactor(#826): trim verbose comments and compress docblock prose (backend) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/829
* refactor(#827): trim verbose comments and docblock prose (frontend) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/828
* fix(#830): stop the mobile search-scroll spec from racing its own scroll events by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/831
* feat(#832): sidebar brightness control with automatic contrast by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/833


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v1.0.0...v1.0.1

## [v1.0.0] - 2026-09-03

### Highlights

**Manage feeds together.** The new Organise page brings feeds and tags into one
place. Select several feeds to change tags or unsubscribe in one action. Choose
which feeds appear in All items and For You, individually or in bulk.

**Improved support for embedded audio and video.** Play more embedded audio and
video directly in the reader, including streaming video.

**More control over your reading layout.** Choose between boxed cards and the
new airy magazine style. Resize the desktop split view by dragging the divider.
Search results now support reading articles alongside the results list.

**Email digests.** Receive new unread articles from selected saved searches in a
daily or weekly email.

**Passkey sign-in.** Sign in with a passkey on supported devices when your
administrator enables the feature.

**Better search and saved views.** Use quotation marks to search for an exact
phrase. Open all saved searches as one combined view, with duplicate matches
shown only once.

## What's Changed
* fix(#634): lead the GitHub Release body with the Unreleased Highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/635
* fix(#638): phase-weighted recommendation ETA from run-log history by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/640
* fix(#641): lift the scroll-to-top button clear of the run toast on mobile by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/642
* fix(#643): reset fetch interval on new items, cap grow-on-empty at 2h by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/644
* fix(#645): drop the saved-search unread badge when a matching entry is read by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/646
* fix(#647): flatten a picture to its image so no source overrides it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/648
* Desktop: show search results in split view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/649
* fix(#639): show the feed hero only when the article has no image by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/650
* fix(#653): suppress the article hero when the body repeats it at another size by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/655
* fix(#654): fall back to the feed body when extraction misses the article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/656
* fix(#657): suppress the reader hero whenever the body carries any image by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/658
* fix: parse blob backup errors by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/660
* refactor(#483): rename EntryState isRead to isHidden by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/661
* fix(#573): classify authorization smoke failures by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/662
* fix(#615): stabilize testing inside git worktrees by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/663
* feat(#666): reset recommendation expert defaults by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/667
* fix(#668): use time-based recommendation progress by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/669
* fix(#670): break mobile search title after prefix by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/672
* Show recommendation expert bounds and validation by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/673
* fix(#664): refresh sidebar counts on selection change by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/674
* fix(admin): make catalog import progress visible by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/676
* fix(#677): reset subscriptions on identity change by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/678
* fix: add borders to mobile list-header actions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/680
* Add a reading focus setting by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/683
* fix(#681): restore the article lead image into the reader body by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/685
* fix(#686): unwrap proxy-CDN image URLs before fingerprinting by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/687
* feat(#636): email digest of saved-search matches by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/689
* fix(#690): pick the widest <picture> rendition, not the LQIP fallback by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/692
* fix(#691): keep the reader off /discover when the subscriptions load fails by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/693
* feat(#688): exclude a feed from All items and from For You by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/694
* refactor(#695): extract SubscriptionController tag-sync into a collaborator by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/696
* refactor(#684): restore reader lead image on the parsed document by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/697
* fix(#698): spin the refresh glyph, not the bordered icon box by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/699
* fix(#700): a toast must not block page scroll by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/701
* feat(#702): quoted queries search the exact phrase by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/703
* fix(#704): make magazine card hover pointer-only by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/705
* fix(#706): read a srcset by the HTML rules, not by splitting on commas by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/707
* feat(#709): show the list count in the tab title and the heading by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/711
* feat(#659): manage feeds in bulk on a new Organise settings page by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/712
* feat(#710): give the For you header the actions every other list has by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/713
* test(#659): raise the mutation score on the bulk-subscription code by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/715
* feat(#708): refresh the sidebar counts on their own every 30 seconds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/716
* chore(#714): remove /settings/tags, Organise replaced it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/717
* fix(#718): stub saved searches in the shape the store reads by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/719
* fix(#721): give the refresh run its own progress by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/722
* Passkey (WebAuthn) sign-in, admin-configured and off by default by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/728
* fix(#721): keep a refresh legible under prefers-reduced-motion by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/729
* feat(#723): a boxed or airy magazine entry design by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/731
* fix(#732): give the airy magazine its own side gutter by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/733
* fix(#721): drop the refresh sheen for a solid bar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/734
* Sidebar poll: static change marker + counts-only endpoint (#720) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/735
* Airy magazine: tint only the content column (#736) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/737
* Serve the sidebar change marker as readable last-updated JSON (#720) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/738
* Fix exact sign-in locators and stabilize E2E tests by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/739
* feat(#725): memoise the instance-settings row per request by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/740
* fix(#724): count only unread picks in the For-You badge by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/741
* feat(#726): HTML digest email by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/742
* fix(reader): strip site-header/nav chrome readability keeps by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/743
* Reader cleanup audit: measure the pipeline across every subscribed feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/745
* Reader cleanup audit: stop reporting chrome that is not there by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/747
* fix(#627): reader chrome cleaners — strip share bars, menus, gated-video chrome by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/753
* fix(#752): distinguish article prefixes from image assets by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/754
* Reader: recover the media the extraction drops, host-agnostically (#748, #750, #755) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/757
* feat(#758): brighter reading surface, translucent chrome, iOS header slide by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/759
* fix(#758): keep reader-view under the 8kB component-style budget by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/760
* fix(#766): stop MeControllerTest trial test from expiring in the past by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/767
* fix(#763): constrain empty feed intro to magazine width by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/765
* fix(#761): improve airy grouped-entry rhythm by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/762
* fix(#764): show public base URL default in placeholder by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/768
* feat(#769): a combined saved-searches view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/772
* fix(#771): let reader images use their natural width by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/773
* fix(#770): remove reader engagement chrome and stop nested promos carding the body by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/774
* fix(#748): place recovered media after the prose block it followed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/776
* fix(#770): keep leading media when the engagement sweep runs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/778
* fix(#748): skip page chrome when discovering an article's media by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/780
* fix(#779): drop a trailing teaser carousel the edge trimmer let through by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/781
* fix(#783): re-measure the sweep's failed articles alone before they count by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/784
* feat(#785): detect a paywalled article and mark the free preview by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/790
* fix(#788): merge media across sources so a declared embed hides no page embed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/791
* fix(#789): keep the photos of a lazy/custom-element/media-classed immersive gallery by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/792
* fix(#782): render a player for HLS-only and Brightcove-only video pages by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/793
* fix(#787): use the WordPress site name for subscriptions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/794
* fix(#782): stream playback follow-up — hls.js-first, stream landing URL, one player per node by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/797
* fix(#795): find a YouTube video declared only as a data-video-id by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/798
* fix(#796): a broadcast video with no og:image takes the still beside its player by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/799
* fix(#800): recover the videos a page names only by a sibling id (derive then verify) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/801
* fix(#786): Substack audio post keeps the subscribe card, the player clock labels and a share link by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/802
* Reader media layers: pin the priority order, delete the dead LinkedFile layer (#756) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/803
* fix(#775): repair the airy light-mode gutter and un-rot two e2e guards by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/804
* fix(#805): project the add-category button into the settings-group header (NG8011) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/806
* build(#807): clear the fixable frontend CI warnings by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/808
* perf(#584): read every saved-search badge's unread ids in one scan by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/809
* feat(#810): drag the split-pane divider to resize both panes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/811
* docs(#812): prepare v1.0.0 release highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/813


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.7.0...v1.0.0

## [v0.7.0] - 2026-08-25

### Highlights

**Saved searches.** Name a search and keep it as a saved view in the sidebar,
next to your tags and feeds. Each one carries a live count that climbs as fresh
articles match it, so you can tell at a glance when new content is waiting.

**Smarter For You recommendations.** Ranking is now a two-step pass: your
reading history is distilled once into a durable taste profile, then each run
scores unread entries against that profile in a single consolidation pass. The
provider prompt cache is warmed with one batch before the concurrent fan-out,
which cuts both latency and cost on every run.

**WordPress REST API support.** When a site exposes the WordPress REST API,
discovery now offers it as a feed source, so you get full articles and images
from WordPress publishers instead of the site's bare RSS feed.

**Optional egress proxy.** Route all outbound fetches through a SOCKS5 or HTTP
proxy, behind a single master switch, with a direct-connection fallback when the
proxy is off.

## What's Changed
* Group top-level Service classes into cohesive subdirectories by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/512
* refactor(reader): migrate normalization to \Dom\HTMLDocument, drop the round-trip by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/521
* refactor(recommendation): split dedup and finalize out of RecommendationRunAdvancer (#338) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/522
* fix(reader): one reload authority for a refresh (#502) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/523
* fix(#520): suppress hero when the body leads with an image by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/524
* feat(parser): find card images in Atom summary and custom <image> elements (#513) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/525
* feat(#515): one-line dek in the magazine compact block by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/526
* fix(#516): route image-less entries with a summary to a dek-showing block by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/527
* fix(#488): fold entry-row actions onto shared app-entry-actions by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/529
* feat(#516): collapse summary-less entries out of the kicker block by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/528
* fix(#484): dedupe ingest on stable URL to defeat volatile GUIDs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/530
* feat(#493): two-step recommendations — distill history into a profile, consolidate in one pass by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/531
* fix(#493): source the connection batch-cap default from the backend by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/532
* fix(#497): document-wide no-referrer policy for body images by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/533
* feat(#495): warm the provider prompt cache with one batch before the concurrent fan-out by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/534
* feat(#518): offer the WordPress REST API as a richer feed alternative during discovery by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/535
* test(#536): skip body-limit agreement check where docker/ isn't mounted by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/537
* fix(#411): translate the reader list heading and add per-view icons by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/538
* feat(#539): show update-available badge in the sidebar version display by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/540
* fix(#542): restore the previous view when a search is closed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/544
* fix(#543): fall back to Atom <id> for the entry URL by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/545
* AI settings redesign: grouped design system + reason/debug decouple (#541) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/546
* feat(#519): render the add-feed preview like the reader by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/548
* fix(#549): title every page from its route by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/551
* fix(#550): let the search field's own ✕ close the mobile bar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/552
* feat(#490): optional SOCKS5/HTTP egress proxy by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/553
* fix(#554): clear a settings-saved toast after three seconds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/555
* feat: expand the onboarding catalog to 226 feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/558
* feat: correct the catalog admission rule, add 54 feeds and two categories by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/560
* Roll the settings design system across settings + admin (#547, #454) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/563
* fix: make every category reachable in the picker, on both layouts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/564
* Guard the backup format against silent schema drift by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/565
* feat: add Mixmag to the Electronic Music catalog by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/567
* Show a feed's image, description and website at the top of its entry list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/570
* fix(#489): clear the e2e rot in both suites by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/571
* fix(#574): let the mobile search ✕ empty the box before it leaves by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/575
* fix(#576): let one switch carry the whole explanation by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/577
* fix(#576): shorten the German score label to "Punkte" by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/578
* fix(#579): let a closed search return to the list it covered by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/580
* feat(#581): saved searches by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/583
* Strip share-widget bars and edge boilerplate from reader articles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/585
* Saved searches follow-ups: save toast, remove confirm, mobile header polish by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/587
* fix(#588): mute the excerpt colour in search-result rows by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/589
* fix(#590): match a photo's identity by path, not just basename by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/591
* fix(#594): read tick does not flip on an open entry by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/595
* refactor(#592): consolidate the hero duplicate-image rule into the backend by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/597
* fix(#593): mount docs read-only into the php container by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/599
* feat(#596): rotate dev and test logs daily, keep 3 files by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/600
* refactor(#598): one DeclaredImage value object, not ParsedImage + HeroImage by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/601
* fix(#602): fill the unread dot, empty it once read by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/603
* fix(#602): unread dot fill + read filter as a single switch, default all by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/604
* fix(#605): show the persisted image in list and search rows by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/606
* fix(#608, #610): collapse CDN size-variant image identities (taz path segment, deutschlandfunk basename suffix) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/609
* feat(#613): add --help to the operator scripts by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/614
* feat(#612): make the sidebar Tags and Feeds sections collapsible by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/616
* fix(#617): unify the list-header action controls by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/618
* fix(#619): dedupe zdfheute tilde-separated image size variants by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/620
* refactor(#586): share one Dom document across reader title-removal and trim by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/621
* feat(#622): reveal toggle for password fields by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/623
* fix(#625): dedupe Substack hero by the origin behind the CDN fetch proxy by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/626
* fix(#628): fall back to the content lead image for wp-json feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/629
* fix(#630): app bar stays hidden after switching lists from the drawer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/631
* feat(#632): promote the Unreleased Highlights block into the tagged version section by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/633


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.6.1...v0.7.0

## [v0.6.1] - 2026-08-20

## What's Changed
* docs: v0.6.0 changelog highlights by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/491
* feat: autodiscover Substack profile URLs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/503
* fix: stamp the release version into the Docker install (#500) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/507
* fix: resolve Substack profiles via the public-profile API (#504) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/508
* fix: keep the article hero when the body shows a different image by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/509


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.6.0...v0.6.1

## [v0.6.0] - 2026-08-19

### Highlights

**AI recommendations (For You).** A per-account "For You" feed that ranks your
unread entries with an AI provider of your choice. Save one or more provider
profiles and switch between them, run a ranking on demand or on a per-user
schedule, and follow it with a live run view, an ETA, and cost bounds. A
background worker and a detached drainer carry long runs to completion, and
results are scored so the strongest articles surface first.

**Full-text search.** Search across your entries, backed by Meilisearch with a
permanent database fallback so search keeps working even when the index is
unavailable. You choose whether to include Meilisearch at install time — the
database fallback covers the rest. Whole-word matching is supported, and results
reload in place without blanking the list.

**Account backup and restore.** Export a whole account — feeds, tags, read
state, and your kept and favorited articles — and restore it into another
instance. A self-hosted install accepts a real account backup, so you can move
between instances or keep an off-site copy.

**Simplified install and update.** The production installer sets up the full
stack from a single package question and survives a second run, and
`scripts/update.sh` moves an existing install to the latest release. Both
resolve the latest release straight from git, with no dependency on the GitHub
Release object.

## What's Changed
* Per-account AI provider configuration (groundwork) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/306
* Record actively opened entries as viewed (#307) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/313
* feat(#308): AI-powered For you recommendation feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/314
* feat(#311): background worker container for recommendation runs, feed refresh and housekeeping by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/315
* Score-based recommendation ranking (#316) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/317
* Stream provider responses in the AI client for early stall detection by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/318
* Realtime debug view for recommendation runs (#309) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/319
* Stop charging reasoning tokens to the answer's budget (#320) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/322
* For-you polish: layout, controls, cost bounds (#321) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/324
* Move the For You run trigger into the list title bar by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/326
* fix(#327): reasoning models fail ranking — max_tokens starves the answer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/328
* fix(#329): LM Studio json_schema, real transport errors, batch degrade, resume-or-fresh choice by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/330
* For You: show the recommendation strip in every reading layout (#331) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/332
* feat(#333): scheduled auto-generation of For You (per-user cadence + external-cron endpoint) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/335
* Save multiple AI provider configurations and switch the active one (#334) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/337
* fix(#323): recover the recommendation answer from reasoning_content when content is empty by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/339
* For-You run: ETA + anticipatory progress bar (#336) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/340
* feat(#323): per-config toggle to ask the provider not to reason by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/341
* fix(#342): mobile layout regressions + settings polish by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/343
* Parallel recommendation batch calls + recommendation-quality tuning (#344) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/345
* feat(#346): single /maintenance/tick endpoint (refresh + recommendations) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/349
* feat: duplicate an AI provider configuration + collapsible AI settings UI (#347) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/350
* For You: run-boundary headers between recommendation runs (#348) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/351
* refactor: collapsible settings-card composes app-disclosure (#352) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/353
* fix(#354): pin every resolved IP so the fetch client can fall back across families by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/355
* fix(#356): cross-family fetch failover on a dead-route reset by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/357
* fix(#358): cross-family failover on a route-specific error status (taz.de) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/359
* fix(#360): force a fresh connection on a failover retry (taz.de) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/361
* fix(#362): exclude the worker from the e2e stack boot by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/363
* fix(#364): tighten adaptive refresh bounds (floor 5 min, ceiling 6 h) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/365
* feat(#366): sort entry list by refresh run, not article publication time by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/367
* fix(#368): read Atom <dc:date> so tagesschau & NDR entries get a published date by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/369
* fix(e2e): let the seeded admin accept a scraped candidate by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/377
* refactor: give the page URL a home in the scraper and discovery by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/375
* build: gate the backend on phptramp by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/379
* build: run the gate against phptramp's latest develop by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/381
* fix(security): php_codesniffer 3.13.6 closes CVE-2026-67434 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/383
* fix(#388): follow phptramp to Packagist by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/389
* fix(#384): sort on a clamped effective date, purge by fetch date by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/387
* feat(#386): recommendation look-back window (1-7 days, default 2) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/391
* Spawn a detached CLI drainer to drive recommendation runs to completion (#371) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/392
* feat(#372): in-page documentation for the AI settings by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/395
* fix(#396): reject a dedup reply that names most of the list by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/397
* fix(#399): stop the batch prompt asking for candidates to be left out by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/400
* feat(#401): keep the debug log of the last ten runs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/402
* feat(#403): score on 0-1000, and ask for exact values by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/404
* feat(#406): dedup lines carry the description, not the reason by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/407
* Search entries by title and summary by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/413
* Show the entry actions on every magazine card by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/418
* fix(#415): report a rejected AI configuration where it happened, with the server's reason by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/420
* feat(#398): show For-You progress in the app-wide pill, not only the reader header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/421
* fix(#423): parse feeds that start after the XML declaration by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/425
* fix(#424): report a bot gate as a refusal, not as a missing feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/426
* docs(#428): target the README at end users, polish the operator guides by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/429
* feat(#430): print the setup information last, and default to port 3333 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/431
* feat(#409): record what each recommendation run costs, and show a month-paged run history by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/427
* Per-connection AI timeout profile, and the info tip that opened in the wrong place by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/434
* Design polish sweep by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/436
* fix(#437): bound a runaway completion where the runaway is by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/438
* fix(#441): clean up the #437 runaway bounds, and close what review found by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/442
* Meilisearch-backed entry search with a permanent database fallback (#432) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/446
* fix(#448): let a search reload the list without dimming or veiling it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/449
* fix(#450): carry the whole-word mode into the search index query by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/451
* Bound a stranded recommendation run to minutes, split slow_model, move the drainer spawn by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/452
* docs(#432): move Meilisearch wire-format evidence out of scratch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/447
* Back up and restore a whole account between instances (#412) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/457
* fix(#458): let a self-hosted install accept a real account backup by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/459
* fix(#462): fade a list's rows as soon as they render by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/463
* feat(#453): one package question, with the memory each one needs by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/464
* fix(#465): fit the run-history row on a phone by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/466
* fix(#467): keep the image when a page lazy-loads it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/469
* Reader header: kept/favorite on mobile, per-article refresh, shared loading overlay (#470) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/471
* Box publisher inserts as cards, strip orphaned icon glyphs (#472) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/474
* fix(#468): halve the article reading-focus change from #435 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/477
* feat(#478): add "Recently read" saved view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/479
* fix(#476): reader extracts the wrong block — extract both ways, keep the richer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/481
* feat(#482): tick=viewed, circle=read; enforce viewed⊆read by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/485
* Visual refinements: AI settings hint, mobile search, sidebar chevrons, entry rows (#486) by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/487


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.5.6...v0.6.0

## [v0.5.6] - 2026-08-06

## What's Changed
* fix(#302): stop the refresh poll loop on a rationed feed by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/303


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.5.5...v0.5.6

## [v0.5.5] - 2026-08-06

## What's Changed
* fix(#274): measure the magazine kicker after the layout settles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/279
* fix(#280): never gate boot on the i18n dictionary fetch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/281
* fix(#282): boot watchdog reveals the error surface when nothing renders by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/284
* fix(#285): a navigation watchdog for stalls the router cannot report by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/287
* fix(#286): show a clicked list from the top by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/288
* fix(#283): find the feed a page hides — conventional paths and feed-shaped links by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/289
* fix(#290): fill a new feed from the document discovery already read, and stop treating 429 as a failure by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/291
* fix(#292): let an unbreakable word wrap, once, for every surface by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/293
* feat(#294): show the tag's glyph and colour in the list header by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/295
* fix(#296): trim the blank tail a feed leaves on an article by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/297
* Add Infection mutation testing to the quality pipeline by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/299
* refactor(#300): drop DatabaseClock, the timezone pin from #154 covers it by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/301


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.5.4...v0.5.5

## [v0.5.4] - 2026-08-04

## What's Changed
* fix(#275): stop docker compose from eating a piped installer by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/276
* feat(#277): let the installer choose SQLite instead of MySQL by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/278


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.5.3...v0.5.4

## [v0.5.3] - 2026-08-04

## What's Changed
* fix(#250, #260): clear the PhpStorm ERROR findings in backend/src and backend/tests by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/268
* fix(#267): give each list its own scroll position on a view switch by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/269
* feat(#270): keep the article named while it scrolls by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/271
* feat(#272): a production installer that survives a second install, and sets up the catalog it ships by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/273


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.5.2...v0.5.3

## [v0.5.2] - 2026-08-03

## What's Changed
* feat(#237): make website scraping an opt-in experimental preference by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/239
* feat(#238): a reading-progress bar for the article view by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/240
* feat(#241): an All Items pill in the mobile tag row by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/242
* fix(#141): cache-bust the Transloco dictionaries with the release version by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/243
* fix(#119): tell the user when a refresh accomplished nothing by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/244
* fix(#245): materialize entry.effective_date and index the list sort by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/248
* feat(#246): delete a user account with all of its content, and reclaim orphaned feeds by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/249
* fix(#247): show the account status after an OAuth sign-in by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/251
* feat(#252): split the installer's public-URL question into three by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/253
* Run both e2e suites weekly in CI by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/258
* Cover frontend/e2e with the Prettier check by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/259
* fix(#255): drop the host from the outbound User-Agent by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/261
* fix(#254): compress responses and keep the list rendered while it reloads by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/262
* fix(#263): void per-user caches when the signed-in identity changes by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/264
* chore: back-merge main into develop before cutting v0.5.2 by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/265


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.5.1...v0.5.2

### Changed

- The production installer asks how users reach the instance, under which
  hostname, and on which port, instead of one "Public URL" question that
  carried all three. The new first question offers plain HTTP, a certificate
  this stack serves, or a reverse proxy in front — and the proxy answer now
  writes the loopback bind address and the moved TLS port itself, instead of
  leaving them as a hand edit ([#252](https://github.com/larspohlmann/simple-feed-reader/issues/252)).

### Fixed

- A port equal to the scheme's default no longer reaches `PUBLIC_URL`. The
  resulting `https://host:443/...` did not match an OAuth redirect URI
  registered as `https://host/...`, which providers compare exactly
  ([#252](https://github.com/larspohlmann/simple-feed-reader/issues/252)).
- Answering the public-origin question with a malformed value asks again
  instead of aborting the installer after the clone
  ([#252](https://github.com/larspohlmann/simple-feed-reader/issues/252)).

## [v0.5.1] - 2026-08-02

## What's Changed
* feat(#230,#224): mailless-capable instance + registration-gate toggles by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/231
* fix(#213): stronger reading focus, no scroll lag by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/232
* fix(#212): keep long tag names inside the mobile viewport by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/233
* fix(#212): keep settings/tags rows on one line on mobile by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/234
* Reader extraction fixes and typographic variety by @larspohlmann in https://github.com/larspohlmann/simple-feed-reader/pull/236


**Full Changelog**: https://github.com/larspohlmann/simple-feed-reader/compare/v0.5.0...v0.5.1
