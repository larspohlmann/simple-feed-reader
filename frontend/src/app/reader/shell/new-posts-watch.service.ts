import { Injectable, Signal, computed, inject, linkedSignal } from '@angular/core';
import { rxResource } from '@angular/core/rxjs-interop';
import { injectTabHidden } from '../../core/tab-visibility';
import { injectOffline } from '../../offline/connectivity.service';
import { ListPreferences } from '../list/list-preferences.service';
import { queryFromSelection } from '../query/entry-query';
import { watchesNewPosts } from '../query/query';
import { ReaderApi } from '../reader-api';
import { ContentChangeMarker } from '../state/content-change-marker';
import { ListContext } from '../state/list-context';
import { ListPage } from '../state/list-page';
import { NewPosts, findNewPosts, newestPostId } from '../state/new-posts';
import { RefreshService } from '../state/refresh.service';

interface VersionAtLoad {
  readonly loadedAt: string;
  readonly version: string | null;
}

interface PageRead {
  readonly loadedAt: string;
  readonly isOut: boolean;
  readonly page: ListPage | null;
}

/** Reads the open list's first page again once the server's lists have moved, and counts the rows the list lacks (#3295). */
@Injectable()
export class NewPostsWatch {
  private readonly api = inject(ReaderApi);
  private readonly list = inject(ListContext);
  private readonly marker = inject(ContentChangeMarker);
  private readonly refresh = inject(RefreshService);
  private readonly preferences = inject(ListPreferences);
  private readonly tabHidden = injectTabHidden();
  private readonly offline = injectOffline();

  /** The version the shown list was loaded against, or the first one read after that load. */
  private readonly baseline = linkedSignal<VersionAtLoad, string | null>({
    source: () => ({
      loadedAt: this.list.entries.loadedAt(),
      version: this.marker.listsVersion(),
    }),
    computation: ({ loadedAt, version }, previous) =>
      previous?.source.loadedAt === loadedAt ? (previous.value ?? version) : version,
  });

  private readonly mayRead = computed(
    () =>
      this.preferences.ready() &&
      watchesNewPosts(this.list.selection()) &&
      this.list.entries.items().length > 0 &&
      !this.list.entries.loading() &&
      !this.refresh.running() &&
      !this.tabHidden() &&
      !this.offline(),
  );

  private readonly firstPage = rxResource({
    params: () => {
      const version = this.marker.listsVersion();
      // Read ahead of `mayRead()`: a baseline first read when a hidden tab returns would be too new.
      const moved = version !== this.baseline();
      return moved && this.mayRead() ? version : undefined;
    },
    stream: () => this.api.entries(queryFromSelection(this.list.selection())!),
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

  /** The newest post the reader closed the notice on; a load of the list forgets it. */
  private readonly newestDismissedId = linkedSignal({
    source: this.list.entries.loadedAt,
    computation: () => 0,
  });

  /** What the route's list lacks; null while that is nothing, or the reader closed the notice. */
  readonly pending: Signal<NewPosts | null> = computed(() => {
    const page = this.freshPage();
    if (page === null || newestPostId(page.items) <= this.newestDismissedId()) return null;
    return findNewPosts(page, this.newestShownId());
  });

  dismiss(): void {
    this.newestDismissedId.set(newestPostId(this.freshPage()?.items ?? []));
  }
}
