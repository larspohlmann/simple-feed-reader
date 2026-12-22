import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import {
  stubNotificationCount,
  provideFeatureCountStubs,
} from '../../../testing/feature-count-testing';
import { SubscriptionReload } from '../feeds/manage/subscription-reload.service';
import { ListPreferences } from '../list/list-preferences.service';
import { EntriesStore } from '../state/entries.store';
import { ListContext } from '../state/list-context';
import { RecommendationsService } from '../state/recommendations.service';
import { RefreshService } from '../state/refresh.service';
import { SavedSearchesStore } from '../state/saved-searches.store';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { TagsStore } from '../state/tags.store';
import { ListReload } from './list-reload.service';
import { ReaderOnboarding } from './reader-onboarding.service';
import { ReaderRouteState } from './reader-route-state.service';

describe('ListReload', () => {
  const slice = signal(0);
  const running = signal(true);
  const notificationCount = stubNotificationCount();
  const afterImport = jest.fn();

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        ListReload,
        provideFeatureCountStubs({ notifications: notificationCount }),
        { provide: SubscriptionReload, useValue: { afterImport } },
        { provide: RefreshService, useValue: { slice, running } },
        { provide: ReaderOnboarding, useValue: { sweeping: signal(true) } },
        { provide: ListPreferences, useValue: { ready: signal(false) } },
        { provide: RecommendationsService, useValue: { completedStamp: signal(0) } },
        { provide: ReaderRouteState, useValue: { selection: signal({ kind: 'all' }) } },
        { provide: SubscriptionsStore, useValue: {} },
        { provide: ListContext, useValue: {} },
        { provide: EntriesStore, useValue: { load: jest.fn() } },
        { provide: SavedSearchesStore, useValue: { load: jest.fn() } },
        { provide: TagsStore, useValue: { load: jest.fn() } },
      ],
    });
    TestBed.inject(ListReload);
  });

  it('asks the notification count when a refresh has finished, not on a slice on the way (#2914)', () => {
    slice.set(1);
    TestBed.tick();

    expect(afterImport).toHaveBeenCalledTimes(1);
    expect(notificationCount.load).not.toHaveBeenCalled();

    slice.set(2);
    running.set(false);
    TestBed.tick();

    expect(afterImport).toHaveBeenCalledTimes(2);
    expect(notificationCount.load).toHaveBeenCalledTimes(1);
  });
});
