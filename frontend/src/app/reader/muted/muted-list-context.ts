import { Injectable, computed, effect, inject, linkedSignal, untracked } from '@angular/core';
import { queryFromSelection } from '../query/entry-query';
import { Selection } from '../query/query';
import { MutedOverlay } from '../shell/muted-overlay.service';
import { ListContext } from '../state/list-context';
import { EntriesStore } from '../state/entries.store';

/** The muted layer's list over the route's (#2649): what the list beneath hides, newest first. */
@Injectable()
export class MutedListContext extends ListContext {
  private readonly overlay = inject(MutedOverlay);
  readonly entries = new EntriesStore();
  private readonly openSelection = computed(() =>
    this.overlay.open() ? this.overlay.selection() : null,
  );
  /** The list beneath, held while the layer slides out after the overlay has closed. */
  readonly selection = linkedSignal<Selection | null, Selection>({
    source: this.openSelection,
    computation: (open, previous) => open ?? previous!.value,
  }).asReadonly();

  constructor() {
    super();
    effect(() => {
      const query = queryFromSelection(this.selection());
      const muted = query === null ? null : { ...query, order: undefined, muted: true };
      untracked(() => this.entries.load(muted));
    });
  }
}
