import { Directive, ElementRef, Renderer2, effect, inject, input } from '@angular/core';

import { BOOKMARKLET_PREFIX } from './bookmarklet-code';

@Directive({
  selector: 'a[appBookmarkletHref]',
})
export class BookmarkletHrefDirective {
  readonly code = input.required<string>({ alias: 'appBookmarkletHref' });

  private readonly host = inject<ElementRef<HTMLAnchorElement>>(ElementRef).nativeElement;
  private readonly renderer = inject(Renderer2);

  constructor() {
    effect(() => {
      const code = this.code();
      if (!code.startsWith(BOOKMARKLET_PREFIX)) {
        throw new Error('Not a bookmarklet');
      }
      this.renderer.setAttribute(this.host, 'href', code);
    });
  }
}
