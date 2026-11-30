import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ReadingFocusService } from '../../../core/preferences/reading-focus.service';
import { elementScrollHost } from '../../../../testing/scroll-testing';
import { ReadingFocusApplier } from '../../article/reading/reading-focus-applier';
import { LayoutService } from '../../layout.service';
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
  const focusEnabled = signal(true);
  const wide = signal(false);

  function bind(reduceMotion = false): void {
    const scroller = elementScrollHost(document.createElement('div'));
    const items = signal<ListItem[]>([]);
    TestBed.runInInjectionContext(
      () =>
        new ListReadingFocus({
          scroller: () => scroller,
          rendered: items,
          items,
          selection: signal({ kind: 'all' } as Selection),
          reduceMotion,
        }),
    );
    TestBed.tick();
  }

  function lastApplier(): MockApplier {
    return jest.mocked(ReadingFocusApplier).mock.results.at(-1)!.value as MockApplier;
  }

  beforeEach(() => {
    jest.mocked(ReadingFocusApplier).mockClear();
    focusEnabled.set(true);
    wide.set(false);
    TestBed.configureTestingModule({
      providers: [
        { provide: ReadingFocusService, useValue: { enabled: focusEnabled } },
        { provide: LayoutService, useValue: { isWide: wide } },
      ],
    });
  });

  it('builds an applier while reading focus is active', () => {
    bind();

    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
  });

  it('builds no applier while reading focus is off', () => {
    focusEnabled.set(false);
    bind();

    expect(ReadingFocusApplier).not.toHaveBeenCalled();
  });

  it('builds no applier on a wide screen', () => {
    wide.set(true);
    bind();

    expect(ReadingFocusApplier).not.toHaveBeenCalled();
  });

  it('builds no applier when the reader prefers reduced motion', () => {
    bind(true);

    expect(ReadingFocusApplier).not.toHaveBeenCalled();
  });

  it('clears and drops the applier when reading focus is switched off', () => {
    bind();
    const applier = lastApplier();

    focusEnabled.set(false);
    TestBed.tick();

    expect(applier.clear).toHaveBeenCalled();
    expect(applier.destroy).toHaveBeenCalled();
    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
  });

  it('builds the applier when reading focus is switched on', () => {
    focusEnabled.set(false);
    bind();

    focusEnabled.set(true);
    TestBed.tick();

    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
  });
});
