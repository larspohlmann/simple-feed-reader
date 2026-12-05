import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouteListForTest } from '../../../../testing/list-context-testing';
import { Selection } from '../../query/query';
import { ListHeading } from '../../shell/list-heading.service';
import { TitleCount } from '../list-header/list-header.component';
import { EmptyListReload } from './empty-list-reload';

function setVisibility(state: 'visible' | 'hidden'): void {
  Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
  document.dispatchEvent(new Event('visibilitychange'));
}

describe('EmptyListReload', () => {
  const reload = jest.fn();
  const loading = signal(false);
  const titleCount = signal<TitleCount>({ value: 3, counts: 'unread' });
  const selection = signal<Selection>({ kind: 'all', unread: true });

  function setCount(value: number): void {
    titleCount.set({ value, counts: 'unread' });
    TestBed.tick();
  }

  function create(): void {
    TestBed.inject(EmptyListReload);
    TestBed.tick();
  }

  beforeEach(() => {
    reload.mockClear();
    loading.set(false);
    titleCount.set({ value: 3, counts: 'unread' });
    selection.set({ kind: 'all', unread: true });
    setVisibility('visible');
    TestBed.configureTestingModule({
      providers: [
        EmptyListReload,
        { provide: ListHeading, useValue: { titleCount } },
        ...provideRouteListForTest({ loading, reload }, selection),
      ],
    });
  });

  afterEach(() => setVisibility('visible'));

  it('reloads once when the count rises', () => {
    create();
    setCount(4);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('takes its baseline from the count when created', () => {
    titleCount.set({ value: 7, counts: 'unread' });
    create();
    expect(reload).not.toHaveBeenCalled();
  });

  it('does not reload when the count stays or falls', () => {
    create();
    setCount(3);
    setCount(2);
    expect(reload).not.toHaveBeenCalled();
  });

  it('does not reload again when the count stays where it rose to', () => {
    create();
    setCount(4);
    TestBed.tick();
    TestBed.tick();
    TestBed.tick();
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('reloads on each further rise', () => {
    create();
    setCount(4);
    setCount(5);
    expect(reload).toHaveBeenCalledTimes(2);
  });

  it('counts a rise from a lowered count', () => {
    create();
    setCount(2);
    setCount(3);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('waits for the tab to be visible', () => {
    create();
    setVisibility('hidden');
    TestBed.tick();
    setCount(4);
    setCount(6);
    expect(reload).not.toHaveBeenCalled();
    setVisibility('visible');
    TestBed.tick();
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('does not reload while a load is in flight', () => {
    create();
    loading.set(true);
    setCount(4);
    expect(reload).not.toHaveBeenCalled();
    loading.set(false);
    TestBed.tick();
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it.each<Selection>([
    { kind: 'search', unread: false, term: 'cats' },
    { kind: 'trending', window: 'day' },
    { kind: 'trending-story', unread: false, id: 1 },
    { kind: 'notifications', network: 'mastodon' },
  ])('never reloads $kind', (excluded) => {
    selection.set(excluded);
    create();
    setCount(4);
    expect(reload).not.toHaveBeenCalled();
  });
});
