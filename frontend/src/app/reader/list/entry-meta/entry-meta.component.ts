import { Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { EntryPillsComponent } from '../../entry/entry-pills/entry-pills.component';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { EntryActionsComponent } from '../../entry/entry-actions/entry-actions.component';
import { EntryDto, SubscriptionTagDto } from '../../models';
import { IconComponent, IconSize } from '../../../shared/icon/icon.component';
import { CompactCount } from '../../../core/i18n/compact-count';
import { buildDiscussionCount } from '../../../core/i18n/discussion-count';
import { VotePillComponent } from '../../vote-pill/vote-pill.component';
import { showsShortPill } from '../preview-image';
import { VoteValue } from '../../vote-pill/vote';
import { Observable } from 'rxjs';
import { CommentTotals } from '../../state/comment-totals';
import { ListContext } from '../../state/list-context';
import { WITHIN_STORY } from '../../trending/story-context';

/**
 * The line a magazine card or a list row ends on: the entry's pills, led by a Lemmy
 * post's score and the comment count, with its actions, the like first, right-aligned against
 * them. One component, not a row assembled per host, so the wrap geometry has one definition
 * everywhere. A grouped compact entry has no pills, so its actions live on the
 * kicker line.
 */
@Component({
  selector: 'app-entry-meta',
  imports: [
    EntryPillsComponent,
    EntryActionsComponent,
    VotePillComponent,
    IconComponent,
    TranslocoPipe,
  ],
  templateUrl: './entry-meta.component.html',
  styleUrl: './entry-meta.component.scss',
})
export class EntryMetaComponent {
  readonly entry = input.required<EntryDto>();
  readonly tags = input<SubscriptionTagDto[]>([]);
  readonly imageShown = input(false);
  readonly size = input<Extract<IconSize, 'sm' | 'md'>>('sm');
  readonly labelsShown = input(true);
  protected readonly actions = inject(EntryActionHandler);
  protected readonly voteOnEntry = (to: VoteValue): Observable<void> =>
    this.actions.vote(this.entry(), to);
  private readonly compactCount = inject(CompactCount);
  private readonly commentTotals = inject(CommentTotals);
  protected readonly comments = computed(() =>
    buildDiscussionCount(
      this.compactCount,
      this.commentTotals.latestCount(this.entry()),
      'reader.discussionCounts.comments',
    ),
  );
  readonly shortPill = computed(() => showsShortPill(this.entry(), this.imageShown()));
  private readonly withinStory = inject(WITHIN_STORY, { optional: true }) ?? false;
  /** The row's own list, not the one on screen: a story laid over the list leaves its rows' pills in place. */
  private readonly list = inject(ListContext, { optional: true });
  protected readonly story = computed(() => (this.namesStory() ? this.entry().story : null));

  private namesStory(): boolean {
    const kind = this.list?.selection().kind;
    return !this.withinStory && kind !== 'trending' && kind !== 'trending-story';
  }
}
