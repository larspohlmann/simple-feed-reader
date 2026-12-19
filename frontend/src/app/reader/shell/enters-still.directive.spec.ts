import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { EntersStillDirective } from './enters-still.directive';

@Component({
  imports: [EntersStillDirective],
  template: `<div [appEntersStill]="still()"></div>`,
})
class HostComponent {
  readonly still = signal(false);
}

describe('EntersStillDirective', () => {
  let fixture: ComponentFixture<HostComponent>;

  const marked = () =>
    (fixture.nativeElement as HTMLElement).querySelector('div')!.classList.contains('enters-still');

  function create(still: boolean): void {
    TestBed.configureTestingModule({ imports: [HostComponent] });
    fixture = TestBed.createComponent(HostComponent);
    fixture.componentInstance.still.set(still);
    fixture.detectChanges();
  }

  it('marks a host created still', () => {
    create(true);
    expect(marked()).toBe(true);
  });

  it('leaves a host created moving unmarked', () => {
    create(false);
    expect(marked()).toBe(false);
  });

  it('keeps the mark it was created with when the input changes', () => {
    create(true);
    fixture.componentInstance.still.set(false);
    fixture.detectChanges();
    expect(marked()).toBe(true);
  });

  it('stays unmarked when the input turns still after creation', () => {
    create(false);
    fixture.componentInstance.still.set(true);
    fixture.detectChanges();
    expect(marked()).toBe(false);
  });
});
