import { Injectable, computed, inject } from '@angular/core';
import { AuthService } from '../auth/auth.service';
import { DigestService } from './digest.service';

export type DigestAvailability = 'mailDisabled' | 'unverified' | 'ready';

@Injectable({ providedIn: 'root' })
export class DigestAvailabilityService {
  private readonly auth = inject(AuthService);
  private readonly digest = inject(DigestService);

  readonly state = computed<DigestAvailability>(() => {
    const currentUser = this.auth.user();
    if (!currentUser?.mail.enabled) return 'mailDisabled';
    if (!currentUser.emailVerified) return 'unverified';
    return 'ready';
  });

  readonly digestOn = computed(
    () => (this.auth.user()?.mail.enabled ?? false) && this.digest.enabled(),
  );
}
