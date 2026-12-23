import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { UndoOffer } from '../../state/undo-offers';
import { UndoPlaceholderComponent } from './undo-placeholder.component';

describe('UndoPlaceholderComponent (#3192)', () => {
  const mount = (offer: UndoOffer) => {
    TestBed.configureTestingModule({
      imports: [UndoPlaceholderComponent, provideTranslocoTesting()],
    });
    const fixture = TestBed.createComponent(UndoPlaceholderComponent);
    fixture.componentRef.setInput('offer', offer);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  };

  it('says what happened and takes it back', () => {
    const undo = jest.fn();
    const element = mount({ undo, expired: false });
    const button = element.querySelector('button')!;

    expect(element.querySelector('[role="status"]')!.textContent).toBe('Story hidden');
    expect(button.textContent!.trim()).toBe('Undo');
    button.click();
    expect(undo).toHaveBeenCalledTimes(1);
  });

  it('offers no undo before the hide is saved', () => {
    expect(mount({ undo: null, expired: false }).querySelector('button')!.disabled).toBe(true);
  });
});
