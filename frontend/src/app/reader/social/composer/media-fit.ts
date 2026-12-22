import { Attachment } from './composer-attachments';
import { MediaLimitsDto, VideoLimitsDto } from './composer-dto';

const BYTES_PER_MEGABYTE = 1_000_000;
const MILLISECONDS_PER_MINUTE = 60_000;

/** A translation key with what its text fills in: why attached media does not fit. */
export interface MediaNotice {
  key: string;
  params?: Record<string, number>;
}

/** Rounded down, so a text naming a cap never promises too much. */
export function megabytesWithin(bytes: number): number {
  return Math.floor(bytes / BYTES_PER_MEGABYTE);
}

/** Why the attachments do not fit one network's limits; null when they do or none count. */
export function findMediaWarning(
  limits: MediaLimitsDto | null,
  items: readonly Attachment[],
): MediaNotice | null {
  const attached = items.filter((item) => item.status !== 'failed' && item.status !== 'refused');
  if (attached.length === 0) return null;
  const video = attached.find((item) => item.kind === 'video');
  const unfit =
    video === undefined
      ? findImageWarning(attached, limits)
      : findVideoWarning(video, limits?.video ?? null);
  return unfit ?? findAltWarning(attached, limits?.maxAltText ?? null);
}

function findImageWarning(
  attached: Attachment[],
  limits: MediaLimitsDto | null,
): MediaNotice | null {
  if (limits === null) return { key: 'social.composer.media.none' };
  if (attached.length > limits.maxAttachments) return { key: 'social.composer.media.tooMany' };
  const staged = attached.flatMap((item) => item.staged ?? []);
  if (staged.some((image) => !limits.mimeTypes.includes(image.mimeType))) {
    return { key: 'social.composer.media.type' };
  }
  if (!limits.takesAnimatedGif && staged.some((image) => image.animated)) {
    return { key: 'social.composer.media.animated' };
  }
  if (attached.some((item) => isAnimatedFileOverCap(item, limits.maxAnimatedBytes))) {
    return { key: 'social.composer.media.animatedTooLarge' };
  }
  return null;
}

function isAnimatedFileOverCap(item: Attachment, maxAnimatedBytes: number): boolean {
  return (
    item.staged?.animated === true &&
    item.source instanceof File &&
    item.source.size > maxAnimatedBytes
  );
}

function findVideoWarning(video: Attachment, limits: VideoLimitsDto | null): MediaNotice | null {
  if (limits === null) return { key: 'social.composer.media.videoNone' };
  if (video.staged !== null && !limits.mimeTypes.includes(video.staged.mimeType)) {
    return { key: 'social.composer.media.videoType' };
  }
  return (
    findSizeWarning(video, limits.maxBytes) ??
    findLengthWarning(video, limits.maxDurationMs) ??
    findPixelWarning(video, limits.maxPixels)
  );
}

function findSizeWarning({ source }: Attachment, maxBytes: number): MediaNotice | null {
  if (!(source instanceof File) || source.size <= maxBytes) return null;
  return {
    key: 'social.composer.media.videoTooLarge',
    params: { megabytes: megabytesWithin(maxBytes) },
  };
}

function findLengthWarning({ facts }: Attachment, maxMs: number | null): MediaNotice | null {
  const durationMs = facts?.durationMs ?? null;
  if (maxMs === null || durationMs === null || durationMs <= maxMs) return null;
  return {
    key: 'social.composer.media.videoTooLong',
    params: { minutes: Math.floor(maxMs / MILLISECONDS_PER_MINUTE) },
  };
}

function findPixelWarning({ facts }: Attachment, maxPixels: number | null): MediaNotice | null {
  const pixels = (facts?.width ?? 0) * (facts?.height ?? 0);
  if (maxPixels === null || pixels <= maxPixels) return null;
  return { key: 'social.composer.media.videoTooManyPixels' };
}

function findAltWarning(attached: Attachment[], maxAltText: number | null): MediaNotice | null {
  if (maxAltText === null || attached.every((item) => item.altText.length <= maxAltText)) {
    return null;
  }
  return { key: 'social.composer.media.altTooLong' };
}
