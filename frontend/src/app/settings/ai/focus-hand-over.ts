import { DOCUMENT } from '@angular/common';
import { afterRenderEffect, inject, Signal, untracked } from '@angular/core';

interface Focusable {
  focus(): void;
}

/** Focuses an area that replaces the pressed button, and `opener` when the focus goes away with the area. */
export function handOverFocus(
  area: Signal<Focusable | undefined>,
  opener: Signal<Focusable | undefined>,
): void {
  const document = inject(DOCUMENT);
  let wasShown = false;

  afterRenderEffect(() => {
    const shown = area();
    const focusIsLost = document.activeElement === document.body;

    if (shown) shown.focus();
    else if (wasShown && focusIsLost) untracked(opener)?.focus();
    wasShown = shown !== undefined;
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
