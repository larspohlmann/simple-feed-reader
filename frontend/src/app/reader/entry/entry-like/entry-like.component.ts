import { Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { PendingAction } from '../../../core/rx/pending-action';
import { CompactCount } from '../../../core/i18n/compact-count';
import { buildDiscussionCount } from '../../../core/i18n/discussion-count';
import { IconComponent, IconSize } from '../../../shared/icon/icon.component';
import { PendingDotsComponent } from '../../../shared/pending-dots/pending-dots.component';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { EntryDto } from '../../models';
import { formatLikeKey, likeToggle } from '../../entry-social';
import { EntryActionHandler } from '../entry-actions/entry-action-handler';
import { SubscriptionRows } from '../../state/subscription-rows';
import { entryNetwork } from '../entry-source/source-name';

/**
 * The like of an entry: on its network with the like count where the reader can like there (#1600),
 * kept here otherwise (#2587). A bare count shows where the like cannot be given.
 */
@Component({
  selector: 'app-entry-like',
  imports: [IconComponent, PendingDotsComponent, TranslocoPipe, FlagToggleDirective],
  templateUrl: './entry-like.component.html',
  styleUrl: './entry-like.component.scss',
  host: {
    '[class.glyph-md]': "size() === 'md'",
    '[class.count-start]': "countSide() === 'start'",
  },
})
export class EntryLikeComponent {
  readonly entry = input.required<EntryDto>();
  readonly size = input<Extract<IconSize, 'sm' | 'md'>>('sm');
  readonly countSide = input<'start' | 'end'>('end');
  /** True while the entry's state has not loaded: the like is dimmed and inert, no pending dots. */
  readonly busy = input(false);
  private readonly subscriptions = inject(SubscriptionRows);
  private readonly network = computed(() => entryNetwork(this.entry(), this.subscriptions));
  /** A Lemmy vote still to come may stand alone; a network like that never came is not kept here instead (#2779). */
  protected readonly toggle = computed(() =>
    this.network() === 'lemmy' && !this.entry().stateLoaded ? null : likeToggle(this.entry()),
  );
  private readonly awaitsNetworkLike = computed(() => {
    const network = this.network();
    return network !== null && network !== 'lemmy' && this.entry().social === null;
  });
  protected readonly inert = computed(() => this.busy() || this.awaitsNetworkLike());
  protected readonly likeKey = computed(() => {
    const toggle = this.toggle();
    return toggle === null ? null : formatLikeKey(toggle.isLiked, toggle.target);
  });
  private readonly compactCount = inject(CompactCount);
  protected readonly likes = computed(() =>
    buildDiscussionCount(this.compactCount, this.entry().likeCount, 'reader.socialCounts.likes'),
  );
  private readonly actions = inject(EntryActionHandler);
  protected readonly liking = new PendingAction<true>();
  protected readonly awaitingCount = computed(
    () => this.liking.pending() !== null && this.likes() !== null,
  );

  protected toggleLike(): void {
    this.liking.run(true, () => this.actions.like(this.entry()));
  }
}
