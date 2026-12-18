import { buildOpenAddress, buildSubscribeAddress } from './bookmarklet-code';
import { SEND_TARGETS } from './send-targets';

const BASE_URI = 'https://reader.example/app/';

describe('SEND_TARGETS', () => {
  it('lists opening before subscribing', () => {
    expect(SEND_TARGETS.map((target) => target.id)).toEqual(['open', 'subscribe']);
  });

  it('builds each target its own reader address', () => {
    const [open, subscribe] = SEND_TARGETS;

    expect(open.buildAddress(BASE_URI)).toBe(buildOpenAddress(BASE_URI));
    expect(subscribe.buildAddress(BASE_URI)).toBe(buildSubscribeAddress(BASE_URI));
  });
});
