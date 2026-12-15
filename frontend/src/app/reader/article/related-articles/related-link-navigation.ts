import { Injectable, inject } from '@angular/core';
import { LinkCardDto } from '../../link-card/link-card';
import { LinkReaderNavigation } from '../../shell/link-reader-navigation.service';
import { RelatedTrail } from './related-trail';

/** The shell's link reader navigation, with a card opened from a related card remembered for back. */
@Injectable()
export class RelatedLinkNavigation extends LinkReaderNavigation {
  private readonly trail = inject(RelatedTrail);
  private readonly shellNavigation = inject(LinkReaderNavigation, { skipSelf: true });

  openedCard(url: string): LinkCardDto | null {
    return this.shellNavigation.openedCard(url);
  }

  layer(card: LinkCardDto): void {
    this.trail.record();
    this.shellNavigation.layer(card);
  }

  openAlone(card: LinkCardDto): void {
    this.trail.record();
    this.shellNavigation.openAlone(card);
  }

  close(): void {
    this.shellNavigation.close();
  }
}
