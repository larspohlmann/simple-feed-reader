import {
  EnvironmentInjector,
  Injector,
  createEnvironmentInjector,
  signal,
  type WritableSignal,
} from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { elementScrollHost } from '../../../../testing/scroll-testing';
import { LIST_FOCUS_CURVE } from './reading-focus';
import { ReadingFocusApplier, type ReadingFocusConfig } from './reading-focus-applier';
import { bindReadingFocus, type ReadingFocusBinding } from './reading-focus-binding';
import { ReadingFocusGate } from './reading-focus-gate.service';

jest.mock('./reading-focus-applier', () => ({
  ReadingFocusApplier: jest.fn().mockImplementation(() => ({
    refresh: jest.fn(),
    blank: jest.fn(),
    destroy: jest.fn(),
  })),
}));

interface MockApplier {
  readonly refresh: jest.Mock;
  readonly blank: jest.Mock;
  readonly destroy: jest.Mock;
}

function configWith(blocks: () => HTMLElement[] = () => []): ReadingFocusConfig {
  return {
    scroller: elementScrollHost(document.createElement('div')),
    blocks,
    curve: LIST_FOCUS_CURVE,
  };
}

function appliers(): MockApplier[] {
  return jest.mocked(ReadingFocusApplier).mock.results.map((result) => result.value as MockApplier);
}

describe('bindReadingFocus', () => {
  const active = signal(true);

  function bind(
    source: WritableSignal<ReadingFocusConfig | undefined>,
    injector: Injector = TestBed.inject(Injector),
  ): ReadingFocusBinding {
    const binding = TestBed.runInInjectionContext(() => bindReadingFocus(source, injector));
    TestBed.tick();
    return binding;
  }

  beforeEach(() => {
    jest.mocked(ReadingFocusApplier).mockClear();
    active.set(true);
    TestBed.configureTestingModule({
      providers: [{ provide: ReadingFocusGate, useValue: { active } }],
    });
  });

  it('builds the applier with the config while active', () => {
    const config = configWith();
    bind(signal<ReadingFocusConfig | undefined>(config));

    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
    expect(ReadingFocusApplier).toHaveBeenCalledWith(config);
  });

  it('builds nothing while inactive', () => {
    active.set(false);
    bind(signal<ReadingFocusConfig | undefined>(configWith()));

    expect(ReadingFocusApplier).not.toHaveBeenCalled();
  });

  it('builds nothing while the source has no config', () => {
    bind(signal<ReadingFocusConfig | undefined>(undefined));

    expect(ReadingFocusApplier).not.toHaveBeenCalled();
  });

  it('blanks the applier when it turns inactive', () => {
    bind(signal<ReadingFocusConfig | undefined>(configWith()));
    const [applier] = appliers();

    active.set(false);
    TestBed.tick();

    expect(applier.blank).toHaveBeenCalled();
    expect(applier.destroy).toHaveBeenCalled();
    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
  });

  it('rebuilds when the config source changes', () => {
    const source = signal<ReadingFocusConfig | undefined>(configWith());
    const binding = bind(source);

    source.set(configWith());
    TestBed.tick();
    binding.refresh();

    const [first, second] = appliers();
    const secondConstruction = jest.mocked(ReadingFocusApplier).mock.invocationCallOrder[1];
    expect(first.destroy.mock.invocationCallOrder[0]).toBeLessThan(secondConstruction);
    expect(first.refresh).not.toHaveBeenCalled();
    expect(second.refresh).toHaveBeenCalledTimes(1);
  });

  it('does not blank on a rebuild after a swap', () => {
    const source = signal<ReadingFocusConfig | undefined>(configWith());
    bind(source);

    source.set(configWith());
    TestBed.tick();

    const [first] = appliers();
    expect(first.destroy).toHaveBeenCalled();
    expect(first.blank).not.toHaveBeenCalled();
  });

  it('builds the applier untracked', () => {
    const tracked = signal(0);
    jest.mocked(ReadingFocusApplier).mockImplementationOnce((config: ReadingFocusConfig) => {
      config.blocks();
      return {
        refresh: jest.fn(),
        blank: jest.fn(),
        destroy: jest.fn(),
      } as unknown as ReadingFocusApplier;
    });
    bind(
      signal<ReadingFocusConfig | undefined>(
        configWith(() => {
          tracked();
          return [];
        }),
      ),
    );

    tracked.set(1);
    TestBed.tick();

    expect(ReadingFocusApplier).toHaveBeenCalledTimes(1);
  });

  it('destroys the applier with its injector', () => {
    const child = createEnvironmentInjector([], TestBed.inject(EnvironmentInjector));
    bind(signal<ReadingFocusConfig | undefined>(configWith()), child);
    const [applier] = appliers();

    child.destroy();

    expect(applier.destroy).toHaveBeenCalled();
  });

  it('does not blank when the injector is destroyed', () => {
    const child = createEnvironmentInjector([], TestBed.inject(EnvironmentInjector));
    bind(signal<ReadingFocusConfig | undefined>(configWith()), child);
    const [applier] = appliers();

    child.destroy();

    expect(applier.destroy).toHaveBeenCalled();
    expect(applier.blank).not.toHaveBeenCalled();
  });

  it('refresh() reaches no applier once it turns inactive', () => {
    const binding = bind(signal<ReadingFocusConfig | undefined>(configWith()));
    const [applier] = appliers();

    active.set(false);
    TestBed.tick();
    binding.refresh();

    expect(applier.refresh).not.toHaveBeenCalled();
  });
});
