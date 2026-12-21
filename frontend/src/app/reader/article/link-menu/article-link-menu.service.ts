import { DestroyRef, Injectable, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { TranslocoService } from '@jsverse/transloco';
import { finalize } from 'rxjs';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { injectOffline } from '../../../offline/connectivity.service';
import { ActionSheetAction } from '../../../shared/action-sheet/action-sheet.component';
import { ActionSheet } from '../../../shared/action-sheet/action-sheet.service';
import { openExternal } from '../../../shared/open-external';
import { CopyConfirmation } from '../../../shared/toast/copy-confirmation.service';
import { ToastService } from '../../../shared/toast/toast.service';
import { hostOf } from '../../../shared/url-host';
import { UrlOpener } from '../../shell/url-opener.service';
import { SHARE_GLYPH } from '../share/share-targets';

/** What an article page offers for the links in its text and comments, once the user has asked for it. */
@Injectable()
export class ArticleLinkMenu {
  private readonly sheet = inject(ActionSheet);
  private readonly opener = inject(UrlOpener);
  private readonly copies = inject(CopyConfirmation);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);
  private readonly offline = injectOffline();
  private readonly destroyRef = inject(DestroyRef);
  private readonly openingState = signal(false);

  readonly enabled = inject(PreferencesService).articleLinkMenu;
  readonly opening = this.openingState.asReadonly();

  openSheet(link: HTMLAnchorElement): void {
    const url = link.href;
    this.sheet
      .open({ title: hostOf(new URL(url)), actions: this.sheetActions() })
      .subscribe((choice) => this.choose(choice, url));
  }

  openInReader(url: string): void {
    if (this.opening()) return;
    this.openingState.set(true);
    this.opener
      .openFromArticle(url)
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.openingState.set(false)),
      )
      .subscribe();
  }

  private sheetActions(): ActionSheetAction[] {
    return [
      ...(this.offline()
        ? []
        : [this.sheetAction('reader', 'reader.openInReader', 'chrome_reader_mode')]),
      this.sheetAction('original', 'reader.openOriginal', 'open_in_new'),
      this.sheetAction('copy', 'reader.share.copyLink', 'link'),
      ...(typeof navigator.share === 'function'
        ? [this.sheetAction('share', 'reader.share.button', SHARE_GLYPH)]
        : []),
    ];
  }

  private sheetAction(id: string, labelKey: string, symbol: string): ActionSheetAction {
    return { id, label: this.i18n.translate(labelKey), symbol };
  }

  /** Runs inside the sheet's answer, so Safari still sees the tap that share needs. */
  private choose(choice: string | undefined, url: string): void {
    if (choice === 'reader') this.openInReader(url);
    if (choice === 'original') openExternal(url);
    if (choice === 'copy') this.copy(url);
    if (choice === 'share') this.shareThroughSystem(url);
  }

  private copy(url: string): void {
    this.copies.copy(url, { copied: 'reader.share.copied', failed: 'reader.share.copyFailed' });
  }

  private shareThroughSystem(url: string): void {
    navigator.share({ url }).catch((error: unknown) => {
      if (error instanceof DOMException && error.name === 'AbortError') return;
      this.toast.show({ message: this.i18n.translate('reader.share.failed') });
    });
  }
}
