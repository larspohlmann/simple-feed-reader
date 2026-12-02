import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { LIGHTBOX_PICTURE, markEnlargeable, unmarkEnlargeable } from './enlargeable-picture';
import { LightboxPictureDirective } from './lightbox-picture.directive';

@Component({
  imports: [LightboxPictureDirective],
  template: `<img alt="" [appLightboxPicture]="enabled()" (enlarge)="requests.push($event)" />`,
})
class HostComponent {
  readonly enabled = signal(true);
  readonly requests: Event[] = [];
}

describe('LightboxPictureDirective', () => {
  function mount(enabled: boolean) {
    TestBed.configureTestingModule({ imports: [HostComponent, provideTranslocoTesting()] });
    const fixture = TestBed.createComponent(HostComponent);
    fixture.componentInstance.enabled.set(enabled);
    fixture.detectChanges();
    const image = fixture.nativeElement.querySelector('img') as HTMLImageElement;
    return { fixture, image, requests: fixture.componentInstance.requests };
  }

  it('marks an enlargeable picture as a labelled button', () => {
    const { image } = mount(true);

    expect(image.classList).toContain(LIGHTBOX_PICTURE);
    expect(image.getAttribute('tabindex')).toBe('0');
    expect(image.getAttribute('role')).toBe('button');
    expect(image.getAttribute('aria-label')).toBe('Enlarge image');
  });

  it('asks to enlarge on click, Enter and Space, and leaves the event to the host', () => {
    const { image, requests } = mount(true);
    const click = new MouseEvent('click', { bubbles: true, cancelable: true });

    image.dispatchEvent(click);
    image.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    image.dispatchEvent(new KeyboardEvent('keydown', { key: ' ', bubbles: true }));

    expect(requests).toHaveLength(3);
    expect(requests[0]).toBe(click);
    expect(click.defaultPrevented).toBe(false);
  });

  it('leaves a picture that cannot enlarge unmarked and quiet', () => {
    const { image, requests } = mount(false);

    image.click();
    image.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));

    expect(image.classList).not.toContain(LIGHTBOX_PICTURE);
    expect(image.hasAttribute('tabindex')).toBe(false);
    expect(image.hasAttribute('role')).toBe(false);
    expect(image.hasAttribute('aria-label')).toBe(false);
    expect(requests).toEqual([]);
  });

  it('binds the marks markEnlargeable gives a body picture, and unmarkEnlargeable takes them off', () => {
    const { image } = mount(true);
    const bodyPicture = document.createElement('img');

    markEnlargeable(bodyPicture, 'Enlarge image');

    expect(bodyPicture.className).toBe(image.className);
    for (const name of ['tabindex', 'role', 'aria-label']) {
      expect(bodyPicture.getAttribute(name)).toBe(image.getAttribute(name));
    }

    unmarkEnlargeable(bodyPicture);

    expect(bodyPicture.className).toBe('');
    expect(bodyPicture.getAttributeNames()).toEqual(['class']);
  });
});
