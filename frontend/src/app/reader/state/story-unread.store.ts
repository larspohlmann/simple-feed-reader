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
  /** Reads the server has not saved yet: a load's answer cannot know of them, so none hands one back. */
  private readonly saving = accountSignal<ReadonlySet<number>>(new Set());
  private lastSequence = 0;

  beginLoad(): StoryUnreadLoad {
    const saving = this.saving();
    const saved = [...this.readSinceLoad.ids()].filter((id) => !saving.has(id));
    return { sequence: ++this.lastSequence, readsWhenSent: new Set(saved) };
  }

  adopt(load: StoryUnreadLoad, unreadByStory: ReadonlyMap<number, readonly number[]>): void {
    const updated = new Set<number>();
    const next = new Map(this.stories());
    for (const [storyId, entryIds] of unreadByStory) {
      if (load.sequence > (next.get(storyId)?.sequence ?? 0)) {
        next.set(storyId, { entryIds, sequence: load.sequence });
        updated.add(storyId);
      }
    }
    if (updated.size > 0) this.stories.set(next);
    if (load.readsWhenSent.size === 0) return;
    const listedElsewhere = this.collectListedOutside(updated);
    this.readSinceLoad.forgetWhere((id) => load.readsWhenSent.has(id) && !listedElsewhere.has(id));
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
    this.readSinceLoad.markAll(entryIds);
    this.saving.update((saving) => new Set([...saving, ...entryIds]));
  }

  confirmEntriesRead(entryIds: readonly number[]): void {
    this.saving.update((saving) => new Set([...saving].filter((id) => !entryIds.includes(id))));
  }

  markEntriesReadConfirmed(entryIds: readonly number[]): void {
    this.readSinceLoad.markAll(entryIds);
  }

  markEntryUnread(entryId: number): void {
    this.readSinceLoad.unmark(entryId);
    this.confirmEntriesRead([entryId]);
  }

  private collectListedOutside(updated: ReadonlySet<number>): ReadonlySet<number> {
    const listed = new Set<number>();
    for (const [storyId, story] of this.stories()) {
      if (!updated.has(storyId)) story.entryIds.forEach((id) => listed.add(id));
    }
    return listed;
  }
}
