import { Clipboard } from '@angular/cdk/clipboard';
import { Injectable, inject } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { CONFIRMATION_DURATION_MS, ToastService } from './toast.service';

/** Translation keys for the toast that follows a copy. */
export interface CopyMessages {
  readonly copied: string;
  readonly failed: string;
}

@Injectable({ providedIn: 'root' })
export class CopyConfirmation {
  private readonly clipboard = inject(Clipboard);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);

  copy(text: string, messages: CopyMessages): void {
    const key = this.clipboard.copy(text) ? messages.copied : messages.failed;
    this.toast.show({ message: this.i18n.translate(key), durationMs: CONFIRMATION_DURATION_MS });
  }
}
