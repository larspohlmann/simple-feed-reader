import { LabelTally } from '../app/reader/labels/labels.models';

/** A plain label nothing carries; `over` names what a test is about. */
export const aLabelTally = (over: Partial<LabelTally> = {}): LabelTally => ({
  id: 1,
  name: 'Work',
  color: null,
  icon: null,
  favoriteCount: 0,
  keptCount: 0,
  articleCount: 0,
  unreadCount: 0,
  ruleCount: 0,
  ...over,
});
