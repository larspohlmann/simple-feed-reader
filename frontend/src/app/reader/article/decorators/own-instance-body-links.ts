const originalHrefs = new WeakMap<HTMLAnchorElement, string>();

/** The address the article gave a link, whether or not it now leads to the user's own instance. */
export function originalHrefOf(link: HTMLAnchorElement): string {
  return originalHrefs.get(link) ?? link.href;
}

export function rewriteLinks(
  host: HTMLElement,
  rewrite: (href: string, text: string) => string,
): void {
  for (const link of Array.from(host.querySelectorAll<HTMLAnchorElement>('a[href]'))) {
    const href = link.getAttribute('href') ?? '';
    const target = rewrite(href, link.textContent?.trim() ?? '');
    if (target === href) continue;
    originalHrefs.set(link, originalHrefOf(link));
    link.setAttribute('href', target);
  }
}
