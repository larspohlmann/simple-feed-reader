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
  private lastSequence = 0;

  beginLoad(): StoryUnreadLoad {
    return { sequence: ++this.lastSequence, readsWhenSent: this.readSinceLoad.ids() };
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
    entryIds.forEach((id) => this.readSinceLoad.mark(id));
  }

  markEntryUnread(entryId: number): void {
    this.readSinceLoad.unmark(entryId);
  }
}
