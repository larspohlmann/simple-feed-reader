import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { RefreshActions } from '../../shell/refresh-actions.service';
import { FindFeedsButtonComponent } from './find-feeds-button.component';

describe('FindFeedsButtonComponent', () => {
  const discoverFeeds = jest.fn();

  function mount(offline = false): HTMLButtonElement {
    TestBed.configureTestingModule({
      imports: [FindFeedsButtonComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(signal(offline)),
        { provide: RefreshActions, useValue: { discoverFeeds } },
      ],
    });
    const fixture = TestBed.createComponent(FindFeedsButtonComponent);
    fixture.componentRef.setInput('url', 'https://blog.test/post?id=7');
    fixture.detectChanges();
    return (fixture.nativeElement as HTMLElement).querySelector('button')!;
  }

  beforeEach(() => discoverFeeds.mockReset());

  it('looks for feeds of the address it is given', () => {
    mount().click();

    expect(discoverFeeds.mock.calls).toEqual([['https://blog.test/post?id=7']]);
  });

  it('is off without a connection', () => {
    expect(mount(true).disabled).toBe(true);
  });
});
