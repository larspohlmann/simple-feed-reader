import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { parseHttpUrl } from '../url-host';

export type ProxyOutcome = 'recovered' | 'failed' | 'superseded';

const MAX_IN_FLIGHT = 4;

interface RecoveredImage {
  readonly objectUrl: string;
  readonly source: string;
}

/** Retries an image the browser could not load direct through the backend proxy (#475). */
@Injectable({ providedIn: 'root' })
export class ImageProxyService {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly tried = new WeakMap<HTMLImageElement, string>();
  private readonly recovered = new WeakMap<HTMLImageElement, RecoveredImage>();
  private inFlight = 0;
  private readonly waiting: (() => void)[] = [];

  async recover(image: HTMLImageElement): Promise<ProxyOutcome> {
    const source = image.currentSrc || image.src;
    if (!isForeignHttp(source) || this.tried.get(image) === source) return 'failed';
    this.tried.set(image, source);

    let bytes: Blob | null;
    try {
      bytes = await this.fetchWhileShowing(image, source);
    } catch {
      bytes = null;
    }
    if (shows(image) !== source) return 'superseded';
    if (!bytes) return 'failed';
    const objectUrl = URL.createObjectURL(bytes);
    swapIn(image, objectUrl);
    this.recovered.set(image, { objectUrl, source });
    return 'recovered';
  }

  /** True while the image still shows the bytes `recover()` swapped in. */
  isRecovered(image: HTMLImageElement): boolean {
    return this.findRecovery(image) !== null;
  }

  /** The swapped-in bytes, fetched again since their object URL is revoked on load; null when gone or failed. */
  async fetchRecoveredBytes(image: HTMLImageElement): Promise<Blob | null> {
    const recovery = this.findRecovery(image);
    if (recovery === null) return null;
    try {
      return await this.fetchProxied(recovery.source);
    } catch {
      return null;
    }
  }

  private findRecovery(image: HTMLImageElement): RecoveredImage | null {
    const recovered = this.recovered.get(image);
    if (recovered === undefined) return null;
    if (image.getAttribute('src') === recovered.objectUrl) return recovered;
    this.recovered.delete(image);
    return null;
  }

  private async fetchWhileShowing(image: HTMLImageElement, source: string): Promise<Blob | null> {
    const turn = this.acquire();
    if (turn) await turn;
    try {
      if (shows(image) !== source) return null;
      return await this.fetchProxied(source);
    } finally {
      this.release();
    }
  }

  private fetchProxied(source: string): Promise<Blob> {
    return firstValueFrom(
      this.http.get(`${this.base}/api/image-proxy`, {
        params: { url: source },
        responseType: 'blob',
      }),
    );
  }

  private acquire(): Promise<void> | null {
    if (this.inFlight < MAX_IN_FLIGHT) {
      this.inFlight++;
      return null;
    }
    return new Promise<void>((resolve) => this.waiting.push(resolve));
  }

  private release(): void {
    const next = this.waiting.shift();
    if (next) next();
    else this.inFlight--;
  }
}

function shows(image: HTMLImageElement): string {
  return image.currentSrc || image.src;
}

function isForeignHttp(source: string): boolean {
  const url = parseHttpUrl(source);
  return url !== null && url.origin !== location.origin;
}

function swapIn(image: HTMLImageElement, objectUrl: string): void {
  const release = () => URL.revokeObjectURL(objectUrl);
  image.addEventListener('load', release, { once: true });
  image.addEventListener('error', release, { once: true });
  image.removeAttribute('srcset');
  image.removeAttribute('sizes');
  image.src = objectUrl;
}
