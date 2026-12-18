import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { ImageLightbox } from '../../shared/lightbox/image-lightbox.service';
import { LightboxGallery } from '../../shared/lightbox/lightbox-slide';
import { IllustratedStep, IllustratedStepsComponent } from './illustrated-steps.component';

const STEPS: IllustratedStep[] = [
  {
    textKey: 'settings.sendToReader.android.step.install',
    altKey: 'settings.sendToReader.android.screenshot.install',
    image: 'android-install',
    width: 360,
    height: 808,
  },
  {
    textKey: 'settings.sendToReader.android.step.choose',
    altKey: 'settings.sendToReader.android.screenshot.choose',
    image: 'android-choose',
    width: 360,
    height: 234,
  },
];

@Component({
  imports: [IllustratedStepsComponent],
  template: `<app-illustrated-steps [steps]="steps" />`,
})
class HostComponent {
  readonly steps = STEPS;
}

describe('IllustratedStepsComponent', () => {
  let open: jest.Mock;
  let element: HTMLElement;

  beforeEach(() => {
    open = jest.fn().mockResolvedValue(null);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: ImageLightbox, useValue: { open } }],
    });
    Object.defineProperty(document, 'baseURI', {
      value: 'https://example.org/reader/',
      configurable: true,
    });
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    element = fixture.nativeElement as HTMLElement;
  });

  afterEach(() => {
    Reflect.deleteProperty(document, 'baseURI');
  });

  function shots(): HTMLButtonElement[] {
    return Array.from(element.querySelectorAll<HTMLButtonElement>('button.tutorial-shot'));
  }

  it('keeps the steps collapsed behind “Show the steps” until opened', () => {
    const details = element.querySelector('details') as HTMLDetailsElement;
    expect(details.open).toBe(false);
    expect(details.querySelector('summary')?.textContent?.trim()).toBe('Show the steps');
    expect(details.querySelector('ol.tutorial')).not.toBeNull();
  });

  it('numbers each step and sets its screenshot beside it at its own size', () => {
    const items = Array.from(element.querySelectorAll('ol.tutorial > li'));
    expect(items).toHaveLength(2);
    expect(items[0].querySelector('.tutorial-text')?.textContent).toContain(
      'Open the reader in Chrome',
    );
    const image = items[1].querySelector('img') as HTMLImageElement;
    expect(image.getAttribute('src')).toBe('send-to-reader/android-choose.webp');
    expect(image.getAttribute('width')).toBe('360');
    expect(image.getAttribute('height')).toBe('234');
    expect(image.getAttribute('loading')).toBe('lazy');
  });

  it('names each screenshot button after what it enlarges', () => {
    expect(shots()[1].getAttribute('aria-label')).toBe(
      'Enlarge screenshot: The reader’s “Send to reader” dialog with “Read the page” and “Find its feeds”',
    );
  });

  it('opens every step in the lightbox at the clicked one, in the large version', () => {
    shots()[1].click();

    const gallery = open.mock.calls[0][0] as LightboxGallery;
    expect(gallery.index).toBe(1);
    expect(gallery.slides).toHaveLength(2);
    expect(gallery.slides[1]).toMatchObject({
      src: 'https://example.org/reader/send-to-reader/android-choose-large.webp',
      width: 720,
      height: 468,
      sizeKnown: true,
      origin: shots()[1],
    });
    expect(gallery.slides[1].caption).toMatch(/^2\. The reader opens\./);
  });
});
