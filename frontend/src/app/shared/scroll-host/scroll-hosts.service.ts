import { DOCUMENT } from '@angular/common';
import { ElementRef, Injectable, NgZone, Signal, computed, inject } from '@angular/core';
import { ElementScrollHost, ScrollHost } from './scroll-host';
import { PageScrollHost } from './page-scroll-host';
import { PageLayer } from './page-layer';

@Injectable({ providedIn: 'root' })
export class ScrollHosts {
  private readonly zone = inject(NgZone);
  private readonly document = inject(DOCUMENT);
  private readonly outsideZone = <T>(run: () => T): T => this.zone.runOutsideAngular(run);
  private readonly pageWriteListeners = new Set<(top: number) => void>();
  private readonly announcePageWrite = (top: number): void =>
    this.pageWriteListeners.forEach((listener) => listener(top));

  forElement(element: HTMLElement): ScrollHost {
    return new ElementScrollHost(element, this.outsideZone);
  }

  forPage(content: HTMLElement, layer: PageLayer | null = null): ScrollHost {
    return new PageScrollHost(
      content,
      {
        view: this.document.defaultView ?? window,
        outsideZone: this.outsideZone,
        announceWrite: this.announcePageWrite,
      },
      layer,
    );
  }

  /** Hears every offset the app writes to the page, through any page host; returns its removal. */
  observePageWrites(listener: (top: number) => void): () => void {
    this.pageWriteListeners.add(listener);
    return () => this.pageWriteListeners.delete(listener);
  }
}

/** The page as the scroller of a list's `rows`, in the page layer around the caller; undefined while there are none. */
export function injectPageScrollHost(
  rows: Signal<ElementRef<HTMLElement> | undefined>,
): Signal<ScrollHost | undefined> {
  const scrollHosts = inject(ScrollHosts);
  const pageLayer = inject(PageLayer, { optional: true });
  return computed(() => {
    const content = rows()?.nativeElement;
    return content ? scrollHosts.forPage(content, pageLayer) : undefined;
  });
}
