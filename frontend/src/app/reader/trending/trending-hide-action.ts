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

  /** An undo asked for before the hide is saved shows the card at once and is sent once it is, so the server never
   *  gets them the other way round. */
  private hideCard(story: StoryRef, cardId: number): void {
    let saved = false;
    let undoRequested = false;
    this.hide(story, {
      onStarted: () => {
        undoRequested = false;
        this.list.markLeaving(cardId);
        this.list.undoOffers.open(cardId, () => {
          if (saved) return this.undo(story, cardId);
          undoRequested = true;
          this.list.stayInList(cardId);
        });
      },
      onSaved: () => {
        saved = true;
        if (undoRequested) this.undo(story, cardId);
        else this.trendingCount.load();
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
