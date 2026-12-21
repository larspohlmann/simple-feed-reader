import { Directive, ElementRef, NgZone, computed, effect, inject } from '@angular/core';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { ArticleLinkMenu } from './article-link-menu.service';
import { LinkHold } from './link-hold';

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
      if (!this.enabled()) return;
      const hold = this.zone.runOutsideAngular(
        () => new LinkHold(this.element, (link) => this.zone.run(() => this.menu?.openSheet(link))),
      );
      onCleanup(() => hold.release());
    });
  }
}
