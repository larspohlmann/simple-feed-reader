import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineSettings } from '../offline-settings.service';
import { ImageToStore, OfflineImageSummary, OfflineItem } from '../library/offline-records';
import { DownloadPass } from '../sync/download-pass';
import { FetchBackoff } from '../sync/fetch-backoff.service';
import { IMAGES_PER_WINDOW, PACE_WINDOW_MS, PacedQueue } from '../sync/paced-queue';
import { sendWhileRateLimited } from '../sync/rate-limited';
import { IMAGE_WORKERS, runConcurrently } from '../sync/run-concurrently';
import { SyncProgress } from '../sync/sync-progress.service';
import { collectEntryImageUrls } from './entry-image-urls';
import { ImageBytes, ImageCompressor } from './image-compressor.service';
import { OfflineImagesSetting } from './offline-images-setting.service';
import { entrySortTime } from '../entry-sort-time';

interface PlannedItem {
  item: OfflineItem;
  urls: string[];
}

interface PlannedImage {
  url: string;
  rank: number;
  entryIds: number[];
}

/** Fills the cap newest first: an image fits when it fits beside every image ranked before it. */
class DownloadRun {
  private readonly claimed = new Map<string, { rank: number; size: number }>();
  private readonly startCap: number;
  private exhaustedFrom = Infinity;

  constructor(
    readonly pass: DownloadPass,
    private readonly liveCap: () => number,
  ) {
    this.startCap = liveCap();
  }

  /** A cap picked mid-run applies at once when smaller, and from the next run when larger. */
  capNow(): number {
    return Math.min(this.startCap, this.liveCap());
  }

  imagesThatFit(): number {
    const bytes = this.bytesBefore(Infinity);
    return Math.floor((this.capNow() - bytes) / (bytes / this.claimed.size));
  }

  isExhausted(): boolean {
    return this.exhaustedFrom !== Infinity;
  }

  /** Once an image would pass the cap, older items' images are not worth fetching any more. */
  hasRoomAt(rank: number): boolean {
    return rank < this.exhaustedFrom;
  }

  claimRoom(image: PlannedImage, size: number): boolean {
    if (!this.hasRoomAt(image.rank)) return false;
    if (this.bytesBefore(image.rank) + size > this.capNow()) {
      this.exhaustedFrom = image.rank;
      return false;
    }
    this.count(image, size);
    return true;
  }

  count({ url, rank }: PlannedImage, size: number): void {
    if (!this.claimed.has(url)) this.claimed.set(url, { rank, size });
  }

  private bytesBefore(rank: number): number {
    let bytes = 0;
    for (const claim of this.claimed.values()) if (claim.rank < rank) bytes += claim.size;
    return bytes;
  }
}

@Injectable({ providedIn: 'root' })
export class ImageDownload {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly library = inject(OfflineLibrary);
  private readonly setting = inject(OfflineImagesSetting);
  private readonly settings = inject(OfflineSettings);
  private readonly progress = inject(SyncProgress);
  private readonly compressor = inject(ImageCompressor);
  private readonly imageQueue = new PacedQueue(IMAGES_PER_WINDOW, PACE_WINDOW_MS);
  private readonly backoff = inject(FetchBackoff);

  async run(items: OfflineItem[], pass: DownloadPass): Promise<void> {
    if (!this.isStoring()) return this.evictOverCap(0, pass);
    const ordered = [...items].sort(newestFirst);
    const planned = await this.planItems(ordered);
    const missing = await this.countMissing(planned);
    if (missing > 0 && !pass.isInterrupted()) this.progress.startPhase('images', missing, {});
    const run = new DownloadRun(pass, () => this.settings.imageCapBytes());
    await this.downloadPlanned(planned, run);
    await this.evictOverCap(run.capNow(), pass);
  }

  /** A lower bound before the pass stores this pass's texts and articles, whose images it cannot see yet. */
  async countMissingNow(items: readonly OfflineItem[]): Promise<number> {
    if (!this.isStoring()) return 0;
    return this.countMissing(await this.planItems(items));
  }

  private async planItems(ordered: readonly OfflineItem[]): Promise<PlannedItem[]> {
    return Promise.all(
      ordered.map(async (item) => {
        const [body, article] = await Promise.all([
          this.library.findBody(item.entryId),
          this.library.findArticle(item.entryId),
        ]);
        return { item, urls: collectEntryImageUrls(item, body, article) };
      }),
    );
  }

  private async countMissing(planned: readonly PlannedItem[]): Promise<number> {
    const stored = await this.library.listImageSummaries();
    const missing = new Set(
      planned
        .flatMap(({ urls }) => urls)
        .filter((url) => !stored.has(url) && !this.backoff.isWaiting(backoffKey(url))),
    );
    return missing.size;
  }

  private async downloadPlanned(planned: readonly PlannedItem[], run: DownloadRun): Promise<void> {
    const downloads = imagesInOrder(planned).map((image) => () => this.downloadImage(image, run));
    await runConcurrently(
      downloads,
      IMAGE_WORKERS,
      () => !run.isExhausted() && this.mayGoOn(run.pass),
    );
  }

  private async downloadImage(image: PlannedImage, run: DownloadRun): Promise<void> {
    if (!this.mayStore(run, image)) return;
    const stored = await this.library.findImageSummary(image.url);
    if (stored) return this.claimStored(stored, image, run);
    if (this.backoff.isWaiting(backoffKey(image.url))) return;
    await this.imageQueue.next();
    if (!this.mayStore(run, image)) return;
    const fetched = await this.backoff.attempt(backoffKey(image.url), () =>
      this.fetchImage(image.url, run.pass),
    );
    this.progress.stepDone();
    if (fetched === null || !this.mayStore(run, image)) return;
    const kept = await this.compressIfWanted(image.url, fetched);
    if (!this.mayStore(run, image)) return;
    const size = kept.bytes.byteLength;
    if (size > run.capNow() || !run.claimRoom(image, size)) return;
    this.progress.limitRemaining(run.imagesThatFit());
    await this.library.putImage(kept, this.findOwners(image, run));
  }

  private async claimStored(
    stored: OfflineImageSummary,
    image: PlannedImage,
    run: DownloadRun,
  ): Promise<void> {
    run.count(image, stored.size);
    for (const entryId of this.findOwners(image, run)) {
      if (!stored.entryIds.includes(entryId)) await this.library.addImageOwner(stored.url, entryId);
    }
  }

  private findOwners({ entryIds }: PlannedImage, run: DownloadRun): number[] {
    return entryIds.filter((entryId) => run.pass.isStillWanted(entryId));
  }

  private async compressIfWanted(url: string, image: ImageBytes): Promise<ImageToStore> {
    if (!this.settings.compressImages()) return { url, ...image };
    const copy = await this.compressor.compress(image).catch(() => null);
    return copy === null ? { url, ...image } : { url, ...copy, compressed: true };
  }

  private async fetchImage(url: string, pass: DownloadPass): Promise<ImageBytes> {
    const response = await sendWhileRateLimited(
      () =>
        firstValueFrom(
          this.http.get(`${this.base}/api/image-proxy`, {
            params: { url, for: 'offline' },
            responseType: 'arraybuffer',
            observe: 'response',
          }),
        ),
      pass,
    );
    if (response.body === null) throw new Error(`no image bytes for ${url}`);
    return {
      bytes: response.body,
      type: response.headers.get('Content-Type') ?? 'application/octet-stream',
    };
  }

  async evictOverCap(cap: number, pass: Pick<DownloadPass, 'isInterrupted'>): Promise<void> {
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

  private isStoring(): boolean {
    return this.setting.enabled() && this.settings.imageCapBytes() > 0;
  }

  private mayGoOn(pass: Pick<DownloadPass, 'isInterrupted'>): boolean {
    return this.setting.enabled() && !pass.isInterrupted();
  }

  private mayStore(run: DownloadRun, image: PlannedImage): boolean {
    return (
      run.hasRoomAt(image.rank) &&
      this.isStoring() &&
      !run.pass.isInterrupted() &&
      this.findOwners(image, run).length > 0
    );
  }
}

/** One download per address, in the order its newest owner comes, owned by every item that shows it. */
function imagesInOrder(planned: readonly PlannedItem[]): PlannedImage[] {
  const images = new Map<string, PlannedImage>();
  for (const { item, urls } of planned) {
    for (const url of urls) {
      const image = images.get(url) ?? { url, rank: images.size, entryIds: [] };
      if (!image.entryIds.includes(item.entryId)) image.entryIds.push(item.entryId);
      images.set(url, image);
    }
  }
  return [...images.values()];
}

function backoffKey(url: string): string {
  return `image ${url}`;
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
