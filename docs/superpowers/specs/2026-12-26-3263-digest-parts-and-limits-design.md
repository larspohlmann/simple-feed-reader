# Digest mail: named parts, each article once, up to 60 articles — design (#3263)

## Intent

The digest mixes sections of saved searches, followed stories and rules without saying which is which, and an article
that matches several of them is listed several times. Lars wants named parts, no duplicate articles, and a longer mail.

## Decided by Lars

- Three named parts: saved searches, followed stories, rules.
- No article twice in one mail. This replaces "appears in both sections" from #3200 and #3233.
- At most 60 articles per mail and 20 per section (today 30 and 10).

## Non-goals

- A setting for the limits.
- Remembering what earlier mails held. A mail still covers what is new since the last one.
- Any change to which articles a section finds, to Settings → Email digest or to the API.

## The mail

    SAVED SEARCHES
      nato (12)
        article …
        +4 more in "nato"
      ukraine (2)
        article …
    FOLLOWED STORIES
      Headline of the story (3)
        article …
    RULES
      Label name (5)
        article …

My calls:

- The parts keep today's order. A part without a section has no heading; a mail with one part still names it.
- The headings use the app's own words: Saved searches / Followed stories / Rules, Gespeicherte Suchen / Gefolgte
  Stories / Regeln, Recherches enregistrées / Sujets suivis / Règles, Búsquedas guardadas / Noticias seguidas / Reglas.
- Both limits hold for the HTML and the text format, which show the same articles. Today the text format has no total.
- **Why 60:** Gmail cuts a mail at about 102 KB. With 15 sections and an image, icon and full summary on every article, 60
  articles make 99 KB and 70 make 113 KB. Many more sections can still cross the line; Gmail then links to the whole mail.
- The HTML mail downloads up to twice as many images, one after the other as today, so sending can take longer.

**Each article once**

- The same article means the same entry, the same link in another feed, the same post, or a cross-post: the rule lists
  use for copies. A social post that links to an article stays a post of its own.
- The 60 places are dealt in turn: each section takes its next article that is not in the mail yet, until it has 20 or
  runs out. So an article goes to the section whose turn reaches it first, and the other sections move up their next one.
- A section whose articles all stand in other sections disappears.
- With more than 60 sections, the later ones show their heading and "+N more", as today.
- A section's number counts its articles, less those the mail shows in another section. "+N more" is that number less
  the ones shown.
- The number in the subject and header counts every new article once, also those not shown.

## Approaches

- **Where duplicates go.**
  - Strictly to the first section in the mail: easy to explain, but a story whose only new article is number 9 of a
    saved search vanishes from the mail.
  - **Proposed: dealt in turn.** It is one pass with the limits, and small sections keep their articles more often.
- **Where the limits apply.**
  - Raise the two numbers and drop duplicates in the composer: small, but the HTML format cuts to its total afterwards,
    so an article could be dropped from one section as a duplicate and then be cut from the other.
  - **Proposed: one dealing step in the composer** decides limits and duplicates together. Both formats render its result,
    and `DigestPageFactory` with its two page models goes.

## Shape

- A digest source also names its part by a translation key, so `Outbound/Mail` still names no source.
- The digest model holds parts, each with its sections. The renderers and `emails/digest/` add the part heading.
- One new repository read returns the copy keys (`CollapseKeyDql`) of the found entries, in chunks, as a weekly mail can
  find hundreds. Only the entries shown are loaded in full, as today.
- No migration and no frontend change. `docs/features.md` and `docs/architecture.md` follow.

## Left to the builder

Names, file split, the look of the part heading within the mail's present styles, and tests. The tests cover both
formats, a copy in another feed, a cross-post, a section that disappears, both limits and all counts.

## Framework check

**Installed:** using Twig, the Translation component and Doctrine, as the digest does today. None of them deals entries
out or knows the app's copies, so that step is plain PHP.
**Not installed:** nothing applies; the change regroups one mail.
