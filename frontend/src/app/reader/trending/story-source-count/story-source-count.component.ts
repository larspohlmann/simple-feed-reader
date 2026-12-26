import { ChangeDetectionStrategy, Component, ElementRef, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { cssPixels } from '../../../shared/css-pixels';
import { IconComponent } from '../../../shared/icon/icon.component';
import { STORY_ICON } from '../story';
import { StorySources, TrendingWindow } from '../trending.models';

/** `short-window` says "24h" for "Last 24 h:" (#3279); `numbers` also drops the words of sources and shares (#3287). */
export type CountsForm = 'long' | 'short-window' | 'numbers';

/** "Last 24 h: 7 sources · +4 in 2 h · 3 shares" on a Trending story (#2017, #2229, #3104, #3287). */
@Component({
  selector: 'app-story-source-count',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TranslocoPipe, IconComponent],
  templateUrl: './story-source-count.component.html',
  styleUrl: './story-source-count.component.scss',
  host: {
    '[class.short-window]': "form() !== 'long'",
    '[class.numbers]': "form() === 'numbers'",
  },
})
export class StorySourceCountComponent {
  readonly story = input.required<StorySources>();
  /** The Trending window the counts cover (#3104); null for counts over the whole story. */
  readonly window = input<TrendingWindow | null>(null);
  readonly form = input<CountsForm>('long');
  /** The new sources that make the story rising, null when it is not. */
  readonly risingSources = input<number | null>(null);
  protected readonly storyIcon = STORY_ICON;

  readonly element = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;

  /** Its width on one line in each form, whichever shows: what a form hides keeps its box. */
  measureLine(): Record<CountsForm, number> {
    const hiddenText = this.isNarrow() ? '.words' : '.number';
    return {
      long: this.measureWithout(`.window-short, ${hiddenText}`),
      'short-window': this.measureWithout(`.window, ${hiddenText}`),
      numbers: this.measureWithout('.window, .words'),
    };
  }

  private isNarrow(): boolean {
    const count = this.element.querySelector('.count');
    return !!count && getComputedStyle(count).getPropertyValue('--narrow-counts') !== '';
  }

  private measureWithout(hidden: string, row: Element = this.element): number {
    const shown = [...row.children].filter((part) => !part.matches(hidden));
    const widths = shown.map((part) =>
      part.querySelector('.words')
        ? this.measureWithout(hidden, part)
        : part.getBoundingClientRect().width,
    );
    const gaps = cssPixels(getComputedStyle(row).columnGap) * (shown.length - 1);
    return widths.reduce((sum, width) => sum + width, gaps);
  }
}
