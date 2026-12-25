import { LinkCardDto } from '../link-card/link-card';
import {
  entryDek,
  entryDisplayTitle,
  entryHeadline,
  withoutLinkLines,
  withoutLinkLinesBesideCard,
} from '../entry/entry-text';
import { hostLabelOf } from '../../shared/url-host';
import { EntryDto } from '../models';
import { StoryArticleDto } from './trending.models';

/** What a mini card shows of an article; `card` and its `site` are null for an outlet's own row. */
export interface ArticleFace {
  title: string;
  dek: string;
  picture: string | null;
  site: string | null;
  card: LinkCardDto | null;
}

/**
 * The card a Trending row stands for when it is a post sharing an article no followed outlet carries (#2229): an
 * outlet's own row carries no card, and a link post's title of its own (Lemmy's) still leads with the card.
 */
export function sharedArticleCard(article: StoryArticleDto): LinkCardDto | null {
  return article.shares.length > 0 ? (article.linkCards[0] ?? null) : null;
}

/** What a mini card shows of an article: its shared card when it stands for one, else the row's own text and picture. */
export function articleFaceOf(article: StoryArticleDto): ArticleFace {
  const card = sharedArticleCard(article);
  if (card) {
    return {
      title: card.title,
      dek: card.description ?? '',
      picture: card.imageUrl,
      site: card.siteName || hostLabelOf(card.url),
      card,
    };
  }
  return entryFaceOf(article);
}

/** What a mini card shows of a post: its own text, or its link card's title when the text is only the link. */
export function postFaceOf(post: EntryDto): ArticleFace {
  const face = entryFaceOf(post);
  const text = withoutLinkLinesBesideCard(post, face.title).trim();
  return { ...face, title: text || post.linkCards[0].title };
}

function entryFaceOf(entry: EntryDto): ArticleFace {
  return {
    title: entryHeadline(entry) || entryDisplayTitle(entry),
    dek: withoutLinkLines(entryDek(entry)),
    picture: entry.imageUrl,
    site: null,
    card: null,
  };
}
