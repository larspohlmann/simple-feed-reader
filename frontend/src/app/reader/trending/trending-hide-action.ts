import { inject, Injectable } from '@angular/core';
import { ListContext } from '../state/list-context';
import { isStory, leadOf } from '../state/list-item';
import { StoryRef } from './trending.models';
import { TrendingCountStore } from './trending-count.store';

/** Hide on a Trending story (#2017): its card, when the list holds it, leaves in place (#2066) behind an offer to
 *  undo (#3192), and comes back if the hide fails. */
@Injectable()
export class TrendingHideAction {
  private readonly list = inject(ListContext);
  private readonly trendingCount = inject(TrendingCountStore);

  run(story: StoryRef): void {
    const card = this.list.entries.items().find((item) => isStory(item) && item.id === story.id);
    if (card) this.hideCard(story, leadOf(card).id);
    else this.list.entries.hideTrendingStory(story, { onSaved: () => this.trendingCount.load() });
  }

  private hideCard(story: StoryRef, cardId: number): void {
    this.list.entries.hideTrendingStory(story, {
      onStarted: () => {
        this.list.markLeaving(cardId);
        this.list.undoOffers.open(cardId);
      },
      onSaved: () => {
        this.trendingCount.load();
        this.list.undoOffers.arm(cardId, () => this.undo(story, cardId));
      },
      onFailed: () => this.showCard(cardId),
    });
  }

  private undo(story: StoryRef, cardId: number): void {
    this.list.entries.unhideTrendingStory(story, {
      onStarted: () => this.showCard(cardId),
      onSaved: () => this.trendingCount.load(),
      onFailed: () => this.list.markLeaving(cardId),
    });
  }

  private showCard(cardId: number): void {
    this.list.undoOffers.withdraw(cardId);
    this.list.stayInList(cardId);
  }
}
