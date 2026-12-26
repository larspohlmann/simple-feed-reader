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
import { cssPixels } from '../../../shared/css-pixels';
import { observeResize } from '../../../shared/observe-resize';
import { StoryHeadlineComponent } from '../story-headline/story-headline.component';
import { StoryActionsComponent } from '../story-actions/story-actions.component';
import { StoryDatesComponent } from '../story-dates/story-dates.component';
import {
  CountsForm,
  StorySourceCountComponent,
} from '../story-source-count/story-source-count.component';
import {
  STORY_LIST_QUERY_PARAMS,
  storyListLink,
  storyRisingId,
  storySynopsisId,
  storyTitleId,
} from '../story';
import { StoryCard } from '../trending.models';
import { injectShownTrendingWindow } from '../shown-trending-window';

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

  readonly story = input.required<StoryCard>();
  readonly linked = input(true);
  /** The new sources that make the story rising (#3287), null when it is not. */
  readonly risingSources = input<number | null>(null);
  readonly unreadCount = input(0);
  /** Shows the synopsis's first line, with "more" beside it: the list layout's card (#2721). */
  readonly collapsibleSynopsis = input(false, { transform: booleanAttribute });
  /** The window its counts cover, on the Trending list; the story's own list counts the whole story (#3104). */
  protected readonly countsWindow = injectShownTrendingWindow();
  /** The unread number is live, the card's total is from the list's load: never show more unread than posts. */
  protected readonly postCount = computed(() =>
    Math.max(this.story().memberCount, this.unreadCount()),
  );
  protected readonly storyLink = computed(() => storyListLink(this.story().id));
  protected readonly storyListQueryParams = STORY_LIST_QUERY_PARAMS;
  protected readonly titleId = computed(() => storyTitleId(this.story().id));
  protected readonly synopsisId = computed(() =>
    this.story().synopsis ? storySynopsisId(this.story().id) : null,
  );
  protected readonly descriptionIds = computed(() => {
    const ids = [
      this.risingSources() === null ? null : storyRisingId(this.story().id),
      this.synopsisId(),
    ];
    return ids.filter((id) => id !== null).join(' ') || null;
  });
  protected readonly rowSynopsis = computed(() =>
    this.collapsibleSynopsis() ? this.story().synopsis : null,
  );
  protected readonly synopsisExpanded = linkedSignal({
    source: () => this.story().id,
    computation: () => false,
  });

  private readonly synopsisText = viewChild<ElementRef<HTMLElement>>('synopsisText');
  protected readonly synopsisOverflows = signal(false);

  private readonly foot = viewChild.required<ElementRef<HTMLElement>>('foot');
  private readonly counts = viewChild.required(StorySourceCountComponent);
  private readonly actions = viewChild.required(StoryActionsComponent);
  protected readonly countsForm = signal<CountsForm>('long');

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
    afterRenderEffect({
      read: () => {
        this.story();
        this.countsWindow();
        this.risingSources();
        this.actions().actions();
        this.fitCounts();
      },
    });
    effect((onCleanup) => {
      const resizing = [this.foot().nativeElement, this.counts().element];
      onCleanup(observeResize(this.zone, resizing, () => this.fitCounts()));
    });
  }

  private fitCounts(): void {
    const foot = this.foot().nativeElement;
    const isHidden = foot.clientWidth === 0;
    if (isHidden) return;
    const { paddingLeft, paddingRight, columnGap } = getComputedStyle(foot);
    const line = foot.clientWidth - cssPixels(paddingLeft) - cssPixels(paddingRight);
    const room = line - cssPixels(columnGap);
    const actions = this.actions().measureWidths();
    const counts = this.counts().measureLine();
    const numbersFit = counts.numbers + actions.withEnvelope <= room;
    this.countsForm.set(
      this.risingSources() !== null && numbersFit
        ? this.pickLongestForm(counts, room - actions.shown)
        : this.pickWindowForm(counts, actions, { line, room }),
    );
  }

  private pickLongestForm(counts: Record<CountsForm, number>, room: number): CountsForm {
    if (counts.long <= room) return 'long';
    return counts['short-window'] <= room ? 'short-window' : 'numbers';
  }

  /** Short only where that keeps the counts and the actions on one line, also once a follow adds the envelope: a row
   *  too long for that breaks from the start, not at the follow (#3279). */
  private pickWindowForm(
    counts: Record<CountsForm, number>,
    actions: { shown: number; withEnvelope: number },
    { line, room }: { line: number; room: number },
  ): CountsForm {
    const isShort =
      counts.long + actions.shown > room &&
      (counts['short-window'] + actions.withEnvelope <= room || counts.long > line);
    return isShort ? 'short-window' : 'long';
  }

  /** Measured only while cut to one line: open, the text never overflows its box. */
  private measureSynopsisOverflow(): void {
    if (this.synopsisExpanded()) return;
    const text = this.synopsisText()?.nativeElement;
    this.synopsisOverflows.set(!!text && text.scrollWidth > text.clientWidth);
  }
}
