import { InjectionToken } from '@angular/core';
import { findHiddenPlaybackHost, hiddenPlaybackHost } from './hidden-frame';

export function canShowPlaybackVideo(): boolean {
  if (typeof CSS === 'undefined') return false;
  return CSS.supports('position-anchor', '--a') && CSS.supports('width', 'anchor-size(width)');
}

export function showPlaybackVideo(shown: boolean): void {
  const host = shown ? hiddenPlaybackHost() : findHiddenPlaybackHost();
  host?.classList.toggle('shown', shown);
}

export const PLAYBACK_VIDEO_SUPPORTED = new InjectionToken<boolean>('PLAYBACK_VIDEO_SUPPORTED', {
  providedIn: 'root',
  factory: canShowPlaybackVideo,
});
