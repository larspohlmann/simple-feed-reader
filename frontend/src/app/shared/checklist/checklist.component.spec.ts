import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { Checklist, ChecklistOption } from './checklist';
import { ChecklistComponent } from './checklist.component';

@Component({
  imports: [ChecklistComponent],
  template: `<app-checklist
    [list]="list"
    filterLabel="Filter feeds"
    removeLabelKey="settings.feedDirectory.scope.remove"
    [noMatchText]="noMatchText()"
  >
    <ng-template let-option
      ><span class="rendered">{{ option.name }}!</span></ng-template
    >
  </app-checklist>`,
})
class HostComponent {
  readonly noMatchText = signal<string | null>(null);
  readonly list = new Checklist<number, ChecklistOption<number>>(
    signal([
      { key: 1, name: 'Heise' },
      { key: 2, name: 'Tagesschau' },
    ]),
    () => [1],
    () => null,
  );
}

describe('ChecklistComponent', () => {
  let fixture: ComponentFixture<HostComponent>;

  const all = <E extends HTMLElement>(selector: string): E[] =>
    Array.from(fixture.nativeElement.querySelectorAll(selector));
  const checked = (): boolean[] =>
    all<HTMLInputElement>('input[type="checkbox"]').map((box) => box.checked);

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [HostComponent, provideTranslocoTesting()],
    }).compileComponents();
    fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
  });

  it('renders the projected template beside the checkbox of each option', () => {
    expect(
      all('label.opt input[type="checkbox"] + .rendered').map((element) => element.textContent),
    ).toEqual(['Heise!', 'Tagesschau!']);
  });

  it('labels a chip with what removing it does, and unchecks its option', () => {
    const [chip] = all<HTMLButtonElement>('.chip');
    expect(chip.getAttribute('aria-label')).toBe('Remove Heise');
    expect(checked()).toEqual([true, false]);

    chip.click();
    fixture.detectChanges();

    expect(checked()).toEqual([false, false]);
    expect(all('.chips')).toEqual([]);
  });

  it('says nothing matches where the options were, when the owner gives the text', () => {
    fixture.componentInstance.list.filter.set('nothing like it');
    fixture.detectChanges();
    expect(all('.options .none')).toHaveLength(0);

    fixture.componentInstance.noMatchText.set('No match.');
    fixture.detectChanges();

    expect(all('.options .none').map((element) => element.textContent)).toEqual(['No match.']);
  });
});
