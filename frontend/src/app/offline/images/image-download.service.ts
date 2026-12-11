import { HttpClient } from '@angular/common/http';
import { Injectable, InjectionToken, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineItem } from '../library/offline-records';
import { IMAGES_PER_WINDOW, PACE_WINDOW_MS, PacedQueue } from '../sync/paced-queue';
import { collectEntryImageUrls } from './entry-image-urls';
import { OfflineImagesSetting } from './offline-images-setting.service';

export const IMAGE_CAP_BYTES = 300 * 1024 * 1024;

export const IMAGE_CAP = new InjectionToken<number>('IMAGE_CAP', {
  providedIn: 'root',
  factory: () => IMAGE_CAP_BYTES,
});

/** The sync pass an image run belongs to: it stops when the pass would, and skips what the pass no longer wants. */
export interface ImagePass {
  isInterrupted(): boolean;
  isStillWanted(entryId: number): boolean;
}

interface FetchedImage {
  bytes: ArrayBuffer;
  type: string;
}

/** One run's walk: the bytes the images of the items walked so far take up, each url counted once. */
class DownloadRun {
  private readonly counted = new Set<string>();
  private bytes = 0;
  private exhausted = false;

  constructor(
    readonly pass: ImagePass,
    private readonly cap: number,
  ) {}

  isOver(): boolean {
    return this.exhausted || this.pass.isInterrupted();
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

/** Downloads the images of stored Kept items through the image proxy, newest first, within the cap. */
@Injectable({ providedIn: 'root' })
export class ImageDownload {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly library = inject(OfflineLibrary);
  private readonly setting = inject(OfflineImagesSetting);
  private readonly cap = inject(IMAGE_CAP);
  private readonly imageQueue = new PacedQueue(IMAGES_PER_WINDOW, PACE_WINDOW_MS);

  async run(items: OfflineItem[], pass: ImagePass): Promise<void> {
    if (!this.setting.enabled()) return;
    const ordered = [...items].sort(newestFirst);
    const run = new DownloadRun(pass, this.cap);
    for (const item of ordered) {
      if (!this.mayGoOn(run)) return;
      if (pass.isStillWanted(item.entryId)) await this.downloadItem(item, run);
    }
    if (this.mayGoOn(run)) await this.evictOverCap(ordered);
  }

  private async downloadItem(item: OfflineItem, run: DownloadRun): Promise<void> {
    const { entryId } = item;
    const [body, article] = await Promise.all([
      this.library.findBody(entryId),
      this.library.findArticle(entryId),
    ]);
    for (const url of collectEntryImageUrls(item, body, article)) {
      if (!this.mayStore(run, entryId)) return;
      await this.downloadImage(url, entryId, run);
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

  /** Drops the images only the oldest items own, item by item from the end, until the total fits. */
  private async evictOverCap(ordered: readonly OfflineItem[]): Promise<void> {
    const evicted = new Set<number>();
    for (let index = ordered.length - 1; index >= 0; index--) {
      if (this.library.stats().imageBytes <= this.cap) return;
      evicted.add(ordered[index].entryId);
      for (const [url, summary] of await this.library.listImageSummaries()) {
        if (summary.entryIds.every((entryId) => evicted.has(entryId))) {
          await this.library.removeImage(url);
        }
      }
    }
  }

  private mayGoOn(run: DownloadRun): boolean {
    return this.setting.enabled() && !run.isOver();
  }

  private mayStore(run: DownloadRun, entryId: number): boolean {
    return this.mayGoOn(run) && run.pass.isStillWanted(entryId);
  }
}

function newestFirst(left: OfflineItem, right: OfflineItem): number {
  return right.enteredAt - left.enteredAt || entryTime(right) - entryTime(left);
}

function entryTime(item: OfflineItem): number {
  return Date.parse(item.entry.publishedAt ?? item.entry.createdAt);
}
