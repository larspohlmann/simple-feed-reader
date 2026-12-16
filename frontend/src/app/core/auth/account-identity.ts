import { Injectable, computed, inject } from '@angular/core';
import { AuthService } from './auth.service';
import { TokenStore } from './token.store';
import { userIdClaim } from './user-id-claim';

/** The signed-in account's id: from the token's claim at once, or from `/api/me`
 *  for a token issued before the claim existed (#1143). */
@Injectable({ providedIn: 'root' })
export class AccountIdentity {
  private readonly tokens = inject(TokenStore);
  private readonly auth = inject(AuthService);

  readonly userId = computed(
    () => userIdClaim(this.tokens.token()) ?? this.auth.user()?.id ?? null,
  );

  /** Whether `userId` is final: known, or unknowable because the account failed to load. */
  readonly settled = computed(() => this.userId() !== null || this.auth.accountLoadFailed());
}
