import { Provider } from '@angular/core';
import { ShareRequest } from '../share-target/share-request.service';
import { SubscribeRequest } from './subscribe-request.service';
import { UrlOpener } from './url-opener.service';

export function provideAddressRequests(): Provider[] {
  return [UrlOpener, SubscribeRequest, ShareRequest];
}
