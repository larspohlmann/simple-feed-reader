import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ConnectivityService } from '../../offline/connectivity.service';
import { BusyDirective } from './busy.directive';

@Component({
  imports: [BusyDirective],
  template: `<button type="button" [appBusy]="busy()">Keep</button>`,
})
class BusyHost {
  readonly busy = signal(false);
}

describe('BusyDirective', () => {
  const offline = signal(false);

  const mount = () => {
    offline.set(false);
    TestBed.configureTestingModule({
      providers: [{ provide: ConnectivityService, useValue: { offline } }],
    });
    const fixture = TestBed.createComponent(BusyHost);
    fixture.detectChanges();
    const button = (fixture.nativeElement as HTMLElement).querySelector('button')!;
    return { fixture, button };
  };

  it('disables a busy button', () => {
    const { fixture, button } = mount();
    expect(button.disabled).toBe(false);
    fixture.componentInstance.busy.set(true);
    fixture.detectChanges();
    expect(button.disabled).toBe(true);
  });

  it('disables a loaded button while offline, without announcing it busy', () => {
    const { fixture, button } = mount();
    offline.set(true);
    fixture.detectChanges();
    expect(button.disabled).toBe(true);
    expect(button.getAttribute('aria-busy')).toBeNull();

    offline.set(false);
    fixture.detectChanges();
    expect(button.disabled).toBe(false);
  });
});
