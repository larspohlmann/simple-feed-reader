import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { elementScrollHost } from '../../../../testing/scroll-testing';
import { ReadingFocusApplier } from '../../article/reading/reading-focus-applier';
import { ReadingFocusGate } from '../../article/reading/reading-focus-gate.service';
import type { Selection } from '../../query/query';
import type { ListItem } from '../../state/list-item';
import { ListReadingFocus } from './list-reading-focus';

jest.mock('../../article/reading/reading-focus-applier', () => ({
  ReadingFocusApplier: jest.fn().mockImplementation(() => ({
    refresh: jest.fn(),
    destroy: jest.fn(),
  })),
}));

describe('ListReadingFocus', () => {
  const active = signal(true);

  function bind(): void {
    const scroller = elementScrollHost(document.createElement('div'));
    const items = signal<ListItem[]>([]);
    TestBed.runInInjectionContext(
      () =>
        new ListReadingFocus({
          scroller: () => scroller,
          rendered: items,
          items,
          selection: signal({ kind: 'all' } as Selection),
        }),
    );
    TestBed.tick();
  }

  beforeEach(() => {
    jest.mocked(ReadingFocusApplier).mockClear();
    active.set(true);
    TestBed.configureTestingModule({
      providers: [{ provide: ReadingFocusGate, useValue: { active } }],
    });
  });

  it('builds an applier while reading focus is active', () => {
    bind();

    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
  });

  it('builds no applier while reading focus is off', () => {
    active.set(false);
    bind();

    expect(ReadingFocusApplier).not.toHaveBeenCalled();
  });
});
