import { Injectable, computed, effect, inject, linkedSignal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { map } from 'rxjs';
import { queryFromSelection } from '../query/entry-query';
import { EntryQuery } from '../models';
import { MutedTermLabel } from './muted-term';
import { Selection } from '../query/query';
import { MutedOverlay } from '../shell/muted-overlay.service';
import { ListContext } from '../state/list-context';
import { EntriesStore } from '../state/entries.store';

interface OpenLayer {
  selection: Selection;
  term: number | null;
}

/** The muted layer's list over All items (#2649): every post the mutes hide, newest first. */
@Injectable()
export class MutedListContext extends ListContext {
  private readonly overlay = inject(MutedOverlay);
  readonly entries = new EntriesStore();
  private readonly openLayer = computed<OpenLayer | null>(() =>
    this.overlay.open() ? { selection: this.overlay.selection(), term: this.overlay.term() } : null,
  );
  /** The open layer, held while it slides out after the overlay has closed. */
  private readonly layer = linkedSignal<OpenLayer | null, OpenLayer>({
    source: this.openLayer,
    computation: (open, previous) => open ?? previous!.value,
  });
  /** The list beneath. */
  readonly selection = computed(() => this.layer().selection);
  /** The one term the list narrows to; null lists every term's. */
  readonly term = computed(() => this.layer().term);
  private readonly landedTerm = toSignal(
    this.entries.listLanded.pipe(
      map(({ query, page }) => ({ id: query.mutedTerm ?? null, label: page?.mutedTerm ?? null })),
    ),
    { initialValue: null },
  );
  /** The narrowing term's name as the API gave it; null while it loads, or when the list lists every term's. */
  readonly termLabel = computed<MutedTermLabel | null>(() => {
    const landed = this.landedTerm();
    return landed !== null && landed.id === this.term() ? landed.label : null;
  });

  constructor() {
    super();
    effect(() => {
      const query = queryFromSelection(this.selection());
      const mutedTerm = this.term() ?? undefined;
      // Read or not, as Settings counts them: an unread-only All items would drop the read ones.
      const muted: EntryQuery | null =
        query === null ? null : { ...query, view: 'all', order: undefined, muted: true, mutedTerm };
      untracked(() => this.entries.load(muted));
    });
  }
}
