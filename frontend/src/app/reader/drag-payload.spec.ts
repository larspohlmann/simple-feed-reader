import { aSubscription } from '../../testing/subscription-testing';
import { isSubscriptionDrag } from './drag-payload';
import { LabelTally } from './labels/labels.models';
import { TagDto } from './models';

const label: LabelTally = {
  id: 1,
  name: 'Work',
  favoriteCount: 2,
  keptCount: 0,
  articleCount: 2,
  ruleCount: 0,
  color: null,
  icon: null,
};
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
