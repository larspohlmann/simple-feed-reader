import {
  afterRenderEffect,
  Directive,
  effect,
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
import { pickTitleStep, TITLE_LINES } from './title-step';

/** Steps a title down until it fits three lines: it wears `step-1` … `step-n`, sized by `type.title-steps`. */
@Directive({ selector: '[appFitTitle]' })
export class FitTitleDirective {
  private readonly zone = inject(NgZone);
  private readonly title: HTMLElement = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly themeName = inject(ThemeNameService).name;
  private readonly fontLoads = inject(FontLoads).count;

  /** How many smaller sizes the title has: 2 on a card, 3 on the story headline. */
  readonly appFitTitle = input.required<number>();
  /** The title's text: it is content, so a new one shows only here. */
  readonly appFitTitleText = input.required<string>();
  /** What widens with the card, where the title itself does not. */
  readonly appFitTitleWithin = input<HTMLElement | null>(null);

  private readonly resizes = signal(0);

  constructor() {
    // All titles of a render are counted before the first one is changed.
    afterRenderEffect({
      earlyRead: () => {
        this.trackWhatChangesLines();
        return this.needsPick();
      },
      mixedReadWrite: (needsPick) => {
        this.trackWhatChangesLines();
        if (needsPick()) this.wearPickedStep();
      },
    });
    effect((onCleanup) => {
      const card = this.appFitTitleWithin();
      const resizing = card ? [this.title, card] : [this.title];
      // Judged in the next render: a title resized within the callback raises a ResizeObserver loop error.
      const judgeAgain = () => this.resizes.update((count) => count + 1);
      onCleanup(observeResize(this.zone, resizing, judgeAgain));
    });
  }

  private trackWhatChangesLines(): void {
    this.appFitTitle();
    this.appFitTitleText();
    this.themeName();
    this.fontLoads();
    this.resizes();
  }

  private needsPick(): boolean {
    const isMeasurable = this.title.clientWidth > 0 && readLineHeight(this.title) > 0;
    return isMeasurable && (readWornStep(this.title) > 0 || countLines(this.title) > TITLE_LINES);
  }

  private wearPickedStep(): void {
    const picked = pickTitleStep(this.appFitTitle(), (step) => {
      wearStep(this.title, step);
      return countLines(this.title);
    });
    wearStep(this.title, picked);
  }
}

function countLines(title: HTMLElement): number {
  return Math.round(title.clientHeight / readLineHeight(title));
}

/** 0 where the computed line height is `normal`. */
function readLineHeight(title: HTMLElement): number {
  return cssPixels(getComputedStyle(title).lineHeight);
}

function readWornStep(title: HTMLElement): number {
  return Number(/\bstep-(\d+)/.exec(title.className)?.[1] ?? 0);
}

function wearStep(title: HTMLElement, step: number): void {
  const worn = readWornStep(title);
  if (worn === step) return;
  title.classList.remove(`step-${worn}`);
  if (step > 0) title.classList.add(`step-${step}`);
}
