import { PillTone } from '../../shared/pill/pill.directive';
import { AdminUserStatus } from '../admin.models';

export function pickUserStatusTone(status: AdminUserStatus): PillTone {
  switch (status) {
    case 'active':
      return 'success';
    case 'pending_approval':
    case 'pending_verification':
      return 'warning';
    case 'suspended':
    case 'rejected':
      return 'danger';
  }
}
