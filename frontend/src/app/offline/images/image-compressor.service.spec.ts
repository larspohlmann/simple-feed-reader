import { TestBed } from '@angular/core/testing';
import {
  COMPRESSED_MAX_EDGE,
  COMPRESSED_QUALITY,
  ImageBytes,
  ImageCompressor,
  NoCanvasContextError,
} from './image-compressor.service';

type BlobPlan = (type: string, quality: number) => Blob;

interface Fake {
  calls: string[];
  encodes: { type: string; quality: number }[];
  canvas: { width: number; height: number };
  bitmapClosed: boolean;
  decodeOptions: unknown[];
  noContext: boolean;
}

const global = globalThis as Record<string, unknown>;
const original = (bytes: number, type = 'image/png'): ImageBytes => ({
  bytes: new ArrayBuffer(bytes),
  type,
});
const fromText = (text: string): ImageBytes => ({
  bytes: new TextEncoder().encode(text.padEnd(100, '\0')).buffer,
  type: 'image/webp',
});
const vp8xHeader = (flags: string): string => `RIFF\0\0\0\0WEBPVP8X\n\0\0\0${flags}`;
const pngOf = (chunks: string[]): ImageBytes => ({
  bytes: new TextEncoder().encode(`\x89PNG\r\n\x1a\n${chunks.join('\0\0\0\0')}`.padEnd(200, '\0'))
    .buffer,
  type: 'image/png',
});
const blobOf = (type: string, size: number): Blob => {
  const blob = new Blob([new ArrayBuffer(size)], { type });
  blob.arrayBuffer = () => Promise.resolve(new ArrayBuffer(size));
  return blob;
};

function installFakes(
  size: { width: number; height: number },
  plan: BlobPlan,
  decodes = true,
): Fake {
  const fake: Fake = {
    calls: [],
    encodes: [],
    canvas: { width: 0, height: 0 },
    bitmapClosed: false,
    decodeOptions: [],
    noContext: false,
  };
  global['createImageBitmap'] = jest.fn((_blob: Blob, options: unknown) => {
    fake.calls.push('decode');
    fake.decodeOptions.push(options);
    return decodes
      ? Promise.resolve({
          ...size,
          close: () => {
            fake.bitmapClosed = true;
          },
        })
      : Promise.reject(new Error('undecodable'));
  });
  const context = {
    set fillStyle(value: string) {
      fake.calls.push(`fillStyle:${value}`);
    },
    fillRect: () => fake.calls.push('fillRect'),
    drawImage: () => fake.calls.push('drawImage'),
  };
  global['OffscreenCanvas'] = class {
    constructor(width: number, height: number) {
      fake.canvas = { width, height };
    }
    getContext(): unknown {
      return fake.noContext ? null : context;
    }
    convertToBlob(options: { type: string; quality: number }): Promise<Blob> {
      fake.encodes.push(options);
      return Promise.resolve(plan(options.type, options.quality));
    }
  };
  return fake;
}

describe('ImageCompressor', () => {
  let compressor: ImageCompressor;

  beforeEach(() => {
    compressor = TestBed.inject(ImageCompressor);
  });

  afterEach(() => {
    delete global['createImageBitmap'];
    delete global['OffscreenCanvas'];
    jest.restoreAllMocks();
  });

  it.each(['image/gif', 'image/svg+xml', 'image/apng'])('keeps a %s as it is', async (type) => {
    const fake = installFakes({ width: 10, height: 10 }, () => blobOf('image/webp', 1));

    expect(await compressor.compress(original(100, type))).toBeNull();
    expect(fake.calls).toEqual([]);
  });

  it('scales the longer edge down to 800 px', async () => {
    const fake = installFakes({ width: 1600, height: 1200 }, () => blobOf('image/webp', 1));

    await compressor.compress(original(100));

    expect(COMPRESSED_MAX_EDGE).toBe(800);
    expect(fake.canvas).toEqual({ width: 800, height: 600 });
  });

  it('never upscales', async () => {
    const fake = installFakes({ width: 400, height: 300 }, () => blobOf('image/webp', 1));

    await compressor.compress(original(100));

    expect(fake.canvas).toEqual({ width: 400, height: 300 });
  });

  it.each([
    ['an animation flag', fromText(vp8xHeader('\u0002'))],
    ['an ANIM chunk', fromText(`${vp8xHeader('\0')}\0\0\0\0\0\0ANIM`)],
  ])('keeps an animated WebP with %s as it is', async (_marker, image) => {
    const fake = installFakes({ width: 10, height: 10 }, () => blobOf('image/webp', 1));

    expect(await compressor.compress(image)).toBeNull();
    expect(fake.calls).toEqual([]);
  });

  it('keeps a PNG with an acTL chunk before its first IDAT as it is', async () => {
    const fake = installFakes({ width: 10, height: 10 }, () => blobOf('image/webp', 1));

    expect(await compressor.compress(pngOf(['IHDR', 'acTL', 'IDAT']))).toBeNull();
    expect(fake.calls).toEqual([]);
  });

  it('compresses a still PNG, whatever follows its first IDAT', async () => {
    installFakes({ width: 10, height: 10 }, () => blobOf('image/webp', 1));

    expect(await compressor.compress(pngOf(['IHDR', 'IDAT', 'acTL']))).not.toBeNull();
  });

  it('compresses a still WebP', async () => {
    installFakes({ width: 10, height: 10 }, () => blobOf('image/webp', 1));

    expect(await compressor.compress(fromText(vp8xHeader('\u0010')))).not.toBeNull();
  });

  it('decodes the image upright, as its EXIF orientation says', async () => {
    const fake = installFakes({ width: 40, height: 30 }, () => blobOf('image/webp', 1));

    await compressor.compress(original(100));

    expect(fake.decodeOptions).toEqual([{ imageOrientation: 'from-image' }]);
  });

  it('keeps the transparency of a WebP copy', async () => {
    const fake = installFakes({ width: 40, height: 30 }, () => blobOf('image/webp', 1));

    await compressor.compress(original(100));

    expect(fake.calls).toEqual(['decode', 'drawImage']);
    expect(fake.bitmapClosed).toBe(true);
  });

  it('repaints on white when WebP falls back to JPEG', async () => {
    const fake = installFakes({ width: 40, height: 30 }, (type) =>
      blobOf(type === 'image/webp' ? 'image/png' : type, 10),
    );

    await compressor.compress(original(100));

    expect(fake.calls).toEqual(['decode', 'drawImage', 'fillStyle:#fff', 'fillRect', 'drawImage']);
  });

  it('encodes JPEG straight away once the browser answered WebP with PNG', async () => {
    const fake = installFakes({ width: 40, height: 30 }, (type) =>
      blobOf(type === 'image/webp' ? 'image/png' : type, 10),
    );
    await compressor.compress(original(100));
    fake.calls = [];
    fake.encodes = [];

    const result = await compressor.compress(original(100));

    expect(fake.encodes).toEqual([{ type: 'image/jpeg', quality: 0.5 }]);
    expect(fake.calls).toEqual(['decode', 'fillStyle:#fff', 'fillRect', 'drawImage']);
    expect(result?.type).toBe('image/jpeg');
  });

  it('encodes WebP alone once the browser answered WebP with WebP', async () => {
    const fake = installFakes({ width: 40, height: 30 }, (type) => blobOf(type, 10));
    await compressor.compress(original(100));
    fake.encodes = [];

    await compressor.compress(original(100));

    expect(fake.encodes).toEqual([{ type: 'image/webp', quality: 0.5 }]);
  });

  it('fails with a typed error when the canvas gives no 2D context', async () => {
    const fake = installFakes({ width: 40, height: 30 }, (type) => blobOf(type, 10));
    fake.noContext = true;

    await expect(compressor.compress(original(100))).rejects.toBeInstanceOf(NoCanvasContextError);
    expect(fake.bitmapClosed).toBe(true);
  });

  it('encodes WebP when the browser does', async () => {
    const fake = installFakes({ width: 40, height: 30 }, (type) => blobOf(type, 10));

    const result = await compressor.compress(original(100));

    expect(COMPRESSED_QUALITY).toBe(0.5);
    expect(fake.encodes).toEqual([{ type: 'image/webp', quality: 0.5 }]);
    expect(result?.type).toBe('image/webp');
    expect(result?.bytes.byteLength).toBe(10);
  });

  it('falls back to JPEG when WebP comes back as PNG', async () => {
    const fake = installFakes({ width: 40, height: 30 }, (type) =>
      blobOf(type === 'image/webp' ? 'image/png' : type, 10),
    );

    const result = await compressor.compress(original(100));

    expect(fake.encodes).toEqual([
      { type: 'image/webp', quality: 0.5 },
      { type: 'image/jpeg', quality: 0.5 },
    ]);
    expect(result?.type).toBe('image/jpeg');
  });

  it('keeps the original when the copy is not smaller', async () => {
    installFakes({ width: 40, height: 30 }, (type) => blobOf(type, 100));

    expect(await compressor.compress(original(100))).toBeNull();
  });

  it('keeps the original when the bytes do not decode', async () => {
    installFakes({ width: 40, height: 30 }, (type) => blobOf(type, 10), false);

    expect(await compressor.compress(original(100))).toBeNull();
  });

  it('uses a canvas element without OffscreenCanvas', async () => {
    const fake = installFakes({ width: 40, height: 30 }, (type) => blobOf(type, 10));
    delete global['OffscreenCanvas'];
    const element = {
      width: 0,
      height: 0,
      getContext: () => ({
        set fillStyle(value: string) {
          fake.calls.push(`fillStyle:${value}`);
        },
        fillRect: () => fake.calls.push('fillRect'),
        drawImage: () => fake.calls.push('drawImage'),
      }),
      toBlob: (done: (blob: Blob | null) => void, type: string, quality: number) => {
        fake.canvas = { width: element.width, height: element.height };
        fake.encodes.push({ type, quality });
        done(blobOf(type, 10));
      },
    };
    jest.spyOn(document, 'createElement').mockReturnValue(element as unknown as HTMLElement);

    const result = await compressor.compress(original(100));

    expect(fake.canvas).toEqual({ width: 40, height: 30 });
    expect(element).toMatchObject({ width: 0, height: 0 });
    expect(fake.encodes).toEqual([{ type: 'image/webp', quality: 0.5 }]);
    expect(result?.type).toBe('image/webp');
  });
});
