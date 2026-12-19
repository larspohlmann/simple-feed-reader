import { Dialog } from '@angular/cdk/dialog';
import { Injectable, computed, effect, inject, signal, untracked } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { AuthService } from '../../core/auth/auth.service';
import { ToastService } from '../../shared/toast/toast.service';
import { injectQueryParameters } from '../query/inject-query-parameters';
import { injectReplaceQueryParameters } from '../query/inject-replace-query-parameters';
import {
  ShareChoiceDialogComponent,
  ShareChoiceDialogData,
} from '../share-target/share-choice-dialog.component';
import { SHARE_URL_PARAMETER } from '../share-target/share-address';
import { SharedFields, findSharedUrl } from '../share-target/shared-url';

export type ShareChoice = 'open' | 'subscribe';

/** Asks what to do with a page sent as `?share_url=`, `?share_text=` or `?share_title=`. */
@Injectable()
export class ShareRequest {
  private readonly auth = inject(AuthService);
  private readonly dialog = inject(Dialog);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);

  private readonly queryParameters = injectQueryParameters();
  private readonly replaceAddress = injectReplaceQueryParameters();
  private readonly signedIn = computed(() => this.auth.user() !== null);
  private readonly asking = signal(false);
  private readonly sharedFields = computed<SharedFields>(
    () => ({
      url: this.queryParameters().get(SHARE_URL_PARAMETER),
      text: this.queryParameters().get('share_text'),
      title: this.queryParameters().get('share_title'),
    }),
    {
      equal: (left, right) =>
        left.url === right.url && left.text === right.text && left.title === right.title,
    },
  );

  readonly pending = computed(() => !isEmpty(this.sharedFields()) || this.asking());

  constructor() {
    effect(() => {
      const fields = this.sharedFields();
      if (isEmpty(fields) || !this.signedIn()) return;
      untracked(() => this.receive(fields));
    });
  }

  dropShare(): void {
    this.replaceAddress({ share_title: null, share_text: null, [SHARE_URL_PARAMETER]: null });
  }

  private receive(fields: SharedFields): void {
    this.dropShare();
    const url = findSharedUrl(fields);
    if (url === null) {
      this.toast.show({ message: this.i18n.translate('dialog.share.noAddress') });
      return;
    }
    this.asking.set(true);
    this.dialog
      .open<ShareChoice, ShareChoiceDialogData>(ShareChoiceDialogComponent, {
        panelClass: 'app-dialog',
        data: { url },
      })
      .closed.subscribe((choice) => {
        this.asking.set(false);
        if (choice !== undefined) this.replaceAddress({ [choice]: url });
      });
  }
}

function isEmpty({ url, text, title }: SharedFields): boolean {
  return url === null && text === null && title === null;
}
