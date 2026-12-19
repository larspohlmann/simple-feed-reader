import { DOCUMENT } from '@angular/common';
import {
  DestroyRef,
  Injectable,
  NgZone,
  computed,
  effect,
  inject,
  signal,
  untracked,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { injectCovered } from '../../../shared/scroll-host/page-layer';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { debounceTime, fromEvent } from 'rxjs';
import { SelectedQuote } from './selected-quote';
import { SelectionOffer } from './selection-offer';
import { SelectionRegionKind } from './selection-region-kind';
import { SEARCH_MAX_WORDS, parseSelectionSearch } from './selection-search';
import { readSearchText, selectionText, wordsOf } from './selection-text';

export const QUOTE_MIN_WORDS = 3;
/** A drag in progress is no quote yet; the same rest delays the hide, so a tap that collapses it still lands. */
export const SELECTION_SETTLE_MS = 150;

interface LiveSelection {
  offer: SelectionOffer;
  range: Range;
}

interface RegionSelection {
  range: Range;
  kind: SelectionRegionKind;
}

/**
 * The reader's selection inside one of the article page's regions, as a quote to share. `remembered` outlives a
 * collapse — a tap on a phone collapses the selection before the share it starts — until another selection or another
 * article ends it.
 */
@Injectable()
export class ArticleSelection {
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);
  private readonly zone = inject(NgZone);
  private readonly live = signal<LiveSelection | null>(null, { equal: sameSelection });
  private readonly keptOffer = signal<SelectionOffer | null>(null);
  private readonly page = inject(ARTICLE_PAGE_SOURCE);
  private readonly covered = injectCovered();
  private readonly shown = computed(() => (this.covered() ? null : this.live()));
  private readonly regions = new Map<HTMLElement, SelectionRegionKind>();

  readonly offer = computed(() => this.shown()?.offer ?? null);
  readonly rememberedOffer = this.keptOffer.asReadonly();
  readonly quote = computed(() => this.offer()?.quote ?? null);
  readonly remembered = computed(() => this.keptOffer()?.quote ?? null);
  readonly range = computed(() => this.shown()?.range ?? null);

  constructor() {
    effect(() => {
      this.page.key();
      untracked(() => this.forget());
    });
  }

  connect(): void {
    this.zone.runOutsideAngular(() =>
      fromEvent(this.document, 'selectionchange')
        .pipe(debounceTime(SELECTION_SETTLE_MS), takeUntilDestroyed(this.destroyRef))
        .subscribe(() => this.read()),
    );
  }

  addRegion(element: HTMLElement, kind: SelectionRegionKind): void {
    this.regions.set(element, kind);
  }

  removeRegion(element: HTMLElement): void {
    this.regions.delete(element);
  }

  /** On a phone the native selection callout floats over whatever the quote opens; collapsing drops it. */
  releasePageSelection(): void {
    this.document.getSelection()?.removeAllRanges();
  }

  private read(): void {
    const selected = this.selectionInRegion();
    if (selected === null) {
      this.live.set(null);
      return;
    }
    const offer = this.offerIn(selected);
    this.live.set(offer && { offer, range: selected.range.cloneRange() });
    this.keptOffer.set(offer);
  }

  private offerIn({ range, kind }: RegionSelection): SelectionOffer | null {
    const { text, singleBlock } = selectionText(range);
    const words = wordsOf(text).length;
    const quote = this.quoteIn(text, words, singleBlock && kind === 'page');
    const search = words <= SEARCH_MAX_WORDS ? parseSelectionSearch(readSearchText(range)) : null;
    return quote || search ? { quote, search } : null;
  }

  private selectionInRegion(): RegionSelection | null {
    const selection = this.document.getSelection();
    if (selection === null || selection.isCollapsed || selection.rangeCount === 0) return null;
    const range = selection.getRangeAt(0);
    const kind = this.findRegionKind(range.commonAncestorContainer);
    return kind === null ? null : { range, kind };
  }

  private findRegionKind(node: Node): SelectionRegionKind | null {
    for (const [element, kind] of this.regions) {
      if (element.contains(node)) return kind;
    }
    return null;
  }

  private quoteIn(text: string, words: number, anchorable: boolean): SelectedQuote | null {
    if (words < QUOTE_MIN_WORDS) return null;
    return { text, words, anchorable: anchorable && !this.page.socialPost() };
  }

  private forget(): void {
    this.live.set(null);
    this.keptOffer.set(null);
  }
}

function sameSelection(left: LiveSelection | null, right: LiveSelection | null): boolean {
  if (left === null || right === null) return left === right;
  return (
    sameQuote(left.offer.quote, right.offer.quote) &&
    left.offer.search?.query === right.offer.search?.query &&
    left.range.compareBoundaryPoints(Range.START_TO_START, right.range) === 0 &&
    left.range.compareBoundaryPoints(Range.END_TO_END, right.range) === 0
  );
}

function sameQuote(left: SelectedQuote | null, right: SelectedQuote | null): boolean {
  if (left === null || right === null) return left === right;
  return left.text === right.text && left.anchorable === right.anchorable;
}
