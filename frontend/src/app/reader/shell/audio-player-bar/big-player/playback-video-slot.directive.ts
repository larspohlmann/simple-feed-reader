import { Dialog, DialogRef } from '@angular/cdk/dialog';
import { CdkScrollable } from '@angular/cdk/scrolling';
import { DestroyRef, Directive, ElementRef, effect, inject, input, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { showPlaybackVideo } from '../../../audio/playback/video-display';

@Directive({ selector: '[appPlaybackVideoSlot]' })
export class PlaybackVideoSlotDirective {
  readonly ready = input.required<boolean>();

  private readonly dialog = inject(Dialog);
  private readonly ownRef = inject(DialogRef);
  private readonly fullyVisible = signal(typeof IntersectionObserver === 'undefined');
  private readonly onTop = signal(this.isTopDialog());

  constructor() {
    const destroyRef = inject(DestroyRef);
    this.observeVisibility(destroyRef);
    this.followDialogStack(destroyRef);
    effect(() => showPlaybackVideo(this.ready() && this.fullyVisible() && this.onTop()));
    destroyRef.onDestroy(() => showPlaybackVideo(false));
  }

  private observeVisibility(destroyRef: DestroyRef): void {
    if (typeof IntersectionObserver === 'undefined') return;
    const observer = new IntersectionObserver(
      (entries) => this.fullyVisible.set(entries.at(-1)!.intersectionRatio === 1),
      { root: inject(CdkScrollable).getElementRef().nativeElement, threshold: 1 },
    );
    observer.observe(inject(ElementRef).nativeElement);
    destroyRef.onDestroy(() => observer.disconnect());
  }

  private followDialogStack(destroyRef: DestroyRef): void {
    this.dialog.afterOpened.pipe(takeUntilDestroyed()).subscribe((opened) => {
      this.refreshOnTop();
      opened.closed.pipe(takeUntilDestroyed(destroyRef)).subscribe(() => this.refreshOnTop());
    });
  }

  private refreshOnTop(): void {
    this.onTop.set(this.isTopDialog());
  }

  private isTopDialog(): boolean {
    return this.dialog.openDialogs.at(-1) === this.ownRef;
  }
}
