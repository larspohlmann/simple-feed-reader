import { Injectable, computed, inject, linkedSignal, untracked } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { pluralKey } from '../../core/i18n/plural-key';
import { SubscriptionDto } from '../../reader/models';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { injectNameCollator } from './name-collator';
import {
  RuleFeeds,
  collectChosenFeeds,
  hasKnownFeed,
  hasNoFeedLeft,
  namedFeeds,
  shortFeedName,
} from './rule-feeds';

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
  /** Latched: a reload of the subscriptions must not take the feed text off the rows again. */
  private readonly loaded = linkedSignal<boolean, boolean>({
    source: () =>
      this.knownIds().size > 0 ||
      (this.subscriptions.resolved() && this.subscriptions.error() === null),
    computation: (loaded, previous) => loaded || previous?.value === true,
  });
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
    return (
      this.loaded() &&
      (feeds.allFeeds || hasNoFeedLeft(feeds) || hasKnownFeed(feeds, this.knownIds()))
    );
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
    return this.formatNamed(feeds, (title) => title);
  }

  formatShort(feeds: RuleFeeds): string {
    return this.formatNamed(feeds, shortFeedName);
  }

  private formatNamed(feeds: RuleFeeds, nameFor: (title: string) => string): string {
    if (feeds.allFeeds) return this.i18n.translate('settings.rules.feeds.all');
    if (!hasKnownFeed(feeds, this.knownIds())) {
      return this.i18n.translate('settings.rules.feeds.gone');
    }
    const { feeds: named, more } = this.pickNamed(feeds);
    const joined = named.map((subscription) => nameFor(subscription.title)).join(', ');
    if (more === 0) return joined;
    const rest = this.i18n.translate(pluralKey('settings.rules.more', more), { count: more });
    return `${joined} ${rest}`;
  }
}
