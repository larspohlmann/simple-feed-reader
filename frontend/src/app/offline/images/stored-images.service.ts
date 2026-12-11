import { Injectable, Signal, effect, inject } from '@angular/core';
import { OfflineLibrary } from '../library/offline-library.service';

/** Images the offline library holds, shown from the device instead of the network. */
@Injectable({ providedIn: 'root' })
export class StoredImages {
  private readonly library = inject(OfflineLibrary);
  private readonly objectUrls = new Map<string, Promise<string | null>>();
  readonly urls: Signal<ReadonlySet<string>> = this.library.imageUrls;
  readonly ready: Signal<boolean> = this.library.ready;

  constructor() {
    effect(() => this.revokeLeft(this.library.imageUrls()));
    void this.library.ensureOpen();
  }

  isStored(url: string): boolean {
    return this.library.imageUrls().has(url);
  }

  findObjectUrl(url: string): Promise<string | null> {
    if (!this.isStored(url)) return Promise.resolve(null);
    let objectUrl = this.objectUrls.get(url);
    if (objectUrl === undefined) {
      objectUrl = this.createObjectUrl(url);
      this.objectUrls.set(url, objectUrl);
    }
    return objectUrl;
  }

  async findBytes(url: string): Promise<Blob | null> {
    const image = await this.library.findImage(url);
    return image === null ? null : new Blob([image.bytes], { type: image.type });
  }

  private async createObjectUrl(url: string): Promise<string | null> {
    const bytes = await this.findBytes(url);
    if (bytes !== null) return URL.createObjectURL(bytes);
    this.objectUrls.delete(url);
    return null;
  }

  private revokeLeft(stored: ReadonlySet<string>): void {
    for (const [url, objectUrl] of this.objectUrls) {
      if (stored.has(url)) continue;
      this.objectUrls.delete(url);
      void objectUrl.then((left) => left !== null && URL.revokeObjectURL(left));
    }
  }
}
