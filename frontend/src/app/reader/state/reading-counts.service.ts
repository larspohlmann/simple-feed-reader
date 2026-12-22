import { Injectable, inject } from '@angular/core';
import { MarkReadTarget } from '../query/mark-read-target';
import { ForYouCountStore } from './for-you-count.store';
import { SubscriptionsStore } from './subscriptions.store';
import { YourStreamCountStore } from './your-stream-count.store';

/** The counts reading moves: the subscriptions', For you's and Your stream's. */
@Injectable({ providedIn: 'root' })
export class ReadingCounts {
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly forYouCount = inject(ForYouCountStore);
  private readonly yourStreamCount = inject(YourStreamCountStore);

  reload(): void {
    this.subscriptions.reloadCountsQuietly();
    this.forYouCount.load();
    this.yourStreamCount.load();
  }

  /** Drops the marked list's own badge at once; every other badge waits for `reload()`. */
  markTargetRead(target: MarkReadTarget): void {
    if (target.scope === 'for-you') this.forYouCount.markListRead();
    else if (target.scope === 'your-stream') this.yourStreamCount.markListRead();
    else this.subscriptions.markTargetRead(target);
  }
}
