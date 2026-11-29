import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { HttpErrorResponse } from '@angular/common/http';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { EditLabelDialogComponent } from './edit-label-dialog.component';
import { LabelPill } from './labels.models';
import { LabelsStore } from './labels.store';

describe('EditLabelDialogComponent (#2646)', () => {
  const close = jest.fn();
  const edit = jest.fn();
  const styled: LabelPill = { id: 7, name: 'Home', color: '#ff8800', icon: 'restaurant' };

  function mount(label: LabelPill = styled): ComponentFixture<EditLabelDialogComponent> {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [EditLabelDialogComponent, provideTranslocoTesting()],
      providers: [
        { provide: DialogRef, useValue: { close } },
        { provide: DIALOG_DATA, useValue: { label } },
        { provide: LabelsStore, useValue: { edit } },
      ],
    });
    const fixture = TestBed.createComponent(EditLabelDialogComponent);
    fixture.detectChanges();
    return fixture;
  }

  const root = (fixture: ComponentFixture<unknown>): HTMLElement => fixture.nativeElement;
  const nameField = (fixture: ComponentFixture<unknown>): HTMLInputElement =>
    root(fixture).querySelector<HTMLInputElement>('#edit-label-name')!;
  const type = (fixture: ComponentFixture<unknown>, name: string): void => {
    nameField(fixture).value = name;
    nameField(fixture).dispatchEvent(new Event('input'));
    fixture.detectChanges();
  };
  const save = (fixture: ComponentFixture<unknown>): void => {
    root(fixture).querySelector<HTMLButtonElement>('button[type="submit"]')!.click();
    fixture.detectChanges();
  };
  const conflict = (): HttpErrorResponse =>
    new HttpErrorResponse({
      status: 409,
      error: {
        type: 'label_name_taken',
        title: 'Taken',
        detail: 'You already have a label named Work.',
        status: 409,
      },
    });

  beforeEach(() => jest.clearAllMocks());

  it('prefills the name, colour and icon', () => {
    const fixture = mount();

    expect(nameField(fixture).value).toBe('Home');
    expect(root(fixture).querySelector<HTMLInputElement>('app-color-field .picker')?.value).toBe(
      '#ff8800',
    );
    expect(root(fixture).querySelector('app-icon-picker .opt.on')?.textContent?.trim()).toBe(
      'restaurant',
    );
  });

  it('saves the trimmed name with its colour and icon, then closes', () => {
    edit.mockReturnValue(of(undefined));
    const fixture = mount();

    type(fixture, '  House ');
    save(fixture);

    expect(edit).toHaveBeenCalledWith(7, { name: 'House', color: '#ff8800', icon: 'restaurant' });
    expect(close).toHaveBeenCalled();
  });

  it('saves a new colour under the unchanged name', () => {
    edit.mockReturnValue(of(undefined));
    const fixture = mount();

    fixture.componentInstance.form.controls.color.setValue('#112233');
    save(fixture);

    expect(edit).toHaveBeenCalledWith(7, { name: 'Home', color: '#112233', icon: 'restaurant' });
  });

  it('sends a null colour once the colour is cleared', () => {
    edit.mockReturnValue(of(undefined));
    const fixture = mount();

    root(fixture).querySelector<HTMLButtonElement>('app-color-field .clear')!.click();
    fixture.detectChanges();
    save(fixture);

    expect(edit).toHaveBeenCalledWith(7, { name: 'Home', color: null, icon: 'restaurant' });
  });

  it('stays open with the server message when the name is taken', () => {
    edit.mockReturnValue(throwError(() => conflict()));
    const fixture = mount();

    type(fixture, 'Work');
    save(fixture);

    expect(close).not.toHaveBeenCalled();
    expect(root(fixture).querySelector('[role="alert"]')?.textContent?.trim()).toBe(
      'You already have a label named Work.',
    );
    expect(root(fixture).querySelector<HTMLButtonElement>('button[type="submit"]')!.disabled).toBe(
      false,
    );
  });

  it('offers no save for a blank name and holds a second save while one is pending', () => {
    const answer = new Subject<void>();
    edit.mockReturnValue(answer);
    const fixture = mount();

    type(fixture, '   ');
    save(fixture);
    expect(edit).not.toHaveBeenCalled();

    type(fixture, 'House');
    save(fixture);
    save(fixture);
    expect(edit).toHaveBeenCalledTimes(1);
  });

  it('closes without saving on Cancel', () => {
    const fixture = mount();

    Array.from(root(fixture).querySelectorAll<HTMLButtonElement>('button'))
      .find((button) => button.textContent?.trim() === 'Cancel')!
      .click();

    expect(close).toHaveBeenCalled();
    expect(edit).not.toHaveBeenCalled();
  });
});
