import {
  afterRenderEffect,
  DestroyRef,
  Directive,
  ElementRef,
  inject,
  input,
  NgZone,
  signal,
} from '@angular/core';
import { ThemeNameService } from '../../core/preferences/theme-name.service';
import { cssPixels } from '../css-pixels';
import { observeResize } from '../observe-resize';
import { FontLoads } from './font-loads';

const TITLE_LINES = 3;

/** Steps a title down until it fits three lines: it wears `step-1` … `step-n`, sized by `type.title-steps`. */
@Directive({ selector: '[appFitTitle]' })
export class FitTitleDirective {
  private readonly title: HTMLElement = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly themeName = inject(ThemeNameService).name;
  private readonly fontLoads = inject(FontLoads).count;

  /** The title's text: it is content, so a new one shows only here. */
  readonly text = input.required<string>({ alias: 'appFitTitle' });

  private readonly resizes = signal(0);
  private wornStep = 0;

  constructor() {
    // All titles of a render are counted before the first one is changed.
    afterRenderEffect({
      earlyRead: () => {
        this.text();
        this.themeName();
        this.fontLoads();
        this.resizes();
        // A new object each time, so the write phase follows every read.
        return this.readFit();
      },
      mixedReadWrite: (fit) => {
        const { smallerSizes, needsPick } = fit();
        if (needsPick) this.wearFirstFittingStep(smallerSizes);
      },
    });
    // Judged in the next render: a title resized within the callback raises a ResizeObserver loop error.
    const judgeAgain = () => this.resizes.update((count) => count + 1);
    inject(DestroyRef).onDestroy(observeResize(inject(NgZone), [this.title], judgeAgain));
  }

  private readFit(): { smallerSizes: number; needsPick: boolean } {
    const style = getComputedStyle(this.title);
    const smallerSizes = Number(style.getPropertyValue('--title-steps'));
    const hasStep = this.wornStep > 0;
    if (smallerSizes === 0 && !hasStep) return { smallerSizes, needsPick: false };
    const isMeasurable = this.title.clientWidth > 0 && cssPixels(style.lineHeight) > 0;
    return { smallerSizes, needsPick: isMeasurable && (hasStep || !this.fits()) };
  }

  /** The smallest size is worn uncounted: a title that does not fit it wraps on. */
  private wearFirstFittingStep(smallerSizes: number): void {
    this.wearStep(0);
    while (this.wornStep < smallerSizes && !this.fits()) this.wearStep(this.wornStep + 1);
  }

  private fits(): boolean {
    const lineHeight = cssPixels(getComputedStyle(this.title).lineHeight);
    return Math.round(this.title.clientHeight / lineHeight) <= TITLE_LINES;
  }

  private wearStep(step: number): void {
    if (step === this.wornStep) return;
    this.title.classList.remove(`step-${this.wornStep}`);
    if (step > 0) this.title.classList.add(`step-${step}`);
    this.wornStep = step;
  }
}
