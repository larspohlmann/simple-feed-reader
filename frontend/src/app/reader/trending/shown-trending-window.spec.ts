import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ListContext } from '../state/list-context';
import { Selection } from '../query/query';
import { injectShownTrendingWindow } from './shown-trending-window';

function shownWindow(selection: Selection | null) {
  TestBed.configureTestingModule({
    providers: selection
      ? [{ provide: ListContext, useValue: { selection: signal(selection) } }]
      : [],
  });
  return TestBed.runInInjectionContext(injectShownTrendingWindow)();
}

describe('the Trending window on screen', () => {
  it("is the Trending list's window", () => {
    expect(shownWindow({ kind: 'trending', window: 'week' })).toBe('week');
  });

  it('is none on another list', () => {
    expect(shownWindow({ kind: 'all', unread: false })).toBeNull();
  });

  it('is none where no list is', () => {
    expect(shownWindow(null)).toBeNull();
  });
});
