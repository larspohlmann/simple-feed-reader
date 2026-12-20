import { Injectable } from '@angular/core';
import { accountSignal } from '../../core/auth/session-identity';
import { ReadSinceLoad } from './read-since-load';

export interface StoryUnreadLoad {
  readonly sequence: number;
  readonly readsWhenSent: ReadonlySet<number>;
}

interface StoryUnread {
  readonly entryIds: readonly number[];
  readonly sequence: number;
}

/** Every Trending story's unread entry ids, so each surface counts a story from one place (#3118). */
@Injectable({ providedIn: 'root' })
export class StoryUnreadStore {
  private readonly stories = accountSignal<ReadonlyMap<number, StoryUnread>>(new Map());
  private readonly readSinceLoad = new ReadSinceLoad();
  private readonly confirmedReads = new ReadSinceLoad();
  private lastSequence = 0;

  beginLoad(): StoryUnreadLoad {
    return { sequence: ++this.lastSequence, readsWhenSent: this.confirmedReads.ids() };
  }

  adopt(load: StoryUnreadLoad, unreadByStory: ReadonlyMap<number, readonly number[]>): void {
    const next = new Map(this.stories());
    const updated = new Set<number>();
    for (const [storyId, entryIds] of unreadByStory) {
      if (load.sequence > (next.get(storyId)?.sequence ?? 0)) {
        next.set(storyId, { entryIds, sequence: load.sequence });
        updated.add(storyId);
      }
    }
    this.stories.set(next);
    const listedElsewhere = new Set(
      [...next].filter(([storyId]) => !updated.has(storyId)).flatMap(([, story]) => story.entryIds),
    );
    const forgotten = (id: number): boolean =>
      load.readsWhenSent.has(id) && !listedElsewhere.has(id);
    this.readSinceLoad.forgetWhere(forgotten);
    this.confirmedReads.forgetWhere(forgotten);
  }

  adoptListed(storyId: number, entryIds: readonly number[]): void {
    this.stories.update((stories) =>
      new Map(stories).set(storyId, { entryIds, sequence: ++this.lastSequence }),
    );
  }

  countUnread(storyId: number): number {
    return this.countUnreadAmong(this.stories().get(storyId)?.entryIds ?? []);
  }

  countUnreadAmong(entryIds: readonly number[]): number {
    return this.readSinceLoad.countUnread(entryIds);
  }

  markEntriesRead(entryIds: readonly number[]): void {
    entryIds.forEach((id) => this.readSinceLoad.mark(id));
  }

  /** Only a read the server has saved may be handed back by a load's answer; one still saving may not. */
  confirmEntriesRead(entryIds: readonly number[]): void {
    const read = this.readSinceLoad.ids();
    entryIds.filter((id) => read.has(id)).forEach((id) => this.confirmedReads.mark(id));
  }

  markEntriesReadConfirmed(entryIds: readonly number[]): void {
    this.markEntriesRead(entryIds);
    this.confirmEntriesRead(entryIds);
  }

  markEntryUnread(entryId: number): void {
    this.readSinceLoad.unmark(entryId);
    this.confirmedReads.unmark(entryId);
  }
}
