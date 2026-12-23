import { Injectable, Signal, computed, inject, signal } from '@angular/core';
import { Observable, catchError, finalize, map, of } from 'rxjs';
import { ReaderApi } from '../reader-api';
import { SavedSearchDraft } from '../saved-search-api-shapes';
import { PendingDigestChoices } from './pending-digest-choices';
import { ReadSinceLoad } from './read-since-load';
import { StaleGatedLoad } from './stale-gated-load';
import { SavedSearchDto, SavedSearchWire } from '../models';
import { SOCIAL_NETWORKS, SocialNetworkName } from '../../core/social-network';
import { sameMembers } from './same-members';

/** The user's saved searches, newest first, each with a live unread-match
 *  count. load() re-syncs the whole set -- the hook the shell calls after every
 *  refresh slice -- and is the only place a count is learned, since it costs a
 *  LIKE scan over every subscribed entry (one scan for all searches, #584).
 *  The API answers each search with the ids of its unread matches, so
 *  markEntryRead() can drop one the moment it's read, no round-trip; the
 *  dropped ids are tracked separately and cleared on the next load() (#645, #581). */
@Injectable({ providedIn: 'root' })
export class SavedSearchesStore {
  private readonly api = inject(ReaderApi);

  private readonly loaded = signal<SavedSearchWire[]>([]);
  private readonly readSinceLoad = new ReadSinceLoad();
  private readonly digestChoices = new PendingDigestChoices({
    save: (id, includeInDigest) =>
      this.api.updateSavedSearch(id, { includeInDigest }).pipe(map(() => undefined)),
    adopt: (id, includeInDigest) => this.adoptIncludeInDigest(id, includeInDigest),
    reload: () => this.load(),
  });

  private readonly storedIncludedNetworks = signal<ReadonlySet<SocialNetworkName>>(new Set(), {
    equal: sameMembers,
  });
  /** The social networks whose feeds count in saved searches; every other network's are left out. */
  readonly includedNetworks = this.storedIncludedNetworks.asReadonly();
  readonly excludedNetworks = computed<ReadonlySet<SocialNetworkName>>(
    () => new Set(SOCIAL_NETWORKS.filter((network) => !this.includedNetworks().has(network))),
    { equal: sameMembers },
  );

  private readonly loads = new StaleGatedLoad();

  private readonly loadedOnce = signal(false);
  /** False until the first load() response is adopted, so an empty list is told apart from an unanswered one. */
  readonly hasLoaded = this.loadedOnce.asReadonly();

  /** Whether a create request is out. The server sweeps every entry for matches
   *  before it answers, so the list shows its wait overlay meanwhile (#1718). */
  readonly saving = signal(false);

  /** The sidebar view: each search with its unread count, the matches read
   *  since the last load already subtracted. */
  readonly savedSearches: Signal<SavedSearchDto[]> = computed(() =>
    this.loaded()
      .map((row) => this.digestChoices.overlay(row))
      .map((wire) => ({
        id: wire.id,
        slug: wire.slug,
        term: wire.term,
        wholeWord: wire.wholeWord,
        phrase: wire.phrase,
        position: wire.position,
        unreadCount: this.readSinceLoad.countUnread(wire.unreadEntryIds),
        memberCount: wire.memberCount,
        includeInDigest: wire.includeInDigest,
      })),
  );

  load(): void {
    const readsWhenSent = this.readSinceLoad.ids();
    this.loads.run(
      this.api.savedSearches(),
      (response) => {
        this.loaded.set(response.savedSearches);
        this.loadedOnce.set(true);
        this.storedIncludedNetworks.set(new Set(response.includedNetworks));
        this.readSinceLoad.forgetWhere((id) => readsWhenSent.has(id));
      },
      () => this.loads.forget(),
    );
  }

  /** The counts poll's reload (#708). `load()` is already silent, so the poll
   *  needs no separate quiet path — only the freshness-window and no-stacking
   *  rules `StaleGatedLoad` keeps. The "already knocked down" rule lives in `load()`'s response. */
  reloadIfStale(): void {
    if (this.loads.isStale()) this.load();
  }

  /** Drop an entry from every saved-search unread tally, the moment it's read.
   *  A no-op unless the entry matches a saved search, so unrelated reads never
   *  churn the sidebar. One-way, matching read-stickiness; re-learned on load(). */
  markEntryRead(entryId: number): void {
    if (!this.loaded().some((wire) => wire.unreadEntryIds.includes(entryId))) return;
    this.readSinceLoad.mark(entryId);
  }

  /** Undo a markEntryRead(): the read PATCH failed, so the entry is unread
   *  again and belongs back in the tallies. */
  markEntryUnread(entryId: number): void {
    this.readSinceLoad.unmark(entryId);
  }

  /** `onSuccess` fires once the row has been adopted, so a caller can toast a
   *  confirmation off the real HTTP success rather than the click (#581). */
  createSavedSearch(draft: SavedSearchDraft, onSuccess?: () => void): void {
    this.saving.set(true);
    this.api
      .createSavedSearch(draft)
      .pipe(finalize(() => this.saving.set(false)))
      .subscribe({
        // Saving a term already saved answers 200 with the existing row, so
        // replace by id rather than prepending a duplicate.
        next: (response) => {
          this.loaded.update((rows) => [
            response.savedSearch,
            ...rows.filter((row) => row.id !== response.savedSearch.id),
          ]);
          onSuccess?.();
        },
      });
  }

  removeSavedSearch(id: number, onSuccess?: () => void): void {
    this.api.deleteSavedSearch(id).subscribe({
      next: () => {
        this.loaded.update((rows) => rows.filter((row) => row.id !== id));
        onSuccess?.();
      },
    });
  }

  toggleNetwork(network: SocialNetworkName): void {
    if (this.includedNetworks().has(network)) this.excludeNetwork(network);
    else this.includeNetwork(network);
  }

  includeNetwork(network: SocialNetworkName): void {
    this.updateIncluded((included) => included.add(network));
    this.reloadAfter(this.api.includeNetworkInSavedSearches(network));
  }

  excludeNetwork(network: SocialNetworkName): void {
    this.updateIncluded((included) => included.delete(network));
    this.reloadAfter(this.api.excludeNetworkFromSavedSearches(network));
  }

  private updateIncluded(mutate: (included: Set<SocialNetworkName>) => void): void {
    this.storedIncludedNetworks.update((current) => {
      const next = new Set(current);
      mutate(next);
      return next;
    });
  }

  /** A failed write reloads too: that is what snaps the optimistic switch back. */
  private reloadAfter(write: Observable<void>): void {
    write.pipe(catchError(() => of(undefined))).subscribe(() => this.load());
  }

  setIncludeInDigest(id: number, value: boolean): void {
    if (this.loaded().some((row) => row.id === id)) this.digestChoices.choose(id, value);
  }

  /** A load sent before the PATCH answered may have read the old value, so a new one cancels it. */
  private adoptIncludeInDigest(id: number, includeInDigest: boolean): void {
    this.loaded.update((rows) =>
      rows.map((row) => (row.id === id ? { ...row, includeInDigest } : row)),
    );
    this.load();
  }
}
