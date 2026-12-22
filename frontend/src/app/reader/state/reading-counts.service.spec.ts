import { TestBed } from '@angular/core/testing';
import {
  FeatureCountStubs,
  provideFeatureCountStubs,
  stubForYouCount,
  stubNotificationCount,
  stubYourStreamCount,
} from '../../../testing/feature-count-testing';
import { MarkReadTarget } from '../query/mark-read-target';
import { ReadingCounts } from './reading-counts.service';
import { SubscriptionsStore } from './subscriptions.store';

describe('ReadingCounts (#2914)', () => {
  let counts: ReadingCounts;
  let featureCounts: FeatureCountStubs;
  const subscriptions = { reloadCountsQuietly: jest.fn(), markTargetRead: jest.fn() };

  beforeEach(() => {
    subscriptions.reloadCountsQuietly.mockReset();
    subscriptions.markTargetRead.mockReset();
    featureCounts = {
      forYou: stubForYouCount(),
      yourStream: stubYourStreamCount(),
      notifications: stubNotificationCount(),
    };
    TestBed.configureTestingModule({
      providers: [
        { provide: SubscriptionsStore, useValue: subscriptions },
        provideFeatureCountStubs(featureCounts),
      ],
    });
    counts = TestBed.inject(ReadingCounts);
  });

  it('reloads the subscription, For you and Your stream counts, never the notifications', () => {
    counts.reload();

    expect(subscriptions.reloadCountsQuietly).toHaveBeenCalledTimes(1);
    expect(featureCounts.forYou.load).toHaveBeenCalledTimes(1);
    expect(featureCounts.yourStream.load).toHaveBeenCalledTimes(1);
    expect(featureCounts.notifications.load).not.toHaveBeenCalled();
  });

  it('drops only the For you badge when For you is marked read', () => {
    counts.markTargetRead({ scope: 'for-you' });

    expect(featureCounts.forYou.markListRead).toHaveBeenCalledTimes(1);
    expect(featureCounts.yourStream.markListRead).not.toHaveBeenCalled();
    expect(subscriptions.markTargetRead).not.toHaveBeenCalled();
  });

  it('drops only the Your stream badge when Your stream is marked read', () => {
    counts.markTargetRead({ scope: 'your-stream' });

    expect(featureCounts.yourStream.markListRead).toHaveBeenCalledTimes(1);
    expect(featureCounts.forYou.markListRead).not.toHaveBeenCalled();
    expect(subscriptions.markTargetRead).not.toHaveBeenCalled();
  });

  it.each<MarkReadTarget>([
    { scope: 'all' },
    { scope: 'feed', id: 1 },
    { scope: 'tag', id: 5 },
    { scope: 'saved-searches' },
  ])('leaves the badge of $scope to the subscriptions store', (target) => {
    counts.markTargetRead(target);

    expect(subscriptions.markTargetRead).toHaveBeenCalledWith(target);
    expect(featureCounts.forYou.markListRead).not.toHaveBeenCalled();
    expect(featureCounts.yourStream.markListRead).not.toHaveBeenCalled();
  });
});
