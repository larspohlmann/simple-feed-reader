import { Signal } from '@angular/core';
import { LabelTalliesResponse, LabelTally } from '../app/reader/labels/labels.models';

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
  positions: { labeled: 0, favorites: 0, kept: 0 },
  ...over,
});

/** The answer of `GET /api/labels` for an account without a label. */
export const labelTallies = (over: Partial<LabelTalliesResponse> = {}): LabelTalliesResponse => ({
  labels: [],
  unlabeled: { favoriteCount: 0, keptCount: 0 },
  labeledCount: 0,
  unreadLabeledCount: 0,
  ...over,
});

/** The part of `LabelsStore` that holds the labels and finds one, over a list the test sets. */
export const heldLabels = <Labels extends Signal<readonly LabelTally[]>>(labels: Labels) => ({
  labels,
  byId: (id: number): LabelTally | null => labels().find((label) => label.id === id) ?? null,
});
