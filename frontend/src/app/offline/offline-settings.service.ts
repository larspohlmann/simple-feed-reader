import { Injectable, Signal, computed, inject } from '@angular/core';
import { UserDeviceStorage } from '../core/preferences/user-device-storage';
import {
  DEFAULT_OFFLINE_AFTER,
  OFFLINE_AFTER_CHOICES,
  OfflineAfterChoice,
  toOfflineAfterMs,
} from './offline-after';

export type OfflineMode = 'automatic' | 'on' | 'off';
export const OFFLINE_MODES: readonly OfflineMode[] = ['automatic', 'on', 'off'];

export const IMAGE_CAP_CHOICES = ['0', '10', '25', '50', '100', '300', '1000'] as const;
export type ImageCapChoice = (typeof IMAGE_CAP_CHOICES)[number];

const MODE_NAME = 'offlineMode';
const IMAGE_CAP_NAME = 'offlineImageCap';
const OFFLINE_AFTER_NAME = 'offlineAfter';
const COMPRESSION_NAME = 'offlineImageCompression';
export const BYTES_PER_MEGABYTE = 1024 * 1024;

function pickChoice<Choice extends string>(
  stored: string | null,
  choices: readonly Choice[],
  fallback: Choice,
): Choice {
  return choices.find((choice) => choice === stored) ?? fallback;
}

/** How this device goes offline and how much it keeps; every value stays on the device. */
@Injectable({ providedIn: 'root' })
export class OfflineSettings {
  private readonly storage = inject(UserDeviceStorage);

  readonly mode: Signal<OfflineMode> = computed(() =>
    pickChoice(this.storage.read(MODE_NAME), OFFLINE_MODES, 'off'),
  );
  readonly imageCap: Signal<ImageCapChoice> = computed(() =>
    pickChoice(this.storage.read(IMAGE_CAP_NAME), IMAGE_CAP_CHOICES, '100'),
  );
  readonly imageCapBytes: Signal<number> = computed(
    () => Number(this.imageCap()) * BYTES_PER_MEGABYTE,
  );
  readonly offlineAfter: Signal<OfflineAfterChoice> = computed(() =>
    pickChoice(this.storage.read(OFFLINE_AFTER_NAME), OFFLINE_AFTER_CHOICES, DEFAULT_OFFLINE_AFTER),
  );
  readonly offlineAfterMs: Signal<number> = computed(() => toOfflineAfterMs(this.offlineAfter()));
  readonly compressImages: Signal<boolean> = computed(
    () => this.storage.read(COMPRESSION_NAME) !== 'off',
  );

  setMode(mode: OfflineMode): void {
    this.storage.write(MODE_NAME, mode);
  }

  setImageCap(choice: ImageCapChoice): void {
    this.storage.write(IMAGE_CAP_NAME, choice);
  }

  setOfflineAfter(choice: OfflineAfterChoice): void {
    this.storage.write(OFFLINE_AFTER_NAME, choice);
  }

  setCompressImages(on: boolean): void {
    this.storage.write(COMPRESSION_NAME, on ? 'on' : 'off');
  }
}
