import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  signal,
  viewChild,
} from '@angular/core';
import { CdkTrapFocus } from '@angular/cdk/a11y';
import { CdkConnectedOverlay, CdkOverlayOrigin, ConnectedPosition } from '@angular/cdk/overlay';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import {
  ACTION_SHEET_DIVIDER,
  ActionSheetAction,
  ActionSheetItem,
} from '../../../shared/action-sheet/action-sheet.component';
import { ActionSheet } from '../../../shared/action-sheet/action-sheet.service';
import { clippedAtWord } from '../../../shared/clipped-at-word';
import { IconComponent, IconSize } from '../../../shared/icon/icon.component';
import { IconButtonDirective } from '../../../shared/icon-button/icon-button.directive';
import { KeepSelectionDirective } from '../../../shared/keep-selection/keep-selection.directive';
import { ListActionDirective } from '../../../shared/list-action/list-action.directive';
import { MenuCheckboxComponent } from '../../../shared/menu-checkbox/menu-checkbox.component';
import { NetworkLogoComponent } from '../../../shared/network-logo/network-logo.component';
import { openExternal } from '../../../shared/open-external';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../../shared/toast/toast.service';
import { MENU_VIEWPORT_MARGIN, TOOLBAR_MENU_POSITIONS, stepMenu } from '../../../shared/menu-keys';
import { SharingService } from '../../../core/preferences/sharing.service';
import { SocialNetworkName } from '../../../core/social-network';
import { LayoutService } from '../../layout.service';
import { ArticlePostActions } from '../post-actions/article-post-actions.service';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { SelectedQuote } from '../selection-share/selected-quote';
import { PostNetworks } from '../../social/post-networks.service';
import {
  ShareContent,
  SharedPage,
  clipboardText,
  linkContent,
  pageAtQuote,
  quoteContent,
  sharedLink,
  sharedPage,
} from './share-content';
import { ShareItem, ShareMenuMode, TargetItem, shareMenuItems } from './share-menu';
import { ShareTargetLogoComponent } from './share-target-logo/share-target-logo.component';
import { SHARE_RECORDER } from './share-recorder';
import { SHARE_GLYPH, shareLogoUrl, shareUrl } from './share-targets';
import { NeedsServerDirective } from '../../../offline/needs-server.directive';

/** Where the trigger sits: in the article toolbar, as a disc in the article's corner, or among a selection's actions. */
export type ShareButtonAppearance = 'toolbar' | 'corner' | 'compact';

const POSITIONS: Record<ShareButtonAppearance, ConnectedPosition[]> = {
  toolbar: TOOLBAR_MENU_POSITIONS,
  corner: [
    { originX: 'start', originY: 'top', overlayX: 'start', overlayY: 'bottom', offsetY: -6 },
  ],
  compact: [
    { originX: 'center', originY: 'bottom', overlayX: 'center', overlayY: 'top', offsetY: 6 },
    { originX: 'center', originY: 'top', overlayX: 'center', overlayY: 'bottom', offsetY: -6 },
  ],
};

const SHEET_SNIPPET_LENGTH = 60;

@Component({
  selector: 'app-share-button',
  imports: [
    TranslocoPipe,
    IconComponent,
    IconButtonDirective,
    KeepSelectionDirective,
    ListActionDirective,
    ShareTargetLogoComponent,
    NetworkLogoComponent,
    MenuCheckboxComponent,
    CdkConnectedOverlay,
    CdkOverlayOrigin,
    CdkTrapFocus,
    NeedsServerDirective,
  ],
  templateUrl: './share-button.component.html',
  styleUrl: './share-button.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ShareButtonComponent {
  readonly url = input.required<string>();
  readonly title = input('');
  readonly appearance = input<ShareButtonAppearance>('toolbar');
  /** Unset, the live selection is shared; a host that remembers the quote passes it, or null for none. */
  readonly offeredQuote = input<SelectedQuote | null | undefined>(undefined);

  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);
  private readonly screen = inject(LayoutService);
  private readonly sheet = inject(ActionSheet);
  private readonly postActions = inject(ArticlePostActions);
  private readonly selection = inject(ArticleSelection, { optional: true });
  private readonly networks = inject(PostNetworks).connected;
  private readonly sharing = inject(SharingService);
  private readonly recorder = inject(SHARE_RECORDER, { optional: true });

  protected readonly glyph = SHARE_GLYPH;
  protected readonly viewportMargin = MENU_VIEWPORT_MARGIN;
  protected readonly positions = computed(() => POSITIONS[this.appearance()]);
  protected readonly step = stepMenu;
  protected readonly compactIconSize = computed((): IconSize =>
    this.screen.isCoarse() ? 'md' : 'sm',
  );
  protected readonly open = signal(false);
  protected readonly origin = viewChild.required(CdkOverlayOrigin);
  private readonly overlay = viewChild.required(CdkConnectedOverlay);
  /** Caught when the menu opens: the press that opens it may collapse the selection it shares. */
  protected readonly quote = signal<SelectedQuote | null>(null);
  protected readonly linksToQuote = signal(false);
  /** A keyboard click has no pointer position, so `detail` is 0; only then is the first item meant to look focused. */
  private opensByKeyboard = false;
  private readonly mode = computed((): ShareMenuMode => {
    if (this.quote() !== null) return 'quote';
    return this.selection === null ? 'link' : 'hinted';
  });
  protected readonly items = computed(() =>
    shareMenuItems(this.networks(), this.mode(), this.sharing.hidden()),
  );
  private readonly itemsById = computed(() => new Map(this.items().map((item) => [item.id, item])));

  constructor() {
    effect(() => {
      this.url();
      this.open.set(false);
    });
  }

  protected press(event: MouseEvent): void {
    this.opensByKeyboard = event.detail === 0;
    this.quote.set(this.selectedQuote());
    this.linksToQuote.set(false);
    if (this.screen.isCoarse()) this.openSheetOverReleasedSelection();
    else this.open.update((open) => !open);
  }

  /** Runs inside the click, so Safari still sees the gesture that share and clipboard need. */
  protected choose(item: TargetItem): void {
    this.open.set(false);
    const content = this.contentFor(item);
    const target = item.target;
    if (target.kind === 'system') this.shareThroughSystem(content);
    if (target.kind === 'copy') this.copy(content);
    if (target.kind === 'link') this.visit(shareUrl(target.url, content));
    if (target.social) this.recorder?.record();
  }

  protected post(network: SocialNetworkName): void {
    this.open.set(false);
    this.postActions
      .postLink(network, sharedLink(this.pageFor(this.quote()), this.quote()))
      .subscribe(() => this.recorder?.record());
  }

  /** Scrolling to the focus would park the first item under the sticky quote snippet. */
  protected focusEntry(): void {
    const overlay = this.overlay().overlayRef.overlayElement;
    const menu = overlay.querySelector<HTMLElement>('[role="menu"]');
    const entry = this.opensByKeyboard
      ? menu?.querySelector<HTMLElement>('[role="menuitem"]')
      : menu;
    entry?.focus({ preventScroll: true });
  }

  protected closed(): void {
    this.open.set(false);
    (this.origin().elementRef.nativeElement as HTMLElement).focus();
  }

  private selectedQuote(): SelectedQuote | null {
    const offered = this.offeredQuote();
    if (offered !== undefined) return offered;
    return this.selection?.quote() ?? null;
  }

  private page(): SharedPage {
    return sharedPage(this.url(), this.title());
  }

  private contentFor(item: TargetItem): ShareContent {
    const quote = this.quote();
    return quote === null || item.linkOnly
      ? linkContent(this.page())
      : quoteContent(this.pageFor(quote), quote);
  }

  private pageFor(quote: SelectedQuote | null): SharedPage {
    return quote !== null && this.linksToQuote() ? pageAtQuote(this.page(), quote) : this.page();
  }

  private openSheetOverReleasedSelection(): void {
    this.openSheet();
    if (this.quote() !== null) this.selection?.releasePageSelection();
  }

  /** Not bound to this component's life: the sheet outlives a trigger in the phone bar, and `closed` completes. */
  private openSheet(): void {
    this.sheet
      .open({
        title: this.sheetTitle(),
        actions: [
          ...this.quoteLinkSheetItems(),
          ...this.items().map((item) => this.sheetItem(item)),
        ],
      })
      .subscribe((choice) => this.chooseById(choice));
  }

  private sheetTitle(): string {
    const quote = this.quote();
    return quote === null
      ? this.i18n.translate('reader.share.button')
      : `“${clippedAtWord(quote.text, SHEET_SNIPPET_LENGTH)}”`;
  }

  private quoteLinkSheetItems(): ActionSheetItem[] {
    if (this.quote()?.anchorable !== true) return [];
    const check = {
      id: 'link-to-quote',
      label: this.i18n.translate('reader.share.linkToQuote'),
      checked: this.linksToQuote.asReadonly(),
      toggle: () => this.linksToQuote.update((links) => !links),
    };
    return [check, ACTION_SHEET_DIVIDER];
  }

  private sheetItem(item: ShareItem): ActionSheetItem {
    switch (item.kind) {
      case 'divider':
        return ACTION_SHEET_DIVIDER;
      case 'hint':
        return { note: this.i18n.translate('reader.share.quoteHint') };
      case 'post':
        return {
          id: item.id,
          label: this.i18n.translate(item.labelKey),
          hint: this.i18n.translate(item.hint.key, item.hint.params),
          logo: {
            url: shareLogoUrl(`${item.network}.svg`),
            color: `var(--brand-${item.network})`,
          },
        };
      case 'target':
        return this.targetSheetItem(item);
    }
  }

  private targetSheetItem({ id, target, linkOnly }: TargetItem): ActionSheetAction {
    return {
      id,
      label: target.labelKey ? this.i18n.translate(target.labelKey) : (target.label ?? ''),
      symbol: target.icon ? undefined : (target.symbol ?? this.glyph),
      logo: target.icon ? { url: shareLogoUrl(target.icon), color: target.color } : undefined,
      ...(linkOnly ? { hint: this.i18n.translate('reader.share.linkOnly') } : {}),
    };
  }

  private chooseById(choice: string | undefined): void {
    const item = choice === undefined ? undefined : this.itemsById().get(choice);
    if (item?.kind === 'post') this.post(item.network);
    if (item?.kind === 'target') this.choose(item);
  }

  private shareThroughSystem(content: ShareContent): void {
    const text = content.quote === null ? {} : { text: content.quote };
    navigator.share({ title: content.title, url: content.url, ...text }).catch((error: unknown) => {
      if (error instanceof DOMException && error.name === 'AbortError') return;
      this.notify('reader.share.failed');
    });
  }

  private copy(content: ShareContent): void {
    const copied = content.quote === null ? 'reader.share.copied' : 'reader.share.quoteCopied';
    (navigator.clipboard?.writeText(clipboardText(content)) ?? Promise.reject()).then(
      () => this.notify(copied, CONFIRMATION_DURATION_MS),
      () => this.notify('reader.share.copyFailed'),
    );
  }

  /** mailto: hands off to another program; a new tab for it would stay blank. */
  private visit(address: string): void {
    if (/^https?:/i.test(address)) openExternal(address);
    else window.location.assign(address);
  }

  private notify(key: string, durationMs?: number): void {
    this.toast.show({ message: this.i18n.translate(key), durationMs });
  }
}
