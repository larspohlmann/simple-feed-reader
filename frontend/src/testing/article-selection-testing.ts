import { ComponentFixture } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { ArticlePageComponent } from '../app/reader/article/article-page/article-page.component';
import {
  ArticleSelection,
  SELECTION_SETTLE_MS,
} from '../app/reader/article/selection-share/article-selection.service';
import { SelectedQuote } from '../app/reader/article/selection-share/selected-quote';

/** Selects `range` as the reader would and lets the selection settle; needs fake timers. */
export function selectRange(range: Range): void {
  document.getSelection()!.removeAllRanges();
  document.getSelection()!.addRange(range);
  document.dispatchEvent(new Event('selectionchange'));
  jest.advanceTimersByTime(SELECTION_SETTLE_MS);
}

export function selectContents(node: Node): void {
  const range = document.createRange();
  range.selectNodeContents(node);
  selectRange(range);
}

/** The quote the article page inside `fixture` offers. */
export function quoteOf(fixture: ComponentFixture<unknown>): SelectedQuote | null {
  return fixture.debugElement
    .query(By.directive(ArticlePageComponent))
    .injector.get(ArticleSelection)
    .quote();
}
