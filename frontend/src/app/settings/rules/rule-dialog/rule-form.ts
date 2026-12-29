import { Signal, computed, signal } from '@angular/core';
import { LabelsStore } from '../../../reader/labels/labels.store';
import { SubscriptionDto } from '../../../reader/models';
import { Checklist } from '../../../shared/checklist/checklist';
import { RuleAction, RuleActionType, RuleKind, RulePreset } from '../rule';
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
  readonly labels: Pick<LabelsStore, 'byId'>;
  readonly collator: Signal<Intl.Collator>;
}

/** What the dialog's fields hold, and the rule they make. */
export class RuleForm {
  readonly kind = signal<RuleKind>('words');
  readonly term = signal('');
  readonly scope = signal<FeedsScope>('all');
  readonly actionType = signal<RuleActionType>('mute');
  readonly labelId = signal<number | null>(null);
  readonly includeInDigest = signal(false);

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
    const labelId = this.labelId();
    if (labelId === null || this.sources.labels.byId(labelId) === null) return null;
    return { type, labelId };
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
    const rule = { kind: this.kind(), term, ...feeds, action };
    return action.type === 'label' ? { ...rule, includeInDigest: this.includeInDigest() } : rule;
  });

  readonly hasChanged = computed(() => {
    const draft = this.draft();
    if (this.rule === null || draft === null) return true;
    return fingerprint(draft) !== fingerprint(this.withoutLostFeeds(this.rule));
  });

  constructor(
    private readonly rule: RuleDto | null,
    private readonly sources: RuleFormSources,
    preset?: RulePreset,
  ) {
    if (rule === null) {
      if (preset !== undefined) this.startFrom(preset);
      return;
    }
    this.kind.set(rule.kind);
    this.term.set(rule.term);
    this.scope.set(rule.allFeeds ? 'all' : 'only');
    this.actionType.set(rule.action.type);
    this.includeInDigest.set(rule.includeInDigest);
    if (rule.action.type === 'label') this.labelId.set(rule.action.labelId);
  }

  private startFrom({ kind, actionType }: RulePreset): void {
    this.kind.set(kind);
    this.actionType.set(actionType);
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

function fingerprint(rule: RuleDraft): string {
  const { kind, term, allFeeds, subscriptionIds, action } = rule;
  const labelParts = action.type === 'label' ? [action.labelId, rule.includeInDigest] : [];
  const sortedIds = [...subscriptionIds].sort((left, right) => left - right);
  return JSON.stringify([kind, term, allFeeds, sortedIds, action.type, ...labelParts]);
}
