import { Injectable, computed, inject, linkedSignal, untracked } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { LanguageService } from '../../core/i18n/language.service';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import {
  MutedTermFeeds,
  buildNameCollator,
  hasKnownFeed,
  hasNoFeedLeft,
  namedFeeds,
  shortFeedName,
} from './muted-term-feeds';

/** How the section names each term's feeds, from the subscriptions held. */
@Injectable()
export class MutedTermFeedLines {
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);

  readonly collator = computed(() => buildNameCollator(this.language.lang()));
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

  reloadSubscriptions(): void {
    this.subscriptions.load();
  }

  /** A feed that joined a term elsewhere has no row yet; each such id asks for one load only. */
  loadMissingSubscriptions(terms: readonly MutedTermFeeds[]): void {
    if (!this.subscriptions.resolved()) return;
    const missing = terms
      .flatMap((term) => term.subscriptionIds)
      .filter((id) => !this.knownIds().has(id) && !this.soughtIds.has(id));
    if (missing.length === 0) return;
    missing.forEach((id) => this.soughtIds.add(id));
    untracked(() => this.reloadSubscriptions());
  }

  canName(feeds: MutedTermFeeds): boolean {
    return (
      this.loaded() &&
      (feeds.allFeeds || hasNoFeedLeft(feeds) || hasKnownFeed(feeds, this.knownIds()))
    );
  }

  format(feeds: MutedTermFeeds): string {
    return this.formatNamed(feeds, (title) => title);
  }

  formatShort(feeds: MutedTermFeeds): string {
    return this.formatNamed(feeds, shortFeedName);
  }

  private formatNamed(feeds: MutedTermFeeds, nameFor: (title: string) => string): string {
    if (feeds.allFeeds) return this.i18n.translate('settings.mutedTerms.feeds.all');
    if (!hasKnownFeed(feeds, this.knownIds())) {
      return this.i18n.translate('settings.mutedTerms.feeds.gone');
    }
    const { names, more } = namedFeeds(feeds, this.sortedByTitle());
    const joined = names.map(nameFor).join(', ');
    if (more === 0) return joined;
    return this.i18n.translate('settings.mutedTerms.feeds.more', { names: joined, count: more });
  }
}
