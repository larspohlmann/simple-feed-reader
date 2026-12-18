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

  it('keeps the bookmarklet instructions off a phone', () => {
    expect(render('android').querySelector('app-bookmarklet-instructions')).toBeNull();
  });
});
