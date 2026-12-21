import { Directive, ElementRef, NgZone, computed, effect, inject } from '@angular/core';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { ArticleLinkMenu } from './article-link-menu.service';
import { LinkHold } from './link-hold';
import { LinkPointer } from './link-pointer';

/** Text whose links the article page's link menu serves; outside an article page it does nothing. */
@Directive({
  selector: '[appLinkRegion]',
  host: {
    '[class.link-region]': 'enabled()',
    '[class.selecting]': 'selecting()',
  },
})
export class LinkRegionDirective {
  private readonly element = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly zone = inject(NgZone);
  private readonly menu = inject(ArticleLinkMenu, { optional: true });
  private readonly selection = inject(ArticleSelection, { optional: true });

  protected readonly enabled = computed(() => this.menu?.enabled() ?? false);
  protected readonly selecting = computed(
    () => this.enabled() && (this.selection?.offer() ?? null) !== null,
  );

  constructor() {
    effect((onCleanup) => {
      const menu = this.menu;
      if (menu === null || !menu.enabled()) return;
      const followers = this.zone.runOutsideAngular(() => [
        new LinkHold(this.element, (link) => this.zone.run(() => menu.openSheet(link))),
        new LinkPointer(this.element, menu),
      ]);
      onCleanup(() => followers.forEach((follower) => follower.release()));
    });
  }
}
