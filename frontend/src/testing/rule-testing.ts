import type { RuleFeeds } from '../app/settings/rules/rule-feeds';
import type { RuleDto } from '../app/settings/rules/rules-api';
import { makeSubscription } from '../app/reader/testing/subscription.factory';
import { aLabelTally } from './label-testing';

export const FEEDS = ['Heise', 'Golem', 'Verge', 'Wired', 'Zeit'].map((title, index) =>
  makeSubscription({ id: index + 1, title }),
);

export const ENERGY = aLabelTally({
  id: 2,
  name: 'Energy',
  icon: 'flag',
  color: '#c08a3e',
  articleCount: 23,
});

/** A mute rule on all feeds that has matched its older posts; `over` names what a test is about. */
export const aRule = (over: Partial<RuleDto> = {}): RuleDto => ({
  id: 1,
  kind: 'words',
  term: 'crypto',
  allFeeds: true,
  subscriptionIds: [],
  action: { type: 'mute' },
  matchCount: 3,
  matching: false,
  progress: null,
  includeInDigest: false,
  ...over,
});

/** A rule that has put the label `ENERGY` on its posts. */
export const aLabelRule = (over: Partial<RuleDto> = {}): RuleDto =>
  aRule({
    id: 2,
    term: 'climate*',
    action: { type: 'label', labelId: ENERGY.id },
    matchCount: 23,
    ...over,
  });

/** The feeds of a rule that covers these alone; none for a rule whose feeds are gone. */
export const onlyFeeds = (...subscriptionIds: number[]): RuleFeeds => ({
  allFeeds: false,
  subscriptionIds,
});
