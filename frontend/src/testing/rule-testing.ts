import type { RuleFeeds } from '../app/settings/rules/rule-feeds';
import type { RuleDto } from '../app/settings/rules/rules-api';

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

/** The feeds of a rule that covers these alone; none for a rule whose feeds are gone. */
export const onlyFeeds = (...subscriptionIds: number[]): RuleFeeds => ({
  allFeeds: false,
  subscriptionIds,
});
