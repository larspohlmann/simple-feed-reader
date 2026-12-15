import { Injectable, signal } from '@angular/core';

export type ReaderMode = 'reader' | 'original';

@Injectable()
export class ReaderModeService {
  readonly mode = signal<ReaderMode>('reader');
  /** True once a reader-extracted article exists to switch to/from. */
  readonly canToggle = signal(false);

  /** A new article is loading: default to reader view, switching disabled. */
  reset(): void {
    this.mode.set('reader');
    this.canToggle.set(false);
  }

  /** Extraction succeeded: allow switching between reader and original. When
   *  toggling was impossible (a fresh load, or a retry recovering from a failed
   *  extraction that forced the original view), present the reader view; a
   *  reload while toggling is already allowed leaves the reader's choice alone. */
  enableToggle(): void {
    if (!this.canToggle()) this.mode.set('reader');
    this.canToggle.set(true);
  }

  /** Extraction failed: only the feed's original content is available. */
  setOriginalOnly(): void {
    this.mode.set('original');
    this.canToggle.set(false);
  }

  toggle(): void {
    if (!this.canToggle()) return;
    this.mode.set(this.mode() === 'reader' ? 'original' : 'reader');
  }
}
