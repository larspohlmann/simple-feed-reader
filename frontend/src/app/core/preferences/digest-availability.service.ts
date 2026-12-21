import { Injectable, Signal, computed, inject } from '@angular/core';
import { AuthService } from '../auth/auth.service';

export type DigestAvailability = 'mailDisabled' | 'unverified' | 'ready';

@Injectable({ providedIn: 'root' })
export class DigestAvailabilityService {
  private readonly auth = inject(AuthService);

  readonly state: Signal<DigestAvailability> = computed(() => {
    const currentUser = this.auth.user();
    if (!currentUser?.mail.enabled) return 'mailDisabled';
    if (!currentUser.emailVerified) return 'unverified';
    return 'ready';
  });
}
