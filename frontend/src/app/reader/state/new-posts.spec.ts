import { aStory, aStoryArticle, anEntry } from '../../../testing/entry-testing';
import { ListItem } from './list-item';
import { ListPage } from './list-page';
import { findNewPosts, newestPostId } from './new-posts';

describe('the posts a list lacks (#3295)', () => {
  const story = aStory({ articles: [aStoryArticle({ id: 12 }), aStoryArticle({ id: 2 })] });

  function rows(...ids: number[]): ListItem[] {
    return ids.map((id) => anEntry({ id }));
  }

  function pageOf(items: ListItem[], nextCursor: string | null = null): ListPage {
    return { items, nextCursor };
  }

  it('counts the rows above the newest shown post', () => {
    expect(findNewPosts(pageOf(rows(7, 6, 5), 'c'), 5)).toEqual({ count: 2, more: false });
  });

  it('ignores a row that only moved onto the page', () => {
    expect(findNewPosts(pageOf(rows(9, 8, 3)), 9)).toBeNull();
  });

  it('counts a story once, by its newest post', () => {
    expect(findNewPosts(pageOf([story]), 10)).toEqual({ count: 1, more: false });
  });

  it('says more when the whole page is new and another follows', () => {
    expect(findNewPosts(pageOf(rows(9, 8, 7), 'c'), 5)).toEqual({ count: 3, more: true });
    expect(findNewPosts(pageOf(rows(9, 8, 7), null), 5)).toEqual({ count: 3, more: false });
  });

  it('knows the newest post of a list, a story’s articles included', () => {
    expect(newestPostId([])).toBe(0);
    expect(newestPostId([anEntry({ id: 4 }), story])).toBe(12);
  });
});
