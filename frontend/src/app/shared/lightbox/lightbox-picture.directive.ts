import { Directive, ElementRef, inject, input, output } from '@angular/core';
import { translateSignal } from '@jsverse/transloco';
import { ENLARGEABLE_ROLE, ENLARGEABLE_TABINDEX } from './enlargeable-picture';

/** A template picture that enlarges: `markEnlargeable` gives a body picture the same marks. */
@Directive({
  selector: 'img[appLightboxPicture]',
  host: {
    // Must spell LIGHTBOX_PICTURE: a class binding takes no constant.
    '[class.lightbox-picture]': 'enabled()',
    '[attr.tabindex]': 'enabled() ? tabindex : null',
    '[attr.role]': 'enabled() ? role : null',
    '[attr.aria-label]': 'enabled() ? label() : null',
    '(click)': 'request($event)',
    '(keydown.enter)': 'request($event)',
    '(keydown.space)': 'request($event)',
  },
})
export class LightboxPictureDirective {
  readonly enabled = input.required<boolean>({ alias: 'appLightboxPicture' });
  readonly image = inject<ElementRef<HTMLImageElement>>(ElementRef).nativeElement;
  /** The host decides whether the event's default and propagation stop. */
  readonly enlarge = output<Event>();

  protected readonly label = translateSignal('lightbox.enlarge');
  protected readonly tabindex = ENLARGEABLE_TABINDEX;
  protected readonly role = ENLARGEABLE_ROLE;

  protected request(event: Event): void {
    if (this.enabled()) this.enlarge.emit(event);
  }
}
