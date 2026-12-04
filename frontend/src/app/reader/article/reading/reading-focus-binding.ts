import { Injector, effect, inject, untracked } from '@angular/core';
import { ReadingFocusApplier, type ReadingFocusConfig } from './reading-focus-applier';
import { ReadingFocusGate } from './reading-focus-gate.service';

export interface ReadingFocusBinding {
  refresh(): void;
}

export function bindReadingFocus(
  config: () => ReadingFocusConfig | undefined,
  injector: Injector = inject(Injector),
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
        // Blank only when focus turns off: a host leaving with an animation stays dimmed.
        if (!active()) built.blank();
        built.destroy();
        applier = undefined;
      });
    },
    { injector },
  );
  return { refresh: () => applier?.refresh() };
}
