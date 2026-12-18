import { InjectionToken } from '@angular/core';
import { isAppleMobile } from '../../reader/own-instance/app-link-platform';

export type SendDevice = 'desktop' | 'android' | 'apple-mobile';

export function detectSendDevice(
  device: Pick<Navigator, 'userAgent' | 'maxTouchPoints'>,
): SendDevice {
  if (isAppleMobile(device)) return 'apple-mobile';
  return /Android/.test(device.userAgent) ? 'android' : 'desktop';
}

export const SEND_DEVICE = new InjectionToken<SendDevice>('SEND_DEVICE', {
  providedIn: 'root',
  factory: () => detectSendDevice(navigator),
});
