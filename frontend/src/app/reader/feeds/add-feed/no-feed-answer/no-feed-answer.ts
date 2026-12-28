import { ScrapeFailureReason } from '../../../models';

export interface NoFeedAnswer {
  /** The reason's entry under `dialog.addFeed.noFeed`. */
  key: string;
  icon: string;
  /** Whether the same address may still answer: the site was away or asked for patience. */
  worthRetrying: boolean;
}

const UNKNOWN: NoFeedAnswer = { key: 'unknown', icon: 'search_off', worthRetrying: false };

const ANSWERS: NoFeedAnswer[] = [
  { key: 'none_found', icon: 'search_off', worthRetrying: false },
  { key: 'not_scrapable', icon: 'search_off', worthRetrying: false },
  { key: 'blocked', icon: 'block', worthRetrying: false },
  { key: 'too_large', icon: 'block', worthRetrying: false },
  { key: 'unreachable', icon: 'cloud_off', worthRetrying: true },
  { key: 'throttled', icon: 'hourglass_empty', worthRetrying: true },
];

/** The server names no reason when it was not allowed to scrape. */
export function noFeedAnswerFor(reason?: ScrapeFailureReason): NoFeedAnswer {
  const key = reason ?? 'none_found';
  return ANSWERS.find((answer) => answer.key === key) ?? UNKNOWN;
}
