import { detectSendDevice } from './send-device';

const IPHONE =
  'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
const MAC =
  'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
const ANDROID =
  'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36';
const WINDOWS =
  'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

describe('detectSendDevice', () => {
  it('names an iPhone apple-mobile', () => {
    expect(detectSendDevice({ userAgent: IPHONE, maxTouchPoints: 5 })).toBe('apple-mobile');
  });

  it('names an iPad, which reports a Mac user agent with touch, apple-mobile', () => {
    expect(detectSendDevice({ userAgent: MAC, maxTouchPoints: 5 })).toBe('apple-mobile');
  });

  it('names an Android phone android', () => {
    expect(detectSendDevice({ userAgent: ANDROID, maxTouchPoints: 5 })).toBe('android');
  });

  it('names a Mac without touch and a Windows PC desktop', () => {
    expect(detectSendDevice({ userAgent: MAC, maxTouchPoints: 0 })).toBe('desktop');
    expect(detectSendDevice({ userAgent: WINDOWS, maxTouchPoints: 0 })).toBe('desktop');
  });
});
