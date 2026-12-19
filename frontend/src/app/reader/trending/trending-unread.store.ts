import { Injectable } from '@angular/core';
import { ReadSinceLoad } from '../state/read-since-load';

/** A Trending card's unread count (#3104): the ids the server sent, less the ones read here since. */
@Injectable({ providedIn: 'root' })
export class TrendingUnreadStore {
  private readonly readSinceLoad = new ReadSinceLoad();

  countUnread(unreadEntryIds: readonly number[]): number {
    return this.readSinceLoad.countUnread(unreadEntryIds);
  }

  markEntryRead(entryId: number): void {
    this.readSinceLoad.mark(entryId);
  }

  markEntryUnread(entryId: number): void {
    this.readSinceLoad.unmark(entryId);
  }
}
