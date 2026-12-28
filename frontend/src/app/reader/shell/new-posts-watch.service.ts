import { Injectable, NgZone, Signal, computed, inject, linkedSignal, signal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { EMPTY, Observable, catchError, concat, defer, map, tap } from 'rxjs';
import { injectTabHidden } from '../../core/tab-visibility';
import { wireTimestamp } from '../../core/wire-timestamp';
import { injectOffline } from '../../offline/connectivity.service';
import { ListPreferences } from '../list/list-preferences.service';
import { queryFromSelection } from '../query/entry-query';
import { Selection, listKey, watchesNewPosts } from '../query/query';
import { ReaderApi } from '../reader-api';
import { ListContext } from '../state/list-context';
import { ListItem } from '../state/list-item';
import { ListPage } from '../state/list-page';
import { NewPosts, findNewPosts, findNewRows, newestPostId } from '../state/new-posts';
import { RefreshService } from '../state/refresh.service';
import { isSocialFeed } from '../state/social-sections';
import { SubscriptionRows } from '../state/subscription-rows';
import { ListArrivals } from './list-arrivals.service';

/** The server rebuilds its list cache each minute (docs/list-cache.md), so a page read sooner may still be the old one. */
export const LIST_CACHE_CATCH_UP_MS = 90_000;

interface ListState {
  readonly selection: Selection;
  readonly loading: boolean;
  readonly arrivalMark: number;
}

interface ReadRequest {
  readonly arrivals: number | undefined;
  readonly hasEnough: boolean;
}

interface FreshPage {
  readonly page: ListPage;
  readonly readAt: string;
}

interface PageRead {
  readonly loadedAt: string;
  readonly isOut: boolean;
  readonly fresh: FreshPage | null;
}

/** Reads the open list's first page again once its arrival mark has moved, and counts the rows the list lacks (#3295). */
@Injectable()
export class NewPostsWatch {
  private readonly api = inject(ReaderApi);
  private readonly list = inject(ListContext);
  private readonly arrivals = inject(ListArrivals);
  private readonly subscriptions = inject(SubscriptionRows);
  private readonly zone = inject(NgZone);
  private readonly refresh = inject(RefreshService);
  private readonly preferences = inject(ListPreferences);
  private readonly tabHidden = injectTabHidden();
  private readonly offline = injectOffline();

  /** How often the arrival mark has moved since the list loaded; the first counts to arrive are no move. */
  private readonly arrivalsSeen = linkedSignal<ListState, number>({
    source: () => ({
      selection: this.list.selection(),
      loading: this.list.entries.loading(),
      arrivalMark: this.arrivals.mark(),
    }),
    computation: ({ selection, loading, arrivalMark }, previous) => {
      if (loading || previous?.source.selection !== selection) return 0;
      const lastMark = previous.source.arrivalMark;
      const moved = lastMark !== 0 && lastMark !== arrivalMark;
      return moved ? previous.value + 1 : previous.value;
    },
  });

  /** The list whatever its order and unread switch, so that neither offers a closed notice again. */
  private readonly openList = computed(() => listKey(this.list.selection()));

  private readonly closed = linkedSignal({ source: this.openList, computation: () => false });

  private readonly mayRead = computed(
    () =>
      this.preferences.ready() &&
      watchesNewPosts(this.list.selection()) &&
      this.list.entries.items().length > 0 &&
      !this.refresh.running() &&
      !this.offline(),
  );

  private readonly newestShownId = computed(() => newestPostId(this.list.entries.items()));

  /** What the latest read brought. Kept apart from `freshPage`, which hangs on the arrivals read and so cannot decide them. */
  private readonly lastRead = signal<FreshPage | null>(null);
  private readonly lastReadFoundPosts = computed(
    () => this.findNewPostsIn(this.lastRead()) !== null,
  );

  /** The arrivals the page is read for. A hidden tab that has found posts keeps to those until the reader is back. */
  private readonly arrivalsRead = linkedSignal<ReadRequest, number | undefined>({
    source: () => {
      // Both are read ahead of the rest: unread, they miss a change taken back, or a list left and returned to.
      const arrivals = this.arrivalsSeen();
      const closed = this.closed();
      return {
        arrivals: arrivals > 0 && !closed && this.mayRead() ? arrivals : undefined,
        hasEnough: this.tabHidden() && this.lastReadFoundPosts(),
      };
    },
    computation: ({ arrivals, hasEnough }, previous) =>
      hasEnough && arrivals !== undefined ? (previous?.value ?? arrivals) : arrivals,
  });

  private readonly firstPage = rxResource({
    params: () => this.arrivalsRead(),
    stream: () => this.readNowAndOnceCacheCaughtUp(),
  });

  /** The page last read for the shown list, held while a newer read is out so that the count does not flicker. */
  private readonly freshPage = linkedSignal<PageRead, FreshPage | null>({
    source: () => ({
      loadedAt: this.list.entries.loadedAt(),
      isOut: this.firstPage.isLoading(),
      fresh: this.firstPage.hasValue() ? this.firstPage.value() : null,
    }),
    computation: ({ loadedAt, isOut, fresh }, previous) =>
      isOut && previous?.source.loadedAt === loadedAt ? previous.value : fresh,
  });

  /** The rows the route's list lacks, the first to show first. */
  readonly waitingRows: Signal<readonly ListItem[]> = computed(() => {
    const fresh = this.freshPage();
    return fresh === null ? [] : findNewRows(fresh.page, this.newestShownId());
  });

  /** What the route's list lacks; null while that is nothing, or the reader closed the notice. */
  readonly pending: Signal<NewPosts | null> = computed(() => this.findNewPostsIn(this.freshPage()));

  /** Puts the waiting posts above the list. More of them than a page leave a gap below, so their page then takes the
   *  list's place, as in a list by publish time: a new post can sort past that page, and only its cursor leads there (#3326). */
  show(): void {
    const fresh = this.freshPage();
    if (fresh === null) return;
    const { entries } = this.list;
    const waiting = this.waitingRows();
    if (this.pending()?.more) entries.replaceWith(fresh.page, fresh.readAt);
    else if (this.listsNetworkPosts()) entries.replaceWith(fresh.page, fresh.readAt, waiting);
    else entries.prepend(waiting, fresh.readAt);
  }

  /** Closes the notice for as long as the reader stays in this list. */
  dismiss(): void {
    this.closed.set(true);
  }

  private listsNetworkPosts(): boolean {
    const selection = this.list.selection();
    if (selection.kind === 'network') return true;
    const feed = selection.kind === 'subscription' ? this.subscriptions.find(selection.id) : null;
    return feed !== null && isSocialFeed(feed);
  }

  private findNewPostsIn(fresh: FreshPage | null): NewPosts | null {
    return fresh === null ? null : findNewPosts(fresh.page, this.newestShownId());
  }

  private readNowAndOnceCacheCaughtUp(): Observable<FreshPage> {
    this.lastRead.set(null);
    const query = queryFromSelection(this.list.selection())!;
    const page = defer(() => {
      const readAt = wireTimestamp(new Date());
      return this.api.entries(query).pipe(map((read) => ({ page: read, readAt })));
    }).pipe(
      tap((fresh) => this.lastRead.set(fresh)),
      catchError(() => EMPTY),
    );
    return concat(page, this.waitForListCache(), page);
  }

  private waitForListCache(): Observable<never> {
    return new Observable((subscriber) => {
      const timer = this.zone.runOutsideAngular(() =>
        setTimeout(() => this.zone.run(() => subscriber.complete()), LIST_CACHE_CATCH_UP_MS),
      );
      return () => clearTimeout(timer);
    });
  }
}
