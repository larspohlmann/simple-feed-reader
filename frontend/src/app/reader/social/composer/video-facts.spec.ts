import { readVideoFacts } from './video-facts';

const NO_FACTS = { width: null, height: null, durationMs: null, preview: null };
const file = new File(['x'], 'clip.mov', { type: 'video/quicktime' });

interface Metadata {
  videoWidth: number;
  videoHeight: number;
  duration: number;
}

describe('readVideoFacts', () => {
  let video: HTMLVideoElement;
  let drawImage: jest.Mock;
  let revoke: jest.Mock;

  const announce = (metadata: Metadata) => {
    for (const [name, value] of Object.entries(metadata)) {
      Object.defineProperty(video, name, { configurable: true, value });
    }
    video.dispatchEvent(new Event('loadedmetadata'));
  };
  const load = (metadata: Metadata) => {
    announce(metadata);
    video.dispatchEvent(new Event('loadeddata'));
  };
  const seeked = () => video.dispatchEvent(new Event('seeked'));
  const released = () => {
    expect(revoke).toHaveBeenCalledWith('blob:clip');
    expect(video.hasAttribute('src')).toBe(false);
  };

  beforeEach(() => {
    revoke = jest.fn();
    URL.createObjectURL = jest.fn().mockReturnValue('blob:clip');
    URL.revokeObjectURL = revoke;
    drawImage = jest.fn();
    jest.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => undefined);
    jest
      .spyOn(HTMLCanvasElement.prototype, 'getContext')
      .mockReturnValue({ drawImage } as unknown as CanvasRenderingContext2D);
    jest
      .spyOn(HTMLCanvasElement.prototype, 'toDataURL')
      .mockReturnValue('data:image/jpeg;base64,frame');
    const createElement = document.createElement.bind(document);
    jest.spyOn(document, 'createElement').mockImplementation((tag: string) => {
      const element = createElement(tag);
      if (tag === 'video') video = element as HTMLVideoElement;
      return element;
    });
  });

  afterEach(() => {
    jest.restoreAllMocks();
    jest.useRealTimers();
  });

  it('reads size and duration and draws a frame 200 px wide', async () => {
    const facts = readVideoFacts(file);
    load({ videoWidth: 1920, videoHeight: 1080, duration: 42.0004 });
    seeked();

    await expect(facts).resolves.toEqual({
      width: 1920,
      height: 1080,
      durationMs: 42_000,
      preview: 'data:image/jpeg;base64,frame',
    });
    expect(drawImage).toHaveBeenCalledWith(video, 0, 0, 200, 113);
    released();
  });

  it('seeks only once the first frame is loaded', () => {
    void readVideoFacts(file);
    announce({ videoWidth: 640, videoHeight: 360, duration: 2 });
    expect(video.currentTime).toBe(0);

    video.dispatchEvent(new Event('loadeddata'));

    expect(video.currentTime).toBeGreaterThan(0);
  });

  it('draws a very wide video at least 1 px high', async () => {
    const facts = readVideoFacts(file);
    load({ videoWidth: 4000, videoHeight: 5, duration: 1 });
    seeked();

    await facts;

    expect(drawImage).toHaveBeenCalledWith(video, 0, 0, 200, 1);
  });

  it('never draws a frame wider than the video', async () => {
    const facts = readVideoFacts(file);
    load({ videoWidth: 120, videoHeight: 90, duration: 1 });
    seeked();

    await facts;

    expect(drawImage).toHaveBeenCalledWith(video, 0, 0, 120, 90);
  });

  it('has no size and no frame for a video without a picture', async () => {
    const facts = readVideoFacts(file);
    load({ videoWidth: 0, videoHeight: 0, duration: 3 });
    seeked();

    await expect(facts).resolves.toEqual({ ...NO_FACTS, durationMs: 3000 });
    expect(drawImage).not.toHaveBeenCalled();
  });

  it.each([Infinity, NaN])('has no duration for %s seconds', async (duration) => {
    const facts = readVideoFacts(file);
    load({ videoWidth: 0, videoHeight: 0, duration });
    seeked();

    await expect(facts).resolves.toEqual(NO_FACTS);
  });

  it('keeps what it read when the frame cannot be drawn', async () => {
    drawImage.mockImplementation(() => {
      throw new Error('no canvas');
    });
    const facts = readVideoFacts(file);
    load({ videoWidth: 640, videoHeight: 360, duration: 2 });
    seeked();

    await expect(facts).resolves.toEqual({
      width: 640,
      height: 360,
      durationMs: 2000,
      preview: null,
    });
  });

  it('answers nulls for a file the browser cannot decode', async () => {
    const facts = readVideoFacts(file);
    video.dispatchEvent(new Event('error'));

    await expect(facts).resolves.toEqual(NO_FACTS);
    released();
  });

  it('gives up after 5 seconds', async () => {
    jest.useFakeTimers();
    let answer: unknown;
    void readVideoFacts(file).then((facts) => (answer = facts));

    await jest.advanceTimersByTimeAsync(4999);
    expect(answer).toBeUndefined();
    await jest.advanceTimersByTimeAsync(1);

    expect(answer).toEqual(NO_FACTS);
    released();
  });

  it('keeps size and length when it gives up before a frame came', async () => {
    jest.useFakeTimers();
    const facts = readVideoFacts(file);
    announce({ videoWidth: 640, videoHeight: 360, duration: 2 });

    await jest.advanceTimersByTimeAsync(5000);

    await expect(facts).resolves.toEqual({
      width: 640,
      height: 360,
      durationMs: 2000,
      preview: null,
    });
    released();
  });

  it('leaves no timer behind once it answered', () => {
    jest.useFakeTimers();
    void readVideoFacts(file);

    video.dispatchEvent(new Event('error'));

    expect(jest.getTimerCount()).toBe(0);
  });
});
