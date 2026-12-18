import { buildOpenAddress, buildSubscribeAddress } from './bookmarklet-code';

export const SEND_TARGETS = [
  {
    id: 'open',
    groupKey: 'settings.sendToReader.openGroup',
    nameKey: 'settings.sendToReader.linkName',
    buildAddress: buildOpenAddress,
  },
  {
    id: 'subscribe',
    groupKey: 'settings.sendToReader.subscribeGroup',
    nameKey: 'settings.sendToReader.subscribeLinkName',
    buildAddress: buildSubscribeAddress,
  },
] as const;
