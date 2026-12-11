import { Injectable, Injector, Signal, effect, inject, signal, untracked } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { AccountIdentity } from '../../core/auth/account-identity';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';
import { isPost } from '../../reader/entry/entry-text';
import { EntryDto, EntryListRowDto, EntryStateDto } from '../../reader/models';
import { ReaderApi } from '../../reader/reader-api';
import { EntryRowCache, KeptChange } from '../../reader/state/entry-row-cache';
import { withAdoptedState, withHeldState } from '../../reader/state/entry-state';
import { MAX_STATE_IDS } from '../../reader/state/entry-states-loader';
import { articlesOf } from '../../reader/state/list-item';
import { ListPage } from '../../reader/state/list-page';
import { ConnectivityService } from '../connectivity.service';
import { ImageDownload } from '../images/image-download.service';
import { OfflineImagesSetting } from '../images/offline-images-setting.service';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineArticle, OfflineItem, isCurrentArticle } from '../library/offline-records';
import { LastSync } from './last-sync';
import { PACE_WINDOW_MS, PacedQueue, READER_PER_WINDOW } from './paced-queue';
import { RateLimitWait, sendWhileRateLimited } from './rate-limited';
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
  private readonly readerVersion = inject(ReaderOutputVersion);
  private readonly rows = inject(EntryRowCache);
  private readonly injector = inject(Injector);
  private readonly imageDownload = inject(ImageDownload);
  private readonly imagesSetting = inject(OfflineImagesSetting);
  private readonly lastSync = inject(LastSync);
  private readonly progress = inject(SyncProgress);
  private readonly readerQueue = new PacedQueue(READER_PER_WINDOW, PACE_WINDOW_MS);
  private readonly runningState = signal(false);
  readonly running: Signal<boolean> = this.runningState.asReadonly();
  readonly lastSyncAt: Signal<number | null> = this.lastSync.at;

  private started = false;
  private passRequested = false;
  private shrinking = false;
  private persistenceAsked = false;
  private reloadQueued = false;
  private passOwner: number | null = null;
  private pass = new AbortController();
  private unkeptDuringPass = new Set<number>();
  private readonly unextractableUnder = new Map<number, string | null>();
  private readonly rateLimitWait: RateLimitWait = {
    isInterrupted: () => this.isInterrupted(),
    waitUntil: (time) => this.progress.waitUntil(time),
  };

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
    if (this.passRequested) this.requestPass();
  }

  requestPass(): void {
    if (this.running() || this.shrinking) {
      this.passRequested = true;
      return;
    }
    void this.runPasses();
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
    let wasReady = this.isReady();
    effect(
      () => {
        const ready = this.isReady();
        if (ready && !wasReady) untracked(() => this.requestPass());
        wasReady = ready;
      },
      { injector: this.injector },
    );
  }

  private isReady(): boolean {
    return (
      this.connectivity.mode() === 'automatic' &&
      !this.connectivity.unreachable() &&
      this.identity.userId() !== null
    );
  }

  private async runPasses(): Promise<void> {
    this.runningState.set(true);
    try {
      await this.whileNoOtherTabSyncs(() => this.runRequestedPasses());
    } finally {
      this.progress.clear();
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
      await this.runPass().catch(() => undefined);
      this.progress.clear();
    } while (this.passRequested);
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
    const texts = await this.planTexts(entries);
    const articles = await this.planArticles(entries);
    await this.syncBodies(texts, articles.length);
    await this.syncArticles(articles);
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

  private async planTexts(entries: readonly EntryDto[]): Promise<EntryDto[]> {
    const plan: EntryDto[] = [];
    for (const entry of entries) {
      if (this.isStillWanted(entry.id) && !(await this.library.findBody(entry.id))) {
        plan.push(entry);
      }
    }
    return plan;
  }

  private async planArticles(entries: readonly EntryDto[]): Promise<EntryDto[]> {
    const plan: EntryDto[] = [];
    for (const entry of entries) {
      if (await this.isArticleMissing(entry)) plan.push(entry);
    }
    return plan;
  }

  private async isArticleMissing(entry: EntryDto): Promise<boolean> {
    if (!this.isStillWanted(entry.id) || !entry.url || isPost(entry)) return false;
    if (this.isKnownUnextractable(entry.id)) return false;
    return !this.isCurrent(await this.library.findArticle(entry.id));
  }

  private async syncBodies(plan: readonly EntryDto[], articlesAhead: number): Promise<void> {
    if (plan.length === 0) return;
    this.progress.startPhase('texts', plan.length, { articles: articlesAhead });
    for (const entry of plan) {
      if (this.isInterrupted()) return;
      await this.storeBody(entry.id).catch(() => undefined);
      this.progress.stepDone();
    }
  }

  private async storeBody(entryId: number): Promise<void> {
    if (!this.isStillWanted(entryId)) return;
    const { contentHtml, chapters, transcript } = (await firstValueFrom(this.api.entry(entryId)))
      .entry;
    if (!this.isStillWanted(entryId)) return;
    await this.library.putBody({ entryId, detail: { contentHtml, chapters, transcript } });
  }

  private async syncArticles(plan: readonly EntryDto[]): Promise<void> {
    if (plan.length === 0) return;
    this.progress.startPhase('articles', plan.length, {});
    for (const entry of plan) {
      if (this.isInterrupted()) return;
      await this.storeArticle(entry.id).catch(() => undefined);
      this.progress.stepDone();
    }
  }

  private async storeArticle(entryId: number): Promise<void> {
    if (!this.isStillWanted(entryId)) return;
    await this.readerQueue.next();
    if (this.isInterrupted() || !this.isStillWanted(entryId)) return;
    const content = await sendWhileRateLimited(
      () => firstValueFrom(this.api.offlineReaderContent(entryId)),
      this.rateLimitWait,
    );
    if (content.status !== 'ok') {
      this.unextractableUnder.set(entryId, this.readerVersion.current());
      return;
    }
    if (!this.isStillWanted(entryId)) return;
    await this.library.putArticle({
      entryId,
      content,
      readerVersion: this.readerVersion.current(),
    });
  }

  private async syncImages(items: OfflineItem[]): Promise<void> {
    if (!this.imagesSetting.enabled() || this.isInterrupted()) return;
    const wanted = items.filter((item) => this.isStillWanted(item.entryId));
    await this.imageDownload.run(wanted, {
      isInterrupted: () => this.isInterrupted(),
      isStillWanted: (entryId) => this.isStillWanted(entryId),
    });
  }

  /** Until the reader version changes or the app reloads, a failed extraction would only fail again. */
  private isKnownUnextractable(entryId: number): boolean {
    return this.unextractableUnder.get(entryId) === this.readerVersion.current();
  }

  private isCurrent(article: OfflineArticle | null): boolean {
    return article !== null && isCurrentArticle(article, this.readerVersion.current());
  }

  /** Out of reach, out of Automatic or another account aborts the pass for the rest of its run. */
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
