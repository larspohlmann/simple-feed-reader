import { DOCUMENT } from '@angular/common';
import {
  DestroyRef,
  ElementRef,
  Injectable,
  NgZone,
  Signal,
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
import { searchTermFor } from './selection-search';
import { selectionText, wordsOf } from './selection-text';

export const QUOTE_MIN_WORDS = 3;
/** A drag in progress is no quote yet; the same rest delays the hide, so a tap that collapses it still lands. */
export const SELECTION_SETTLE_MS = 150;

interface LiveSelection {
  quote: SelectedQuote | null;
  searchTerm: string | null;
  range: Range;
}

/**
 * The reader's selection inside the article body, as a quote to share. `remembered` outlives a collapse — a tap on a
 * phone collapses the selection before the share it starts — until another selection or another article ends it.
 */
@Injectable()
export class ArticleSelection {
  private readonly document = inject(DOCUMENT);
  private readonly destroyRef = inject(DestroyRef);
  private readonly zone = inject(NgZone);
  private readonly live = signal<LiveSelection | null>(null, { equal: sameSelection });
  private readonly keptQuote = signal<SelectedQuote | null>(null);
  private readonly keptSearchTerm = signal<string | null>(null);
  private readonly page = inject(ARTICLE_PAGE_SOURCE);
  private readonly covered = injectCovered();
  private readonly shown = computed(() => (this.covered() ? null : this.live()));
  private body: Signal<ElementRef<HTMLElement> | undefined> | null = null;

  readonly quote = computed(() => this.shown()?.quote ?? null);
  readonly searchTerm = computed(() => this.shown()?.searchTerm ?? null);
  readonly remembered = this.keptQuote.asReadonly();
  readonly rememberedSearchTerm = this.keptSearchTerm.asReadonly();
  readonly range = computed(() => this.shown()?.range ?? null);

  constructor() {
    effect(() => {
      this.page.key();
      untracked(() => this.forget());
    });
  }

  connect(body: Signal<ElementRef<HTMLElement> | undefined>): void {
    this.body = body;
    this.zone.runOutsideAngular(() =>
      fromEvent(this.document, 'selectionchange')
        .pipe(debounceTime(SELECTION_SETTLE_MS), takeUntilDestroyed(this.destroyRef))
        .subscribe(() => this.read()),
    );
  }

  /** On a phone the native selection callout floats over whatever the quote opens; collapsing drops it. */
  releasePageSelection(): void {
    this.document.getSelection()?.removeAllRanges();
  }

  private read(): void {
    const range = this.rangeInBody();
    const { text, singleBlock } = range ? selectionText(range) : { text: '', singleBlock: false };
    const quote = range && this.quoteIn(text, singleBlock);
    const searchTerm = range && searchTermFor(text);
    this.live.set(
      range && (quote || searchTerm) ? { quote, searchTerm, range: range.cloneRange() } : null,
    );
    if (range !== null) {
      this.keptQuote.set(quote);
      this.keptSearchTerm.set(searchTerm);
    }
  }

  private rangeInBody(): Range | null {
    const selection = this.document.getSelection();
    if (selection === null || selection.isCollapsed || selection.rangeCount === 0) return null;
    const range = selection.getRangeAt(0);
    return this.inBody(range) ? range : null;
  }

  private inBody(range: Range): boolean {
    const body = this.body?.()?.nativeElement;
    return body !== undefined && body.contains(range.commonAncestorContainer);
  }

  private quoteIn(text: string, singleBlock: boolean): SelectedQuote | null {
    const words = wordsOf(text).length;
    if (words < QUOTE_MIN_WORDS) return null;
    return { text, words, anchorable: singleBlock && !this.page.socialPost() };
  }

  private forget(): void {
    this.live.set(null);
    this.keptQuote.set(null);
    this.keptSearchTerm.set(null);
  }
}

function sameSelection(left: LiveSelection | null, right: LiveSelection | null): boolean {
  if (left === null || right === null) return left === right;
  return (
    sameQuote(left.quote, right.quote) &&
    left.searchTerm === right.searchTerm &&
    left.range.compareBoundaryPoints(Range.START_TO_START, right.range) === 0 &&
    left.range.compareBoundaryPoints(Range.END_TO_END, right.range) === 0
  );
}

function sameQuote(left: SelectedQuote | null, right: SelectedQuote | null): boolean {
  if (left === null || right === null) return left === right;
  return left.text === right.text && left.anchorable === right.anchorable;
}
