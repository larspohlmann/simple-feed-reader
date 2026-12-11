import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ListenOffer } from '../../audio/listen-offer';
import { ListenRowComponent } from './listen-row.component';

describe('ListenRowComponent', () => {
  const offline = signal(false);
  const offer: ListenOffer = {
    duration: () => null,
    queued: () => false,
    play: jest.fn(),
    toggleQueued: jest.fn(),
  };

  const buttons = (): HTMLButtonElement[] => {
    TestBed.configureTestingModule({
      imports: [ListenRowComponent, provideTranslocoTesting()],
      providers: provideConnectivityForTest(offline),
    });
    const fixture = TestBed.createComponent(ListenRowComponent);
    fixture.componentRef.setInput('audio', offer);
    fixture.detectChanges();
    return [...(fixture.nativeElement as HTMLElement).querySelectorAll('button')];
  };

  it('offers play and the queue toggle online', () => {
    offline.set(false);
    expect(buttons().map((button) => button.disabled)).toEqual([false, false]);
  });

  it('disables play and the queue toggle offline (#2830)', () => {
    offline.set(true);
    expect(buttons().map((button) => button.disabled)).toEqual([true, true]);
  });

  it('says play needs a connection in place of Listen while offline', () => {
    offline.set(true);
    const [play] = buttons();
    expect(play.querySelector('.listen-label')?.textContent?.trim()).toBe('Needs a connection');
  });

  it('says Listen online', () => {
    offline.set(false);
    const [play] = buttons();
    expect(play.querySelector('.listen-label')?.textContent?.trim()).toBe('Listen');
  });
});
