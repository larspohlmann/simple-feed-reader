import { ElementRef, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { elementScrollHost } from '../../../../testing/scroll-testing';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { LanguageService } from '../../../core/i18n/language.service';
import { articleHost } from '../../../../testing/article-host-testing';
import { ReadingFocusApplier, type ReadingFocusConfig } from './reading-focus-applier';
import { ReadingFocusGate } from './reading-focus-gate.service';
import { ReadingScope, type TrailingPart } from './reading-scope.service';
import {
  MockResizeObserver,
  fireResizeOf,
  installMockResizeObserver,
} from '../../../../testing/resize-observer-testing';

jest.mock('./reading-focus-applier', () => ({
  ReadingFocusApplier: jest.fn().mockImplementation(() => ({
    refresh: jest.fn(),
    destroy: jest.fn(),
  })),
}));

const VIEWPORT = 800;

function partEndingAt(bottom: number, html = '<p>Text</p>'): HTMLElement {
  const part = articleHost(html);
  part.getBoundingClientRect = () => ({ top: 0, bottom }) as DOMRect;
  return part;
}

function partSpanning(top: number, bottom: number): HTMLElement {
  const part = articleHost('<p>Comment</p>');
  part.getBoundingClientRect = () => ({ top, bottom, height: bottom - top }) as DOMRect;
  return part;
}

function scrollerOfViewport(): ScrollHost {
  const scroller = document.createElement('div');
  Object.defineProperty(scroller, 'clientHeight', { configurable: true, value: VIEWPORT });
  scroller.getBoundingClientRect = () => ({ top: 0, bottom: VIEWPORT }) as DOMRect;
  return elementScrollHost(scroller);
}

const query = (element: HTMLElement | undefined) =>
  signal(element === undefined ? undefined : new ElementRef(element));

function connectScope(parts: {
  content: HTMLElement;
  linkCards?: HTMLElement;
  comments?: HTMLElement;
  commentsExpected?: TrailingPart['expectedHeight'];
}): ReadingScope {
  const scope = TestBed.inject(ReadingScope);
  scope.connect({
    scroller: signal(scrollerOfViewport()),
    content: query(parts.content),
    trailing: signal([
      { query: query(parts.linkCards), joinsFocus: false },
      { query: query(parts.comments), joinsFocus: true, expectedHeight: parts.commentsExpected },
    ]),
  });
  scope.observeResizes();
  TestBed.tick();
  scope.refresh();
  return scope;
}

function focusBlocks(): HTMLElement[] {
  const applier = jest.mocked(ReadingFocusApplier);
  const config = applier.mock.calls.at(-1)![0] as ReadingFocusConfig;
  return config.blocks();
}

describe('ReadingScope', () => {
  const active = signal(true);
  let pageLayer: PageLayer;

  beforeEach(() => {
    jest.mocked(ReadingFocusApplier).mockClear();
    active.set(true);
    installMockResizeObserver();
    pageLayer = new PageLayer(document.createElement('div'));
    TestBed.configureTestingModule({
      providers: [
        ReadingScope,
        { provide: PageLayer, useValue: pageLayer },
        { provide: ReadingFocusGate, useValue: { active } },
        { provide: LanguageService, useValue: { lang: signal('en') } },
      ],
    });
  });

  it('dims the body and the comments, never the link cards', () => {
    const content = partEndingAt(400, '<p>Body one</p><p>Body two</p>');
    const linkCards = partEndingAt(600, '<p>Card</p>');
    const comments = partEndingAt(900, '<p>Comment</p>');
    connectScope({ content, linkCards, comments });

    expect(focusBlocks().map((block) => block.textContent)).toEqual([
      'Body one',
      'Body two',
      'Comment',
    ]);
  });

  describe('while another article covers it (#2969)', () => {
    const showAt = (content: HTMLElement, bottom: number): void => {
      content.getBoundingClientRect = () =>
        ({ top: 0, bottom, width: 300, height: bottom }) as DOMRect;
    };
    const hide = (content: HTMLElement): void => {
      content.getBoundingClientRect = () => ({ top: 0, bottom: 0, width: 0, height: 0 }) as DOMRect;
    };

    it('keeps its last measurement once it is no longer displayed', () => {
      const content = partEndingAt(900);
      const scope = connectScope({ content });

      pageLayer.pinAt(0);
      hide(content);
      fireResizeOf(content);
      window.dispatchEvent(new Event('resize'));

      expect(scope.hasTail()).toBe(true);
      expect(scope.readingEnd()).toBe(900);
    });

    it('measures as it shows beneath the sliding article, since uncovering resizes nothing', () => {
      const content = partEndingAt(900);
      const scope = connectScope({ content });
      pageLayer.pinAt(0);
      hide(content);
      fireResizeOf(content);

      showAt(content, 500);
      fireResizeOf(content);
      pageLayer.unpin();

      expect(scope.hasTail()).toBe(false);
      expect(scope.readingEnd()).toBe(500);
    });
  });

  it('re-measures when the body, the link cards or the comments change size', () => {
    const content = partEndingAt(400);
    const linkCards = partEndingAt(600);
    const comments = partEndingAt(900);
    connectScope({ content, linkCards, comments });

    expect([...MockResizeObserver.instances.at(-1)!.targets]).toEqual([
      content,
      linkCards,
      comments,
    ]);
  });

  it('ends at the comments, below the link cards', () => {
    const scope = connectScope({
      content: partEndingAt(400),
      linkCards: partEndingAt(2400),
      comments: partEndingAt(600),
    });

    expect(scope.hasTail()).toBe(false);
  });

  it('ends at the link cards when the entry has no comments', () => {
    const scope = connectScope({ content: partEndingAt(400), linkCards: partEndingAt(2400) });

    expect(scope.hasTail()).toBe(true);
  });

  it('ends at the body when nothing follows it', () => {
    const scope = connectScope({ content: partEndingAt(2400) });

    expect(scope.hasTail()).toBe(true);
    expect(scope.readingEnd()).toBe(2400);
  });

  it('ends the progress rail at the end of the scope, past the body', () => {
    const scope = connectScope({ content: partEndingAt(400), comments: partEndingAt(2400) });

    expect(scope.hasTail()).toBe(true);
    expect(scope.readingEnd()).toBe(2400);
  });

  it('runs the progress rail on by what a part still expects to grow', () => {
    const content = partEndingAt(400);
    const expected = signal<number | null>(3000);
    const expectedHeight = jest.fn(() => expected());
    const comments = partSpanning(2000, 2400);
    const scope = connectScope({ content, comments, commentsExpected: expectedHeight });

    expect(scope.readingEnd()).toBe(5000);
    expect(expectedHeight).toHaveBeenCalledWith(comments, content);

    expected.set(null);

    expect(scope.readingEnd()).toBe(2400);
  });

  it('adds nothing for a part already as tall as it expects to be', () => {
    const scope = connectScope({
      content: partEndingAt(400),
      comments: partSpanning(400, 2400),
      commentsExpected: () => 1500,
    });

    expect(scope.readingEnd()).toBe(2400);
  });

  it('builds no reading-focus applier while reading focus is off', () => {
    active.set(false);
    connectScope({ content: partEndingAt(400) });

    expect(ReadingFocusApplier).not.toHaveBeenCalled();
  });
});
