import { HttpClient } from '@angular/common/http';
import { Injectable, InjectionToken, Signal, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineItem } from '../library/offline-records';
import { IMAGES_PER_WINDOW, PACE_WINDOW_MS, PacedQueue } from '../sync/paced-queue';
import { collectEntryImageUrls } from './entry-image-urls';
import { OfflineImagesSetting } from './offline-images-setting.service';
import { entrySortTime } from '../entry-sort-time';

export const IMAGE_CAP_BYTES = 300 * 1024 * 1024;

export const IMAGE_CAP = new InjectionToken<number>('IMAGE_CAP', {
  providedIn: 'root',
  factory: () => IMAGE_CAP_BYTES,
});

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
    private readonly cap: number,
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
  private readonly cap = inject(IMAGE_CAP);
  private readonly imageQueue = new PacedQueue(IMAGES_PER_WINDOW, PACE_WINDOW_MS);
  private readonly pendingState = signal(0);
  /** Images this run has still to fetch; zero outside a run. */
  readonly pendingImages: Signal<number> = this.pendingState.asReadonly();

  async run(items: OfflineItem[], pass: ImagePass): Promise<void> {
    if (!this.setting.enabled()) return;
    const ordered = [...items].sort(newestFirst);
    const planned = await this.planItems(ordered);
    this.pendingState.set(await this.countMissing(planned));
    try {
      await this.downloadPlanned(planned, new DownloadRun(pass, this.cap));
    } finally {
      this.pendingState.set(0);
    }
    await this.evictOverCap(ordered, pass);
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
      if (!stored.entryIds.includes(entryId)) await this.addOwner(url, entryId);
      return;
    }
    await this.imageQueue.next();
    if (!this.mayStore(run, entryId)) return;
    const fetched = await this.fetchImage(url).catch(() => null);
    this.pendingState.update((pending) => Math.max(0, pending - 1));
    if (fetched === null || !this.mayStore(run, entryId)) return;
    const size = fetched.bytes.byteLength;
    if (size > this.cap || !run.claimRoom(size)) return;
    await this.library.putImage({ url, ...fetched, size, entryIds: [entryId] });
    run.count(url, size);
  }

  private async addOwner(url: string, entryId: number): Promise<void> {
    const image = await this.library.findImage(url);
    if (image === null) return;
    await this.library.putImage({ ...image, entryIds: [...image.entryIds, entryId] });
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

  private async evictOverCap(ordered: readonly OfflineItem[], pass: ImagePass): Promise<void> {
    const summaries = await this.library.listImageSummaries();
    const evicted = new Set<number>();
    for (let index = ordered.length - 1; index >= 0; index--) {
      if (this.library.stats().imageBytes <= this.cap) return;
      evicted.add(ordered[index].entryId);
      for (const [url, summary] of summaries) {
        if (!summary.entryIds.every((entryId) => evicted.has(entryId))) continue;
        if (!this.mayGoOn(pass)) return;
        await this.library.removeImage(url);
        summaries.delete(url);
      }
    }
  }

  private mayGoOn(pass: ImagePass): boolean {
    return this.setting.enabled() && !pass.isInterrupted();
  }

  private mayStore(run: DownloadRun, entryId: number): boolean {
    return !run.isExhausted() && this.mayGoOn(run.pass) && run.pass.isStillWanted(entryId);
  }
}

function newestFirst(left: OfflineItem, right: OfflineItem): number {
  return right.enteredAt - left.enteredAt || entrySortTime(right.entry) - entrySortTime(left.entry);
}
