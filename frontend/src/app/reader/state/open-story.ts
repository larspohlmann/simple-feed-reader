import { Injectable, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { accountSignal } from '../../core/auth/session-identity';
import { ListContext } from './list-context';
import { LandedList } from './landed-list';
import { StoryUnreadStore } from './story-unread.store';
import { publishedOrCreated } from '../format';
import { EntryDto } from '../models';
import { StoryCard } from '../trending/trending.models';

interface LandedStory {
  readonly id: number;
  readonly card: StoryCard | null;
  readonly followed: boolean;
  readonly memberCount: number;
}

/** What the last story page its host's list landed said of its story (#2329): its card, row count,
 *  and whether the reader follows it. */
@Injectable()
export class OpenStory {
  private readonly storyUnread = inject(StoryUnreadStore);
  private readonly landedStory = accountSignal<LandedStory | null>(null);

  constructor() {
    inject(ListContext)
      .entries.listLanded.pipe(takeUntilDestroyed())
      .subscribe((list) => this.landed(list));
  }

  cardOf(id: number): StoryCard | null {
    return this.storyOf(id)?.card ?? null;
  }

  memberCountOf(id: number): number | null {
    return this.storyOf(id)?.memberCount ?? null;
  }

  followedOnServer(id: number): boolean {
    return this.storyOf(id)?.followed ?? false;
  }

  /** Whether the entry is from the 2 hours whose new sources make the story rise (#3306). */
  isOfTheRise(entry: Pick<EntryDto, 'publishedAt' | 'createdAt'>): boolean {
    const card = this.landedStory()?.card;
    if (!card?.rising) return false;
    return Date.parse(publishedOrCreated(entry)) >= Date.parse(card.newSourcesSince);
  }

  private storyOf(id: number): LandedStory | null {
    const story = this.landedStory();
    return story?.id === id ? story : null;
  }

  private landed({ query, page }: LandedList): void {
    if (query.storyId == null || page === null) {
      this.landedStory.set(null);
      return;
    }
    this.storyUnread.adoptListed(query.storyId, page.unreadEntryIds ?? []);
    this.landedStory.set({
      id: query.storyId,
      card: page.story ?? null,
      followed: typeof page.lastOpenedAt === 'string',
      memberCount: page.memberCount ?? 0,
    });
  }
}
