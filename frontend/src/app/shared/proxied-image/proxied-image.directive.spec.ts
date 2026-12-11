import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ImageProxyService, ProxyOutcome } from './image-proxy.service';
import { ProxiedImageDirective } from './proxied-image.directive';
import { fakeStoredImages } from '../../../testing/stored-images-testing';
import { recordSourceChanges } from '../../../testing/source-changes-testing';

const STORED = 'https://www.oxmoxhh.de/stored.png';

@Component({
  imports: [ProxiedImageDirective],
  template: `<img
    appProxiedImage
    [appProxiedImageFallback]="fallback"
    [src]="src"
    (imageFailed)="failed.set(true)"
    alt=""
    referrerpolicy="no-referrer"
  />`,
})
class HostComponent {
  src = 'https://www.oxmoxhh.de/cover.png';
  fallback = true;
  readonly failed = signal(false);
}

describe('ProxiedImageDirective', () => {
  let recover: jest.Mock<Promise<ProxyOutcome>, [HTMLImageElement]>;

  function mount(fallback = true, source = 'https://www.oxmoxhh.de/cover.png') {
    const fixture = TestBed.createComponent(HostComponent);
    fixture.componentInstance.fallback = fallback;
    fixture.componentInstance.src = source;
    fixture.detectChanges();
    return fixture;
  }

  beforeEach(() => {
    recover = jest.fn();
    TestBed.configureTestingModule({
      imports: [HostComponent],
      providers: [
        { provide: ImageProxyService, useValue: { recover } },
        fakeStoredImages({ [STORED]: 'blob:app/stored' }).provider,
      ],
    });
  });

  it('hands a failed image to the proxy and stays quiet when the proxy recovers it', async () => {
    recover.mockResolvedValue('recovered');
    const fixture = mount();
    const img = fixture.nativeElement.querySelector('img') as HTMLImageElement;

    img.dispatchEvent(new Event('error'));
    await fixture.whenStable();

    expect(recover).toHaveBeenCalledWith(img);
    expect(fixture.componentInstance.failed()).toBe(false);
  });

  it('reports the failure once the proxy cannot help', async () => {
    recover.mockResolvedValue('failed');
    const fixture = mount();

    fixture.nativeElement.querySelector('img').dispatchEvent(new Event('error'));
    await fixture.whenStable();

    expect(fixture.componentInstance.failed()).toBe(true);
  });

  it('stays quiet when the result was superseded by a newer image', async () => {
    recover.mockResolvedValue('superseded');
    const fixture = mount();

    fixture.nativeElement.querySelector('img').dispatchEvent(new Event('error'));
    await fixture.whenStable();

    expect(recover).toHaveBeenCalled();
    expect(fixture.componentInstance.failed()).toBe(false);
  });

  it('reports the failure straight away, without the proxy, when the fallback is off', () => {
    const fixture = mount(false);

    fixture.nativeElement.querySelector('img').dispatchEvent(new Event('error'));

    expect(recover).not.toHaveBeenCalled();
    expect(fixture.componentInstance.failed()).toBe(true);
  });

  it('binds the template src to its input and shows an unstored url as it is', () => {
    const img = mount().nativeElement.querySelector('img') as HTMLImageElement;

    expect(img.getAttribute('src')).toBe('https://www.oxmoxhh.de/cover.png');
    expect(img.hasAttribute('data-stored-src')).toBe(false);
  });

  it('shows a stored image from the device and never asks for the remote one', async () => {
    const fixture = TestBed.createComponent(HostComponent);
    fixture.componentInstance.src = STORED;
    const img = fixture.nativeElement.querySelector('img') as HTMLImageElement;
    const sources = recordSourceChanges(fixture.nativeElement);
    expect(img.getAttribute('referrerpolicy')).toBe('no-referrer');

    fixture.detectChanges();
    expect(img.hasAttribute('src')).toBe(false);
    await fixture.whenStable();
    fixture.detectChanges();

    expect(img.getAttribute('src')).toBe('blob:app/stored');
    expect(img.getAttribute('data-stored-src')).toBe(STORED);
    expect(sources()).toEqual(['blob:app/stored']);
  });
});
