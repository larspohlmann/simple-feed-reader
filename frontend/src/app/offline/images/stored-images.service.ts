import { Injectable, Signal, computed, effect, inject } from '@angular/core';
import { ConnectivityService } from '../connectivity.service';
import { OfflineLibrary } from '../library/offline-library.service';
import { hasSameMembers } from '../library/same-members';

@Injectable({ providedIn: 'root' })
export class StoredImages {
  private readonly library = inject(OfflineLibrary);
  private readonly connectivity = inject(ConnectivityService);
  private readonly objectUrls = new Map<string, Promise<string | null>>();
  private readonly handedOut = new Map<string, string>();
  /** Compressed copies stand in only offline; online the original loads from the network. */
  readonly urls: Signal<ReadonlySet<string>> = computed(
    () => (this.connectivity.offline() ? this.library.imageUrls() : this.withoutCompressed()),
    { equal: hasSameMembers },
  );
  readonly ready: Signal<boolean> = this.library.ready;

  constructor() {
    effect(() => this.revokeLeft(this.library.imageUrls()));
    void this.library.ensureOpen();
  }

  isStored(url: string): boolean {
    return this.urls().has(url);
  }

  /** The object URL handed out for the image, offered right now or not. */
  shownObjectUrl(url: string): string | null {
    return this.handedOut.get(url) ?? null;
  }

  findObjectUrl(url: string): Promise<string | null> {
    if (!this.isStored(url)) return Promise.resolve(null);
    const known = this.objectUrls.get(url);
    if (known !== undefined) return known;
    const created = this.createObjectUrl(url).then((objectUrl) => {
      if (this.objectUrls.get(url) !== created) return objectUrl;
      if (objectUrl === null) this.objectUrls.delete(url);
      else this.handedOut.set(url, objectUrl);
      return objectUrl;
    });
    this.objectUrls.set(url, created);
    return created;
  }

  async findBytes(url: string): Promise<Blob | null> {
    const image = await this.library.findImage(url);
    return image === null ? null : new Blob([image.bytes], { type: image.type });
  }

  private async createObjectUrl(url: string): Promise<string | null> {
    const bytes = await this.findBytes(url);
    return bytes === null ? null : URL.createObjectURL(bytes);
  }

  private withoutCompressed(): ReadonlySet<string> {
    const compressed = this.library.compressedImageUrls();
    if (compressed.size === 0) return this.library.imageUrls();
    return new Set([...this.library.imageUrls()].filter((url) => !compressed.has(url)));
  }

  private revokeLeft(stored: ReadonlySet<string>): void {
    for (const [url, objectUrl] of this.objectUrls) {
      if (stored.has(url)) continue;
      this.objectUrls.delete(url);
      this.handedOut.delete(url);
      void objectUrl.then((left) => left !== null && URL.revokeObjectURL(left));
    }
  }
}
