# Summary link in the article action row (#2894)

Follow-up to #2886 (AI article summaries). The dashed "✦ Summarize this article" strip under the article head moves up into the article's action row as a "✦ Summary" link, as in option B of the #2886 mock-ups. The summary card below stays exactly as it is.

## What Lars decided

- **Entry article view:** a "✦ Summary" link sits in the action row (star · like · keep · read), after the last icon, in the accent colour with the `auto_awesome` icon, like option B. The row keeps its divider below.
- **The link shows only when the strip showed before:** summaries available, online, a usable target, at least 200 words, no saved summary and no stream for this article. Once a summary is being written, failed or exists, the link is gone; the card carries Regenerate, Retry and Copy.
- **Link reader (`?link=`):** it has no action row, so the same link goes on a row of its own under the byline, where the strip was, with the same divider below as the article view's action row.
- **The card is unchanged:** the writing card, the done card (stays expanded after a fresh write), the collapsed saved summary, the failure banner, and model · Regenerate · Copy.
- **No model name next to the link** (option B shows none). The label is "Summary", in all four languages.

## Approaches

1. **A page-scoped summary service shared by the link and the card (chosen).** One `@Injectable()` provided by `provideArticlePage` holds `canGenerate`, "show the link", and `generate()`. The link component and the card both inject it. The card loses its idle strip. A summary started from the link opens expanded when it finishes, because the card expands on its own whenever a stream it watched goes from writing to done.
2. Keep everything in the card and have the link emit an event to it. Rejected: the link is projected by the view and the card is rendered by the article page, so they have no direct line, and an event bus duplicates what a shared service does.
3. Render the link from inside `app-entry-actions`. Rejected: that component also serves the entry list and magazine, which must not get the link.

## Framework check

**Installed:** Angular DI hierarchy (a provider in `provideArticlePage` reaches both the view's projected parts and the page's own template) and signals; nothing else needed.
**Not installed:** nothing applies; no new dependency.

## Left to the builder

The exact wrapper markup around `app-entry-actions` so the link sits in the same row with the row's gap, the link reader row's spacing (tokens only), and the component and service names.
