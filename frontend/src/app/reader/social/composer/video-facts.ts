export interface VideoFacts {
  width: number | null;
  height: number | null;
  durationMs: number | null;
  preview: string | null;
}

const NO_FACTS: VideoFacts = { width: null, height: null, durationMs: null, preview: null };
const PREVIEW_WIDTH = 200;
const FRAME_AT_SECONDS = 0.1;
const GIVE_UP_AFTER_MS = 5000;

export function readVideoFacts(file: File): Promise<VideoFacts> {
  return new Promise((resolve) => {
    const video = document.createElement('video');
    const address = URL.createObjectURL(file);
    let facts = NO_FACTS;
    const settle = (): void => {
      clearTimeout(givingUp);
      video.removeAttribute('src');
      video.load();
      URL.revokeObjectURL(address);
      resolve(facts);
    };
    const givingUp = setTimeout(settle, GIVE_UP_AFTER_MS);
    video.onloadedmetadata = () => {
      facts = readMetadata(video);
    };
    // Sought before `loadeddata`, WebKit fires `seeked` while the frame still draws black.
    video.onloadeddata = () => {
      video.currentTime = FRAME_AT_SECONDS;
    };
    video.onseeked = () => {
      facts = { ...facts, preview: drawFrame(video) };
      settle();
    };
    video.onerror = settle;
    // iOS Safari loads no frame without these.
    video.muted = true;
    video.playsInline = true;
    video.preload = 'auto';
    video.src = address;
  });
}

function readMetadata({ videoWidth, videoHeight, duration }: HTMLVideoElement): VideoFacts {
  const hasSize = videoWidth > 0 && videoHeight > 0;
  return {
    width: hasSize ? videoWidth : null,
    height: hasSize ? videoHeight : null,
    durationMs: Number.isFinite(duration) ? Math.round(duration * 1000) : null,
    preview: null,
  };
}

function drawFrame(video: HTMLVideoElement): string | null {
  if (video.videoWidth === 0 || video.videoHeight === 0) return null;
  const canvas = document.createElement('canvas');
  canvas.width = Math.min(PREVIEW_WIDTH, video.videoWidth);
  canvas.height = Math.max(1, Math.round((video.videoHeight * canvas.width) / video.videoWidth));
  try {
    const context = canvas.getContext('2d');
    if (context === null) return null;
    context.drawImage(video, 0, 0, canvas.width, canvas.height);
    return canvas.toDataURL('image/jpeg');
  } catch {
    return null;
  }
}
