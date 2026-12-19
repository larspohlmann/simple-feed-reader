import { Injectable, effect, inject } from '@angular/core';
import { PageTitleService } from '../../core/i18n/page-title.service';
import { ArticleLayers } from './article-layers.service';
import { ReaderRouteState } from './reader-route-state.service';
import { entryDisplayTitle } from '../entry/entry-text';
import { onScreen } from './list-cover';
import { ListHeading } from './list-heading.service';
import { OpenLinkTitle } from './open-link-title';

/** Names the tab after the open link's page, else the open article, else the product while a page
 *  loads, else the list on screen (#2329, #3079).
 *  The reader route carries no title of its own, so this is the only writer
 *  while the reader is on screen. Injected for its effect. */
@Injectable()
export class ReaderTabTitle {
  private readonly pageTitle = inject(PageTitleService);
  private readonly heading = onScreen(inject(ListHeading), (list) => list.heading);
  private readonly openEntry = inject(ReaderRouteState).openEntry;
  private readonly linkTitle = inject(OpenLinkTitle).title;
  private readonly articleLayers = inject(ArticleLayers).layers;

  constructor() {
    effect(() => {
      const linkTitle = this.linkTitle();
      if (linkTitle !== '') {
        this.pageTitle.useText(linkTitle);
        return;
      }
      const entry = this.openEntry();
      if (entry !== null) {
        this.pageTitle.useText(entryDisplayTitle(entry));
        return;
      }
      if (this.articleLayers().length > 0) {
        this.pageTitle.reset();
        return;
      }
      const heading = this.heading();
      this.pageTitle.useText(heading.tabTitle(), heading.titleCount().value);
    });
  }
}
