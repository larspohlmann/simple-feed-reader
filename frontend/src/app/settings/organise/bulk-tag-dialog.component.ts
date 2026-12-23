import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { A11yModule } from '@angular/cdk/a11y';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { TranslocoPipe } from '@jsverse/transloco';
import { OverlayPanelComponent } from '../../shared/overlay-panel/overlay-panel.component';
import { ButtonComponent } from '../../shared/button/button.component';
import { TagGlyphComponent } from '../../shared/tag-glyph/tag-glyph.component';
import { SubscriptionDto, TagDto } from '../../reader/models';
import { tagLabel, tagsInTreeOrder } from '../../reader/state/subscription-derivations';
import { pluralKey } from '../../core/i18n/plural-key';
import { PillDirective } from '../../shared/pill/pill.directive';

export interface BulkTagDialogData {
  readonly mode: 'add' | 'remove';
  readonly subscriptions: SubscriptionDto[];
  readonly tags: TagDto[];
}

/** Choose one tag to add to, or remove from, the current selection.
 *
 *  Nothing is written here: the dialog closes with the chosen tag and the
 *  caller performs the bulk write through BulkSubscriptionActions -- a wrong click is
 *  free until Apply. */
@Component({
  selector: 'app-bulk-tag-dialog',
  imports: [
    A11yModule,
    PillDirective,
    TranslocoPipe,
    OverlayPanelComponent,
    ButtonComponent,
    TagGlyphComponent,
  ],
  templateUrl: './bulk-tag-dialog.component.html',
  styleUrl: './bulk-tag-dialog.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BulkTagDialogComponent {
  readonly ref = inject<DialogRef<TagDto | undefined>>(DialogRef);
  readonly data = inject<BulkTagDialogData>(DIALOG_DATA);

  readonly chosen = signal<TagDto | null>(null);

  readonly total = this.data.subscriptions.length;

  private readonly isAddMode = this.data.mode === 'add';

  /** i18n key for the panel heading — resolved once here rather than three
   *  times in the template (also `effectKey`, `applyKey` below). `total` is
   *  fixed for the dialog's lifetime, so this needs no signal. */
  readonly titleKey = pluralKey(
    this.isAddMode ? 'settings.organise.addTagTitle' : 'settings.organise.removeTagTitle',
    this.total,
  );

  /** i18n key for the Apply button's label. */
  readonly applyKey = this.isAddMode
    ? 'settings.organise.addTagApply'
    : 'settings.organise.removeTagApply';

  /** Add mode offers every tag; remove mode offers only what the selection
   *  actually carries — a tag nobody has is not a tag anybody can lose. */
  readonly offered = computed<TagDto[]>(() => {
    const ordered = tagsInTreeOrder(this.data.tags);
    if (this.data.mode === 'add') return ordered;

    return ordered.filter((tag) => this.carriedBy(tag) > 0);
  });

  protected labelOf(tag: TagDto): string {
    return tagLabel(tag, this.data.tags);
  }

  /** How many selected feeds carry each tag id, built once rather than
   *  rescanned per tag: `carriedBy` is read in a template loop over every
   *  offered tag, and again by `offered()`/`affected()` -- unmemoised, the
   *  500-id cap over 18 tags would be ~9,000 comparisons per CD pass. */
  private readonly carrierCounts = computed<ReadonlyMap<number, number>>(() => {
    const counts = new Map<number, number>();
    for (const subscription of this.data.subscriptions) {
      for (const tag of subscription.tags) {
        counts.set(tag.id, (counts.get(tag.id) ?? 0) + 1);
      }
    }

    return counts;
  });

  /** How many of the selected feeds already carry this tag. */
  carriedBy(tag: TagDto): number {
    return this.carrierCounts().get(tag.id) ?? 0;
  }

  /** In remove mode, how many feeds would be left with no tag at all. */
  readonly losingLastTag = computed<number>(() => {
    const tag = this.chosen();
    if (tag === null || this.data.mode !== 'remove') return 0;

    return this.data.subscriptions.filter(
      (subscription) => subscription.tags.length === 1 && subscription.tags[0].id === tag.id,
    ).length;
  });

  /** i18n key for the "N of them lose their last tag" sentence. */
  readonly losingLastTagKey = computed<string>(() =>
    pluralKey('settings.organise.losingLastTag', this.losingLastTag()),
  );

  /** How many feeds the Apply button will actually change. */
  readonly affected = computed<number>(() => {
    const tag = this.chosen();
    if (tag === null) return 0;
    const carried = this.carriedBy(tag);

    return this.data.mode === 'add' ? this.total - carried : carried;
  });

  /** i18n key for the sentence describing what Apply will do. Reactive,
   *  unlike `titleKey`: `affected()` changes with every tag the user picks. */
  readonly effectKey = computed<string>(() =>
    pluralKey(
      this.isAddMode ? 'settings.organise.addEffect' : 'settings.organise.removeEffect',
      this.affected(),
    ),
  );

  choose(tag: TagDto): void {
    this.chosen.set(tag);
  }

  apply(): void {
    const tag = this.chosen();
    if (tag === null) return;
    this.ref.close(tag);
  }

  cancel(): void {
    this.ref.close(undefined);
  }
}
