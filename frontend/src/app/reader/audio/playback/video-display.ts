import { InjectionToken } from '@angular/core';
import { findHiddenPlaybackHost, hiddenPlaybackHost } from './hidden-frame';

export function canShowPlaybackVideo(): boolean {
  if (typeof CSS === 'undefined') return false;
  return CSS.supports('position-anchor', '--a') && CSS.supports('width', 'anchor-size(width)');
}

export function showPlaybackVideo(): void {
  hiddenPlaybackHost().classList.add('shown');
}

export function hidePlaybackVideo(): void {
  findHiddenPlaybackHost()?.classList.remove('shown');
}

export const PLAYBACK_VIDEO_SUPPORTED = new InjectionToken<boolean>('PLAYBACK_VIDEO_SUPPORTED', {
  providedIn: 'root',
  factory: canShowPlaybackVideo,
});
