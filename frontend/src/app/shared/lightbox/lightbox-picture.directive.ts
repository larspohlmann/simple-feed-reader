import { Directive, input, output } from '@angular/core';
import { translateSignal } from '@jsverse/transloco';

export const LIGHTBOX_PICTURE = 'lightbox-picture';

/** A template picture that enlarges: the body's pictures get the same marks from `ArticleBodyPictures`. */
@Directive({
  selector: 'img[appLightboxPicture]',
  host: {
    '[class.lightbox-picture]': 'enabled()',
    '[attr.tabindex]': 'enabled() ? 0 : null',
    '[attr.role]': "enabled() ? 'button' : null",
    '[attr.aria-label]': 'enabled() ? label() : null',
    '(click)': 'request($event)',
    '(keydown.enter)': 'request($event)',
    '(keydown.space)': 'request($event)',
  },
})
export class LightboxPictureDirective {
  readonly enabled = input.required<boolean>({ alias: 'appLightboxPicture' });
  /** The host decides whether the event's default and propagation stop. */
  readonly enlarge = output<Event>();

  protected readonly label = translateSignal('lightbox.enlarge');

  protected request(event: Event): void {
    if (this.enabled()) this.enlarge.emit(event);
  }
}
