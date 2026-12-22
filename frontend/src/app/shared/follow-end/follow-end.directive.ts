import { Directive, ElementRef, NgZone, afterRenderEffect, inject, input } from '@angular/core';
import { atBottom } from '../at-bottom';

/** Keeps a scroll box at its end as the given text grows, until the reader scrolls away from it. */
@Directive({ selector: '[appFollowEnd]' })
export class FollowEndDirective {
  readonly text = input.required<string>({ alias: 'appFollowEnd' });

  private readonly box = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private following = true;

  constructor() {
    const noteScroll = (): void => {
      this.following = atBottom(this.box);
    };
    inject(NgZone).runOutsideAngular(() =>
      this.box.addEventListener('scroll', noteScroll, { passive: true }),
    );
    afterRenderEffect(() => {
      this.text();
      if (this.following) this.box.scrollTop = this.box.scrollHeight;
    });
  }
}
