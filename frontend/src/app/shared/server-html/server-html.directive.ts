import { Directive, ElementRef, Renderer2, effect, inject, input } from '@angular/core';

@Directive({
  selector: '[appServerHtml]',
})
export class ServerHtmlDirective {
  readonly html = input.required<string>({ alias: 'appServerHtml' });

  private readonly host: HTMLElement = inject(ElementRef).nativeElement;
  private readonly renderer = inject(Renderer2);

  constructor() {
    effect(() => {
      // Trusted: the backend sanitizes it (ServedHtmlSanitizer, EntrySanitizer for the reader article), the XSS barrier.
      this.renderer.setProperty(this.host, 'innerHTML', this.html());
    });
  }
}
