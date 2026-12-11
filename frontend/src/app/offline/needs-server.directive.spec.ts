import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideConnectivityForTest } from '../../testing/connectivity-testing';
import { injectOffline } from './connectivity.service';
import { NeedsServerDirective } from './needs-server.directive';

@Component({
  imports: [NeedsServerDirective],
  template: `<button type="button" appNeedsServer [disabledOnline]="busy()">Go</button>`,
})
class HostComponent {
  readonly busy = signal(false);
  readonly offline = injectOffline();
}

describe('NeedsServerDirective', () => {
  const offline = signal(false);

  function render(): { host: HostComponent; button: () => HTMLButtonElement } {
    TestBed.configureTestingModule({ providers: provideConnectivityForTest(offline) });
    const fixture = TestBed.createComponent(HostComponent);
    fixture.autoDetectChanges();
    return {
      host: fixture.componentInstance,
      button: () => {
        fixture.detectChanges();
        return fixture.nativeElement.querySelector('button') as HTMLButtonElement;
      },
    };
  }

  beforeEach(() => offline.set(false));

  it('leaves the button enabled online', () => {
    expect(render().button().disabled).toBe(false);
  });

  it('disables the button offline', () => {
    const { button } = render();
    offline.set(true);
    expect(button().disabled).toBe(true);
  });

  it('disables the button online when the host says so', () => {
    const { host, button } = render();
    host.busy.set(true);
    expect(button().disabled).toBe(true);
  });

  it('injectOffline reads the connectivity offline signal', () => {
    const { host } = render();
    offline.set(true);
    expect(host.offline()).toBe(true);
  });
});
