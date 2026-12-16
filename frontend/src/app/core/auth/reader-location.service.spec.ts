import { TestBed } from '@angular/core/testing';
import { NavigationEnd, Router } from '@angular/router';
import { Subject } from 'rxjs';
import { jwtWith } from '../../../testing/jwt-testing';
import { TokenStore } from './token.store';
import { ReaderLocationService } from './reader-location.service';

describe('ReaderLocationService', () => {
  let events: Subject<unknown>;

  const build = (): ReaderLocationService => TestBed.inject(ReaderLocationService);

  beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    events = new Subject<unknown>();
    TestBed.configureTestingModule({
      providers: [{ provide: Router, useValue: { events } }],
    });
  });

  it('restores a reader and pending sign-in URL after a reload', () => {
    const initial = build();
    initial.rememberAttemptedReaderUrl('/?tag=17&entry=42-example#comments');

    TestBed.resetTestingModule();
    events = new Subject<unknown>();
    TestBed.configureTestingModule({
      providers: [{ provide: Router, useValue: { events } }],
    });

    const restored = build();
    expect(restored.savedReaderUrl()).toBe('/?tag=17&entry=42-example#comments');
    expect(restored.consumeSignInReturnUrl()).toBe('/?tag=17&entry=42-example#comments');
  });

  it('discards an address stored before it named its account', () => {
    sessionStorage.setItem('sfr.reader-location.sign-in-return', '/?tag=17');

    expect(build().consumeSignInReturnUrl()).toBe('/');
  });

  it('discards invalid stored URLs after a reload', () => {
    const stored = (url: string): string => JSON.stringify({ url, userId: null });
    sessionStorage.setItem('sfr.reader-location.current', stored('https://example.test'));
    sessionStorage.setItem('sfr.reader-location.sign-in-return', stored('/settings/organise'));

    const service = build();

    expect(service.savedReaderUrl()).toBe('/');
    expect(service.consumeSignInReturnUrl()).toBe('/');
  });

  it('remembers the final URL of a successful reader navigation', () => {
    const service = build();

    events.next(new NavigationEnd(1, '/temporary', '/?tag=17&entry=42-example#comments'));

    expect(service.savedReaderUrl()).toBe('/?tag=17&entry=42-example#comments');
  });

  it('keeps the last reader URL when a navigation ends outside the reader', () => {
    const service = build();
    events.next(new NavigationEnd(1, '/?tag=17', '/?tag=17'));

    events.next(new NavigationEnd(2, '/settings', '/settings'));
    events.next(new NavigationEnd(3, '/discover', '/discover'));

    expect(service.savedReaderUrl()).toBe('/?tag=17');
  });

  it('rejects external and non-reader URLs without replacing remembered destinations', () => {
    const service = build();
    service.rememberAttemptedReaderUrl('/?tag=17&entry=42-example#comments');

    for (const url of [
      'https://example.test',
      '//example.test',
      '/settings',
      '/discover',
      '/login',
    ]) {
      service.rememberAttemptedReaderUrl(url);
    }

    expect(service.savedReaderUrl()).toBe('/?tag=17&entry=42-example#comments');
    expect(service.consumeSignInReturnUrl()).toBe('/?tag=17&entry=42-example#comments');
  });

  it('uses the saved reader URL as the pending destination after a session expires', () => {
    const service = build();
    events.next(new NavigationEnd(1, '/?tag=17', '/?tag=17&entry=42-example#comments'));

    service.rememberSavedReaderUrlForSignIn();

    expect(service.consumeSignInReturnUrl()).toBe('/?tag=17&entry=42-example#comments');
    expect(service.consumeSignInReturnUrl()).toBe('/');
  });

  it('returns to the page an address asked to open', () => {
    const url = '/?open=https%3A%2F%2Fexample.com%2Fa%3Fid%3D7%26x%3Da%2520b%23part';
    const service = build();

    service.rememberAttemptedReaderUrl(url);

    expect(service.consumeSignInReturnUrl()).toBe(url);
  });

  describe('between accounts (#2999)', () => {
    const PAGE = '/?link=token~https://private.test/page';

    const signIn = (userId: number): void => TestBed.inject(TokenStore).set(jwtWith({ userId }));
    const signOut = (): void => TestBed.inject(TokenStore).clear();

    function readAs(userId: number, url: string): ReaderLocationService {
      const service = build();
      signIn(userId);
      events.next(new NavigationEnd(1, url, url));
      return service;
    }

    it('returns the account whose session expired to its page', () => {
      const service = readAs(1, PAGE);
      signOut();
      service.rememberSavedReaderUrlForSignIn();

      signIn(1);

      expect(service.consumeSignInReturnUrl()).toBe(PAGE);
    });

    it('drops the page when another account signs in, for good', () => {
      const service = readAs(1, PAGE);
      signOut();
      service.rememberSavedReaderUrlForSignIn();

      signIn(2);
      expect(service.consumeSignInReturnUrl()).toBe('/');
      expect(service.savedReaderUrl()).toBe('/');

      signIn(1);
      expect(service.consumeSignInReturnUrl()).toBe('/');
    });

    it('remembers the owner through a reload, as an OAuth sign-in causes', () => {
      readAs(1, PAGE).rememberSavedReaderUrlForSignIn();

      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        providers: [{ provide: Router, useValue: { events } }],
      });
      const restored = build();
      signIn(2);

      expect(restored.consumeSignInReturnUrl()).toBe('/');
    });

    it('keeps the owner when the browser goes back to the page signed out', () => {
      const service = readAs(1, PAGE);
      signOut();
      service.rememberAttemptedReaderUrl(PAGE);

      signIn(2);

      expect(service.consumeSignInReturnUrl()).toBe('/');
    });

    it('hands an address opened signed out to whoever signs in', () => {
      const service = readAs(1, PAGE);
      signOut();
      service.rememberAttemptedReaderUrl('/?open=https%3A%2F%2Fexample.com');

      signIn(2);

      expect(service.consumeSignInReturnUrl()).toBe('/?open=https%3A%2F%2Fexample.com');
    });

    it('never makes a page of the account before the destination of an expired session', () => {
      const service = readAs(1, PAGE);
      signIn(2);
      service.rememberSavedReaderUrlForSignIn();

      expect(service.consumeSignInReturnUrl()).toBe('/');
    });
  });

  it('clears only the pending sign-in destination', () => {
    const service = build();
    service.rememberAttemptedReaderUrl('/?tag=17');

    service.clearSignInReturnUrl();

    expect(service.savedReaderUrl()).toBe('/?tag=17');
    expect(service.consumeSignInReturnUrl()).toBe('/');
  });

  it('falls back to the reader root when no stored destination is available', () => {
    const service = build();

    expect(service.savedReaderUrl()).toBe('/');
    expect(service.consumeSignInReturnUrl()).toBe('/');
  });

  it('survives unavailable session storage', () => {
    TestBed.inject(TokenStore);
    const getItem = jest.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('storage blocked');
    });

    expect(() => build()).not.toThrow();
    getItem.mockRestore();

    const setItem = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('storage blocked');
    });
    const removeItem = jest.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => {
      throw new Error('storage blocked');
    });
    const service = build();

    expect(() => service.rememberAttemptedReaderUrl('/?tag=17')).not.toThrow();
    expect(service.savedReaderUrl()).toBe('/?tag=17');
    expect(service.consumeSignInReturnUrl()).toBe('/?tag=17');
    expect(() => service.clearSignInReturnUrl()).not.toThrow();

    setItem.mockRestore();
    removeItem.mockRestore();
  });
});
