import { ElementRef, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { StubArticlePageSource } from '../../../../testing/article-page-source-testing';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { ListScrollMemory } from '../../scroll/list-scroll-memory';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { ArticleScrollRestore } from './article-scroll-restore.service';

describe('ArticleScrollRestore', () => {
  let host: HTMLElement;
  let saveArticle: jest.Mock;
  let restore: ArticleScrollRestore;

  beforeEach(() => {
    host = document.createElement('div');
    saveArticle = jest.fn();
    const page = new StubArticlePageSource();
    page.key.set('entry:7');
    TestBed.configureTestingModule({
      providers: [
        ArticleScrollRestore,
        { provide: ElementRef, useValue: new ElementRef(host) },
        { provide: ListScrollMemory, useValue: { readArticle: () => 400, saveArticle } },
        { provide: ARTICLE_PAGE_SOURCE, useValue: page },
      ],
    });
    restore = TestBed.inject(ArticleScrollRestore);
    TestBed.tick();
  });

  it('keeps the remembered position while a restore is pending', () => {
    restore.remember(0);
    expect(saveArticle).not.toHaveBeenCalled();
  });

  it.each(['wheel', 'touchstart'])('hands scrolling back to the user on %s', (type) => {
    host.dispatchEvent(new Event(type));
    restore.remember(120);
    expect(saveArticle).toHaveBeenCalledWith('entry:7', 120);
  });
});

describe('ArticleScrollRestore releasing the seat', () => {
  it.each(['wheel', 'touchstart'])('releases the connected layer on %s (#3139)', (type) => {
    const host = document.createElement('div');
    const page = new StubArticlePageSource();
    page.key.set('entry:7');
    TestBed.configureTestingModule({
      providers: [
        ArticleScrollRestore,
        { provide: ElementRef, useValue: new ElementRef(host) },
        { provide: ListScrollMemory, useValue: { readArticle: () => 400, saveArticle: jest.fn() } },
        { provide: ARTICLE_PAGE_SOURCE, useValue: page },
      ],
    });
    const restore = TestBed.inject(ArticleScrollRestore);
    const releaseSeat = jest.fn();
    restore.connect(signal({ scroller: signal(undefined), seatAt: jest.fn(), releaseSeat }));
    TestBed.tick();

    host.dispatchEvent(new Event(type));

    expect(releaseSeat).toHaveBeenCalledTimes(1);
  });
});

describe('ArticleScrollRestore when a page opens again', () => {
  it('returns a reopened page to the spot it was left at', () => {
    const savedTops = new Map<string, number>();
    const page = new StubArticlePageSource();
    page.key.set('entry:12');
    TestBed.configureTestingModule({
      providers: [
        ArticleScrollRestore,
        { provide: ElementRef, useValue: new ElementRef(document.createElement('div')) },
        {
          provide: ListScrollMemory,
          useValue: {
            readArticle: (key: string) => savedTops.get(key) ?? 0,
            saveArticle: (key: string, top: number) => savedTops.set(key, top),
          },
        },
        { provide: ARTICLE_PAGE_SOURCE, useValue: page },
      ],
    });
    const restore = TestBed.inject(ArticleScrollRestore);
    const scroller = { scrollTop: 0, scrollHeight: 2000 } as ScrollHost;
    const seatAt = jest.fn((top: number) => {
      scroller.scrollTop = top;
    });
    restore.connect(signal({ scroller: signal(scroller), seatAt, releaseSeat: jest.fn() }));
    TestBed.tick();
    restore.remember(640);
    page.key.set('entry:99');
    TestBed.tick();

    page.key.set('entry:12');
    TestBed.tick();
    restore.reseat();

    expect(seatAt).toHaveBeenCalledWith(640);
    expect(scroller.scrollTop).toBe(640);
  });
});
