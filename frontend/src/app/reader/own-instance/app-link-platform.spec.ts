import { isAndroid, isAppleMobile } from './app-link-platform';

const IPHONE =
  'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
const MAC =
  'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
const ANDROID =
  'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36';

describe('isAppleMobile', () => {
  it('names an iPhone', () => {
    expect(isAppleMobile({ userAgent: IPHONE, maxTouchPoints: 5 })).toBe(true);
  });

  it('names an iPad, which reports a Mac user agent with touch', () => {
    expect(isAppleMobile({ userAgent: MAC, maxTouchPoints: 5 })).toBe(true);
  });

  it('names neither a Mac nor an Android phone', () => {
    expect(isAppleMobile({ userAgent: MAC, maxTouchPoints: 0 })).toBe(false);
    expect(isAppleMobile({ userAgent: ANDROID, maxTouchPoints: 5 })).toBe(false);
  });
});

describe('isAndroid', () => {
  it('names an Android phone', () => {
    expect(isAndroid({ userAgent: ANDROID })).toBe(true);
  });

  it('names neither an iPhone nor a Mac', () => {
    expect(isAndroid({ userAgent: IPHONE })).toBe(false);
    expect(isAndroid({ userAgent: MAC })).toBe(false);
  });
});
