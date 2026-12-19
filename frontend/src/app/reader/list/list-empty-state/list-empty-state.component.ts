import { Component, computed, inject, input, ChangeDetectionStrategy } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { CaughtUpIllustrationComponent } from '../caught-up-illustration/caught-up-illustration.component';
import { CatalogAvailability } from '../../feeds/catalog/catalog-availability';
import { EmptyListReload } from './empty-list-reload';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import {
  Selection,
  isUnreadOnly,
  searchTermOf,
  trendingWindowOf,
  visibleSearchTerm,
} from '../../query/query';
import { injectOffline } from '../../../offline/connectivity.service';

const FEW_SUBSCRIPTIONS = 5;

/** The message a list shows when nothing in it is left to see. */
@Component({
  selector: 'app-list-empty-state',
  imports: [RouterLink, TranslocoPipe, CaughtUpIllustrationComponent],
  templateUrl: './list-empty-state.component.html',
  styleUrl: './list-empty-state.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  hostDirectives: [EmptyListReload],
})
export class ListEmptyStateComponent {
  readonly selection = input.required<Selection>();
  /** How many saved searches the account keeps. The combined view's empty state
   *  distinguishes "you have none" from "yours match nothing". */
  readonly savedSearchCount = input(0);

  private readonly catalog = inject(CatalogAvailability);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly offline = injectOffline();

  /** Kept is stored on the device; every other list needs the server (#2830). */
  protected readonly unavailableOffline = computed(
    () => this.offline() && this.selection().kind !== 'kept',
  );

  /** The search term for the message — the trailing space is the server's
   *  whole-word-match signal, not part of what the user typed, so it must not
   *  appear in text a human reads (#408 follow-up). */
  protected readonly displayedSearchTerm = computed(() =>
    visibleSearchTerm(searchTermOf(this.selection())),
  );

  protected readonly trendingRule = computed(() =>
    trendingWindowOf(this.selection()) === 'week'
      ? 'reader.trendingEmptyWeek'
      : 'reader.trendingEmptyDay',
  );

  protected readonly unreadOnly = computed(() => isUnreadOnly(this.selection()));

  /** The /discover nudge is for an account still building its reading list. */
  protected readonly suggestFeeds = computed(
    () =>
      !this.catalog.knownEmpty() &&
      this.subscriptions.resolved() &&
      this.subscriptions.subscriptions().length < FEW_SUBSCRIPTIONS,
  );
}
