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
    clear: jest.fn(),
    destroy: jest.fn(),
  })),
}));

interface MockApplier {
  readonly clear: jest.Mock;
  readonly destroy: jest.Mock;
}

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

  function lastApplier(): MockApplier {
    return jest.mocked(ReadingFocusApplier).mock.results.at(-1)!.value as MockApplier;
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

  it('clears and drops the applier when reading focus is switched off', () => {
    bind();
    const applier = lastApplier();

    active.set(false);
    TestBed.tick();

    expect(applier.clear).toHaveBeenCalled();
    expect(applier.destroy).toHaveBeenCalled();
    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
  });

  it('builds the applier when reading focus is switched on', () => {
    active.set(false);
    bind();

    active.set(true);
    TestBed.tick();

    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
  });
});
