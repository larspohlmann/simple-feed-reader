import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { AuthService, CurrentUser } from '../auth/auth.service';
import { DigestAvailabilityService } from './digest-availability.service';
import { DigestService } from './digest.service';

function userWith(mailEnabled: boolean, emailVerified: boolean): CurrentUser {
  return { mail: { enabled: mailEnabled }, emailVerified } as CurrentUser;
}

describe('DigestAvailabilityService', () => {
  function serviceFor(currentUser: CurrentUser | null): DigestAvailabilityService {
    TestBed.configureTestingModule({
      providers: [{ provide: AuthService, useValue: { user: signal(currentUser) } }],
    });
    return TestBed.inject(DigestAvailabilityService);
  }

  const stateFor = (currentUser: CurrentUser | null) => serviceFor(currentUser).state();

  function digestOnFor(currentUser: CurrentUser, digestEnabled: boolean): boolean {
    const service = serviceFor(currentUser);
    TestBed.inject(DigestService).enabled.set(digestEnabled);
    return service.digestOn();
  }

  it('is mailDisabled when the instance cannot send mail', () => {
    expect(stateFor(userWith(false, true))).toBe('mailDisabled');
  });

  it('is mailDisabled without a signed-in user', () => {
    expect(stateFor(null)).toBe('mailDisabled');
  });

  it('is unverified when mail is on but the address is not verified', () => {
    expect(stateFor(userWith(true, false))).toBe('unverified');
  });

  it('is ready when mail is on and the address is verified', () => {
    expect(stateFor(userWith(true, true))).toBe('ready');
  });

  it.each([
    { mailEnabled: false, digestEnabled: false, digestOn: false },
    { mailEnabled: false, digestEnabled: true, digestOn: false },
    { mailEnabled: true, digestEnabled: false, digestOn: false },
    { mailEnabled: true, digestEnabled: true, digestOn: true },
  ])(
    'says digestOn $digestOn with mail $mailEnabled and the digest $digestEnabled',
    ({ mailEnabled, digestEnabled, digestOn }) => {
      expect(digestOnFor(userWith(mailEnabled, true), digestEnabled)).toBe(digestOn);
    },
  );

  it('says the digest is on with an unverified address', () => {
    expect(digestOnFor(userWith(true, false), true)).toBe(true);
  });
});
