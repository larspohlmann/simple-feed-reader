import { aStory } from '../../../testing/entry-testing';
import { trendingPage } from './trending-page';

describe('trendingPage', () => {
  it('lists the stories as items, in the order the server ranked them, with no further page', () => {
    const stories = [aStory({ id: 4 }), aStory({ id: 2 })];

    expect(trendingPage({ window: 'day', builtAt: null, stories })).toEqual({
      items: stories,
      nextCursor: null,
    });
  });

  it("names each story's counts by the page's window (#3104)", () => {
    const stories = [aStory({ id: 4, window: 'day' }), aStory({ id: 2, window: 'day' })];

    const items = trendingPage({ window: 'week', builtAt: null, stories }).items;

    expect(items.map((story) => (story as { window: string }).window)).toEqual(['week', 'week']);
  });
});
