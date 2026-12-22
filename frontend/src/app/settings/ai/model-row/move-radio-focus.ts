const ARROW_STEPS: Readonly<Partial<Record<string, number>>> = {
  ArrowDown: 1,
  ArrowRight: 1,
  ArrowUp: -1,
  ArrowLeft: -1,
};

/** A native arrow press also selects, and each selection here is a rate-limited call to the provider. */
export function moveRadioFocus(event: KeyboardEvent): void {
  const step = ARROW_STEPS[event.key];
  if (!step || event.altKey || event.ctrlKey || event.metaKey) return;

  event.preventDefault();
  const radio = event.currentTarget as HTMLInputElement;
  const group = Array.from(
    radio.ownerDocument.querySelectorAll<HTMLInputElement>(
      `input[type="radio"][name="${radio.name}"]:enabled`,
    ),
  );
  group.at((group.indexOf(radio) + step) % group.length)?.focus();
}
