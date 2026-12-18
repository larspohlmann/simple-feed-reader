import { hiddenPlaybackHost } from './hidden-frame';
import { canShowPlaybackVideo, hidePlaybackVideo, showPlaybackVideo } from './video-display';

const ANCHOR_POSITIONING = ['position-anchor', '--a'];
const ANCHOR_SIZE = ['width', 'anchor-size(width)'];

function supporting(...supported: string[][]): jest.Mock {
  return jest.fn((property: string, value: string) =>
    supported.some(([name, text]) => name === property && text === value),
  );
}

describe('video display', () => {
  const original = window.CSS;

  afterEach(() => {
    Object.defineProperty(window, 'CSS', { value: original, configurable: true });
    document.body.innerHTML = '';
  });

  function stubCss(css: unknown): void {
    Object.defineProperty(window, 'CSS', { value: css, configurable: true });
  }

  it('needs anchor positioning and anchor-size', () => {
    const both = supporting(ANCHOR_POSITIONING, ANCHOR_SIZE);
    stubCss({ supports: both });
    expect(canShowPlaybackVideo()).toBe(true);
    expect(both).not.toHaveBeenCalledWith('position-visibility', expect.anything());

    stubCss({ supports: supporting(ANCHOR_POSITIONING) });
    expect(canShowPlaybackVideo()).toBe(false);

    stubCss({ supports: supporting(ANCHOR_SIZE) });
    expect(canShowPlaybackVideo()).toBe(false);

    stubCss(undefined);
    expect(canShowPlaybackVideo()).toBe(false);
  });

  it("toggles the hidden host's shown state", () => {
    showPlaybackVideo();
    expect(hiddenPlaybackHost().classList.contains('shown')).toBe(true);

    hidePlaybackVideo();
    expect(hiddenPlaybackHost().classList.contains('shown')).toBe(false);
  });

  it('creates no host when hiding without one', () => {
    hidePlaybackVideo();

    expect(document.body.querySelector('.hidden-playback')).toBeNull();
  });
});
