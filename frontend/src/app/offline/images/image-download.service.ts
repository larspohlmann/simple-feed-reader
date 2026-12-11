import { HttpClient } from '@angular/common/http';
import { Injectable, Signal, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineSettings } from '../offline-settings.service';
import { OfflineImageSummary, OfflineItem } from '../library/offline-records';
import { IMAGES_PER_WINDOW, PACE_WINDOW_MS, PacedQueue } from '../sync/paced-queue';
import { collectEntryImageUrls } from './entry-image-urls';
import { OfflineImagesSetting } from './offline-images-setting.service';
import { entrySortTime } from '../entry-sort-time';

export interface ImagePass {
  isInterrupted(): boolean;
  isStillWanted(entryId: number): boolean;
}

interface PlannedItem {
  item: OfflineItem;
  urls: string[];
}

interface FetchedImage {
  bytes: ArrayBuffer;
  type: string;
}

class DownloadRun {
  private readonly counted = new Set<string>();
  private bytes = 0;
  private exhausted = false;

  constructor(
    readonly pass: ImagePass,
    readonly cap: number,
  ) {}

  isExhausted(): boolean {
    return this.exhausted;
  }

  /** False once an image would pass the cap: older items' images are not worth fetching any more. */
  claimRoom(size: number): boolean {
    this.exhausted = this.bytes + size > this.cap;
    return !this.exhausted;
  }

  count(url: string, size: number): void {
    if (this.counted.has(url)) return;
    this.counted.add(url);
    this.bytes += size;
  }
}

@Injectable({ providedIn: 'root' })
export class ImageDownload {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly library = inject(OfflineLibrary);
  private readonly setting = inject(OfflineImagesSetting);
  private readonly settings = inject(OfflineSettings);
  private readonly imageQueue = new PacedQueue(IMAGES_PER_WINDOW, PACE_WINDOW_MS);
  private readonly pendingState = signal(0);
  /** Images this run has still to fetch; zero outside a run. */
  readonly pendingImages: Signal<number> = this.pendingState.asReadonly();

  async run(items: OfflineItem[], pass: ImagePass): Promise<void> {
    if (!this.setting.enabled()) return;
    const ordered = [...items].sort(newestFirst);
    const planned = await this.planItems(ordered);
    this.pendingState.set(await this.countMissing(planned));
    const run = new DownloadRun(pass, this.settings.imageCapBytes());
    try {
      await this.downloadPlanned(planned, run);
    } finally {
      this.pendingState.set(0);
    }
    await this.evictOverCap(run.cap, pass);
  }

  private async planItems(ordered: readonly OfflineItem[]): Promise<PlannedItem[]> {
    const planned: PlannedItem[] = [];
    for (const item of ordered) {
      const [body, article] = await Promise.all([
        this.library.findBody(item.entryId),
        this.library.findArticle(item.entryId),
      ]);
      planned.push({ item, urls: collectEntryImageUrls(item, body, article) });
    }
    return planned;
  }

  private async countMissing(planned: readonly PlannedItem[]): Promise<number> {
    const stored = await this.library.listImageSummaries();
    const missing = new Set(planned.flatMap(({ urls }) => urls).filter((url) => !stored.has(url)));
    return missing.size;
  }

  private async downloadPlanned(planned: readonly PlannedItem[], run: DownloadRun): Promise<void> {
    for (const { item, urls } of planned) {
      if (run.isExhausted() || !this.mayGoOn(run.pass)) return;
      if (!run.pass.isStillWanted(item.entryId)) continue;
      for (const url of urls) {
        if (!this.mayStore(run, item.entryId)) break;
        await this.downloadImage(url, item.entryId, run);
      }
    }
  }

  private async downloadImage(url: string, entryId: number, run: DownloadRun): Promise<void> {
    const stored = await this.library.findImageSummary(url);
    if (stored) {
      run.count(url, stored.size);
      if (!stored.entryIds.includes(entryId)) await this.library.addImageOwner(url, entryId);
      return;
    }
    await this.imageQueue.next();
    if (!this.mayStore(run, entryId)) return;
    const fetched = await this.fetchImage(url).catch(() => null);
    this.pendingState.update((pending) => Math.max(0, pending - 1));
    if (fetched === null || !this.mayStore(run, entryId)) return;
    const size = fetched.bytes.byteLength;
    if (size > run.cap || !run.claimRoom(size)) return;
    await this.library.putImage({ url, ...fetched }, [entryId]);
    run.count(url, size);
  }

  private async fetchImage(url: string): Promise<FetchedImage> {
    const response = await firstValueFrom(
      this.http.get(`${this.base}/api/image-proxy`, {
        params: { url },
        responseType: 'arraybuffer',
        observe: 'response',
      }),
    );
    if (response.body === null) throw new Error(`no image bytes for ${url}`);
    return {
      bytes: response.body,
      type: response.headers.get('Content-Type') ?? 'application/octet-stream',
    };
  }

  async evictOverCap(cap: number, pass: Pick<ImagePass, 'isInterrupted'>): Promise<void> {
    await this.evictDownTo(cap, () => this.mayGoOn(pass));
  }

  /** Stored images still count against a lowered cap while downloading is switched off. */
  async shrinkTo(cap: number): Promise<void> {
    await this.evictDownTo(cap, () => true);
  }

  private async evictDownTo(cap: number, mayGoOn: () => boolean): Promise<void> {
    if (!mayGoOn() || this.library.stats().imageBytes <= cap) return;
    const [items, summaries] = await Promise.all([
      this.library.listItems(),
      this.library.listImageSummaries(),
    ]);
    const dropped = oldestGroupsOverCap([...items].sort(newestFirst), summaries, cap);
    if (dropped.length === 0 || !mayGoOn()) return;
    await this.library.removeImages(dropped);
  }

  private mayGoOn(pass: Pick<ImagePass, 'isInterrupted'>): boolean {
    return this.setting.enabled() && !pass.isInterrupted();
  }

  private mayStore(run: DownloadRun, entryId: number): boolean {
    return !run.isExhausted() && this.mayGoOn(run.pass) && run.pass.isStillWanted(entryId);
  }
}

function newestFirst(left: OfflineItem, right: OfflineItem): number {
  return right.enteredAt - left.enteredAt || entrySortTime(right.entry) - entrySortTime(left.entry);
}

function oldestGroupsOverCap(
  items: readonly OfflineItem[],
  summaries: ReadonlyMap<string, OfflineImageSummary>,
  cap: number,
): string[] {
  const rankOf = new Map(items.map((item, rank) => [item.entryId, rank]));
  const groups = new Map<number, OfflineImageSummary[]>();
  let bytes = 0;
  for (const summary of summaries.values()) {
    bytes += summary.size;
    const newestOwner = newestOwnerRank(summary, rankOf);
    if (newestOwner === null) continue;
    const group = groups.get(newestOwner) ?? [];
    group.push(summary);
    groups.set(newestOwner, group);
  }
  const dropped: string[] = [];
  for (const rank of [...groups.keys()].sort((left, right) => right - left)) {
    if (bytes <= cap) break;
    for (const summary of groups.get(rank) ?? []) {
      dropped.push(summary.url);
      bytes -= summary.size;
    }
  }
  return dropped;
}

function newestOwnerRank(
  summary: OfflineImageSummary,
  rankOf: ReadonlyMap<number, number>,
): number | null {
  let newest = Infinity;
  for (const entryId of summary.entryIds) {
    const rank = rankOf.get(entryId);
    if (rank === undefined) return null;
    newest = Math.min(newest, rank);
  }
  return newest;
}
