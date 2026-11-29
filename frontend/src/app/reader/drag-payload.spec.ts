import { aSubscription } from '../../testing/subscription-testing';
import { isLabelDrag, isSubscriptionDrag } from './drag-payload';
import { LabelTally } from './labels/labels.models';
import { TagDto } from './models';

const label: LabelTally = { id: 1, name: 'Work', favoriteCount: 2, keptCount: 0, articleCount: 2 };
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
  it('takes a label for a label drag, and neither a feed nor a tag', () => {
    expect(isLabelDrag(label)).toBe(true);
    expect(isLabelDrag(aSubscription())).toBe(false);
    expect(isLabelDrag(tag)).toBe(false);
    expect(isLabelDrag(null)).toBe(false);
  });

  it('takes no label for a feed drag', () => {
    expect(isSubscriptionDrag(label)).toBe(false);
    expect(isSubscriptionDrag(aSubscription())).toBe(true);
  });
});
