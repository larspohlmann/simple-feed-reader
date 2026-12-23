import { inject, Injectable } from '@angular/core';
import { StateSaveOutcome } from '../state/entries.store';
import { ListContext } from '../state/list-context';
import { isStory, leadOf } from '../state/list-item';
import { StoryRef } from './trending.models';
import { TrendingApi } from './trending-api';
import { TrendingCountStore } from './trending-count.store';

/** Hide on a Trending story (#2017): its card, when the list holds it, leaves in place (#2066) behind an offer to
 *  undo (#3192), and comes back if the hide fails. */
@Injectable()
export class TrendingHideAction {
  private readonly list = inject(ListContext);
  private readonly api = inject(TrendingApi);
  private readonly trendingCount = inject(TrendingCountStore);

  run(story: StoryRef): void {
    const card = this.list.entries.items().find((item) => isStory(item) && item.id === story.id);
    if (card) this.hideCard(story, leadOf(card).id);
    else this.hide(story, { onSaved: () => this.trendingCount.load() });
  }

  private hideCard(story: StoryRef, cardId: number): void {
    this.hide(story, {
      onStarted: () => {
        this.list.markLeaving(cardId);
        this.list.undoOffers.open(cardId);
      },
      onSaved: () => {
        this.trendingCount.load();
        this.list.undoOffers.arm(cardId, () => this.undo(story, cardId));
      },
      onFailed: () => this.list.stayInList(cardId),
    });
  }

  private hide(story: StoryRef, outcome: StateSaveOutcome): void {
    this.list.entries.runReported(
      this.api.hideStory(story.id),
      () => this.hide(story, outcome),
      outcome,
    );
  }

  private undo(story: StoryRef, cardId: number): void {
    this.list.entries.runReported(this.api.unhideStory(story.id), () => this.undo(story, cardId), {
      onStarted: () => this.list.stayInList(cardId),
      onSaved: () => this.trendingCount.load(),
      onFailed: () => this.list.markLeaving(cardId),
    });
  }
}
