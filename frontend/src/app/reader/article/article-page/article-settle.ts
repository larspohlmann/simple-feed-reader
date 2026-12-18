import { DestroyRef, Signal, effect, inject, signal, untracked } from '@angular/core';

export const SETTLE_CAP_MS = 1500;

export interface ArticleSettleParts {
  readonly key: Signal<string>;
  readonly loading: Signal<boolean>;
  readonly expectsBody: Signal<boolean>;
  readonly region: Signal<HTMLElement | undefined>;
  readonly partsPending: Signal<boolean>;
}

export class ArticleSettle {
  private readonly settledState = signal(false);
  readonly settled = this.settledState.asReadonly();
  private generation = 0;
  private awaitingDecoration = false;
  private firstScreenReady = false;
  private capTimer: ReturnType<typeof setTimeout> | undefined;
  private imageWait: AbortController | undefined;

  constructor(private readonly parts: ArticleSettleParts) {
    inject(DestroyRef).onDestroy(() => this.supersede());
    effect(() => {
      this.parts.key();
      const loading = this.parts.loading();
      untracked(() => (loading ? this.startGeneration() : this.finishLoading()));
    });
    effect(() => {
      const pending = this.parts.partsPending();
      untracked(() => {
        if (!pending && this.firstScreenReady) this.settle(this.generation);
      });
    });
  }

  markDecorated(): void {
    if (!this.awaitingDecoration) return;
    this.awaitingDecoration = false;
    this.waitForFirstScreenImages(this.generation);
  }

  private startGeneration(): number {
    this.supersede();
    this.settledState.set(false);
    return this.generation;
  }

  private supersede(): void {
    this.generation++;
    this.awaitingDecoration = false;
    this.firstScreenReady = false;
    clearTimeout(this.capTimer);
    this.imageWait?.abort();
  }

  private finishLoading(): void {
    const generation = this.startGeneration();
    this.capTimer = setTimeout(() => this.settle(generation), SETTLE_CAP_MS);
    if (this.parts.expectsBody()) {
      this.awaitingDecoration = true;
      return;
    }
    this.waitForFirstScreenImages(generation);
  }

  private waitForFirstScreenImages(generation: number): void {
    const pending = this.firstScreenImages();
    if (pending.length === 0) return this.markFirstScreenReady(generation);
    const wait = new AbortController();
    this.imageWait = wait;
    let remaining = pending.length;
    const onSettled = (): void => {
      if (--remaining === 0) this.markFirstScreenReady(generation);
    };
    for (const image of pending) {
      image.addEventListener('load', onSettled, { once: true, signal: wait.signal });
      image.addEventListener('error', onSettled, { once: true, signal: wait.signal });
    }
  }

  private firstScreenImages(): HTMLImageElement[] {
    const images = this.parts.region()?.querySelectorAll('img') ?? [];
    return Array.from(images).filter((image) => !image.complete && isOnScreen(image));
  }

  private markFirstScreenReady(generation: number): void {
    if (generation !== this.generation) return;
    this.firstScreenReady = true;
    if (!untracked(this.parts.partsPending)) this.settle(generation);
  }

  private settle(generation: number): void {
    if (generation !== this.generation) return;
    clearTimeout(this.capTimer);
    this.imageWait?.abort();
    this.awaitingDecoration = false;
    this.settledState.set(true);
  }
}

function isOnScreen(image: HTMLImageElement): boolean {
  const box = image.getBoundingClientRect();
  return box.bottom > 0 && box.top < window.innerHeight;
}
