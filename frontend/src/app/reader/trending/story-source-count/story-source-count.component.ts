import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  inject,
  input,
  signal,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { cssPixels } from '../../../shared/css-pixels';
import { IconComponent } from '../../../shared/icon/icon.component';
import { STORY_ICON } from '../story';
import { StorySources, TrendingWindow } from '../trending.models';

/** From widest to narrowest, with the parts each form hides: `short-window` says "24h" for "Last 24 h:" (#3279),
 *  `numbers` also drops the words of sources and shares, `bare-numbers` the label too (#3287). */
const COUNTS_FORMS = [
  { name: 'long', hides: '.window-short, .number' },
  { name: 'short-window', hides: '.window, .number' },
  { name: 'numbers', hides: '.window, .words' },
  { name: 'bare-numbers', hides: '.window, .window-short, .words' },
] as const;
type CountsForm = (typeof COUNTS_FORMS)[number]['name'];

/** "Last 24 h: 7 sources · +4 in 2 h · 3 shares" on a Trending story (#2017, #2229, #3104, #3287). */
@Component({
  selector: 'app-story-source-count',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TranslocoPipe, IconComponent],
  templateUrl: './story-source-count.component.html',
  styleUrl: './story-source-count.component.scss',
  host: {
    '[class.short-window]': "form() !== 'long'",
    '[class.numbers]': "form() === 'numbers' || form() === 'bare-numbers'",
    '[class.bare-numbers]': "form() === 'bare-numbers'",
  },
})
export class StorySourceCountComponent {
  readonly story = input.required<StorySources>();
  /** The Trending window the counts cover (#3104); null for counts over the whole story. */
  readonly window = input<TrendingWindow | null>(null);
  readonly risingSources = input<number | null>(null);
  protected readonly storyIcon = STORY_ICON;
  protected readonly form = signal<CountsForm>('long');

  readonly element = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;

  /** Takes the first form that fits `room` on one line, else the narrowest: what a form hides keeps its box. */
  fitInto(room: number): void {
    const fitting = COUNTS_FORMS.find(({ hides }) => this.measureWithout(hides) <= room);
    this.form.set(fitting?.name ?? 'bare-numbers');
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
