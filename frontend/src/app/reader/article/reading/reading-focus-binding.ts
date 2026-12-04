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
  let retired: ReadingFocusApplier | undefined;
  effect(
    (onCleanup) => {
      const current = config();
      const isActive = active();
      // Never blank on teardown: a host leaving with an animation must stay dimmed while it slides out.
      if (!isActive) untracked(() => retired?.blank());
      retired = undefined;
      if (!isActive || !current) return;
      const built = untracked(() => new ReadingFocusApplier(current));
      applier = built;
      onCleanup(() => {
        built.destroy();
        retired = built;
        applier = undefined;
      });
    },
    { injector },
  );
  return { refresh: () => applier?.refresh() };
}
