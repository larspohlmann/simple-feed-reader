import { DestroyRef, Signal, computed, effect, inject, signal, untracked } from '@angular/core';

export const SETTLE_CAP_MS = 1500;

export interface ArticleSettleParts {
  readonly key: Signal<string>;
  readonly loading: Signal<boolean>;
  readonly expectsBody: Signal<boolean>;
  readonly region: Signal<HTMLElement | undefined>;
  readonly partsPending: Signal<boolean>;
}

type SettlePhase = 'loading' | 'decorating' | 'images' | 'ready' | 'settled';

export class ArticleSettle {
  private readonly phase = signal<SettlePhase>('loading');
  readonly settled = computed(() => this.phase() === 'settled');
  private generation = 0;
  private capTimer: ReturnType<typeof setTimeout> | undefined;
  private imageWait: AbortController | undefined;

  constructor(private readonly parts: ArticleSettleParts) {
    inject(DestroyRef).onDestroy(() => this.stopWaiting());
    effect(() => {
      this.parts.key();
      const loading = this.parts.loading();
      untracked(() => (loading ? this.startGeneration() : this.finishLoading()));
    });
    effect(() => {
      this.parts.partsPending();
      untracked(() => this.settleIfReady());
    });
  }

  markDecorated(): void {
    if (this.phase() !== 'decorating') return;
    this.waitForFirstScreenImages(this.generation);
  }

  private startGeneration(): void {
    this.generation++;
    this.stopWaiting();
    this.phase.set('loading');
  }

  private stopWaiting(): void {
    clearTimeout(this.capTimer);
    this.imageWait?.abort();
  }

  private finishLoading(): void {
    this.startGeneration();
    const generation = this.generation;
    this.capTimer = setTimeout(() => this.settle(generation), SETTLE_CAP_MS);
    if (this.parts.expectsBody()) {
      this.phase.set('decorating');
      return;
    }
    this.waitForFirstScreenImages(generation);
  }

  private waitForFirstScreenImages(generation: number): void {
    this.phase.set('images');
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
    this.phase.set('ready');
    this.settleIfReady();
  }

  private settleIfReady(): void {
    if (this.phase() === 'ready' && !untracked(this.parts.partsPending)) {
      this.settle(this.generation);
    }
  }

  private settle(generation: number): void {
    if (generation !== this.generation) return;
    this.stopWaiting();
    this.phase.set('settled');
  }
}

function isOnScreen(image: HTMLImageElement): boolean {
  const box = image.getBoundingClientRect();
  return box.bottom > 0 && box.top < window.innerHeight;
}
