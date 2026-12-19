import { Directive, ElementRef, OnInit, inject, input } from '@angular/core';

@Directive({ selector: '[appEntersStill]' })
export class EntersStillDirective implements OnInit {
  readonly appEntersStill = input(false);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;

  /** Read once: dropping the class from a live element would replay the slide. */
  ngOnInit(): void {
    if (this.appEntersStill()) this.host.classList.add('enters-still');
  }
}
