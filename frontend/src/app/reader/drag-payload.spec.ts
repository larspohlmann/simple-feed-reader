import { aLabelTally } from '../../testing/label-testing';
import { aSubscription } from '../../testing/subscription-testing';
import { isSubscriptionDrag } from './drag-payload';
import { TagDto } from './models';

const label = aLabelTally({ favoriteCount: 2, articleCount: 2 });
const tag: TagDto = {
  id: 2,
  name: 'News',
  color: null,
  icon: null,
  position: 0,
  parentId: null,
  includeInAllItems: true,
  includeInForYou: true,
  includeInYourStream: true,
  includeInSavedSearches: true,
  includeInTrending: true,
};

describe('drag payloads (#2640)', () => {
  it('takes neither a label nor a tag for a feed drag', () => {
    expect(isSubscriptionDrag(label)).toBe(false);
    expect(isSubscriptionDrag(tag)).toBe(false);
    expect(isSubscriptionDrag(aSubscription())).toBe(true);
  });
});
