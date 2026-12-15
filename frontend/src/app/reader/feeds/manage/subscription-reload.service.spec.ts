import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../../core/api';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { SubscriptionReload } from './subscription-reload.service';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { SavedSearchesStore } from '../../state/saved-searches.store';
import { EntriesStore } from '../../state/entries.store';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { LabelsStore } from '../../labels/labels.store';
import {
  provideTrendingUnopenedStub,
  stubTrendingUnopened,
} from '../../../../testing/trending-unopened-testing';

describe('SubscriptionReload', () => {
  let reload: SubscriptionReload;
  let reloadSubscriptions: jest.SpyInstance;
  let reloadSavedSearches: jest.SpyInstance;
  let reloadIfShowing: jest.SpyInstance;
  let loadFollowedStories: jest.SpyInstance;
  let reloadLabels: jest.SpyInstance;
  let badge: ReturnType<typeof stubTrendingUnopened>;

  beforeEach(() => {
    badge = stubTrendingUnopened();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        provideTrendingUnopenedStub(badge),
      ],
    });
    reload = TestBed.inject(SubscriptionReload);
    reloadSubscriptions = jest
      .spyOn(TestBed.inject(SubscriptionsStore), 'reloadQuietly')
      .mockImplementation(() => undefined);
    reloadSavedSearches = jest
      .spyOn(TestBed.inject(SavedSearchesStore), 'load')
      .mockImplementation(() => undefined);
    reloadIfShowing = jest
      .spyOn(TestBed.inject(EntriesStore), 'reloadIfShowing')
      .mockImplementation(() => undefined);
    loadFollowedStories = jest
      .spyOn(TestBed.inject(FollowedStoriesStore), 'load')
      .mockImplementation(() => undefined);
    reloadLabels = jest
      .spyOn(TestBed.inject(LabelsStore), 'reload')
      .mockImplementation(() => undefined);
  });

  it('reloads the subscriptions, the label tallies, the followed stories and the Trending badge after a subscribe or unsubscribe', () => {
    reload.afterMembershipChange();

    expect(reloadSubscriptions).toHaveBeenCalledTimes(1);
    expect(reloadLabels).toHaveBeenCalledTimes(1);
    expect(loadFollowedStories).toHaveBeenCalledTimes(1);
    expect(badge.load).toHaveBeenCalledTimes(1);
  });

  it('leaves the label tallies alone after a write that kept the subscription', () => {
    reload.afterWrite(['savedSearches', 'trending']);

    expect(reloadLabels).not.toHaveBeenCalled();
  });

  it('reloads only the subscriptions when the write left the saved-search flag alone', () => {
    reload.afterWrite([]);

    expect(reloadSubscriptions).toHaveBeenCalledTimes(1);
    expect(reloadSavedSearches).not.toHaveBeenCalled();
    expect(reloadIfShowing).not.toHaveBeenCalled();
  });

  it('also reloads saved searches when the write changed their switch', () => {
    reload.afterWrite(['savedSearches']);

    expect(reloadSubscriptions).toHaveBeenCalledTimes(1);
    expect(reloadSavedSearches).toHaveBeenCalledTimes(1);
    expect(reloadIfShowing).not.toHaveBeenCalledWith('trending');
  });

  it('also reloads the Trending list when the write changed its switch', () => {
    reload.afterWrite(['trending']);

    expect(reloadSubscriptions).toHaveBeenCalledTimes(1);
    expect(reloadIfShowing).toHaveBeenCalledTimes(1);
    expect(reloadIfShowing).toHaveBeenCalledWith('trending');
    expect(reloadSavedSearches).not.toHaveBeenCalled();
  });

  it("reloads the followed stories and the Trending badge after a feed's Trending switch", () => {
    reload.afterWrite(['trending']);

    expect(loadFollowedStories).toHaveBeenCalledTimes(1);
    expect(badge.load).toHaveBeenCalledTimes(1);
  });

  it('leaves the followed stories alone when the write left Trending alone', () => {
    reload.afterWrite(['allItems', 'forYou', 'savedSearches']);

    expect(loadFollowedStories).not.toHaveBeenCalled();
    expect(badge.load).not.toHaveBeenCalled();
  });
});
