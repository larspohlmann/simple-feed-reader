import { Locator } from '@playwright/test';

/** A colour `value` (a token) resolved where `element` stands, as getComputedStyle reports it. */
export async function resolveColour(element: Locator, value: string): Promise<string> {
  return element.evaluate((host, colour) => {
    const probe = document.createElement('div');
    probe.style.color = colour;
    host.append(probe);
    const resolved = getComputedStyle(probe).color;
    probe.remove();
    return resolved;
  }, value);
}
