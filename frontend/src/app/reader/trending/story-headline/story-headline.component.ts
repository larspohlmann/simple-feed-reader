import {
  afterRenderEffect,
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  ElementRef,
  inject,
  input,
  NgZone,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ThemeNameService } from '../../../core/preferences/theme-name.service';
import { cssPixels } from '../../../shared/css-pixels';
import { observeResize } from '../../../shared/observe-resize';
import { IconComponent } from '../../../shared/icon/icon.component';
import { STORY_ICON, storyRisingId, storySynopsisId, storyTitleId } from '../story';
import { pickTitleStep, TitleStep } from './title-step';

/** A Trending story's glyph, event headline, optional `storyMeta` line and synopsis: the Trending card's face, and the story page's lead. */
@Component({
  selector: 'app-story-headline',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [IconComponent, TranslocoPipe],
  templateUrl: './story-headline.component.html',
  styleUrl: './story-headline.component.scss',
})
export class StoryHeadlineComponent {
  private readonly zone = inject(NgZone);
  private readonly host: ElementRef<HTMLElement> = inject(ElementRef);
  private readonly themeName = inject(ThemeNameService).name;

  readonly storyId = input.required<number>();
  readonly title = input.required<string>();
  readonly synopsis = input<string | null>(null);
  readonly unreadCount = input(0);
  readonly rising = input(false);
  protected readonly storyIcon = STORY_ICON;
  protected readonly titleId = computed(() => storyTitleId(this.storyId()));
  protected readonly risingId = computed(() => storyRisingId(this.storyId()));
  protected readonly synopsisId = computed(() => storySynopsisId(this.storyId()));

  private readonly heading = viewChild.required<ElementRef<HTMLElement>>('heading');
  private pendingFrame: number | null = null;

  constructor() {
    afterRenderEffect({
      mixedReadWrite: () => {
        this.title();
        this.themeName();
        this.fitTitle();
      },
    });
    effect((onCleanup) => {
      // The host too: it widens while the title and its column stay at the title's max-width.
      const resizing = [this.heading().nativeElement, this.host.nativeElement];
      const refit = () => this.fitTitleNextFrame();
      const stopObserving = observeResize(this.zone, resizing, refit);
      const stopAwaitingFonts = onFontsLoaded(this.zone, refit);
      onCleanup(() => {
        stopObserving();
        stopAwaitingFonts();
        this.cancelPendingFrame();
      });
    });
  }

  /** Resizing the observed title within its own callback raises a ResizeObserver loop error. */
  private fitTitleNextFrame(): void {
    this.pendingFrame ??= requestAnimationFrame(() => {
      this.pendingFrame = null;
      this.fitTitle();
    });
  }

  private cancelPendingFrame(): void {
    if (this.pendingFrame === null) return;
    cancelAnimationFrame(this.pendingFrame);
    this.pendingFrame = null;
  }

  private fitTitle(): void {
    const heading = this.heading().nativeElement;
    const isMeasurable = heading.clientWidth > 0 && readLineHeight(heading) > 0;
    if (!isMeasurable) return;
    const picked = pickTitleStep((step) => {
      wearStep(heading, step);
      return Math.round(heading.clientHeight / readLineHeight(heading));
    });
    wearStep(heading, picked);
  }
}

/** A font swap can leave the worn step's box unchanged, so no resize tells of it. */
function onFontsLoaded(zone: NgZone, callback: () => void): () => void {
  const fonts = 'fonts' in document ? document.fonts : null;
  if (!fonts) return () => undefined;
  zone.runOutsideAngular(() => fonts.addEventListener('loadingdone', callback));
  return () => fonts.removeEventListener('loadingdone', callback);
}

/** 0 where the computed line height is `normal`. */
function readLineHeight(heading: HTMLElement): number {
  return cssPixels(getComputedStyle(heading).lineHeight);
}

function wearStep(heading: HTMLElement, step: TitleStep): void {
  heading.classList.toggle('step-1', step === 1);
  heading.classList.toggle('step-2', step === 2);
}
