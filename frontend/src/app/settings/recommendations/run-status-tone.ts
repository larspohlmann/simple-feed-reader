import { PillTone } from '../../shared/pill/pill.directive';
import { DebugLogRunStatus } from '../settings.models';

export function pickRunStatusTone(status: DebugLogRunStatus): PillTone {
  switch (status) {
    case 'completed':
      return 'success';
    case 'failed':
    case 'cancelled':
      return 'danger';
    case 'pending':
    case 'running':
      return 'filled';
  }
}
