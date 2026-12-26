import { DestroyRef, inject, Injectable, NgZone, signal } from '@angular/core';

/** Counts the times fonts finished loading: a swap can change a text's lines without resizing its box. */
@Injectable({ providedIn: 'root' })
export class FontLoads {
  private readonly finished = signal(0);
  readonly count = this.finished.asReadonly();

  constructor() {
    const fonts = 'fonts' in document ? document.fonts : null;
    if (!fonts) return;
    const countLoad = () => this.finished.update((count) => count + 1);
    inject(NgZone).runOutsideAngular(() => fonts.addEventListener('loadingdone', countLoad));
    inject(DestroyRef).onDestroy(() => fonts.removeEventListener('loadingdone', countLoad));
  }
}
