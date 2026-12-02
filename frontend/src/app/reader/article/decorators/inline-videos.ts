/** iOS Safari plays a video fullscreen unless it carries `playsinline`, which
 *  a body's markup rarely does, so every video gets it here. */
export function playVideosInline(host: HTMLElement): void {
  for (const video of Array.from(host.querySelectorAll('video'))) {
    video.playsInline = true;
  }
}
