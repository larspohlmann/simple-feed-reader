import { Injectable, NgZone, Signal, computed, inject, linkedSignal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { EMPTY, Observable, catchError, concat, defer, switchMap } from 'rxjs';
import { injectTabHidden } from '../../core/tab-visibility';
import { injectOffline } from '../../offline/connectivity.service';
import { ListPreferences } from '../list/list-preferences.service';
import { queryFromSelection } from '../query/entry-query';
import { identityKey, watchesNewPosts } from '../query/query';
import { ReaderApi } from '../reader-api';
import { ListContext } from '../state/list-context';
import { ListPage } from '../state/list-page';
import { NewPosts, findNewPosts, newestPostId } from '../state/new-posts';
import { RefreshService } from '../state/refresh.service';
import { ListHeading } from './list-heading.service';

/** The server rebuilds its list cache each minute (docs/list-cache.md), so a page read sooner may still be the old one. */
export const LIST_CACHE_CATCH_UP_MS = 90_000;

interface ListTotal {
  readonly loading: boolean;
  readonly entries: number;
}

interface PageRead {
  readonly loadedAt: string;
  readonly isOut: boolean;
  readonly page: ListPage | null;
}

/** Reads the open list's first page again once its total count has changed, and counts the rows the list lacks (#3295). */
@Injectable()
export class NewPostsWatch {
  private readonly api = inject(ReaderApi);
  private readonly list = inject(ListContext);
  private readonly heading = inject(ListHeading);
  private readonly zone = inject(NgZone);
  private readonly refresh = inject(RefreshService);
  private readonly preferences = inject(ListPreferences);
  private readonly tabHidden = injectTabHidden();
  private readonly offline = injectOffline();

  /** How often the list's total has changed since the list loaded; the first counts to arrive are no change. */
  private readonly totalChanges = linkedSignal<ListTotal, number>({
    source: () => ({
      loading: this.list.entries.loading(),
      entries: this.heading.entryTotal(),
    }),
    computation: ({ loading, entries }, previous) => {
      if (loading || !previous) return 0;
      const lastSeen = previous.source.entries;
      const changed = lastSeen !== 0 && lastSeen !== entries;
      return changed ? previous.value + 1 : previous.value;
    },
  });

  /** The list whatever its order and unread switch, so that neither offers a closed notice again. */
  private readonly listIdentity = computed(() => {
    const selection = this.list.selection();
    return `${selection.kind}:${identityKey(selection)}`;
  });

  private readonly closed = linkedSignal({ source: this.listIdentity, computation: () => false });

  private readonly mayRead = computed(
    () =>
      this.preferences.ready() &&
      watchesNewPosts(this.list.selection()) &&
      this.list.entries.items().length > 0 &&
      !this.refresh.running() &&
      !this.tabHidden() &&
      !this.offline(),
  );

  private readonly firstPage = rxResource({
    params: () => {
      // Both are read ahead of the rest: unread, they miss a change taken back, or a list left and returned to.
      const changes = this.totalChanges();
      const closed = this.closed();
      return changes > 0 && !closed && this.mayRead() ? changes : undefined;
    },
    stream: () => this.readNowAndOnceCacheCaughtUp(),
  });

  /** The page last read for the shown list, held while a newer read is out so that the count does not flicker. */
  private readonly freshPage = linkedSignal<PageRead, ListPage | null>({
    source: () => ({
      loadedAt: this.list.entries.loadedAt(),
      isOut: this.firstPage.isLoading(),
      page: this.firstPage.hasValue() ? this.firstPage.value() : null,
    }),
    computation: ({ loadedAt, isOut, page }, previous) =>
      isOut && previous?.source.loadedAt === loadedAt ? previous.value : page,
  });

  private readonly newestShownId = computed(() => newestPostId(this.list.entries.items()));

  /** What the route's list lacks; null while that is nothing, or the reader closed the notice. */
  readonly pending: Signal<NewPosts | null> = computed(() => {
    const page = this.freshPage();
    return page === null ? null : findNewPosts(page, this.newestShownId());
  });

  /** Closes the notice for as long as the reader stays in this list. */
  dismiss(): void {
    this.closed.set(true);
  }

  private readNowAndOnceCacheCaughtUp(): Observable<ListPage> {
    const query = queryFromSelection(this.list.selection())!;
    const page = defer(() => this.api.entries(query)).pipe(catchError(() => EMPTY));
    return concat(page, this.waitForListCache().pipe(switchMap(() => page)));
  }

  private waitForListCache(): Observable<void> {
    return new Observable((subscriber) => {
      const fire = (): void => {
        subscriber.next();
        subscriber.complete();
      };
      const timer = this.zone.runOutsideAngular(() =>
        setTimeout(() => this.zone.run(fire), LIST_CACHE_CATCH_UP_MS),
      );
      return () => clearTimeout(timer);
    });
  }
}
