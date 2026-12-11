import { DestroyRef, Injectable, inject, signal } from '@angular/core';
import { AccountIdentity } from '../auth/account-identity';

export function userDeviceKey(userId: number, name: string): string {
  return `sfr.user.${userId}.${name}`;
}

/** Cycle-free access for a service `UserDeviceStorage` cannot serve: it reaches `AuthService`. */
export function readDeviceValue(key: string | null): string | null {
  return key === null ? null : localStorage.getItem(key);
}

export function writeDeviceValue(key: string, value: string | null): void {
  if (value === null) localStorage.removeItem(key);
  else localStorage.setItem(key, value);
}

/** Per-account values that stay on this device: `sfr.user.<id>.<name>` in localStorage. */
@Injectable({ providedIn: 'root' })
export class UserDeviceStorage {
  private readonly identity = inject(AccountIdentity);
  private readonly revision = signal(0);

  constructor() {
    const followOtherTabs = (event: StorageEvent): void => {
      if (this.isOwnChange(event.key)) this.revision.update((count) => count + 1);
    };
    window.addEventListener('storage', followOtherTabs);
    inject(DestroyRef).onDestroy(() => window.removeEventListener('storage', followOtherTabs));
  }

  read(name: string): string | null {
    this.revision();
    return readDeviceValue(this.keyFor(name));
  }

  write(name: string, value: string | null): void {
    const key = this.keyFor(name);
    if (key === null) return;
    writeDeviceValue(key, value);
    this.revision.update((count) => count + 1);
  }

  forgetCurrentUser(): void {
    const prefix = this.keyFor('');
    if (prefix === null) return;
    for (let index = localStorage.length - 1; index >= 0; index--) {
      const key = localStorage.key(index);
      if (key?.startsWith(prefix)) localStorage.removeItem(key);
    }
    this.revision.update((count) => count + 1);
  }

  private isOwnChange(key: string | null): boolean {
    if (key === null) return true;
    const prefix = this.keyFor('');
    return prefix !== null && key.startsWith(prefix);
  }

  private keyFor(name: string): string | null {
    const userId = this.identity.userId();
    return userId === null ? null : userDeviceKey(userId, name);
  }
}
