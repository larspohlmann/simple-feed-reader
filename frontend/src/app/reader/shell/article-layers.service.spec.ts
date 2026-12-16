import { TestBed } from '@angular/core/testing';
import { WritableSignal, signal } from '@angular/core';
import { Subject } from 'rxjs';
import { ToastService } from '../../shared/toast/toast.service';
import { A_READER_TOKEN, aLinkCard, anEntry } from '../../../testing/entry-testing';
import { TokenStore } from '../../core/auth/token.store';
import { RelatedTrail, TrailStop } from '../article/related-articles/related-trail';
import { EntryDto } from '../models';
import { SignedUrl, linkParam } from '../query/link-param';
import { ListContext } from '../state/list-context';
import { ArticleLayer, ArticleLayers } from './article-layers.service';
import { EntryStateActions } from './entry-state-actions.service';
import { ListCover } from './list-cover';
import { ReaderRouteState, UnavailableEntry } from './reader-route-state.service';

const FIRST = anEntry({ id: 1, title: 'A' });
const SECOND = anEntry({ id: 2, title: 'B' });
const THIRD = anEntry({ id: 3, title: 'C' });
const LINK: SignedUrl = { url: 'https://news.test/story', token: A_READER_TOKEN };

const at = (entry: EntryDto, link: SignedUrl | null = null): TrailStop => ({
  entry: `${entry.id}-${entry.title}`,
  link: link && linkParam(link),
});
const linkAlone = (link: SignedUrl): TrailStop => ({ entry: null, link: linkParam(link) });
const CLOSED: TrailStop = { entry: null, link: null };

describe('ArticleLayers', () => {
  let chain: WritableSignal<readonly TrailStop[]>;
  let loaded: WritableSignal<readonly EntryDto[]>;
  const findLinkCard = jest.fn();
  const stepBackFrom = jest.fn<boolean, [number]>();
  const closeLinkAt = jest.fn();
  const closeEntry = jest.fn();
  const stepBack = jest.fn();
  const showProblem = jest.fn();
  let unavailable: Subject<UnavailableEntry>;
  let layers: ArticleLayers;

  beforeEach(() => {
    localStorage.clear();
    findLinkCard.mockReset().mockReturnValue(null);
    stepBackFrom.mockReset().mockImplementation((depth) => depth > 0);
    closeLinkAt.mockReset();
    closeEntry.mockReset();
    stepBack.mockReset();
    showProblem.mockReset();
    unavailable = new Subject();
    chain = signal<readonly TrailStop[]>([CLOSED]);
    loaded = signal<readonly EntryDto[]>([FIRST, SECOND, THIRD]);
    const entries = { entry: (id: number) => loaded().find((entry) => entry.id === id) ?? null };
    TestBed.configureTestingModule({
      providers: [
        ArticleLayers,
        {
          provide: RelatedTrail,
          useValue: { chain, depth: () => chain().length - 1, stepBack, stepBackFrom, closeLinkAt },
        },
        { provide: ReaderRouteState, useValue: { findLinkCard, entryUnavailable$: unavailable } },
        { provide: ToastService, useValue: { showProblem } },
        { provide: EntryStateActions, useValue: { closeEntry } },
        { provide: ListContext, useValue: { entries } },
        { provide: ListCover, useValue: { list: signal(null) } },
      ],
    });
    layers = TestBed.inject(ArticleLayers);
  });

  const keys = () => layers.layers().map((layer) => layer.key);
  const entryOf = (layer: ArticleLayer) => (layer.kind === 'entry' ? layer.entry : null);

  it('has no layer while nothing is open', () => {
    expect(layers.layers()).toEqual([]);
  });

  it('gives a stop its entry layer, then its link layer', () => {
    const card = aLinkCard();
    findLinkCard.mockReturnValue(card);
    chain.set([at(FIRST, LINK)]);

    expect(layers.layers()).toEqual([
      { kind: 'entry', depth: 0, key: '0', returnsTo: 'list', entry: FIRST },
      {
        kind: 'link',
        depth: 0,
        key: '1',
        returnsTo: 'article',
        target: LINK,
        card,
      },
    ]);
    expect(findLinkCard).toHaveBeenCalledWith(LINK, FIRST);
  });

  it('gives a stop whose entry has not loaded no entry layer', () => {
    loaded.set([]);
    chain.set([at(FIRST, LINK)]);

    expect(keys()).toEqual(['1']);
  });

  it('keeps the left article on top until the next one has loaded', () => {
    loaded.set([FIRST]);
    chain.set([at(FIRST), at(SECOND)]);

    expect(layers.layers()).toMatchObject([{ key: '0', entry: FIRST }]);

    loaded.set([FIRST, SECOND]);

    expect(layers.layers()).toMatchObject([
      { key: '0', entry: FIRST },
      { key: '1', entry: SECOND },
    ]);
  });

  it('gives A, B, A three keys', () => {
    chain.set([at(FIRST), at(SECOND), at(FIRST)]);

    expect(keys()).toEqual(['0', '1', '2']);
    expect(layers.layers().map(entryOf)).toEqual([FIRST, SECOND, FIRST]);
  });

  it('gives the article that replaces a link page the key of that page', () => {
    chain.set([linkAlone(LINK)]);
    expect(keys()).toEqual(['0']);
    chain.set([at(SECOND)]);
    expect(keys()).toEqual(['0']);

    chain.set([at(FIRST, LINK)]);
    expect(keys()).toEqual(['0', '1']);
    chain.set([at(FIRST), at(SECOND)]);
    expect(keys()).toEqual(['0', '1']);
  });

  it('stays as it is when a row outside the chain changes', () => {
    chain.set([at(FIRST), at(SECOND)]);
    const before = layers.layers();

    loaded.set([FIRST, SECOND, { ...THIRD, isFavorite: true }]);
    expect(layers.layers()).toBe(before);

    loaded.set([FIRST, { ...SECOND, isFavorite: true }, THIRD]);
    expect(layers.layers()).not.toBe(before);
  });

  it('keeps the last known version of a covered entry the list drops, uncovered again included', () => {
    const starred = { ...FIRST, isFavorite: true };
    chain.set([at(FIRST), at(SECOND)]);
    expect(entryOf(layers.layers()[0])).toBe(FIRST);

    loaded.set([starred, SECOND]);
    expect(entryOf(layers.layers()[0])).toBe(starred);

    loaded.set([SECOND]);
    expect(entryOf(layers.layers()[0])).toBe(starred);

    chain.set([at(FIRST)]);
    expect(entryOf(layers.layers()[0])).toBe(starred);
  });

  it('forgets an entry once its stop has left the chain', () => {
    chain.set([at(FIRST)]);
    expect(keys()).toEqual(['0']);

    chain.set([CLOSED]);
    expect(keys()).toEqual([]);
    loaded.set([]);
    chain.set([at(FIRST)]);

    expect(keys()).toEqual([]);
  });

  it('keeps no entry for the next account', () => {
    chain.set([at(FIRST)]);
    expect(keys()).toEqual(['0']);

    TestBed.inject(TokenStore).set('another.account.token');
    loaded.set([]);
    TestBed.tick();

    expect(keys()).toEqual([]);
  });

  it('returns to the article from a link over its entry and from every stop above the first', () => {
    chain.set([at(FIRST), at(SECOND), linkAlone(LINK)]);
    expect(layers.layers().map((layer) => layer.returnsTo)).toEqual(['list', 'article', 'article']);

    chain.set([linkAlone(LINK)]);
    expect(layers.layers().map((layer) => layer.returnsTo)).toEqual(['list']);
  });

  it('returns a link to its article before that article has loaded', () => {
    loaded.set([]);
    chain.set([at(FIRST, LINK)]);

    expect(layers.layers()).toMatchObject([{ key: '1', returnsTo: 'article' }]);
  });

  it('holds back an article that loads beneath a layer already up, until that one goes', () => {
    loaded.set([FIRST, THIRD]);
    chain.set([at(FIRST), at(SECOND), at(THIRD)]);
    expect(keys()).toEqual(['0', '2']);

    loaded.set([FIRST, SECOND, THIRD]);
    expect(keys()).toEqual(['0', '2']);

    chain.set([at(FIRST), at(SECOND)]);
    expect(keys()).toEqual(['0', '1']);
  });

  it('names the current stop’s entry and link, a late entry beneath its link included', () => {
    loaded.set([FIRST]);
    chain.set([at(FIRST), at(SECOND, LINK)]);
    expect(layers.currentEntry()).toBeUndefined();
    expect(layers.currentLink()).toMatchObject({ key: '2' });

    loaded.set([FIRST, SECOND]);

    expect(layers.currentEntry()).toMatchObject({ key: '1', entry: SECOND });
  });

  describe('when the next article cannot be loaded', () => {
    const problem = { type: 'gone', title: 'Gone', status: 404 } as UnavailableEntry['problem'];
    const fail = (entry: EntryDto) => unavailable.next({ id: entry.id, problem });

    function expectNoStepBack(): void {
      expect(stepBack).not.toHaveBeenCalled();
      expect(showProblem).not.toHaveBeenCalled();
    }

    it('steps back to the article left and says why', () => {
      loaded.set([FIRST]);
      chain.set([at(FIRST), at(SECOND)]);

      fail(SECOND);

      expect(stepBack).toHaveBeenCalledTimes(1);
      expect(showProblem).toHaveBeenCalledWith(problem);
    });

    it('changes nothing outside a chain', () => {
      loaded.set([]);
      chain.set([at(FIRST)]);

      fail(FIRST);

      expectNoStepBack();
    });

    it('changes nothing once the reader is at another article', () => {
      loaded.set([FIRST]);
      chain.set([at(FIRST), at(THIRD)]);

      fail(SECOND);

      expectNoStepBack();
    });

    it('leaves an article alone that is still on screen, or that a link covers', () => {
      chain.set([at(FIRST), at(SECOND)]);
      expect(keys()).toEqual(['0', '1']);
      loaded.set([FIRST]);
      fail(SECOND);

      chain.set([at(FIRST), at(THIRD, LINK)]);
      fail(THIRD);

      expectNoStepBack();
    });
  });

  describe('back', () => {
    const pressBackOn = (key: string) =>
      layers.back(layers.layers().find((layer) => layer.key === key)!);

    it('closes a link over its own entry', () => {
      chain.set([at(FIRST), at(SECOND, LINK)]);

      pressBackOn('2');

      expect(closeLinkAt).toHaveBeenCalledWith(1);
      expect(stepBackFrom).not.toHaveBeenCalled();
      expect(closeEntry).not.toHaveBeenCalled();
    });

    it('steps back from any other layer above the first', () => {
      chain.set([at(FIRST), linkAlone(LINK)]);
      pressBackOn('1');
      expect(stepBackFrom).toHaveBeenLastCalledWith(1);

      chain.set([at(FIRST), at(SECOND), at(THIRD)]);
      pressBackOn('1');
      expect(stepBackFrom).toHaveBeenCalledTimes(2);
      expect(closeLinkAt).not.toHaveBeenCalled();
      expect(closeEntry).not.toHaveBeenCalled();
    });

    it('closes the first stop to the list', () => {
      chain.set([at(FIRST)]);
      pressBackOn('0');
      chain.set([linkAlone(LINK)]);
      pressBackOn('0');

      expect(closeEntry).toHaveBeenCalledTimes(2);
      expect(closeLinkAt).not.toHaveBeenCalled();
    });
  });
});
