import { Injectable } from '@angular/core';

export interface ImageBytes {
  bytes: ArrayBuffer;
  type: string;
}

export const COMPRESSED_MAX_EDGE = 800;
export const COMPRESSED_QUALITY = 0.5;

export class NoCanvasContextError extends Error {}

const KEPT_AS_IS = new Set(['image/gif', 'image/svg+xml', 'image/apng']);
const WEBP = 'image/webp';
const JPEG = 'image/jpeg';
const WEBP_ANIMATION_FLAG = 0x02;
const WEBP_HEAD_BYTES = 64;
const PNG = 'image/png';
const PNG_HEAD_BYTES = 4096;

type Surface = OffscreenCanvas | HTMLCanvasElement;
type Context = OffscreenCanvasRenderingContext2D | CanvasRenderingContext2D;

@Injectable({ providedIn: 'root' })
export class ImageCompressor {
  /** Safari answers a WebP request with PNG; learnt from the first image, so later ones encode once. */
  private webpEncodes: boolean | null = null;

  /** The smaller copy, or null when the image is kept as it is. */
  async compress(image: ImageBytes): Promise<ImageBytes | null> {
    if (isKeptAsIs(image)) {
      return null;
    }
    const bitmap = await this.decode(image);
    if (bitmap === null) {
      return null;
    }
    try {
      const blob = await this.encode(bitmap);
      return blob.size < image.bytes.byteLength
        ? { bytes: await blob.arrayBuffer(), type: blob.type }
        : null;
    } finally {
      bitmap.close();
    }
  }

  private async decode(image: ImageBytes): Promise<ImageBitmap | null> {
    try {
      return await createImageBitmap(new Blob([image.bytes], { type: image.type }), {
        imageOrientation: 'from-image',
      });
    } catch {
      return null;
    }
  }

  private async encode(bitmap: ImageBitmap): Promise<Blob> {
    const scale = Math.min(1, COMPRESSED_MAX_EDGE / Math.max(bitmap.width, bitmap.height));
    const surface = this.createSurface(
      Math.max(1, Math.round(bitmap.width * scale)),
      Math.max(1, Math.round(bitmap.height * scale)),
    );
    try {
      return await this.encodeOn(surface, bitmap);
    } finally {
      releaseMemory(surface);
    }
  }

  private async encodeOn(surface: Surface, bitmap: ImageBitmap): Promise<Blob> {
    const context = requireContext(surface);
    if (this.webpEncodes !== false) {
      draw(context, bitmap, surface);
      const webp = await encodeAs(surface, WEBP);
      this.webpEncodes = webp.type === WEBP;
      if (this.webpEncodes) return webp;
    }
    context.fillStyle = '#fff';
    context.fillRect(0, 0, surface.width, surface.height);
    draw(context, bitmap, surface);
    return encodeAs(surface, JPEG);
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
}

function isKeptAsIs(image: ImageBytes): boolean {
  return (
    KEPT_AS_IS.has(image.type) ||
    (image.type === WEBP && isAnimatedWebp(image.bytes)) ||
    (image.type === PNG && isAnimatedPng(image.bytes))
  );
}

function isAnimatedPng(bytes: ArrayBuffer): boolean {
  const head = new Uint8Array(bytes, 0, Math.min(PNG_HEAD_BYTES, bytes.byteLength));
  const text = String.fromCodePoint(...head);
  const animationControl = text.indexOf('acTL');
  return (
    animationControl !== -1 && (!text.includes('IDAT') || animationControl < text.indexOf('IDAT'))
  );
}

function isAnimatedWebp(bytes: ArrayBuffer): boolean {
  const head = new Uint8Array(bytes, 0, Math.min(WEBP_HEAD_BYTES, bytes.byteLength));
  const text = String.fromCodePoint(...head);
  if (!text.startsWith('RIFF') || text.slice(8, 12) !== 'WEBP') return false;
  const flaggedAnimated = text.slice(12, 16) === 'VP8X' && (head[20] & WEBP_ANIMATION_FLAG) !== 0;
  return flaggedAnimated || text.includes('ANIM');
}

function requireContext(surface: Surface): Context {
  if ('toBlob' in surface) return requirePresent(surface.getContext('2d'));
  return requirePresent(surface.getContext('2d'));
}

function requirePresent(context: Context | null): Context {
  if (context === null) throw new NoCanvasContextError('canvas has no 2d context');
  return context;
}

function draw(context: Context, bitmap: ImageBitmap, surface: Surface): void {
  context.drawImage(bitmap, 0, 0, surface.width, surface.height);
}

function encodeAs(surface: Surface, type: string): Promise<Blob> {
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

function releaseMemory(surface: Surface): void {
  if (!('toBlob' in surface)) return;
  surface.width = 0;
  surface.height = 0;
}
