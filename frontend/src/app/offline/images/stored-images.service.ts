import { Injectable, Signal, effect, inject } from '@angular/core';
import { OfflineLibrary } from '../library/offline-library.service';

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
    const known = this.objectUrls.get(url);
    if (known !== undefined) return known;
    const created = this.createObjectUrl(url).then((objectUrl) => {
      if (objectUrl === null && this.objectUrls.get(url) === created) this.objectUrls.delete(url);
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

  private revokeLeft(stored: ReadonlySet<string>): void {
    for (const [url, objectUrl] of this.objectUrls) {
      if (stored.has(url)) continue;
      this.objectUrls.delete(url);
      void objectUrl.then((left) => left !== null && URL.revokeObjectURL(left));
    }
  }
}
