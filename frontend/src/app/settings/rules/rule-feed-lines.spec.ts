import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { onlyFeeds } from '../../../testing/rule-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { Problem } from '../../core/problem';
import { SubscriptionDto } from '../../reader/models';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { makeSubscription } from '../../reader/testing/subscription.factory';
import { RuleFeedLines } from './rule-feed-lines';
import { ALL_FEEDS } from './rule-feeds';

const FEEDS = ['Zeit', 'Heise', 'Golem'].map((title, index) =>
  makeSubscription({ id: index + 1, title }),
);

describe('RuleFeedLines', () => {
  let feedLines: RuleFeedLines;

  beforeEach(() => {
    const subscriptions = {
      subscriptions: signal<SubscriptionDto[]>(FEEDS),
      resolved: signal(true),
      error: signal<Problem | null>(null),
    };
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [RuleFeedLines, { provide: SubscriptionsStore, useValue: subscriptions }],
    });
    feedLines = TestBed.inject(RuleFeedLines);
  });

  it('gives the title of every known chosen feed', () => {
    expect(feedLines.collectTitles(onlyFeeds(1, 2, 3, 99))).toEqual(['Golem', 'Heise', 'Zeit']);
  });

  it('gives no titles for a rule on all feeds', () => {
    expect(feedLines.collectTitles(ALL_FEEDS)).toEqual([]);
  });
});
