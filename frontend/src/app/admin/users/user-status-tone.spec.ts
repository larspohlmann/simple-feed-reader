import { PillTone } from '../../shared/pill/pill.directive';
import { AdminUserStatus } from '../admin.models';
import { pickUserStatusTone } from './user-status-tone';

describe('pickUserStatusTone', () => {
  it.each<[AdminUserStatus, PillTone]>([
    ['active', 'success'],
    ['pending_approval', 'warning'],
    ['pending_verification', 'warning'],
    ['suspended', 'danger'],
    ['rejected', 'danger'],
  ])('tones %s as %s', (status, tone) => {
    expect(pickUserStatusTone(status)).toBe(tone);
  });
});
