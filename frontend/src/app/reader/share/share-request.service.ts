import { Dialog } from '@angular/cdk/dialog';
import { Injectable, computed, effect, inject, untracked } from '@angular/core';
import { ActivatedRoute, Params, Router } from '@angular/router';
import { TranslocoService } from '@jsverse/transloco';
import { AuthService } from '../../core/auth/auth.service';
import { ToastService } from '../../shared/toast/toast.service';
import { injectQueryParameters } from '../query/inject-query-parameters';
import { ShareChoiceDialogComponent, ShareChoiceDialogData } from './share-choice-dialog.component';
import { SharedFields, findSharedUrl } from './shared-url';

export type ShareChoice = 'open' | 'subscribe';

/** Asks what to do with a page an Android share sends as `?share_url=`, `?share_text=` or `?share_title=`. */
@Injectable()
export class ShareRequest {
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly auth = inject(AuthService);
  private readonly dialog = inject(Dialog);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);

  private readonly queryParameters = injectQueryParameters();
  private readonly signedIn = computed(() => this.auth.user() !== null);
  private readonly sharedFields = computed<SharedFields>(
    () => ({
      url: this.queryParameters().get('share_url'),
      text: this.queryParameters().get('share_text'),
      title: this.queryParameters().get('share_title'),
    }),
    {
      equal: (left, right) =>
        left.url === right.url && left.text === right.text && left.title === right.title,
    },
  );

  constructor() {
    effect(() => {
      const fields = this.sharedFields();
      if (isEmpty(fields) || !this.signedIn()) return;
      untracked(() => this.receive(fields));
    });
  }

  private receive(fields: SharedFields): void {
    this.replaceAddress({ share_title: null, share_text: null, share_url: null });
    const url = findSharedUrl(fields);
    if (url === null) {
      this.toast.show({ message: this.i18n.translate('dialog.share.noAddress') });
      return;
    }
    this.dialog
      .open<ShareChoice, ShareChoiceDialogData>(ShareChoiceDialogComponent, {
        panelClass: 'app-dialog',
        data: { url },
      })
      .closed.subscribe((choice) => {
        if (choice !== undefined) this.replaceAddress({ [choice]: url });
      });
  }

  private replaceAddress(queryParams: Params): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams,
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  }
}

function isEmpty({ url, text, title }: SharedFields): boolean {
  return url === null && text === null && title === null;
}
