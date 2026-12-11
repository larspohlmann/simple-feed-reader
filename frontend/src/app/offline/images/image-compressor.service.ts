import { Injectable } from '@angular/core';

export interface ImageBytes {
  bytes: ArrayBuffer;
  type: string;
}

export const COMPRESSED_MAX_EDGE = 800;
export const COMPRESSED_QUALITY = 0.5;

const KEPT_AS_IS = new Set(['image/gif', 'image/svg+xml']);
const WEBP = 'image/webp';
const JPEG = 'image/jpeg';

type Surface = OffscreenCanvas | HTMLCanvasElement;

@Injectable({ providedIn: 'root' })
export class ImageCompressor {
  /** The smaller copy, or null when the image is kept as it is. */
  async compress(image: ImageBytes): Promise<ImageBytes | null> {
    if (KEPT_AS_IS.has(image.type)) {
      return null;
    }
    const bitmap = await this.decode(image);
    if (bitmap === null) {
      return null;
    }
    try {
      const blob = await this.encode(this.paint(bitmap));
      return blob.size < image.bytes.byteLength
        ? { bytes: await blob.arrayBuffer(), type: blob.type }
        : null;
    } finally {
      bitmap.close();
    }
  }

  private async decode(image: ImageBytes): Promise<ImageBitmap | null> {
    try {
      return await createImageBitmap(new Blob([image.bytes], { type: image.type }));
    } catch {
      return null;
    }
  }

  private paint(bitmap: ImageBitmap): Surface {
    const scale = Math.min(1, COMPRESSED_MAX_EDGE / Math.max(bitmap.width, bitmap.height));
    const width = Math.max(1, Math.round(bitmap.width * scale));
    const height = Math.max(1, Math.round(bitmap.height * scale));
    const surface = this.createSurface(width, height);
    const context = surface.getContext('2d') as CanvasRenderingContext2D;
    context.fillStyle = '#fff';
    context.fillRect(0, 0, width, height);
    context.drawImage(bitmap, 0, 0, width, height);
    return surface;
  }

  private createSurface(width: number, height: number): Surface {
    if (typeof OffscreenCanvas !== 'undefined') {
      return new OffscreenCanvas(width, height);
    }
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    return canvas;
  }

  private async encode(surface: Surface): Promise<Blob> {
    const webp = await this.encodeAs(surface, WEBP);
    return webp.type === WEBP ? webp : this.encodeAs(surface, JPEG);
  }

  private encodeAs(surface: Surface, type: string): Promise<Blob> {
    if ('toBlob' in surface) {
      return new Promise((resolve, reject) =>
        surface.toBlob(
          (blob) => (blob ? resolve(blob) : reject(new Error('encode failed'))),
          type,
          COMPRESSED_QUALITY,
        ),
      );
    }
    return surface.convertToBlob({ type, quality: COMPRESSED_QUALITY });
  }
}
