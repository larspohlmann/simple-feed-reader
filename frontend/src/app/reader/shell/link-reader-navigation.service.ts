import { Injectable, inject, signal } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { LinkCardDto, signedUrlOf } from '../link-card/link-card';
import { linkParam } from '../query/link-param';

/** Opens a link card's page in the reader. */
export abstract class LinkReaderNavigation {
  /** A comment's card is in no store, so its title and image are known only from the click. */
  abstract openedCard(url: string): LinkCardDto | null;
  abstract layer(card: LinkCardDto): void;
  abstract openAlone(card: LinkCardDto): void;
  abstract close(): void;
}

@Injectable()
export class RoutedLinkReaderNavigation extends LinkReaderNavigation {
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly openedCards = signal<ReadonlyMap<string, LinkCardDto>>(new Map());

  openedCard(url: string): LinkCardDto | null {
    return this.openedCards().get(url) ?? null;
  }

  layer(card: LinkCardDto): void {
    this.remember(card);
    this.navigate({ link: linkParam(signedUrlOf(card)) });
  }

  openAlone(card: LinkCardDto): void {
    this.remember(card);
    this.navigate({ link: linkParam(signedUrlOf(card)), entry: null });
  }

  close(): void {
    this.navigate({ link: null });
  }

  private remember(card: LinkCardDto): void {
    this.openedCards.update((cards) => new Map(cards).set(card.url, card));
  }

  private navigate(queryParams: Record<string, string | null>): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams,
      queryParamsHandling: 'merge',
    });
  }
}

export const provideLinkNavigation = () => ({
  provide: LinkReaderNavigation,
  useClass: RoutedLinkReaderNavigation,
});
