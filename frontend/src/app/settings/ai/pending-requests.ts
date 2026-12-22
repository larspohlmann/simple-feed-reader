import { computed, signal } from '@angular/core';

export class PendingRequests {
  private readonly count = signal(0);
  readonly any = computed(() => this.count() > 0);

  /** Counts one request until the returned release is called; later calls do nothing. */
  start(): () => void {
    this.count.update((count) => count + 1);
    let counted = true;

    return () => {
      if (counted) this.count.update((count) => count - 1);
      counted = false;
    };
  }
}
