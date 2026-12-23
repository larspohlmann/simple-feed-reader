import { PillTone } from '../../shared/pill/pill.directive';

export function pickRunStatusTone(status: string): PillTone {
  if (status === 'completed') return 'success';
  return status === 'failed' || status === 'cancelled' ? 'danger' : 'filled';
}
