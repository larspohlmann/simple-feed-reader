import { Injectable, Provider, inject } from '@angular/core';
import { EntriesStore } from '../state/entries.store';
import { ListContext } from '../state/list-context';
import { OpenStory } from '../state/open-story';
import { ListArrivals } from './list-arrivals.service';
import { ListCover } from './list-cover';
import { ListHeading } from './list-heading.service';
import { ListReload } from './list-reload.service';
import { NewPostsImages } from './new-posts-images.service';
import { NewPostsWatch } from './new-posts-watch.service';
import { ReaderRouteState } from './reader-route-state.service';

/** The list the reader's URL names. */
@Injectable()
export class RouteListContext extends ListContext {
  readonly entries = inject(EntriesStore);
  readonly selection = inject(ReaderRouteState).selection;
}

/** The route's list as the reader shell's list context, the cover a layer's list may lay over it (#2329), and the
 *  services that name it, reload it and watch for posts it lacks. */
export function provideRouteList(): Provider[] {
  return [
    ListCover,
    { provide: ListContext, useClass: RouteListContext },
    OpenStory,
    ListHeading,
    ListArrivals,
    ListReload,
    NewPostsWatch,
    NewPostsImages,
  ];
}
