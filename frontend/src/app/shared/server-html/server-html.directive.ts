import { Directive, ElementRef, Renderer2, effect, inject, input } from '@angular/core';

@Directive({
  selector: '[appServerHtml]',
})
export class ServerHtmlDirective {
  readonly html = input.required<string>({ alias: 'appServerHtml' });

  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly renderer = inject(Renderer2);

  constructor() {
    effect(() => {
      // The XSS barrier is backend-side: ServedHtmlSanitizer, EntrySanitizer (reader article).
      this.renderer.setProperty(this.host, 'innerHTML', this.html());
    });
  }
}
