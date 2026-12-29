import { Provider, computed, signal } from '@angular/core';
import { NotificationCountStore } from '../app/reader/notifications/notification-count.store';
import { ForYouCountStore } from '../app/reader/state/for-you-count.store';
import {
  NO_NOTIFICATION_COUNTS,
  NotificationCounts,
  totalUnseen,
  unseenNetworks,
} from '../app/reader/state/notification-counts';
import { OverdueTasksStore } from '../app/reader/state/overdue-tasks.store';
import { YourStreamCountStore } from '../app/reader/state/your-stream-count.store';
import { NO_YOUR_STREAM_TALLY } from '../app/reader/state/your-stream-tally';

export function stubForYouCount() {
  return {
    unread: signal(0),
    load: jest.fn(),
    reloadIfStale: jest.fn(),
    markListRead: jest.fn(),
  } satisfies Pick<ForYouCountStore, keyof ForYouCountStore>;
}

export function stubYourStreamCount() {
  return {
    tally: signal(NO_YOUR_STREAM_TALLY),
    load: jest.fn(),
    reloadIfStale: jest.fn(),
    markListRead: jest.fn(),
  } satisfies Pick<YourStreamCountStore, keyof YourStreamCountStore>;
}

export function stubNotificationCount() {
  const counts = signal<NotificationCounts>(NO_NOTIFICATION_COUNTS);
  return {
    counts,
    unseenNetworks: computed(() => unseenNetworks(counts())),
    unseenTotal: computed(() => totalUnseen(counts())),
    load: jest.fn(),
    reloadIfStale: jest.fn(),
  } satisfies Pick<NotificationCountStore, keyof NotificationCountStore>;
}

export function stubOverdueTasks() {
  return {
    count: signal(0),
    reloadIfStale: jest.fn(),
  } satisfies Pick<OverdueTasksStore, keyof OverdueTasksStore>;
}

export interface FeatureCountStubs {
  forYou: ReturnType<typeof stubForYouCount>;
  yourStream: ReturnType<typeof stubYourStreamCount>;
  notifications: ReturnType<typeof stubNotificationCount>;
  overdueTasks: ReturnType<typeof stubOverdueTasks>;
}

export function stubFeatureCounts(): FeatureCountStubs {
  return {
    forYou: stubForYouCount(),
    yourStream: stubYourStreamCount(),
    notifications: stubNotificationCount(),
    overdueTasks: stubOverdueTasks(),
  };
}

/** How often For you, Your stream and the notifications were asked for, in that order. */
export function countFeatureLoads(stubs: FeatureCountStubs): number[] {
  return [stubs.forYou, stubs.yourStream, stubs.notifications].map(
    (stub) => stub.load.mock.calls.length,
  );
}

/** Count stores that ask nothing; a stub passed in is one a spec can drive and assert on. */
export function provideFeatureCountStubs(stubs: Partial<FeatureCountStubs> = {}): Provider[] {
  return [
    { provide: ForYouCountStore, useValue: stubs.forYou ?? stubForYouCount() },
    { provide: YourStreamCountStore, useValue: stubs.yourStream ?? stubYourStreamCount() },
    { provide: NotificationCountStore, useValue: stubs.notifications ?? stubNotificationCount() },
    { provide: OverdueTasksStore, useValue: stubs.overdueTasks ?? stubOverdueTasks() },
  ];
}
