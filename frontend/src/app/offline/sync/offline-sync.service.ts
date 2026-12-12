import { Injectable, Injector, Signal, effect, inject, signal, untracked } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { AccountIdentity } from '../../core/auth/account-identity';
import { EntryDto, EntryListRowDto, EntryStateDto } from '../../reader/models';
import { ReaderApi } from '../../reader/reader-api';
import { EntryRowCache, KeptChange } from '../../reader/state/entry-row-cache';
import { withAdoptedState, withHeldState } from '../../reader/state/entry-state';
import { MAX_STATE_IDS } from '../../reader/state/entry-states-loader';
import { articlesOf } from '../../reader/state/list-item';
import { ListPage } from '../../reader/state/list-page';
import { ArticleDownload } from '../articles/article-download.service';
import { ConnectivityService } from '../connectivity.service';
import { ImageDownload } from '../images/image-download.service';
import { OfflineImagesSetting } from '../images/offline-images-setting.service';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineItem } from '../library/offline-records';
import { DownloadPass } from './download-pass';
import { LastSync } from './last-sync';
import { SyncProgress } from './sync-progress.service';

const SYNC_LOCK = 'sfr-offline-sync';

interface Membership {
  entries: EntryDto[];
  items: OfflineItem[];
}

@Injectable({ providedIn: 'root' })
export class OfflineSync {
  private readonly api = inject(ReaderApi);
  private readonly library = inject(OfflineLibrary);
  private readonly connectivity = inject(ConnectivityService);
  private readonly identity = inject(AccountIdentity);
  private readonly rows = inject(EntryRowCache);
  private readonly injector = inject(Injector);
  private readonly articleDownload = inject(ArticleDownload);
  private readonly imageDownload = inject(ImageDownload);
  private readonly imagesSetting = inject(OfflineImagesSetting);
  private readonly lastSync = inject(LastSync);
  private readonly progress = inject(SyncProgress);
  private readonly runningState = signal(false);
  readonly running: Signal<boolean> = this.runningState.asReadonly();
  readonly lastSyncAt: Signal<number | null> = this.lastSync.at;
  private readonly downloadPass: DownloadPass = {
    isInterrupted: () => this.isInterrupted(),
    isStillWanted: (entryId) => this.isStillWanted(entryId),
    waitUntil: (time) => this.progress.waitUntil(time),
  };

  private started = false;
  private passRequested = false;
  private manualPassRequested = false;
  private shrinking = false;
  private persistenceAsked = false;
  private reloadQueued = false;
  private passOwner: number | null = null;
  private pass = new AbortController();
  private unkeptDuringPass = new Set<number>();

  start(): void {
    if (this.started) return;
    this.started = true;
    this.rows.keptChanges.subscribe((change) => this.adoptKeptChange(change));
    this.claimOnAccountChange();
    this.requestPassWhenReady();
    this.requestPass();
  }

  async shrinkImagesTo(capBytes: number): Promise<void> {
    await this.underSyncLock(async () => {
      this.shrinking = true;
      try {
        await this.library.reload();
        await this.imageDownload.shrinkTo(capBytes);
      } finally {
        this.shrinking = false;
      }
    });
    if (this.hasPassWaiting() && !this.running()) void this.runPasses();
  }

  requestPass(): void {
    if (this.syncsOnItsOwn()) this.queuePass();
  }

  syncNow(): void {
    if (!this.isReady()) return;
    if (this.isBusy()) this.manualPassRequested = true;
    else void this.runPasses();
  }

  private queuePass(): void {
    if (this.isBusy()) this.passRequested = true;
    else void this.runPasses();
  }

  private isBusy(): boolean {
    return this.running() || this.shrinking;
  }

  private hasPassWaiting(): boolean {
    return this.manualPassRequested || (this.passRequested && this.syncsOnItsOwn());
  }

  private adoptKeptChange({ entryId, isKept }: KeptChange): void {
    if (isKept) {
      this.unkeptDuringPass.delete(entryId);
      this.requestPass();
      return;
    }
    this.unkeptDuringPass.add(entryId);
    void this.library.removeEntry(entryId);
  }

  private claimOnAccountChange(): void {
    effect(
      () => {
        const userId = this.identity.userId();
        if (userId !== null) untracked(() => void this.library.claimFor(userId));
      },
      { injector: this.injector },
    );
  }

  private requestPassWhenReady(): void {
    let wasReady = this.syncsOnItsOwn() && this.isReady();
    effect(
      () => {
        const ready = this.syncsOnItsOwn() && this.isReady();
        if (ready && !wasReady) untracked(() => this.requestPass());
        wasReady = ready;
      },
      { injector: this.injector },
    );
  }

  private syncsOnItsOwn(): boolean {
    return this.connectivity.mode() === 'automatic';
  }

  private isReady(): boolean {
    return !this.connectivity.unreachable() && this.identity.userId() !== null;
  }

  private async runPasses(): Promise<void> {
    this.runningState.set(true);
    try {
      await this.whileNoOtherTabSyncs(() => this.runRequestedPasses());
    } finally {
      this.runningState.set(false);
    }
  }

  /** Another tab's pass would spend the same per-user rate budget on the same downloads. */
  private async whileNoOtherTabSyncs(work: () => Promise<void>): Promise<void> {
    const locks = navigator.locks as LockManager | undefined;
    if (!locks) return work();
    await locks.request(SYNC_LOCK, { ifAvailable: true }, (lock) =>
      lock ? work() : this.reloadAfterOtherTab(),
    );
  }

  private async underSyncLock(work: () => Promise<void>): Promise<void> {
    const locks = navigator.locks as LockManager | undefined;
    if (!locks) return work();
    await locks.request(SYNC_LOCK, work);
  }

  /** The other tab's pass writes the shared store, but only this tab's own writes reach its indexes. */
  private reloadAfterOtherTab(): void {
    if (this.reloadQueued) return;
    this.reloadQueued = true;
    void this.underSyncLock(() => this.library.reload()).finally(() => (this.reloadQueued = false));
  }

  private async runRequestedPasses(): Promise<void> {
    do {
      this.passRequested = false;
      this.manualPassRequested = false;
      await this.runPass().catch(() => undefined);
      this.progress.clear();
    } while (this.hasPassWaiting());
  }

  private async runPass(): Promise<void> {
    const userId = this.identity.userId();
    if (userId === null || !this.isReady()) return;
    this.passOwner = userId;
    this.unkeptDuringPass = new Set();
    this.pass = new AbortController();
    await this.library.claimFor(userId);
    await this.library.reload();
    this.askForPersistentStorage();
    const { entries, items } = await this.syncMembership();
    const imagesAhead = await this.imageDownload.countMissingNow(this.filterStillWanted(items));
    await this.articleDownload.run(entries, this.downloadPass, imagesAhead);
    await this.syncImages(items);
    if (!this.isInterrupted()) this.lastSync.record(Date.now());
  }

  private askForPersistentStorage(): void {
    if (this.persistenceAsked) return;
    this.persistenceAsked = true;
    void navigator.storage?.persist?.().catch(() => false);
  }

  /** Only a list walked to its end may remove; a listed row the states leave out is skipped, never removed. */
  private async syncMembership(): Promise<Membership> {
    const rows = await this.fetchKeptRows();
    const states = await this.fetchStates(rows.map((row) => row.id));
    const stored = new Map((await this.library.listItems()).map((item) => [item.entryId, item]));
    const entries = rows
      .filter((row) => states.has(row.id))
      .map((row) =>
        withAdoptedState(withHeldState(row, undefined), states.get(row.id), () => false),
      );
    const passStart = Date.now();
    const changed = entries
      .filter((entry) => this.isStillWanted(entry.id))
      .map((entry) => ({
        entryId: entry.id,
        entry,
        enteredAt: stored.get(entry.id)?.enteredAt ?? passStart,
      }))
      .filter((item) => !isUnchanged(item, stored.get(item.entryId)));
    await this.library.putItems(changed);
    const items = new Map(stored);
    for (const item of changed) items.set(item.entryId, item);
    const keptIds = new Set(rows.map((row) => row.id));
    for (const entryId of stored.keys()) {
      if (keptIds.has(entryId)) continue;
      await this.library.removeEntry(entryId);
      items.delete(entryId);
    }
    return { entries, items: [...items.values()].sort(byEntryId) };
  }

  private async fetchKeptRows(): Promise<EntryListRowDto[]> {
    const rows = new Map<number, EntryListRowDto>();
    let cursor: string | null = null;
    do {
      this.passSignal().throwIfAborted();
      const page: ListPage = await firstValueFrom(this.api.entries({ view: 'kept' }, cursor));
      for (const row of page.items.flatMap(articlesOf)) rows.set(row.id, row);
      cursor = page.nextCursor;
    } while (cursor !== null);
    return [...rows.values()];
  }

  private async fetchStates(ids: readonly number[]): Promise<Map<number, EntryStateDto>> {
    const states = new Map<number, EntryStateDto>();
    for (let start = 0; start < ids.length; start += MAX_STATE_IDS) {
      this.passSignal().throwIfAborted();
      const chunk = ids.slice(start, start + MAX_STATE_IDS);
      for (const state of await firstValueFrom(this.api.entryStates(chunk))) {
        states.set(state.id, state);
      }
    }
    return states;
  }

  private async syncImages(items: OfflineItem[]): Promise<void> {
    if (!this.imagesSetting.enabled() || this.isInterrupted()) return;
    await this.imageDownload.run(this.filterStillWanted(items), this.downloadPass);
  }

  private filterStillWanted(items: readonly OfflineItem[]): OfflineItem[] {
    return items.filter((item) => this.isStillWanted(item.entryId));
  }

  /** Out of reach (mode On included) or another account aborts the pass for the rest of its run. */
  private passSignal(): AbortSignal {
    if (!this.isReady() || this.identity.userId() !== this.passOwner) this.pass.abort();
    return this.pass.signal;
  }

  private isInterrupted(): boolean {
    return this.passSignal().aborted;
  }

  /** Checked before every write: an unkeep or a change of account during the pass wins over what it fetched. */
  private isStillWanted(entryId: number): boolean {
    return this.identity.userId() === this.passOwner && !this.unkeptDuringPass.has(entryId);
  }
}

function isUnchanged(item: OfflineItem, stored: OfflineItem | undefined): boolean {
  return stored !== undefined && JSON.stringify(stored.entry) === JSON.stringify(item.entry);
}

function byEntryId(left: OfflineItem, right: OfflineItem): number {
  return left.entryId - right.entryId;
}
