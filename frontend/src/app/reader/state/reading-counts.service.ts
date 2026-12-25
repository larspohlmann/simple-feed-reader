import { Injectable, inject } from '@angular/core';
import { LabelsStore } from '../labels/labels.store';
import { MarkReadTarget } from '../query/mark-read-target';
import { ForYouCountStore } from './for-you-count.store';
import { SubscriptionsStore } from './subscriptions.store';
import { YourStreamCountStore } from './your-stream-count.store';

/** The counts asked for after every read: the subscriptions', For you's and Your stream's. The label tallies cost too
 *  much for that; `reloadWithLabels()` asks for them too. */
@Injectable({ providedIn: 'root' })
export class ReadingCounts {
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly forYouCount = inject(ForYouCountStore);
  private readonly yourStreamCount = inject(YourStreamCountStore);
  private readonly labels = inject(LabelsStore);

  reload(): void {
    this.subscriptions.reloadCountsQuietly();
    this.forYouCount.load();
    this.yourStreamCount.load();
  }

  reloadWithLabels(): void {
    this.reload();
    this.labels.reload();
  }

  /** Drops the marked list's own badge at once; every other badge waits for the recount. */
  markTargetRead(target: MarkReadTarget): void {
    if (target.scope === 'for-you') this.forYouCount.markListRead();
    else if (target.scope === 'your-stream') this.yourStreamCount.markListRead();
    else if (target.scope === 'labeled') this.labels.markListRead(target.label);
    else this.subscriptions.markTargetRead(target);
  }
}
