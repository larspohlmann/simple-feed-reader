import { Dialog, DialogRef } from '@angular/cdk/dialog';
import { CdkScrollable } from '@angular/cdk/scrolling';
import { DestroyRef, Directive, ElementRef, effect, inject, input, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { hidePlaybackVideo, showPlaybackVideo } from '../../../audio/playback/video-display';

// WebKit's fractional rects keep a fully visible slot just under 1.
const FULLY_VISIBLE_RATIO = 0.99;

function canObserveIntersections(): boolean {
  return typeof IntersectionObserver !== 'undefined';
}

@Directive({ selector: '[appPlaybackVideoSlot]' })
export class PlaybackVideoSlotDirective {
  readonly ready = input.required<boolean>();

  private readonly destroyRef = inject(DestroyRef);
  private readonly dialog = inject(Dialog);
  private readonly ownRef = inject(DialogRef);
  private readonly fullyVisible = signal(!canObserveIntersections());
  private readonly onTop = signal(this.isTopDialog());

  constructor() {
    this.observeVisibility();
    this.followDialogStack();
    effect(() => {
      if (this.ready() && this.fullyVisible() && this.onTop()) showPlaybackVideo();
      else hidePlaybackVideo();
    });
    this.destroyRef.onDestroy(() => hidePlaybackVideo());
  }

  private observeVisibility(): void {
    if (!canObserveIntersections()) return;
    const observer = new IntersectionObserver(
      (entries) => this.fullyVisible.set(entries.at(-1)!.intersectionRatio >= FULLY_VISIBLE_RATIO),
      { root: inject(CdkScrollable).getElementRef().nativeElement, threshold: FULLY_VISIBLE_RATIO },
    );
    observer.observe(inject(ElementRef).nativeElement);
    this.destroyRef.onDestroy(() => observer.disconnect());
  }

  private followDialogStack(): void {
    this.dialog.afterOpened.pipe(takeUntilDestroyed()).subscribe((opened) => {
      this.onTop.set(this.isTopDialog());
      opened.closed
        .pipe(takeUntilDestroyed(this.destroyRef))
        .subscribe(() => this.onTop.set(this.isTopDialog()));
    });
  }

  private isTopDialog(): boolean {
    return this.dialog.openDialogs.at(-1) === this.ownRef;
  }
}
