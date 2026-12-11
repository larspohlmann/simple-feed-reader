export const OFFLINE_AFTER_CHOICES = ['15', '60', '300'] as const;
export type OfflineAfterChoice = (typeof OFFLINE_AFTER_CHOICES)[number];
export const DEFAULT_OFFLINE_AFTER: OfflineAfterChoice = '60';

const MILLISECONDS_PER_SECOND = 1000;

export function toOfflineAfterMs(choice: OfflineAfterChoice): number {
  return Number(choice) * MILLISECONDS_PER_SECOND;
}
