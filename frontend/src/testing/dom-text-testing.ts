export function textWithout(element: Element | null, selector: string): string {
  const clone = element?.cloneNode(true) as HTMLElement | undefined;
  clone?.querySelectorAll(selector).forEach((part) => part.remove());
  return (clone?.textContent ?? '').replace(/\s+/g, ' ').trim();
}

export const spokenText = (element: Element | null): string =>
  textWithout(element, '[aria-hidden="true"]');
