import { DestroyRef, Injectable, computed, effect, inject, signal, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { TranslocoService } from '@jsverse/transloco';
import { Subscription, finalize } from 'rxjs';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { injectOffline } from '../../../offline/connectivity.service';
import { ActionSheetAction } from '../../../shared/action-sheet/action-sheet.component';
import { ActionSheet } from '../../../shared/action-sheet/action-sheet.service';
import { openExternal } from '../../../shared/open-external';
import { CopyConfirmation } from '../../../shared/toast/copy-confirmation.service';
import { ToastService } from '../../../shared/toast/toast.service';
import { injectCovered } from '../../../shared/scroll-host/page-layer';
import { hostOf } from '../../../shared/url-host';
import { UrlOpener } from '../../shell/url-opener.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { originalHrefOf } from '../decorators/own-instance-body-links';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { SHARE_GLYPH } from '../share/share-targets';
import { BubbleLifetime } from './bubble-lifetime';
import { leadsToReadablePage } from './inline-link';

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
  private readonly page = inject(ARTICLE_PAGE_SOURCE);
  private readonly covered = injectCovered();
  private readonly selection = inject(ArticleSelection);
  private readonly selecting = computed(() => this.selection.offer() !== null);
  private readonly openingState = signal(false);
  private request = Subscription.EMPTY;

  readonly enabled = inject(PreferencesService).articleLinkMenu;
  readonly opening = this.openingState.asReadonly();
  private readonly bubble = new BubbleLifetime(
    computed(() => this.enabled() && !this.offline() && !this.covered() && !this.selecting()),
  );
  /** The link the "Open in reader" bubble stands beside. */
  readonly pointed = this.bubble.pointed;

  constructor() {
    effect(() => {
      this.page.key();
      untracked(() => {
        this.request.unsubscribe();
        this.dismiss();
      });
    });
  }

  point(link: HTMLAnchorElement, lineIndex: number): void {
    if (leadsToReadablePage(link)) this.bubble.point({ link, lineIndex });
  }

  leave(): void {
    this.bubble.leave();
  }

  stay(): void {
    this.bubble.stay();
  }

  holdFocus(button: HTMLElement): void {
    this.bubble.holdFocus(button);
  }

  dismiss(): void {
    this.bubble.dismiss();
  }

  openSheet(link: HTMLAnchorElement): void {
    this.sheet
      .open({ title: hostOf(new URL(originalHrefOf(link))), actions: this.sheetActions(link) })
      .subscribe((choice) => this.choose(choice, link));
  }

  openInReader(url: string): void {
    if (this.opening()) return;
    this.openingState.set(true);
    this.request = this.opener
      .openFromArticle(url)
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() => this.openingState.set(false)),
      )
      .subscribe();
  }

  private sheetActions(link: HTMLAnchorElement): ActionSheetAction[] {
    return [
      ...(!this.offline() && leadsToReadablePage(link)
        ? [this.sheetAction('reader', 'reader.openInReader', 'chrome_reader_mode')]
        : []),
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
  private choose(choice: string | undefined, link: HTMLAnchorElement): void {
    const url = originalHrefOf(link);
    if (choice === 'reader') this.openInReader(url);
    if (choice === 'original') openExternal(link.href);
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
