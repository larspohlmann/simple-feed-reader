import { Injector, effect, untracked } from '@angular/core';
import { ReadingFocusApplier, type ReadingFocusConfig } from './reading-focus-applier';
import { ReadingFocusGate } from './reading-focus-gate.service';

export interface ReadingFocusBinding {
  refresh(): void;
}

export function bindReadingFocus(
  config: () => ReadingFocusConfig | undefined,
  injector: Injector,
): ReadingFocusBinding {
  const active = injector.get(ReadingFocusGate).active;
  let applier: ReadingFocusApplier | undefined;
  effect(
    (onCleanup) => {
      const current = config();
      if (!active() || !current) return;
      const built = untracked(() => new ReadingFocusApplier(current));
      applier = built;
      onCleanup(() => {
        built.destroy();
        applier = undefined;
      });
    },
    { injector },
  );
  return { refresh: () => applier?.refresh() };
}
