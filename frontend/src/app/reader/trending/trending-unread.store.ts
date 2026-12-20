import { Injectable, inject } from '@angular/core';
import { onIdentityChange } from '../../core/auth/session-identity';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { StaleGatedLoad } from '../state/stale-gated-load';
import { StoryUnreadStore } from '../state/story-unread.store';
import { TrendingApi } from './trending-api';
import { TrendingWindow } from './trending.models';

/** The unread count of each story a Trending window shows (#3104): counted from the shared story store,
 *  recounted after every read as the followed stories are. */
@Injectable({ providedIn: 'root' })
export class TrendingUnreadStore {
  private readonly api = inject(TrendingApi);
  private readonly preferences = inject(PreferencesService);

  private readonly storyUnread = inject(StoryUnreadStore);
  private readonly loads = new StaleGatedLoad();
  private loadedWindow: TrendingWindow | null = null;

  constructor() {
    onIdentityChange(() => this.leave());
  }

  countUnread(storyId: number): number {
    return this.storyUnread.countUnread(storyId);
  }

  load(window: TrendingWindow): void {
    if (!this.preferences.trendingEnabled()) return;
    this.loadedWindow = window;
    const unreadLoad = this.storyUnread.beginLoad();
    this.loads.run(this.api.unread(window), (response) => {
      this.storyUnread.adopt(
        unreadLoad,
        new Map(response.stories.map((story) => [story.id, story.unreadEntryIds])),
      );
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
}
