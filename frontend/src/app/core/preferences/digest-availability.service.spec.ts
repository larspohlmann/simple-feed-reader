import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { AuthService, CurrentUser } from '../auth/auth.service';
import { DigestAvailabilityService } from './digest-availability.service';

function userWith(mailEnabled: boolean, emailVerified: boolean): CurrentUser {
  return { mail: { enabled: mailEnabled }, emailVerified } as CurrentUser;
}

describe('DigestAvailabilityService', () => {
  function stateFor(currentUser: CurrentUser | null) {
    TestBed.configureTestingModule({
      providers: [{ provide: AuthService, useValue: { user: signal(currentUser) } }],
    });
    return TestBed.inject(DigestAvailabilityService).state();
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
});
