import { Injectable, inject } from '@angular/core';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { ReadSinceLoad } from '../state/read-since-load';
import { StaleGatedLoad } from '../state/stale-gated-load';
import { TrendingApi } from './trending-api';
import { TrendingWindow } from './trending.models';

/** The unread count of each story a Trending window shows (#3104): the ids the server names, less the ones read
 *  here since, recounted after every read as the followed stories are. */
@Injectable({ providedIn: 'root' })
export class TrendingUnreadStore {
  private readonly api = inject(TrendingApi);
  private readonly preferences = inject(PreferencesService);

  private readonly unreadByStory = accountSignal<ReadonlyMap<number, readonly number[]>>(new Map());
  private readonly readSinceLoad = new ReadSinceLoad();
  private readonly loads = new StaleGatedLoad();
  private loadedWindow: TrendingWindow | null = null;

  constructor() {
    onIdentityChange(() => this.leave());
  }

  countUnread(storyId: number): number {
    return this.readSinceLoad.countUnread(this.unreadByStory().get(storyId) ?? []);
  }

  load(window: TrendingWindow): void {
    if (!this.preferences.trendingEnabled()) return;
    this.loadedWindow = window;
    const readsWhenSent = this.readSinceLoad.ids();
    this.loads.run(this.api.unread(window), (response) => {
      this.unreadByStory.set(
        new Map(response.stories.map((story) => [story.id, story.unreadEntryIds])),
      );
      this.readSinceLoad.forget(readsWhenSent);
    });
  }

  /** Off the Trending list nothing shows the counts: no recount asks, and the next visit loads afresh. */
  leave(): void {
    this.loads.forget();
    this.loadedWindow = null;
  }

  /** After a read the server saved; nothing while the Trending list is not on screen. */
  recountUnread(): void {
    if (this.loadedWindow !== null) this.load(this.loadedWindow);
  }

  markEntryRead(entryId: number): void {
    if (this.loadedWindow !== null) this.readSinceLoad.mark(entryId);
  }

  markEntryUnread(entryId: number): void {
    this.readSinceLoad.unmark(entryId);
  }
}
