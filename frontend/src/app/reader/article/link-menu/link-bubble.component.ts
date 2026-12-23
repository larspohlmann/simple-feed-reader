import { hasModifierKey } from '@angular/cdk/keycodes';
import { CdkConnectedOverlay, ConnectedPosition } from '@angular/cdk/overlay';
import { DOCUMENT } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  effect,
  inject,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconButtonDirective } from '../../../shared/icon-button/icon-button.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { KeepSelectionDirective } from '../../../shared/keep-selection/keep-selection.directive';
import { MENU_VIEWPORT_MARGIN } from '../../../shared/menu-keys';
import { hostLabelOf } from '../../../shared/url-host';
import { originalHrefOf } from '../decorators/own-instance-body-links';
import { ArticleLinkMenu } from './article-link-menu.service';
import { PointedLink } from './bubble-lifetime';

const ABOVE_THE_LINE_END: ConnectedPosition[] = [
  { originX: 'end', originY: 'top', overlayX: 'center', overlayY: 'bottom', offsetY: -8 },
  { originX: 'end', originY: 'bottom', overlayX: 'center', overlayY: 'top', offsetY: 8 },
];

/** "Open in reader" beside the link a mouse or the keyboard is on. */
@Component({
  selector: 'app-link-bubble',
  imports: [
    TranslocoPipe,
    CdkConnectedOverlay,
    IconButtonDirective,
    IconComponent,
    KeepSelectionDirective,
  ],
  templateUrl: './link-bubble.component.html',
  styleUrl: './link-bubble.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class LinkBubbleComponent {
  protected readonly menu = inject(ArticleLinkMenu);
  private readonly document = inject(DOCUMENT);
  private readonly button = viewChild<ElementRef<HTMLButtonElement>>('button');
  protected readonly positions = ABOVE_THE_LINE_END;
  protected readonly viewportMargin = MENU_VIEWPORT_MARGIN;

  constructor() {
    effect((onCleanup) => {
      if (this.menu.bubble.pointed() === null) return;
      // Capturing, so that a key meant for the bubble closes no menu and no overlay as well.
      const onKeydown = (event: KeyboardEvent): void => this.onKeydown(event);
      this.document.addEventListener('keydown', onKeydown, { capture: true });
      onCleanup(() => this.document.removeEventListener('keydown', onKeydown, { capture: true }));
    });
  }

  protected linkedHost({ link }: PointedLink): string {
    return hostLabelOf(originalHrefOf(link));
  }

  protected open({ link }: PointedLink): void {
    this.menu.bubble.dismiss();
    this.menu.openInReader(originalHrefOf(link));
  }

  protected onFocusOut(bubble: HTMLElement): void {
    if (!bubble.matches(':hover')) this.menu.bubble.leave();
  }

  private onKeydown(event: KeyboardEvent): void {
    const pointed = this.menu.bubble.pointed();
    if (pointed === null || hasModifierKey(event, 'ctrlKey', 'metaKey')) return;
    if (event.key === 'Escape') this.closeOnEscape(event, pointed.link);
    if (event.key === 'Tab') this.moveOnTab(event, pointed.link);
  }

  /** An Escape pressed elsewhere is meant for something else as well. */
  private closeOnEscape(event: KeyboardEvent, link: HTMLAnchorElement): void {
    this.menu.bubble.dismiss();
    if (event.target === link || event.target === this.button()?.nativeElement) consume(event);
  }

  private moveOnTab(event: KeyboardEvent, link: HTMLAnchorElement): void {
    const button = this.button()?.nativeElement;
    if (event.target === button) {
      this.menu.bubble.dismiss();
      consume(event);
    } else if (event.target === link && !event.shiftKey) {
      button?.focus();
      consume(event);
    }
  }
}

function consume(event: KeyboardEvent): void {
  event.preventDefault();
  event.stopPropagation();
}
