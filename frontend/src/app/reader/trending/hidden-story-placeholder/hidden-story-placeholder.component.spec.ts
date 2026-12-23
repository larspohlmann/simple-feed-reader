import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { UndoOffer } from '../../state/undo-offers';
import { HiddenStoryPlaceholderComponent } from './hidden-story-placeholder.component';

describe('HiddenStoryPlaceholderComponent (#3192)', () => {
  const mount = (offer: UndoOffer) => {
    TestBed.configureTestingModule({
      imports: [HiddenStoryPlaceholderComponent, provideTranslocoTesting()],
    });
    const fixture = TestBed.createComponent(HiddenStoryPlaceholderComponent);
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
    const element = mount({ undo: null, expired: false });

    expect(element.querySelector('button')!.disabled).toBe(true);
    expect(element.querySelector('app-button')!.classList).toContain('waiting');
  });
});
