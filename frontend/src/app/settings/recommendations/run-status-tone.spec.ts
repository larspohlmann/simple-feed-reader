import { PillTone } from '../../shared/pill/pill.directive';
import { DebugLogRunStatus } from '../settings.models';
import { pickRunStatusTone } from './run-status-tone';

describe('pickRunStatusTone', () => {
  it.each<[DebugLogRunStatus, PillTone]>([
    ['completed', 'success'],
    ['failed', 'danger'],
    ['cancelled', 'danger'],
    ['running', 'filled'],
    ['pending', 'filled'],
  ])('shows a %s run as %s', (status, tone) => {
    expect(pickRunStatusTone(status)).toBe(tone);
  });
});
