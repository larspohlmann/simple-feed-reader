import { RateLimitWait } from './rate-limited';

export interface DownloadPass extends RateLimitWait {
  isStillWanted(entryId: number): boolean;
}
