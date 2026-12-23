import { Component, computed, inject, input } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { NetworkLogoComponent } from '../../../shared/network-logo/network-logo.component';
import { LabelGlyphComponent } from '../../../shared/label-glyph/label-glyph.component';
import { PillDirective } from '../../../shared/pill/pill.directive';
import { TagGlyphComponent } from '../../../shared/tag-glyph/tag-glyph.component';
import { EntryActionHandler } from '../entry-actions/entry-action-handler';
import { LabelsStore } from '../../labels/labels.store';
import { byLabelOrder } from '../../labels/label-order';
import { LabelMenu } from '../../labels/label-menu.service';
import { isLabellable } from '../../labels/labellable';
import { LabelPill } from '../../labels/labels.models';
import {
  EntryDto,
  EntryStoryDto,
  SavedSearchMembershipDto,
  SubscriptionTagDto,
} from '../../models';
import { selectionQueryParams } from '../../query/selection-params';
import { networkOf } from '../../state/social-sections';
import { injectSelectionOnScreen } from '../../shell/list-cover';
import { SubscriptionRows } from '../../state/subscription-rows';
import { STORY_ICON, buildStoryListQueryParams, storyListLink } from '../../trending/story';

const LABELS_SHOWN = 3;

/**
 * The feed pill of a social post (network logo, feed title), the Short pill, tag pills, then saved-search pills, then the pill of its Trending story, then the labels of a favorite or kept entry, as
 * one wrapping list. Clicks stop propagating so a pill inside a clickable card follows its link instead.
 */
@Component({
  selector: 'app-entry-pills',
  imports: [
    RouterLink,
    TranslocoPipe,
    IconComponent,
    LabelGlyphComponent,
    TagGlyphComponent,
    NetworkLogoComponent,
    PillDirective,
  ],
  templateUrl: './entry-pills.component.html',
  styleUrl: './entry-pills.component.scss',
})
export class EntryPillsComponent {
  protected readonly selectionQueryParams = selectionQueryParams;
  protected readonly storyIcon = STORY_ICON;
  protected readonly storyListLink = storyListLink;

  readonly tags = input<SubscriptionTagDto[]>([]);
  readonly savedSearches = input<SavedSearchMembershipDto[]>([]);
  readonly story = input<EntryStoryDto | null>(null);
  readonly short = input(false);
  readonly subscriptionId = input<number | null>(null);
  /** The entry whose labels end the list; they show only while it is a favorite or kept. */
  readonly labelled = input<EntryDto | null>(null);

  protected readonly labelMenu = inject(LabelMenu);
  protected readonly actions = inject(EntryActionHandler);
  private readonly selection = injectSelectionOnScreen();

  private readonly pathParameters = toSignal(inject(ActivatedRoute).paramMap);
  protected readonly storyListQueryParams = computed(() =>
    buildStoryListQueryParams(this.pathParameters()?.get('savedSearch') ?? null),
  );

  private readonly rows = inject(SubscriptionRows);
  private readonly labels = inject(LabelsStore);
  private readonly feed = computed(() => {
    const subscriptionId = this.subscriptionId();
    return subscriptionId === null ? null : this.rows.find(subscriptionId);
  });
  protected readonly network = computed(() => {
    const feed = this.feed();
    return feed === null ? null : networkOf(feed);
  });
  protected readonly feedTitle = computed(() => this.feed()?.title ?? '');

  private readonly labelledEntry = computed(() => {
    const entry = this.labelled();
    return entry !== null && isLabellable(entry) ? entry : null;
  });
  protected readonly labelPills = computed<LabelPill[]>(() =>
    [...(this.labelledEntry()?.labels ?? [])]
      .sort(byLabelOrder(this.labels.order()))
      .slice(0, LABELS_SHOWN),
  );
  protected readonly hiddenLabelCount = computed(() =>
    Math.max(0, (this.labelledEntry()?.labels.length ?? 0) - LABELS_SHOWN),
  );
  protected readonly labelView = computed<'favorites' | 'kept'>(() => {
    const kind = this.selection()?.kind;
    if (kind === 'favorites' || kind === 'kept') return kind;
    return this.labelled()?.isFavorite ? 'favorites' : 'kept';
  });
}
