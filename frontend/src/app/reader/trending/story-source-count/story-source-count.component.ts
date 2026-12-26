import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  inject,
  input,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { cssPixels } from '../../../shared/css-pixels';
import { IconComponent } from '../../../shared/icon/icon.component';
import { STORY_ICON } from '../story';
import { StorySources, TrendingWindow } from '../trending.models';

/** "Last 24 h: 7 sources · 3 shares" on a Trending story (#2017, #2229, #3104). */
@Component({
  selector: 'app-story-source-count',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TranslocoPipe, IconComponent],
  templateUrl: './story-source-count.component.html',
  styleUrl: './story-source-count.component.scss',
  host: { '[class.short-window]': 'shortWindow()' },
})
export class StorySourceCountComponent {
  readonly story = input.required<StorySources>();
  /** The Trending window the counts cover (#3104); null for counts over the whole story. */
  readonly window = input<TrendingWindow | null>(null);
  /** "24h" in place of "Last 24 h:", where the row has no room for more (#3279). */
  readonly shortWindow = input(false);
  protected readonly storyIcon = STORY_ICON;

  readonly element = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly longLabel = viewChild<ElementRef<HTMLElement>>('longLabel');
  private readonly shortLabel = viewChild<ElementRef<HTMLElement>>('shortLabel');

  /** Its width on one line with either label, whichever shows: the other one keeps its box while it is hidden. */
  measureLine(): { withLongLabel: number; withShortLabel: number } {
    const long = this.longLabel()?.nativeElement;
    const short = this.shortLabel()?.nativeElement;
    const counts = [...this.element.children].filter((part) => part !== long && part !== short);
    const gap = cssPixels(getComputedStyle(this.element).columnGap);
    const lineWith = (label: HTMLElement | undefined): number => {
      const parts = label ? [label, ...counts] : counts;
      const widths = parts.map((part) => part.getBoundingClientRect().width);
      return widths.reduce((sum, width) => sum + width, gap * (parts.length - 1));
    };
    return { withLongLabel: lineWith(long), withShortLabel: lineWith(short) };
  }
}
