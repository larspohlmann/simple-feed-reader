import { Signal, computed, signal } from '@angular/core';
import { LabelPill } from '../../../reader/labels/labels.models';
import { SubscriptionDto } from '../../../reader/models';
import { Checklist } from '../../../shared/checklist/checklist';
import { RuleAction, RuleActionType, RuleKind } from '../rule';
import {
  ALL_FEEDS,
  FeedOption,
  RuleFeeds,
  feedOption,
  fitsKind,
  hasNoFeedLeft,
  offeredFeeds,
} from '../rule-feeds';
import { RuleDraft, RuleDto } from '../rules-api';

export type FeedsScope = 'all' | 'only';

export interface RuleFormSources {
  readonly subscriptions: Signal<readonly SubscriptionDto[]>;
  readonly labels: Signal<readonly LabelPill[]>;
  readonly collator: Signal<Intl.Collator>;
}

/** What the dialog's fields hold, and the rule they make. */
export class RuleForm {
  readonly kind = signal<RuleKind>('words');
  readonly term = signal('');
  readonly scope = signal<FeedsScope>('all');
  readonly actionType = signal<RuleActionType>('mute');
  readonly labelId = signal<number | null>(null);

  readonly offeredFeeds = computed(() =>
    offeredFeeds(this.sources.subscriptions(), this.kind(), this.sources.collator()),
  );
  readonly feeds = new Checklist<number, FeedOption>(
    this.offeredFeeds,
    () => this.rule?.subscriptionIds ?? [],
    (id) => this.findFeed(id),
  );

  /** Null while Add label has no label the reader is known to have. */
  readonly action = computed<RuleAction | null>(() => {
    const type = this.actionType();
    if (type !== 'label') return { type };
    const label = this.sources.labels().find((candidate) => candidate.id === this.labelId());
    return label === undefined ? null : { type, labelId: label.id };
  });

  private readonly chosenFeeds = computed<RuleFeeds>(() =>
    this.scope() === 'all' ? ALL_FEEDS : { allFeeds: false, subscriptionIds: this.feeds.keys() },
  );

  /** The rule as it would be saved; null while a part of it is missing. */
  readonly draft = computed<RuleDraft | null>(() => {
    const term = this.term().trim();
    const action = this.action();
    const feeds = this.chosenFeeds();
    if (term === '' || action === null || hasNoFeedLeft(feeds)) return null;
    return { kind: this.kind(), term, ...feeds, action };
  });

  readonly hasChanged = computed(() => {
    const draft = this.draft();
    if (this.rule === null || draft === null) return true;
    return fingerprint(draft) !== fingerprint(this.withoutLostFeeds(this.rule));
  });

  constructor(
    private readonly rule: RuleDto | null,
    private readonly sources: RuleFormSources,
  ) {
    if (rule === null) return;
    this.kind.set(rule.kind);
    this.term.set(rule.term);
    this.scope.set(rule.allFeeds ? 'all' : 'only');
    this.actionType.set(rule.action.type);
    if (rule.action.type === 'label') this.labelId.set(rule.action.labelId);
  }

  /** The form drops these on its own, which is no change the reader made. */
  private withoutLostFeeds(rule: RuleDraft): RuleDraft {
    return {
      ...rule,
      subscriptionIds: rule.subscriptionIds.filter((id) => this.findFeed(id) !== null),
    };
  }

  private findFeed(id: number): FeedOption | null {
    const subscription = this.sources.subscriptions().find((candidate) => candidate.id === id);
    return subscription !== undefined && fitsKind(subscription, this.kind())
      ? feedOption(subscription)
      : null;
  }
}

function fingerprint({ kind, term, allFeeds, subscriptionIds, action }: RuleDraft): string {
  const labelId = action.type === 'label' ? action.labelId : null;
  const sortedIds = [...subscriptionIds].sort((left, right) => left - right);
  return JSON.stringify([kind, term, allFeeds, sortedIds, action.type, labelId]);
}
