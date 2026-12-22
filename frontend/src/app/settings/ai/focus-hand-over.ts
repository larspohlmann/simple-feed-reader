import { DOCUMENT } from '@angular/common';
import { afterRenderEffect, computed, inject, Signal, untracked } from '@angular/core';

interface Focusable {
  focus(): void;
}

/** Focuses an area that replaces the pressed button, and `opener` when the focus goes away with the area. */
export function handOverFocus(
  area: Signal<Focusable | undefined>,
  opener: Signal<Focusable | undefined>,
): void {
  afterRenderEffect(() => area()?.focus());
  catchLostFocus(
    computed(() => [area()].filter((part) => part !== undefined)),
    opener,
  );
}

/** Focuses `target` when it appears while nothing has the focus. */
export function takeLostFocus(target: Signal<Focusable | undefined>): void {
  const document = inject(DOCUMENT);

  afterRenderEffect(() => {
    const shown = target();
    if (document.activeElement === document.body) shown?.focus();
  });
}

/** Focuses `target` when one of `parts` goes away and takes the focus with it. */
export function catchLostFocus(
  parts: Signal<readonly unknown[]>,
  target: Signal<Focusable | undefined>,
): void {
  const document = inject(DOCUMENT);
  let shown: readonly unknown[] = [];

  afterRenderEffect(() => {
    const current = parts();
    const hasLostPart = shown.some((part) => !current.includes(part));

    if (hasLostPart && document.activeElement === document.body) untracked(target)?.focus();
    shown = current;
  });
}
