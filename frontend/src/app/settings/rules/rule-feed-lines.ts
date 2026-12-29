import { Injectable, computed, inject, untracked } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { pluralKey } from '../../core/i18n/plural-key';
import { SubscriptionDto } from '../../reader/models';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { injectNameCollator } from './name-collator';
import { RuleFeeds, collectChosenFeeds, hasKnownFeed, namedFeeds } from './rule-feeds';

/** How the section names each rule's feeds, from the subscriptions held. */
@Injectable()
export class RuleFeedLines {
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly i18n = inject(TranslocoService);

  readonly collator = injectNameCollator();
  private readonly sortedByTitle = computed(() => {
    const collator = this.collator();
    return [...this.subscriptions.subscriptions()].sort((left, right) =>
      collator.compare(left.title, right.title),
    );
  });
  private readonly knownIds = computed(
    () => new Set(this.subscriptions.subscriptions().map((subscription) => subscription.id)),
  );
  private readonly soughtIds = new Set<number>();

  loadSubscriptionsIfStale(): void {
    this.subscriptions.loadIfStale();
  }

  /** A feed that joined a rule elsewhere has no row yet; each such id asks for one load only. */
  loadMissingSubscriptions(rules: readonly RuleFeeds[]): void {
    if (!this.subscriptions.resolved()) return;
    const missing = rules
      .flatMap((rule) => rule.subscriptionIds)
      .filter((id) => !this.knownIds().has(id) && !this.soughtIds.has(id));
    if (missing.length === 0) return;
    missing.forEach((id) => this.soughtIds.add(id));
    untracked(() => this.subscriptions.load());
  }

  canName(feeds: RuleFeeds): boolean {
    return hasKnownFeed(feeds, this.knownIds());
  }

  pickNamed(feeds: RuleFeeds): { feeds: SubscriptionDto[]; more: number } {
    return namedFeeds(feeds, this.sortedByTitle());
  }

  collectTitles(feeds: RuleFeeds): string[] {
    return collectChosenFeeds(feeds, this.sortedByTitle()).map(
      (subscription) => subscription.title,
    );
  }

  format(feeds: RuleFeeds): string {
    const { feeds: named, more } = this.pickNamed(feeds);
    const joined = named.map((subscription) => subscription.title).join(', ');
    if (more === 0) return joined;
    const rest = this.i18n.translate(pluralKey('settings.rules.more', more), { count: more });
    return `${joined} ${rest}`;
  }
}
