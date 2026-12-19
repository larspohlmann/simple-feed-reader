import {
  afterRenderEffect,
  booleanAttribute,
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  ElementRef,
  inject,
  input,
  linkedSignal,
  NgZone,
  signal,
  viewChild,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { observeResize } from '../../../shared/observe-resize';
import { StoryHeadlineComponent } from '../story-headline/story-headline.component';
import { StoryActionsComponent } from '../story-actions/story-actions.component';
import { StoryDatesComponent } from '../story-dates/story-dates.component';
import { StorySourceCountComponent } from '../story-source-count/story-source-count.component';
import { STORY_LIST_QUERY_PARAMS, storyListLink, storySynopsisId, storyTitleId } from '../story';
import { StoryCard, TrendingWindow } from '../trending.models';
import { TrendingUnreadStore } from '../trending-unread.store';

/** A story's event headline, counts, dates and actions: one card on the Trending list, the magazine and the story page, linking to the story's list unless it is on that page (#2329, #2447). */
@Component({
  selector: 'app-story-title',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    NgTemplateOutlet,
    RouterLink,
    StoryHeadlineComponent,
    StorySourceCountComponent,
    StoryDatesComponent,
    StoryActionsComponent,
    TranslocoPipe,
  ],
  templateUrl: './story-title.component.html',
  styleUrl: './story-title.component.scss',
})
export class StoryTitleComponent {
  private readonly zone = inject(NgZone);
  private readonly trendingUnread = inject(TrendingUnreadStore);

  readonly story = input.required<StoryCard>();
  readonly linked = input(true);
  readonly rising = input(false);
  /** The Trending window its counts cover; none on the story's own page, which counts the whole story (#3104). */
  readonly window = input<TrendingWindow | null>(null);
  /** The story's unread members as the Trending list's card sent them; none on the story's own page. */
  readonly unreadEntryIds = input<readonly number[]>([]);
  /** Shows the synopsis's first line, with "more" beside it: the list layout's card (#2721). */
  readonly collapsibleSynopsis = input(false, { transform: booleanAttribute });
  protected readonly unreadCount = computed(() =>
    this.trendingUnread.countUnread(this.unreadEntryIds()),
  );
  protected readonly storyLink = computed(() => storyListLink(this.story().id));
  protected readonly storyListQueryParams = STORY_LIST_QUERY_PARAMS;
  protected readonly titleId = computed(() => storyTitleId(this.story().id));
  protected readonly synopsisId = computed(() =>
    this.story().synopsis ? storySynopsisId(this.story().id) : null,
  );
  protected readonly rowSynopsis = computed(() =>
    this.collapsibleSynopsis() ? this.story().synopsis : null,
  );
  protected readonly synopsisExpanded = linkedSignal({
    source: () => this.story().id,
    computation: () => false,
  });

  private readonly synopsisText = viewChild<ElementRef<HTMLElement>>('synopsisText');
  protected readonly synopsisOverflows = signal(false);

  constructor() {
    afterRenderEffect({
      read: () => {
        this.rowSynopsis();
        this.measureSynopsisOverflow();
      },
    });
    effect((onCleanup) => {
      const text = this.synopsisText()?.nativeElement;
      if (text) onCleanup(observeResize(this.zone, [text], () => this.measureSynopsisOverflow()));
    });
  }

  /** Measured only while cut to one line: open, the text never overflows its box. */
  private measureSynopsisOverflow(): void {
    if (this.synopsisExpanded()) return;
    const text = this.synopsisText()?.nativeElement;
    this.synopsisOverflows.set(!!text && text.scrollWidth > text.clientWidth);
  }
}
