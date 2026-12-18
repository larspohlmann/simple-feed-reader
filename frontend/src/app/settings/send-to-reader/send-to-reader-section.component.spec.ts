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

  it('shows the bookmarklet instructions on a desktop', () => {
    expect(render('desktop').querySelector('app-bookmarklet-instructions')).not.toBeNull();
  });

  it('explains the share sheet on android', () => {
    const element = render('android');
    expect(element.querySelector('app-android-share-instructions')).not.toBeNull();
    expect(element.querySelector('app-bookmarklet-instructions')).toBeNull();
    expect(element.querySelector('app-shortcut-instructions')).toBeNull();
  });

  it('explains the shortcuts on an iphone or ipad', () => {
    const element = render('apple-mobile');
    expect(element.querySelector('app-shortcut-instructions')).not.toBeNull();
    expect(element.querySelector('app-bookmarklet-instructions')).toBeNull();
    expect(element.querySelector('app-android-share-instructions')).toBeNull();
  });
});
