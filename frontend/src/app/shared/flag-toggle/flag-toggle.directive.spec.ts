import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { FlagToggleDirective } from './flag-toggle.directive';
import { provideConnectivityForTest } from '../../../testing/connectivity-testing';

@Component({
  imports: [FlagToggleDirective],
  template: `<button type="button" [appFlagToggle]="active()" [appFlagToggleBusy]="busy()">
    Keep
  </button>`,
})
class Host {
  readonly active = signal(false);
  readonly busy = signal(false);
}

describe('FlagToggleDirective', () => {
  function mount() {
    TestBed.configureTestingModule({ providers: provideConnectivityForTest() });
    const fixture = TestBed.createComponent(Host);
    fixture.detectChanges();
    const button: HTMLButtonElement = fixture.nativeElement.querySelector('button');
    return { fixture, button };
  }

  it('stamps the shared class and reports an inactive flag as unpressed', () => {
    const { button } = mount();
    expect(button.classList).toContain('flag-toggle');
    expect(button.classList).not.toContain('on');
    expect(button.getAttribute('aria-pressed')).toBe('false');
  });

  it('marks an active flag on and pressed, and follows the state', () => {
    const { fixture, button } = mount();
    fixture.componentInstance.active.set(true);
    fixture.detectChanges();
    expect(button.classList).toContain('on');
    expect(button.getAttribute('aria-pressed')).toBe('true');

    fixture.componentInstance.active.set(false);
    fixture.detectChanges();
    expect(button.classList).not.toContain('on');
  });

  it('is enabled and not busy by default', () => {
    const { button } = mount();
    expect(button.disabled).toBe(false);
    expect(button.hasAttribute('aria-busy')).toBe(false);
    expect(button.classList).not.toContain('busy');
  });

  it('disables itself and reports busy while its state is not loaded', () => {
    const { fixture, button } = mount();
    fixture.componentInstance.busy.set(true);
    fixture.detectChanges();
    expect(button.disabled).toBe(true);
    expect(button.getAttribute('aria-busy')).toBe('true');
    expect(button.classList).toContain('busy');

    fixture.componentInstance.busy.set(false);
    fixture.detectChanges();
    expect(button.disabled).toBe(false);
    expect(button.hasAttribute('aria-busy')).toBe(false);
  });
});
