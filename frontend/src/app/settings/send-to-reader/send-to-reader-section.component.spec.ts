import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { SEND_DEVICE, SendDevice } from './send-device';
import { SendToReaderSectionComponent } from './send-to-reader-section.component';

describe('SendToReaderSectionComponent', () => {
  function render(device: SendDevice): HTMLElement {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: SEND_DEVICE, useValue: device }],
    });
    const fixture = TestBed.createComponent(SendToReaderSectionComponent);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  it('shows the bookmarklets first on a desktop, then the phone instructions', () => {
    const element = render('desktop');
    const blocks = Array.from(element.querySelectorAll(':scope > app-settings-stack > *')).map(
      (block) => block.tagName.toLowerCase(),
    );
    expect(blocks).toEqual([
      'app-bookmarklet-instructions',
      'app-android-share-instructions',
      'app-shortcut-instructions',
    ]);
  });

  it('names the device under each phone group on a desktop', () => {
    const element = render('desktop');
    const caption = (selector: string): string[] =>
      Array.from(element.querySelectorAll(`${selector} .g-caption`)).map(
        (line) => line.textContent ?? '',
      );
    expect(caption('app-android-share-instructions')).toEqual(['On Android']);
    expect(caption('app-shortcut-instructions')).toEqual([
      'On iPhone and iPad',
      'On iPhone and iPad',
    ]);
    expect(caption('app-bookmarklet-instructions')).toEqual([]);
  });

  it('marks the page experimental once on a desktop', () => {
    const element = render('desktop');
    const badges = element.querySelectorAll('[data-testid="send-to-reader-experimental"]');
    expect(badges).toHaveLength(1);
    expect(element.querySelector('app-bookmarklet-instructions')?.contains(badges[0])).toBe(true);
  });

  it('explains the share sheet on android', () => {
    const element = render('android');
    expect(element.querySelector('app-android-share-instructions')).not.toBeNull();
    expect(element.querySelector('app-bookmarklet-instructions')).toBeNull();
    expect(element.querySelector('app-shortcut-instructions')).toBeNull();
    expect(element.querySelector('.g-caption')).toBeNull();
  });

  it('explains the shortcuts on an iphone or ipad', () => {
    const element = render('apple-mobile');
    expect(element.querySelector('app-shortcut-instructions')).not.toBeNull();
    expect(element.querySelector('app-bookmarklet-instructions')).toBeNull();
    expect(element.querySelector('app-android-share-instructions')).toBeNull();
    expect(element.querySelector('.g-caption')).toBeNull();
    expect(element.querySelectorAll('[data-testid="send-to-reader-experimental"]')).toHaveLength(1);
  });
});
