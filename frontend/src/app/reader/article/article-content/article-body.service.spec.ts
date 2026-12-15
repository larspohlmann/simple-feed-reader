import {
  ApplicationRef,
  ElementRef,
  EnvironmentInjector,
  NgZone,
  createEnvironmentInjector,
  signal,
} from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { articleHost } from '../../../../testing/article-host-testing';
import { stubScrollIntoView } from '../../../../testing/article-islands-testing';
import {
  deliverMessage,
  messagesOf,
  recordPosts,
} from '../../../../testing/frame-playback-testing';
import { openReaderPanels } from '../../../../testing/reader-panel-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { neverRecoveringImageProxy } from '../../../../testing/image-proxy-testing';
import { fakeHls, firstPlay, resetFakeHls } from '../../../../testing/hls-testing';
import { ArticleBody } from './article-body.service';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import { PlayingMedium } from '../../media/autoplay/autoplay-player';
import { SocialNetworkName } from '../../../core/social-network';
import { ChapterDto } from '../../models';
import { embedTrackOrigin, EmbedTrackOrigin } from '../../audio/embed-track';
import { AudioPlayerService, AudioTrack } from '../../audio-player.service';
import { anEntry } from '../../../../testing/entry-testing';
import { Observable, Subject, of, throwError } from 'rxjs';
import { TrackDetails, chaptersOnly } from '../../audio/audio-track';
import { EmbedDetailsApi } from '../../embed-details-api';
import { EmbedMedia } from '../../audio/embed-media';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { aMastodonAccount } from '../../../../testing/social-accounts-testing';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { SocialAccountRefDto } from '../../social-feed';
import { fakeStoredImages } from '../../../../testing/stored-images-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

jest.mock('hls.js', () => jest.requireActual('../../../../testing/hls-testing').fakeHlsModule);

const VIDEO = '<video controls src="https://x.test/clip.mp4"></video>';
const STREAM = '<video controls src="https://x.test/master.m3u8"></video>';
const YOUTUBE =
  '<a href="https://www.youtube-nocookie.com/embed/JsBZOcqZerk">Video</a><p>Notes</p>';
const VIDEO_URL = 'https://www.youtube.com/watch?v=JsBZOcqZerk';
const API_FRAME_URL = `https://www.youtube-nocookie.com/embed/JsBZOcqZerk?enablejsapi=1&origin=${encodeURIComponent(window.location.origin)}`;
const CHAPTERS: ChapterDto[] = [
  { startSeconds: 0, title: 'Intro' },
  { startSeconds: 256, title: 'How it works' },
];
const WIDGET_URL =
  'https://w.soundcloud.com/player/?url=https%3A%2F%2Fapi.soundcloud.com%2Ftracks%2F123456789';
const SOUNDCLOUD = `<a href="${WIDGET_URL}">Track</a>`;
const OTHER_VIDEO_URL = 'https://www.youtube.com/watch?v=aaaaaaaaaaa';
const OTHER_YOUTUBE = '<a href="https://www.youtube-nocookie.com/embed/aaaaaaaaaaa">Other</a>';
const VIDEO_CHAPTERS: ChapterDto[] = [
  { startSeconds: 0, title: 'Opening' },
  { startSeconds: 61, title: 'Q&A' },
];
const TRACK_CHAPTERS: ChapterDto[] = [
  { startSeconds: 0, title: 'Side A' },
  { startSeconds: 120, title: 'Side B' },
];
const NO_DETAILS = chaptersOnly([]);
const TRACK_DETAILS: TrackDetails = {
  title: 'Catching Flies',
  durationSeconds: null,
  chapters: TRACK_CHAPTERS,
  artworkUrl: null,
};
const EPISODE: AudioTrack = {
  url: 'https://x.test/ep.mp3',
  title: 'Ep',
  faviconUrl: null,
  imageUrl: null,
  durationInSeconds: 600,
};

stubScrollIntoView();

describe('ArticleBody', () => {
  let imageProxy: ReturnType<typeof neverRecoveringImageProxy>;
  let injector: EnvironmentInjector;
  let pageLayer: PageLayer;
  let decorated: jest.Mock<void, [HTMLElement]>;
  let content: HTMLElement;
  let autoplay: { nowPlaying: jest.Mock; stopped: jest.Mock };
  let embedDetails: jest.Mock<Observable<TrackDetails>, [EmbedMedia]>;
  const html = signal('');
  const chapters = signal<ChapterDto[]>([]);
  const audioTrack = signal<AudioTrack | null>(null);
  const origin = signal<EmbedTrackOrigin | null>(null);
  const accounts = signal<SocialAccountRefDto[]>([]);
  const lemmyHosts = signal<readonly string[]>([]);

  function connectBody(body: string, network: SocialNetworkName | null = null): void {
    content = articleHost(body);
    html.set(body);
    decorated = jest.fn();
    injector.get(ArticleBody).connect({
      content: signal(new ElementRef(content)),
      html,
      pageUrl: () => 'https://news.test/story',
      network: () => network,
      enclosureUrl: () => null,
      chapters,
      audioTrack,
      origin,
      decorated,
    });
    TestBed.tick();
  }

  async function playBodyStream(): Promise<void> {
    connectBody(STREAM);
    document.body.append(content);
    await Promise.resolve();
    await firstPlay(content.querySelector('video')!);
  }

  function playBodyVideo(): HTMLVideoElement {
    const video = content.querySelector('video')!;
    Object.defineProperty(video, 'paused', { configurable: true, value: false });
    video.dispatchEvent(new Event('play'));
    return video;
  }

  const pressT = (): void => {
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 't', cancelable: true }));
  };
  const cinemaWidened = (): boolean =>
    content.querySelector('.reader-cinema')!.classList.contains('reader-cinema--on');

  beforeEach(() => {
    localStorage.clear();
    chapters.set([]);
    audioTrack.set(null);
    origin.set(null);
    accounts.set([]);
    lemmyHosts.set([]);
    imageProxy = neverRecoveringImageProxy();
    embedDetails = jest.fn<Observable<TrackDetails>, [EmbedMedia]>(() => of(NO_DETAILS));
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(),
        provideAccountIdentity(),
        {
          provide: SubscriptionsStore,
          useValue: { lemmyHosts, socialAccounts: accounts },
        },
        { provide: ImageProxyService, useValue: imageProxy },
        { provide: EmbedDetailsApi, useValue: { detailsOf: embedDetails } },
        fakeStoredImages({ 'https://x.test/stored.jpg': 'blob:app/stored' }).provider,
      ],
    });
    autoplay = { nowPlaying: jest.fn(), stopped: jest.fn() };
    pageLayer = new PageLayer(document.createElement('div'));
    injector = createEnvironmentInjector(
      [
        ArticleBody,
        ArticleLightbox,
        { provide: ListAutoplayCoordinator, useValue: autoplay },
        { provide: PageLayer, useValue: pageLayer },
      ],
      TestBed.inject(EnvironmentInjector),
    );
  });

  afterEach(() => {
    if (!injector.destroyed) injector.destroy();
    document.body.innerHTML = '';
  });

  it('hands nothing on when destroyed before the decoration runs', async () => {
    connectBody('<a href="https://ext.test/z">ext</a>');

    injector.destroy();
    await Promise.resolve();

    expect(decorated).not.toHaveBeenCalled();
  });

  it("puts a narration toggle above a narrated body's player", async () => {
    connectBody('<p>x</p><audio class="reader-narration" src="https://x.test/n.mp3"></audio>');

    await Promise.resolve();

    expect(content.querySelector('app-narration-toggle + audio.reader-narration')).not.toBeNull();
  });

  it('decorates the body once it renders, then hands it on', async () => {
    connectBody('<a href="https://ext.test/z">ext</a>');
    expect(decorated).not.toHaveBeenCalled();

    await Promise.resolve();

    expect(content.querySelector('a')!.target).toBe('_blank');
    expect(decorated).toHaveBeenCalledWith(content);
  });

  it('decorates again when the rendered HTML changes', async () => {
    connectBody('<p>Feed.</p>');
    await Promise.resolve();

    html.set('<p>Reader.</p>');
    TestBed.tick();
    await Promise.resolve();

    expect(decorated).toHaveBeenCalledTimes(2);
  });

  it("marks the rendered body's pictures for the lightbox", async () => {
    connectBody('<img src="https://x.test/a.jpg">');
    Object.defineProperty(content.querySelector('img')!, 'complete', { value: false });

    await Promise.resolve();

    expect(content.querySelector('img')!.classList).toContain('lightbox-picture');
  });

  it('shows a stored body picture from the device before marking it for the lightbox', async () => {
    connectBody('<img data-stored-src="https://x.test/stored.jpg">');
    const image = content.querySelector('img')!;
    Object.defineProperty(image, 'complete', { value: false });

    await new Promise((resolve) => setTimeout(resolve));

    expect(image.getAttribute('src')).toBe('blob:app/stored');
    expect(image.classList).toContain('lightbox-picture');
    expect(decorated).toHaveBeenCalledWith(content);
  });

  it('closes the open lightbox when the body re-renders', async () => {
    const forgetBody = jest.spyOn(injector.get(ArticleLightbox), 'forgetBody');
    connectBody('<p>Feed.</p>');
    await Promise.resolve();
    expect(forgetBody).not.toHaveBeenCalled();

    html.set('<p>Reader.</p>');
    TestBed.tick();

    expect(forgetBody).toHaveBeenCalledWith(content);
  });

  it("opens a mention on the reader's instance once the account arrives after the body rendered", async () => {
    connectBody('<a href="https://mastodon.social/@bob">@bob</a>', 'mastodon');
    await Promise.resolve();
    expect(content.querySelector('a')!.getAttribute('href')).toBe('https://mastodon.social/@bob');

    accounts.set([aMastodonAccount('https://home.example')]);
    TestBed.tick();
    await Promise.resolve();

    expect(content.querySelector('a')!.getAttribute('href')).toBe(
      `https://home.example/authorize_interaction?uri=${encodeURIComponent('https://mastodon.social/@bob')}`,
    );
  });

  it('moves a Lemmy link in an article once the Lemmy account and hosts arrive', async () => {
    connectBody('<p><a href="https://lemmy.world/c/rust">a community</a></p>');
    await Promise.resolve();

    accounts.set([
      { id: 9, network: 'lemmy', handle: 'me', status: 'connected', serviceUrl: 'https://l.home' },
    ]);
    lemmyHosts.set(['lemmy.world']);
    TestBed.tick();
    await Promise.resolve();

    expect(content.querySelector('a')!.getAttribute('href')).toBe(
      'https://l.home/c/rust@lemmy.world',
    );
  });

  it('does not decorate the body again when the account arrives', async () => {
    connectBody('<a href="https://mastodon.social/@bob">@bob</a>', 'mastodon');
    await Promise.resolve();

    accounts.set([aMastodonAccount('https://home.example')]);
    TestBed.tick();
    await Promise.resolve();

    expect(decorated).toHaveBeenCalledTimes(1);
  });

  it('destroys the list under a video when the HTML changes, leaving none behind', async () => {
    const appRef = TestBed.inject(ApplicationRef);
    const baseline = appRef.viewCount;
    chapters.set(CHAPTERS);
    connectBody(YOUTUBE);
    document.body.append(content);
    await Promise.resolve();
    expect(content.querySelectorAll('app-embed-chapters.reader-island')).toHaveLength(1);
    expect(content.querySelectorAll('app-player-bar.reader-island')).toHaveLength(1);
    expect(appRef.viewCount).toBe(baseline + 2);

    html.set('<p>Reader.</p>');
    content.innerHTML = '<p>Reader.</p>';
    chapters.set([]);
    TestBed.tick();
    await Promise.resolve();

    expect(appRef.viewCount).toBe(baseline);
    expect(content.querySelectorAll('.reader-island')).toHaveLength(0);
    expect(document.querySelectorAll('app-embed-chapters, app-player-bar')).toHaveLength(0);
    content.remove();
  });

  it('hands a failed body image to the proxy', () => {
    connectBody('<img src="https://www.oxmoxhh.de/cover.png" alt="">');
    const image = content.querySelector('img')!;

    image.dispatchEvent(new Event('error'));

    expect(imageProxy.attempts).toEqual([image]);
  });

  it('hides a body video the browser cannot play behind a link to the original page', () => {
    connectBody(VIDEO);
    const video = content.querySelector('video')!;

    video.dispatchEvent(new Event('error'));

    expect(video.classList.contains('reader-video--unplayable')).toBe(true);
    const link = content.querySelector<HTMLAnchorElement>('app-link-card a')!;
    expect(link.href).toBe('https://news.test/story');
    expect(link.querySelector('strong')!.textContent).toBe("This video can't play in your browser");
  });

  it("leaves an island's own image to its island, not the body's proxy recovery", () => {
    connectBody('<video src="https://cdn.test/clip.mp4" poster="https://cdn.test/p.jpg"></video>');
    content.querySelector('video')!.dispatchEvent(new Event('error'));
    const poster = content.querySelector('app-link-card img')!;

    poster.dispatchEvent(new Event('error'));

    expect(imageProxy.attempts.filter((image) => image === poster)).toHaveLength(1);
    expect(content.querySelector('app-link-card img')).toBe(poster);
  });

  it('keeps the card first and the player bar after the video through a chapters-only re-render', async () => {
    connectBody(VIDEO);
    await Promise.resolve();
    content.querySelector('video')!.dispatchEvent(new Event('error'));
    const before = content.querySelector('app-link-card');

    chapters.set(CHAPTERS);
    TestBed.tick();
    await Promise.resolve();

    expect(content.querySelector('app-link-card')).not.toBe(before);
    expect(content.querySelectorAll('app-link-card')).toHaveLength(1);
    const box = content.querySelector('.reader-cinema')!;
    expect(box.firstElementChild!.matches('app-link-card')).toBe(true);
    expect(box.querySelector('video')!.nextElementSibling!.matches('app-player-bar')).toBe(true);
  });

  it('widens the video on the t key', async () => {
    connectBody(VIDEO);
    await Promise.resolve();

    pressT();

    expect(cinemaWidened()).toBe(true);
  });

  it('the cinema key leaves a covered article alone', async () => {
    connectBody(YOUTUBE);
    await Promise.resolve();

    pageLayer.pinAt(0);
    pressT();
    expect(cinemaWidened()).toBe(false);

    pageLayer.unpin();
    pressT();
    expect(cinemaWidened()).toBe(true);
  });

  describe('going quiet', () => {
    const VIMEO = '<a href="https://player.vimeo.com/video/76979871">Film</a>';

    it('reloads every embed in place, whoever provides it', async () => {
      connectBody(YOUTUBE + SOUNDCLOUD + VIMEO);
      document.body.append(content);
      await Promise.resolve();
      const frames = Array.from(content.querySelectorAll('iframe'));
      const windows = frames.map((frame) => frame.contentWindow);
      const sources = frames.map((frame) => frame.getAttribute('src'));
      expect(frames).toHaveLength(3);

      injector.get(ArticleBody).quiet();

      expect(Array.from(content.querySelectorAll('iframe'))).toEqual(frames);
      expect(frames.map((frame) => frame.getAttribute('src'))).toEqual(sources);
      frames.forEach((frame, index) => {
        expect(frame.contentWindow).not.toBeNull();
        expect(frame.contentWindow === windows[index]).toBe(false);
      });
    });

    it('leaves a frame without a source alone', async () => {
      connectBody('<p>Text</p>');
      content.innerHTML = '<div class="reader-embed"><iframe></iframe></div>';
      document.body.append(content);
      const frame = content.querySelector('iframe')!;
      const window = frame.contentWindow;

      injector.get(ArticleBody).quiet();

      expect(frame.contentWindow === window).toBe(true);
    });

    it('holds a chapter tapped after it until the reloaded video is ready', async () => {
      chapters.set(CHAPTERS);
      connectBody(YOUTUBE);
      document.body.append(content);
      await Promise.resolve();
      const frame = content.querySelector('iframe')!;
      const ready = (): void =>
        deliverMessage(
          frame,
          JSON.stringify({ event: 'onReady' }),
          'https://www.youtube-nocookie.com',
        );
      ready();
      openReaderPanels(content);

      injector.get(ArticleBody).quiet();
      TestBed.tick();
      const posted = recordPosts(frame);
      content.querySelectorAll<HTMLButtonElement>('.reader-chapters__row')[1].click();
      const seek = expect.objectContaining({ func: 'seekTo', args: [256, true] });
      expect(messagesOf(posted)).not.toContainEqual(seek);

      ready();
      expect(messagesOf(posted)).toContainEqual(seek);
    });
  });

  it('lets go of the body and the document once destroyed', async () => {
    connectBody(VIDEO);
    await Promise.resolve();
    const image = document.createElement('img');
    content.append(image);

    injector.destroy();
    pressT();
    image.dispatchEvent(new Event('error'));

    expect(cinemaWidened()).toBe(false);
    expect(imageProxy.attempts).toEqual([]);
  });

  it('keeps a playing stream while the body stays, and releases it when the HTML changes', async () => {
    resetFakeHls();
    await playBodyStream();

    TestBed.tick();
    expect(fakeHls.destroy).not.toHaveBeenCalled();

    html.set('<p>Reader.</p>');
    TestBed.tick();
    expect(fakeHls.destroy).toHaveBeenCalledTimes(1);
  });

  it('releases the body stream once destroyed', async () => {
    resetFakeHls();
    await playBodyStream();

    injector.destroy();

    expect(fakeHls.destroy).toHaveBeenCalledTimes(1);
  });

  it('releases the mounted islands once destroyed', async () => {
    const appRef = TestBed.inject(ApplicationRef);
    const baseline = appRef.viewCount;
    chapters.set(CHAPTERS);
    connectBody(YOUTUBE);
    document.body.append(content);
    await Promise.resolve();
    expect(appRef.viewCount).toBe(baseline + 2);

    injector.destroy();

    expect(appRef.viewCount).toBe(baseline);
    expect(content.querySelector('.reader-island')).toBeNull();
  });

  describe('its media', () => {
    it('tells the autoplay coordinator when the user plays one', async () => {
      connectBody(VIDEO);
      await Promise.resolve();

      const video = playBodyVideo();

      expect(autoplay.nowPlaying).toHaveBeenCalledTimes(1);
      expect((autoplay.nowPlaying.mock.calls[0][0] as PlayingMedium).element).toBe(video);
    });

    it('hears them outside the Angular zone, so a play runs no change detection', async () => {
      const inAngularZone: boolean[] = [];
      autoplay.nowPlaying.mockImplementation(() => inAngularZone.push(NgZone.isInAngularZone()));
      TestBed.inject(NgZone).run(() => connectBody(VIDEO));
      await Promise.resolve();

      playBodyVideo();

      expect(inAngularZone).toEqual([false]);
    });

    it('lets go of the swapped-out media when the HTML changes', async () => {
      connectBody(VIDEO);
      await Promise.resolve();
      const swappedOut = content.querySelector('video')!;

      content.innerHTML = '<p>Reader.</p>';
      html.set('<p>Reader.</p>');
      TestBed.tick();
      await Promise.resolve();
      content.append(swappedOut);
      playBodyVideo();

      expect(autoplay.stopped).toHaveBeenCalledTimes(1);
      expect(autoplay.nowPlaying).not.toHaveBeenCalled();
    });

    it('lets go of them once destroyed', async () => {
      connectBody(VIDEO);
      await Promise.resolve();

      injector.destroy();
      playBodyVideo();

      expect(autoplay.stopped).toHaveBeenCalledTimes(1);
      expect(autoplay.nowPlaying).not.toHaveBeenCalled();
    });
  });

  describe('its chapters', () => {
    it('lists no episode chapters in the body, its header panel owns them (#1880)', async () => {
      chapters.set(CHAPTERS);
      audioTrack.set(EPISODE);
      connectBody('<p>Notes</p>');
      await Promise.resolve();

      expect(content.querySelector('app-embed-chapters')).toBeNull();
    });

    it('drives a video with chapters through its API player, listing them beneath it', async () => {
      chapters.set(CHAPTERS);
      connectBody(YOUTUBE);
      await Promise.resolve();

      const frame = content.querySelector('iframe')!;
      expect(frame.getAttribute('src')).toBe(API_FRAME_URL);
      expect(frame.closest('.reader-cinema')!.nextElementSibling!.tagName).toBe(
        'APP-EMBED-CHAPTERS',
      );
    });

    it('loads a video without chapters with the player API too, so Listen can pause it', async () => {
      connectBody(YOUTUBE);
      await Promise.resolve();

      expect(content.querySelector('iframe')!.getAttribute('src')).toBe(API_FRAME_URL);
      expect(content.querySelector('app-embed-chapters')).toBeNull();
    });

    it("keeps an episode's chapters on the episode when its notes embed a video", async () => {
      chapters.set(CHAPTERS);
      audioTrack.set(EPISODE);
      connectBody(YOUTUBE);
      await Promise.resolve();

      expect(content.querySelector('iframe')!.getAttribute('src')).toBe(API_FRAME_URL);
      expect(content.querySelector('app-embed-chapters')).toBeNull();
    });

    it('hands the player the chapters of the video it lists, for a copy queued earlier, even when its own details fail', async () => {
      const describeTrack = jest
        .spyOn(TestBed.inject(AudioPlayerService), 'describe')
        .mockImplementation(() => undefined);
      embedDetails.mockImplementation(() => throwError(() => new Error('503')));
      chapters.set(CHAPTERS);
      connectBody(YOUTUBE);
      await Promise.resolve();

      expect(describeTrack.mock.calls).toEqual([[VIDEO_URL, chaptersOnly(CHAPTERS)]]);
    });

    it("gives no video the chapters while they are the episode's", async () => {
      const describeTrack = jest
        .spyOn(TestBed.inject(AudioPlayerService), 'describe')
        .mockImplementation(() => undefined);
      chapters.set(CHAPTERS);
      audioTrack.set(EPISODE);
      connectBody(YOUTUBE);
      await Promise.resolve();

      expect(describeTrack).not.toHaveBeenCalledWith(
        VIDEO_URL,
        expect.objectContaining({ chapters: CHAPTERS }),
      );
    });

    it('lists the chapters under a video when they arrive after the body', async () => {
      connectBody(YOUTUBE);
      await Promise.resolve();
      expect(content.querySelector('app-embed-chapters')).toBeNull();

      chapters.set(CHAPTERS);
      TestBed.tick();
      await Promise.resolve();

      const frame = content.querySelector('iframe')!;
      expect(frame.closest('.reader-cinema')!.nextElementSibling!.tagName).toBe(
        'APP-EMBED-CHAPTERS',
      );
      openReaderPanels(content);
      expect(content.querySelectorAll('.reader-chapters__row')).toHaveLength(CHAPTERS.length);
    });

    it('does not decorate again for an equal chapter list or a changed episode object', async () => {
      chapters.set(CHAPTERS);
      audioTrack.set(EPISODE);
      connectBody('<p>Notes</p>');
      await Promise.resolve();

      chapters.set(CHAPTERS.map((chapter) => ({ ...chapter })));
      audioTrack.set({ ...EPISODE });
      TestBed.tick();
      await Promise.resolve();

      expect(decorated).toHaveBeenCalledTimes(1);
    });
  });

  describe('its embeds', () => {
    const listenButton = (): HTMLButtonElement =>
      content.querySelector<HTMLButtonElement>('.reader-listen__button')!;
    const queueToggle = (): HTMLButtonElement =>
      content.querySelector<HTMLButtonElement>('.reader-listen__button[aria-pressed]')!;

    it('offers Listen under a video once the page gives a track origin', async () => {
      origin.set(embedTrackOrigin(anEntry()));
      connectBody(YOUTUBE);
      await Promise.resolve();

      expect(listenButton()).not.toBeNull();
    });

    it('offers no Listen before the page gives a track origin', async () => {
      connectBody(YOUTUBE);
      await Promise.resolve();

      expect(listenButton()).toBeNull();
    });

    it('sends the video to the player on Listen, and its chapter list follows', async () => {
      const audio = TestBed.inject(AudioPlayerService);
      const play = jest.spyOn(audio, 'play').mockImplementation(() => undefined);
      const playFrom = jest.spyOn(audio, 'playFrom').mockImplementation(() => undefined);
      origin.set(embedTrackOrigin(anEntry({ title: 'The video' })));
      chapters.set(CHAPTERS);
      connectBody(YOUTUBE);
      await Promise.resolve();

      listenButton().click();
      openReaderPanels(content);
      content.querySelectorAll<HTMLButtonElement>('.reader-chapters__row')[1].click();
      TestBed.tick();

      const track = expect.objectContaining({
        url: VIDEO_URL,
        title: 'The video',
        chapters: CHAPTERS,
      });
      expect(play).toHaveBeenCalledWith(track);
      expect(playFrom).toHaveBeenCalledWith(track, 256);
    });

    it('shows the queue toggle pressed while the video is in the playlist', async () => {
      const audio = TestBed.inject(AudioPlayerService);
      origin.set(embedTrackOrigin(anEntry()));
      connectBody(YOUTUBE);
      await Promise.resolve();
      TestBed.tick();
      expect(queueToggle().getAttribute('aria-pressed')).toBe('false');

      queueToggle().click();
      TestBed.tick();

      expect(audio.isQueued(VIDEO_URL)).toBe(true);
      expect(queueToggle().getAttribute('aria-pressed')).toBe('true');
    });

    it('follows a playlist change made outside the body', async () => {
      const audio = TestBed.inject(AudioPlayerService);
      const track: AudioTrack = {
        url: VIDEO_URL,
        title: 'V',
        faviconUrl: null,
        imageUrl: null,
        durationInSeconds: null,
      };
      origin.set(embedTrackOrigin(anEntry()));
      connectBody(YOUTUBE);
      await Promise.resolve();
      TestBed.tick();

      audio.enqueue(track);
      TestBed.tick();
      expect(queueToggle().getAttribute('aria-pressed')).toBe('true');

      audio.dequeue(VIDEO_URL);
      TestBed.tick();
      expect(queueToggle().getAttribute('aria-pressed')).toBe('false');
    });

    it('stops following the playlist once destroyed', async () => {
      const audio = TestBed.inject(AudioPlayerService);
      origin.set(embedTrackOrigin(anEntry()));
      connectBody(YOUTUBE);
      await Promise.resolve();
      TestBed.tick();
      const toggle = queueToggle();

      injector.destroy();
      audio.enqueue({
        url: VIDEO_URL,
        title: 'V',
        faviconUrl: null,
        imageUrl: null,
        durationInSeconds: null,
      });
      TestBed.tick();

      expect(toggle.getAttribute('aria-pressed')).toBe('false');
    });
  });
  describe("its embeds' own details", () => {
    const answers = (byUrl: Record<string, Observable<TrackDetails>>): void => {
      embedDetails.mockImplementation((media) => byUrl[media.url] ?? of(NO_DETAILS));
    };
    const askedUrls = (): string[] => embedDetails.mock.calls.map(([media]) => media.url);
    const listRows = (list: Element): string[] => {
      openReaderPanels(list as HTMLElement);
      return Array.from(list.querySelectorAll('.reader-chapters__row')).map((row) =>
        ['.reader-chapters__time', '.reader-chapters__title']
          .map((part) => row.querySelector(part)?.textContent ?? '')
          .join(''),
      );
    };

    it('asks for every embed and lists the chapters under each', async () => {
      answers({
        [VIDEO_URL]: of({ ...NO_DETAILS, chapters: VIDEO_CHAPTERS }),
        [WIDGET_URL]: of(TRACK_DETAILS),
      });
      connectBody(YOUTUBE + SOUNDCLOUD);
      await Promise.resolve();

      expect(askedUrls()).toEqual([VIDEO_URL, WIDGET_URL]);
      const lists = content.querySelectorAll('app-embed-chapters');
      expect(lists).toHaveLength(2);
      expect(listRows(lists[0])).toEqual(['0:00Opening', '1:01Q&A']);
      expect(listRows(lists[1])).toEqual(['0:00Side A', '2:00Side B']);
      expect(content.querySelector('.reader-embed--audio')!.nextElementSibling).toBe(lists[1]);
    });

    it("puts a SoundCloud widget's chapter list after its player bar", async () => {
      answers({ [WIDGET_URL]: of(TRACK_DETAILS) });
      origin.set(embedTrackOrigin(anEntry()));
      connectBody(SOUNDCLOUD);
      await Promise.resolve();

      const bar = content.querySelector('.reader-embed--audio')!.nextElementSibling!;
      expect(bar.tagName).toBe('APP-PLAYER-BAR');
      expect(bar.nextElementSibling!.tagName).toBe('APP-EMBED-CHAPTERS');
    });

    describe("for the video the body's chapters belong to", () => {
      const fetched: TrackDetails = {
        title: 'The video itself',
        durationSeconds: 4964,
        chapters: VIDEO_CHAPTERS,
        artworkUrl: null,
      };

      beforeEach(async () => {
        answers({ [VIDEO_URL]: of(fetched) });
        origin.set(embedTrackOrigin(anEntry({ title: 'The post' })));
        chapters.set(CHAPTERS);
        connectBody(YOUTUBE + OTHER_YOUTUBE + SOUNDCLOUD);
        await Promise.resolve();
      });

      it('asks for its details too', () => {
        expect(askedUrls()).toEqual([VIDEO_URL, OTHER_VIDEO_URL, WIDGET_URL]);
      });

      it("lists only the body's chapters under it, even when its answer has chapters", () => {
        const lists = content.querySelectorAll('app-embed-chapters');

        expect(lists).toHaveLength(1);
        expect(listRows(lists[0])).toEqual(['0:00Intro', '4:16How it works']);
      });

      it("hands Listen a track with its fetched title and length and the body's chapters", () => {
        const play = jest
          .spyOn(TestBed.inject(AudioPlayerService), 'play')
          .mockImplementation(() => undefined);

        content.querySelector<HTMLButtonElement>('.reader-listen__button')!.click();

        expect(play).toHaveBeenCalledWith(
          expect.objectContaining({
            url: VIDEO_URL,
            title: 'The video itself',
            durationInSeconds: 4964,
            chapters: CHAPTERS,
          }),
        );
      });
    });

    it("lists the body's chapters once under every frame of its video", async () => {
      answers({ [VIDEO_URL]: of({ ...NO_DETAILS, chapters: VIDEO_CHAPTERS }) });
      chapters.set(CHAPTERS);
      connectBody(YOUTUBE + YOUTUBE);
      await Promise.resolve();

      const frames = Array.from(content.querySelectorAll('iframe'));
      expect(frames).toHaveLength(2);
      expect(content.querySelectorAll('app-embed-chapters')).toHaveLength(2);
      for (const frame of frames) {
        const list = frame.closest('.reader-cinema')!.nextElementSibling!;
        expect(list.tagName).toBe('APP-EMBED-CHAPTERS');
        expect(listRows(list)).toEqual(['0:00Intro', '4:16How it works']);
      }
    });

    it("describes the body's video by its fetched title and length, keeping the body's chapters", async () => {
      const describeTrack = jest
        .spyOn(TestBed.inject(AudioPlayerService), 'describe')
        .mockImplementation(() => undefined);
      answers({
        [VIDEO_URL]: of({
          title: 'Own',
          durationSeconds: 300,
          chapters: VIDEO_CHAPTERS,
          artworkUrl: null,
        }),
      });
      chapters.set(CHAPTERS);
      connectBody(YOUTUBE);
      await Promise.resolve();

      expect(describeTrack).toHaveBeenLastCalledWith(VIDEO_URL, {
        title: 'Own',
        durationSeconds: 300,
        chapters: CHAPTERS,
        artworkUrl: null,
      });
    });

    it("gives a YouTube entry's own queued video its length, keeping the body's one chapter list", async () => {
      const audio = TestBed.inject(AudioPlayerService);
      audio.enqueue({
        url: VIDEO_URL,
        title: 'The post',
        faviconUrl: null,
        imageUrl: null,
        durationInSeconds: null,
      });
      answers({
        [VIDEO_URL]: of({
          title: null,
          durationSeconds: 600,
          chapters: VIDEO_CHAPTERS,
          artworkUrl: null,
        }),
      });
      origin.set(embedTrackOrigin(anEntry({ url: VIDEO_URL, title: 'The post' })));
      chapters.set(CHAPTERS);
      connectBody(YOUTUBE);
      await Promise.resolve();

      expect(askedUrls()).toEqual([VIDEO_URL]);
      expect(audio.tracks()[0]).toEqual(
        expect.objectContaining({ title: 'The post', durationInSeconds: 600, chapters: CHAPTERS }),
      );
      const lists = content.querySelectorAll('app-embed-chapters');
      expect(lists).toHaveLength(1);
      expect(listRows(lists[0])).toEqual(['0:00Intro', '4:16How it works']);
    });

    it("hands Listen on the widget a track carrying the widget's title and chapters", async () => {
      const play = jest
        .spyOn(TestBed.inject(AudioPlayerService), 'play')
        .mockImplementation(() => undefined);
      answers({ [WIDGET_URL]: of(TRACK_DETAILS) });
      origin.set(embedTrackOrigin(anEntry()));
      connectBody(YOUTUBE + SOUNDCLOUD);
      await Promise.resolve();

      content
        .querySelectorAll('app-player-bar')[1]
        .querySelector<HTMLButtonElement>('.reader-listen__button')!
        .click();

      expect(play).toHaveBeenCalledWith(
        expect.objectContaining({
          url: WIDGET_URL,
          title: 'Catching Flies',
          chapters: TRACK_CHAPTERS,
        }),
      );
    });

    it("names Listen's track for the video the body lists by the post while nothing was fetched", async () => {
      const play = jest
        .spyOn(TestBed.inject(AudioPlayerService), 'play')
        .mockImplementation(() => undefined);
      origin.set(embedTrackOrigin(anEntry({ title: 'The post' })));
      chapters.set(CHAPTERS);
      connectBody(YOUTUBE);
      await Promise.resolve();

      content.querySelector<HTMLButtonElement>('.reader-listen__button')!.click();

      expect(play).toHaveBeenCalledWith(
        expect.objectContaining({
          url: VIDEO_URL,
          title: 'The post',
          durationInSeconds: null,
          chapters: CHAPTERS,
        }),
      );
    });

    it('hands the player the details of an embed queued before they arrived', async () => {
      const describeTrack = jest
        .spyOn(TestBed.inject(AudioPlayerService), 'describe')
        .mockImplementation(() => undefined);
      const answer = new Subject<TrackDetails>();
      answers({ [WIDGET_URL]: answer });
      connectBody(SOUNDCLOUD);
      await Promise.resolve();

      answer.next(TRACK_DETAILS);

      expect(describeTrack).toHaveBeenCalledWith(WIDGET_URL, TRACK_DETAILS);
    });

    it('describes an embed without chapters by its title, and attaches no list', async () => {
      const describeTrack = jest
        .spyOn(TestBed.inject(AudioPlayerService), 'describe')
        .mockImplementation(() => undefined);
      const unchaptered: TrackDetails = {
        title: 'A mix',
        durationSeconds: 4964,
        chapters: [],
        artworkUrl: null,
      };
      answers({ [WIDGET_URL]: of(unchaptered) });
      connectBody(SOUNDCLOUD);
      await Promise.resolve();

      expect(content.querySelector('app-embed-chapters')).toBeNull();
      expect(describeTrack).toHaveBeenCalledWith(WIDGET_URL, unchaptered);
    });

    it("drops a late answer for the swapped-out body's embed", async () => {
      const describeTrack = jest
        .spyOn(TestBed.inject(AudioPlayerService), 'describe')
        .mockImplementation(() => undefined);
      const late = new Subject<TrackDetails>();
      answers({ [WIDGET_URL]: late });
      connectBody(SOUNDCLOUD);
      await Promise.resolve();
      const swappedOut = content.querySelector('.reader-embed--audio')!;

      html.set('<p>Reader.</p>');
      TestBed.tick();
      late.next(TRACK_DETAILS);

      expect(swappedOut.parentElement!.querySelector('app-embed-chapters')).toBeNull();
      expect(describeTrack).not.toHaveBeenCalled();
    });

    it('drops a late answer once destroyed', async () => {
      const late = new Subject<TrackDetails>();
      answers({ [WIDGET_URL]: late });
      connectBody(SOUNDCLOUD);
      await Promise.resolve();

      injector.destroy();
      late.next(TRACK_DETAILS);

      expect(content.querySelector('app-embed-chapters')).toBeNull();
    });
  });
});
