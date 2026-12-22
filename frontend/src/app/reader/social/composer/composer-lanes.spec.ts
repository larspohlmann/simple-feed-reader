import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse, HttpResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { anEntryComment } from '../../../../testing/entry-testing';
import { LinkRequest, ComposeRequest, PostRequest, ResponseRequest } from './compose-request';
import { ComposerContextDto, PostComposerSubjectDto, PublishedPostDto } from './composer-dto';
import { ComposerApi } from './composer-api';
import { PostNetwork, PostNetworks } from '../post-networks.service';
import { ComposerLanes } from './composer-lanes';
import { ComposerAttachments } from './composer-attachments';
import { ComposerMediaApi } from './composer-media-api';
import { MediaLimitsDto, StagedMediaDto, VideoLimitsDto } from './composer-dto';
import { VideoFacts, readVideoFacts } from './video-facts';
import { SentPost } from './composed-post';
import { LemmyCommunityMemory } from './lemmy-community-memory';

jest.mock('./video-facts');

const QUOTED: PostComposerSubjectDto = {
  kind: 'post',
  authorName: 'Ann',
  authorHandle: '@ann@hachyderm.io',
  excerpt: 'What do you think?',
  card: null,
};

const TARGET: ResponseRequest = {
  kind: 'reply',
  entryId: 7,
  network: 'mastodon',
  address: 'https://hachyderm.io/users/ann/statuses/200',
};

const LINK: LinkRequest = {
  kind: 'link',
  network: 'mastodon',
  url: 'https://example.com/story',
  title: 'A long read',
  quote: null,
};

const BOTH: PostNetwork[] = [
  { network: 'bluesky', handles: ['@alice.bsky.social'] },
  { network: 'mastodon', handles: ['@alice@mastodon.example'] },
];

const DRAFT = { text: 'Hi', language: 'en' };

describe('ComposerLanes', () => {
  let api: { context: jest.Mock; send: jest.Mock };
  let mediaApi: { stageFile: jest.Mock; stageUrl: jest.Mock; stageVideo: jest.Mock };
  let memory: { recall: jest.Mock; remember: jest.Mock };

  const context = (overrides: Partial<ComposerContextDto> = {}): ComposerContextDto => ({
    kind: 'reply',
    accounts: [
      { id: 4, handle: '@alice@mastodon.example' },
      { id: 5, handle: '@bea@mastodon.example' },
    ],
    accountId: 4,
    canSend: true,
    maxCharacters: 500,
    visibility: 'unlisted',
    text: '@ann@hachyderm.io ',
    subject: QUOTED,
    lemmy: null,
    media: null,
    ...overrides,
  });

  const refusal = () =>
    new HttpErrorResponse({
      status: 409,
      error: { type: 'social_post_refused', title: 'Refused', detail: 'Mastodon said no' },
    });

  function initialised(
    target: ComposeRequest = TARGET,
    connected: PostNetwork[] = [],
  ): ComposerLanes {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        ComposerLanes,
        ComposerAttachments,
        { provide: ComposerMediaApi, useValue: mediaApi },
        { provide: ComposerApi, useValue: api },
        { provide: PostNetworks, useValue: { connected: signal(connected) } },
        { provide: LemmyCommunityMemory, useValue: memory },
      ],
    });
    const lanes = TestBed.inject(ComposerLanes);
    lanes.init(target);
    return lanes;
  }

  const networksOf = (lanes: readonly { network: string }[]) => lanes.map(({ network }) => network);
  const laneOf = (lanes: ComposerLanes, network: string) =>
    lanes.lanes().find((lane) => lane.network === network)!;

  beforeEach(() => {
    api = {
      context: jest.fn(() => of(context())),
      send: jest.fn(() => of<PublishedPostDto>({ address: 'https://x/1', url: null })),
    };
    mediaApi = { stageFile: jest.fn(), stageUrl: jest.fn(), stageVideo: jest.fn() };
    memory = { recall: jest.fn(() => null), remember: jest.fn() };
  });

  it("loads the target's context on init", () => {
    const lanes = initialised();

    expect(api.context).toHaveBeenCalledWith(TARGET, undefined);
    expect(lanes.lanes()).toHaveLength(1);
    expect(lanes.primary().network).toBe('mastodon');
    expect(lanes.primary().context()).toEqual(context());
    expect(lanes.primary().visibility()).toBe('unlisted');
  });

  it('a newer load drops the one on the wire', () => {
    const slow = new Subject<ComposerContextDto>();
    api.context.mockReturnValueOnce(slow);
    const lanes = initialised();
    expect(lanes.primary().state()).toEqual({ status: 'loading' });

    lanes.primary().load();

    expect(slow.observed).toBe(false);
    expect(lanes.primary().context()).toEqual(context());
  });

  it('choosing an account reloads with it', () => {
    const lanes = initialised();

    lanes.primary().chooseAccount(5);

    expect(api.context).toHaveBeenLastCalledWith(TARGET, 5);
  });

  it('send carries the key minted once, across retries', () => {
    api.send.mockReturnValueOnce(throwError(refusal));
    const lanes = initialised();
    const lane = lanes.primary();

    lane.send(DRAFT, 'Hi').subscribe({ error: () => undefined });
    lane.send(DRAFT, 'Hi').subscribe();

    const [first, retried] = api.send.mock.calls.map((call) => call[1].idempotencyKey);
    expect(retried).toBe(first);
    expect(api.send).toHaveBeenLastCalledWith(TARGET, {
      ...DRAFT,
      accountId: 4,
      idempotencyKey: expect.any(String),
      visibility: 'unlisted',
    });
    expect(lane.sendError()).toBeNull();
    expect(lane.sent()).toEqual({
      address: 'https://x/1',
      url: null,
      kind: 'reply',
      network: 'mastodon',
      text: 'Hi',
      authorHandle: '@alice@mastodon.example',
      subject: QUOTED,
    });
  });

  it("carries the reply's comment the server answered", () => {
    const comment = anEntryComment({ author: 'Alice' });
    api.send.mockReturnValue(of({ address: 'https://x/9', url: null, comment }));
    let sent: SentPost | undefined;

    initialised()
      .primary()
      .send(DRAFT, 'Hi')
      .subscribe((post) => (sent = post));

    expect(sent?.comment).toBe(comment);
  });

  it('a failed send keeps sent null and sets sendError', () => {
    api.send.mockReturnValue(throwError(refusal));
    const lane = initialised().primary();
    const failed = jest.fn();

    lane.send(DRAFT, 'Hi').subscribe({ error: failed });

    expect(failed).toHaveBeenCalled();
    expect(lane.sent()).toBeNull();
    expect(lane.sendError()).toContain('Mastodon said no');
  });

  it.each([
    [
      'social_network_unavailable',
      "lemmy.world isn't responding right now — it's probably overloaded. Nothing was sent; try again in a minute.",
    ],
    [
      'social_write_outcome_unknown',
      'lemmy.world had trouble with your post, so it may or may not have been published. Check before sending it again.',
    ],
  ])('a send failing with %s names the service and whether it was sent', (type, message) => {
    api.send.mockReturnValue(
      throwError(
        () =>
          new HttpErrorResponse({
            status: 502,
            error: { type, title: 'x', status: 502, detail: 'English', serviceName: 'lemmy.world' },
          }),
      ),
    );
    const lane = initialised().primary();

    lane.send(DRAFT, 'Hi').subscribe({ error: () => undefined });

    expect(lane.sendError()).toBe(message);
  });

  it.each([
    [
      503,
      'social_media_processing',
      'The video service is still processing your upload. Try again shortly.',
    ],
    [429, 'bluesky_video_limit', 'Bluesky takes no more video uploads right now. Try again later.'],
    [422, 'bluesky_video_refused', 'Verify your email first.'],
  ])('a send failing with %s %s reads as a lane message', (status, type, message) => {
    api.send.mockReturnValue(
      throwError(
        () =>
          new HttpErrorResponse({
            status,
            error: { type, title: 'x', status, detail: 'Verify your email first.' },
          }),
      ),
    );
    const lane = initialised().primary();

    lane.send(DRAFT, 'Hi').subscribe({ error: () => undefined });

    expect(lane.sendError()).toBe(message);
  });

  it('still processing reads as retry later', () => {
    api.send.mockReturnValue(
      throwError(
        () =>
          new HttpErrorResponse({
            status: 503,
            error: { type: 'social_media_processing', title: 'x', status: 503, detail: 'raw' },
          }),
      ),
    );
    const lane = initialised().primary();

    lane.send(DRAFT, 'Hi').subscribe({ error: () => undefined });

    expect(lane.sendError()).toContain('Try again shortly');
  });

  it('a social_network_unavailable send without a service name shows the problem detail', () => {
    api.send.mockReturnValue(
      throwError(
        () =>
          new HttpErrorResponse({
            status: 502,
            error: {
              type: 'social_network_unavailable',
              title: 'x',
              status: 502,
              detail: 'The network is down',
            },
          }),
      ),
    );
    const lane = initialised().primary();

    lane.send(DRAFT, 'Hi').subscribe({ error: () => undefined });

    expect(lane.sendError()).toBe('The network is down');
  });

  const MAY_HAVE_SENT =
    'Mastodon had trouble with your post, so it may or may not have been published. Check before sending it again.';

  const sendErrorAfter = (failure: HttpErrorResponse) => {
    api.send.mockReturnValue(throwError(() => failure));
    const lane = initialised().primary();
    lane.send(DRAFT, 'Hi').subscribe({ error: () => undefined });
    return lane.sendError();
  };

  it.each([
    ['a gateway timeout page', 504, '<html><title>504 Gateway Time-out</title></html>'],
    ['a dropped connection', 0, null],
    ['an unhandled server error', 500, { type: 'internal_error', title: 'x', status: 500 }],
  ])('%s leaves open whether the post was sent', (_, status, body) => {
    expect(sendErrorAfter(new HttpErrorResponse({ status, error: body }))).toBe(MAY_HAVE_SENT);
  });

  it('a send started offline never claims it may have been sent', () => {
    jest.spyOn(navigator, 'onLine', 'get').mockReturnValue(false);

    expect(sendErrorAfter(new HttpErrorResponse({ status: 0 }))).toBe('Could not reach the server');
  });

  it('deactivating a lane clears its send error', () => {
    api.send.mockReturnValue(throwError(refusal));
    const lane = initialised().primary();
    lane.send(DRAFT, 'Hi').subscribe({ error: () => undefined });

    lane.deactivate();

    expect(lane.sendError()).toBeNull();
  });

  it('keeps a chosen visibility over the next account default', () => {
    const lane = initialised().primary();
    lane.chooseVisibility('private');
    api.context.mockReturnValue(of(context({ accountId: 5, visibility: 'public' })));

    lane.chooseAccount(5);

    expect(lane.visibility()).toBe('private');
  });

  it('drops a load still on the wire when the composer goes', () => {
    const slow = new Subject<ComposerContextDto>();
    api.context.mockReturnValueOnce(slow);
    initialised();
    expect(slow.observed).toBe(true);

    TestBed.resetTestingModule();

    expect(slow.observed).toBe(false);
  });

  it('gives a reply one lane, whatever networks are connected', () => {
    const lanes = initialised(TARGET, BOTH);

    expect(networksOf(lanes.lanes())).toEqual(['mastodon']);
    expect(lanes.showsPills()).toBe(false);
  });

  describe('for a text post', () => {
    const POST: PostRequest = { kind: 'post', network: 'mastodon' };

    it('builds a lane for Bluesky and Mastodon only, the clicked one active', () => {
      const lanes = initialised(POST, [
        ...BOTH,
        { network: 'lemmy', handles: ['@alice@lemmy.world'] },
      ]);

      expect(networksOf(lanes.lanes())).toEqual(['bluesky', 'mastodon']);
      expect(networksOf(lanes.active())).toEqual(['mastodon']);
      expect(lanes.showsPills()).toBe(true);
    });

    it('shows no pills when only the clicked network is connected', () => {
      const lanes = initialised(POST, [
        { network: 'mastodon', handles: ['@alice@mastodon.example'] },
      ]);

      expect(networksOf(lanes.lanes())).toEqual(['mastodon']);
      expect(lanes.showsPills()).toBe(false);
    });
  });

  describe('for a link post', () => {
    it('builds a lane per connected link network, the picked one active and loading', () => {
      const lanes = initialised(LINK, BOTH);

      expect(networksOf(lanes.lanes())).toEqual(['bluesky', 'mastodon']);
      expect(networksOf(lanes.active())).toEqual(['mastodon']);
      expect(lanes.showsPills()).toBe(true);
      expect(api.context).toHaveBeenCalledTimes(1);
      expect(api.context).toHaveBeenCalledWith(LINK, undefined);
      expect(laneOf(lanes, 'bluesky').request).toEqual({ ...LINK, network: 'bluesky' });
    });

    it('keeps the picked lane when nothing else is connected', () => {
      const lanes = initialised(LINK, []);

      expect(networksOf(lanes.lanes())).toEqual(['mastodon']);
      expect(lanes.showsPills()).toBe(false);
    });

    it('loads a lane once, when it is first activated', () => {
      const lanes = initialised(LINK, BOTH);

      lanes.toggle('bluesky');
      lanes.toggle('bluesky');
      lanes.toggle('bluesky');

      expect(networksOf(lanes.active())).toEqual(['bluesky', 'mastodon']);
      expect(api.context).toHaveBeenCalledTimes(2);
      expect(api.context).toHaveBeenLastCalledWith({ ...LINK, network: 'bluesky' }, undefined);
    });

    it('refuses to switch off the last active lane', () => {
      const lanes = initialised(LINK, BOTH);

      lanes.toggle('mastodon');

      expect(networksOf(lanes.active())).toEqual(['mastodon']);
    });

    it('makes the first active lane primary once the picked one is off', () => {
      const lanes = initialised(LINK, BOTH);
      lanes.toggle('bluesky');
      expect(lanes.primary().network).toBe('mastodon');

      lanes.toggle('mastodon');

      expect(lanes.primary().network).toBe('bluesky');
      expect(lanes.picked().network).toBe('mastodon');
    });

    it('turns a lane off whose load fails while another is active', () => {
      const lanes = initialised(LINK, BOTH);
      api.context.mockReturnValueOnce(throwError(refusal));

      lanes.toggle('bluesky');

      expect(laneOf(lanes, 'bluesky').active()).toBe(false);
      expect(laneOf(lanes, 'bluesky').loadError()).toContain('Mastodon said no');
    });

    it('keeps the only active lane on when its load fails', () => {
      api.context.mockReturnValueOnce(throwError(refusal));
      const lanes = initialised(LINK, BOTH);

      expect(lanes.primary().active()).toBe(true);
      expect(lanes.primary().loadError()).toContain('Mastodon said no');
    });

    it('reloads a failed lane when it is activated again', () => {
      const lanes = initialised(LINK, BOTH);
      api.context.mockReturnValueOnce(throwError(refusal));
      lanes.toggle('bluesky');

      lanes.toggle('bluesky');

      expect(laneOf(lanes, 'bluesky').active()).toBe(true);
      expect(laneOf(lanes, 'bluesky').context()).toEqual(context());
    });

    it('drops the load of a lane switched off mid-load, and loads again on its return', () => {
      const lanes = initialised(LINK, BOTH);
      const slow = new Subject<ComposerContextDto>();
      api.context.mockReturnValueOnce(slow);
      lanes.toggle('bluesky');

      lanes.toggle('bluesky');

      expect(slow.observed).toBe(false);
      expect(laneOf(lanes, 'bluesky').context()).toBeNull();
      lanes.toggle('bluesky');
      expect(api.context).toHaveBeenCalledTimes(3);
    });

    it('lets only the Mastodon lane carry its content warning', () => {
      const lanes = initialised(LINK, BOTH);
      api.context.mockReturnValueOnce(of(context({ kind: 'link', visibility: null })));
      lanes.toggle('bluesky');
      lanes.primary().contentWarning.set(' Ending ');
      laneOf(lanes, 'bluesky').contentWarning.set('Stray');

      laneOf(lanes, 'mastodon').send(DRAFT, 'Hi').subscribe();
      laneOf(lanes, 'bluesky').send(DRAFT, 'Hi').subscribe();

      expect(api.send.mock.calls[0][1]).toMatchObject({ contentWarning: 'Ending' });
      expect(api.send.mock.calls[1][1]).not.toHaveProperty('contentWarning');
    });

    it('sends every pending lane, answering once all have, and leaves a sent lane as it is', () => {
      const lanes = initialised(LINK, BOTH);
      lanes.toggle('bluesky');
      api.send.mockImplementation((posted: ComposeRequest) =>
        posted.network === 'mastodon'
          ? of<PublishedPostDto>({ address: 'https://x/1', url: null })
          : throwError(refusal),
      );
      const answered = jest.fn();

      lanes.sendAll(DRAFT, 'Hi').subscribe({ complete: answered });

      expect(answered).toHaveBeenCalled();
      expect(networksOf(lanes.sentPosts())).toEqual(['mastodon']);
      expect(networksOf(lanes.pending())).toEqual(['bluesky']);
      lanes.toggle('mastodon');
      expect(laneOf(lanes, 'mastodon').active()).toBe(true);
    });
  });

  describe('the Lemmy lane', () => {
    const ON_LEMMY: LinkRequest = { ...LINK, network: 'lemmy' };
    const COMMUNITIES = [
      { id: 41, handle: '!php@programming.dev' },
      { id: 42, handle: '!rss@lemmy.world' },
    ];
    const lemmyContext = (
      lemmy: Partial<NonNullable<ComposerContextDto['lemmy']>> = {},
      overrides: Partial<ComposerContextDto> = {},
    ): ComposerContextDto =>
      context({
        kind: 'link',
        accounts: [
          { id: 8, handle: '@alice@lemmy.world' },
          { id: 9, handle: '@alice@programming.dev' },
        ],
        accountId: 8,
        maxCharacters: 10000,
        visibility: null,
        text: '',
        lemmy: {
          communities: COMMUNITIES,
          title: 'A long read',
          minTitleCharacters: 3,
          maxTitleCharacters: 200,
          ...lemmy,
        },
        ...overrides,
      });

    function lemmyLane() {
      return initialised(ON_LEMMY).primary();
    }

    it('seeds the title from the context and the community from memory', () => {
      memory.recall.mockReturnValue(42);
      api.context.mockReturnValue(of(lemmyContext()));

      const lane = lemmyLane();

      expect(memory.recall).toHaveBeenCalledWith(8);
      expect(lane.title()).toBe('A long read');
      expect(lane.community()).toBe(42);
      expect(lane.fieldsReady()).toBe(true);
    });

    it('drops a remembered community the account no longer offers', () => {
      memory.recall.mockReturnValue(99);
      api.context.mockReturnValue(of(lemmyContext()));

      const lane = lemmyLane();

      expect(lane.community()).toBeNull();
      expect(lane.fieldsReady()).toBe(false);
    });

    it("keeps a typed title on a switch, and resets the community to the next account's", () => {
      memory.recall.mockImplementation((accountId: number) => (accountId === 8 ? 41 : 42));
      api.context.mockReturnValue(of(lemmyContext()));
      const lane = lemmyLane();
      lane.writeTitle('Mine');
      api.context.mockReturnValue(of(lemmyContext({ title: 'Theirs' }, { accountId: 9 })));

      lane.chooseAccount(9);

      expect(lane.community()).toBe(42);
      expect(lane.title()).toBe('Mine');
    });

    it('reseeds an untouched title from the next account on a switch', () => {
      memory.recall.mockReturnValue(41);
      api.context.mockReturnValue(of(lemmyContext()));
      const lane = lemmyLane();
      api.context.mockReturnValue(of(lemmyContext({ title: 'Theirs' }, { accountId: 9 })));

      lane.chooseAccount(9);

      expect(lane.title()).toBe('Theirs');
    });

    it('collapses a line break in a typed title to one space, as Lemmy titles hold none', () => {
      api.context.mockReturnValue(of(lemmyContext()));
      const lane = lemmyLane();

      lane.writeTitle('A long \r\n  read\nabout\rnothing');

      expect(lane.title()).toBe('A long read about nothing');
    });

    it('is not ready with a title of only whitespace', () => {
      memory.recall.mockReturnValue(41);
      api.context.mockReturnValue(of(lemmyContext()));
      const lane = lemmyLane();

      lane.writeTitle('   ');

      expect(lane.fieldsReady()).toBe(false);
    });

    it("is not ready with a title under Lemmy's three characters once trimmed", () => {
      memory.recall.mockReturnValue(41);
      api.context.mockReturnValue(of(lemmyContext()));
      const lane = lemmyLane();

      lane.writeTitle(' ab ');
      expect(lane.fieldsReady()).toBe(false);

      lane.writeTitle(' abc ');
      expect(lane.fieldsReady()).toBe(true);
    });

    it('is not ready with a title over the limit, counting code points', () => {
      memory.recall.mockReturnValue(41);
      api.context.mockReturnValue(of(lemmyContext()));
      const lane = lemmyLane();

      lane.writeTitle('😀'.repeat(200));
      expect(lane.fieldsReady()).toBe(true);
      expect(lane.titleLength()).toBe(200);

      lane.writeTitle('😀'.repeat(201));
      expect(lane.fieldsReady()).toBe(false);
    });

    it('waits for a title the context left empty', () => {
      memory.recall.mockReturnValue(41);
      api.context.mockReturnValue(of(lemmyContext({ title: '' })));
      const lane = lemmyLane();
      expect(lane.fieldsReady()).toBe(false);

      lane.writeTitle('Typed');

      expect(lane.fieldsReady()).toBe(true);
    });

    it('sends the trimmed title and the community, and remembers the community', () => {
      memory.recall.mockReturnValue(41);
      api.context.mockReturnValue(of(lemmyContext()));
      const lane = lemmyLane();
      lane.community.set(42);
      lane.writeTitle(' A long read ');

      lane.send(DRAFT, 'Hi').subscribe();

      expect(api.send).toHaveBeenCalledWith(ON_LEMMY, {
        ...DRAFT,
        accountId: 8,
        idempotencyKey: expect.any(String),
        title: 'A long read',
        communityId: 42,
      });
      expect(memory.remember).toHaveBeenCalledWith(8, 42);
    });

    it('shows what it posted by its title, not its body', () => {
      memory.recall.mockReturnValue(41);
      api.context.mockReturnValue(of(lemmyContext()));
      const lane = lemmyLane();
      lane.writeTitle(' A long read ');
      let sent: SentPost | undefined;

      lane.send(DRAFT, 'The body').subscribe((post) => (sent = post));

      expect(sent?.text).toBe('A long read');
    });

    it('remembers nothing when the send fails', () => {
      memory.recall.mockReturnValue(41);
      api.context.mockReturnValue(of(lemmyContext()));
      api.send.mockReturnValue(throwError(refusal));
      const lane = lemmyLane();

      lane.send(DRAFT, 'Hi').subscribe({ error: () => undefined });

      expect(memory.remember).not.toHaveBeenCalled();
    });

    it('leaves a lane without Lemmy fields always ready, sending neither title nor community', () => {
      const lanes = initialised(LINK, BOTH);
      lanes.toggle('bluesky');
      const bluesky = laneOf(lanes, 'bluesky');

      bluesky.send(DRAFT, 'Hi').subscribe();

      expect(bluesky.fieldsReady()).toBe(true);
      expect(api.send.mock.calls[0][1]).not.toHaveProperty('title');
      expect(api.send.mock.calls[0][1]).not.toHaveProperty('communityId');
      expect(memory.recall).not.toHaveBeenCalled();
      expect(memory.remember).not.toHaveBeenCalled();
    });
  });

  describe('images', () => {
    const LIMITS: MediaLimitsDto = {
      maxAttachments: 2,
      mimeTypes: ['image/jpeg', 'image/png'],
      maxBytes: 1_000_000,
      maxAnimatedBytes: 5_000_000,
      maxPixels: null,
      maxAltText: null,
      takesAnimatedGif: false,
      video: null,
    };
    const staged = (id: string, overrides: Partial<StagedMediaDto> = {}): StagedMediaDto => ({
      id,
      mediaType: 'image',
      mimeType: 'image/png',
      width: 10,
      height: 10,
      animated: false,
      preview: 'data:image/jpeg;base64,AA',
      ...overrides,
    });
    const attach = (lanes: ComposerLanes, ...images: StagedMediaDto[]) => {
      const attachments = TestBed.inject(ComposerAttachments);
      for (const image of images) {
        mediaApi.stageFile.mockReturnValueOnce(of(image));
        attachments.addFiles([new File(['x'], 'a.png', { type: image.mimeType })], 9);
      }
      return attachments;
    };

    it('warns when a lane allows fewer images than attached', () => {
      api.context.mockReturnValue(of(context({ media: { ...LIMITS, maxAttachments: 1 } })));
      const lanes = initialised();
      expect(lanes.primary().mediaWarning()).toBeNull();

      attach(lanes, staged('a'), staged('b'));

      expect(lanes.primary().mediaWarning()).toEqual({ key: 'social.composer.media.tooMany' });
    });

    it('warns on a lane without media', () => {
      const lanes = initialised();

      attach(lanes, staged('a'));

      expect(lanes.primary().mediaWarning()).toEqual({ key: 'social.composer.media.none' });
    });

    it('warns on a type the lane refuses and on an animated GIF it cannot take', () => {
      api.context.mockReturnValue(of(context({ media: LIMITS })));
      const lanes = initialised();
      const attachments = attach(lanes, staged('a', { mimeType: 'image/webp' }));
      expect(lanes.primary().mediaWarning()).toEqual({ key: 'social.composer.media.type' });

      attachments.remove(attachments.items()[0].key);
      attach(lanes, staged('b', { animated: true }));
      expect(lanes.primary().mediaWarning()).toEqual({ key: 'social.composer.media.animated' });
    });

    it('sends no images field without images', () => {
      initialised().sendAll(DRAFT, 'Hi').subscribe();

      expect(api.send.mock.calls[0][1]).not.toHaveProperty('media');
    });

    it('sends the images with their alt text, and marks them missing when the server lost them', () => {
      api.context.mockReturnValue(of(context({ media: LIMITS })));
      const lanes = initialised();
      const attachments = attach(lanes, staged('a'));
      attachments.writeAlt(attachments.items()[0].key, 'A cat');
      api.send.mockReturnValueOnce(
        throwError(
          () =>
            new HttpErrorResponse({
              status: 404,
              error: { type: 'staged_media_not_found', title: 'Gone' },
            }),
        ),
      );
      lanes.sendAll(DRAFT, 'Hi').subscribe();

      expect(api.send.mock.calls[0][1].media).toEqual([{ id: 'a', altText: 'A cat' }]);
      expect(attachments.items()[0].status).toBe('failed');
    });

    it('warns on an animated gif file over the byte cap, not under it, not from a url', () => {
      api.context.mockReturnValue(of(context({ media: { ...LIMITS, takesAnimatedGif: true } })));
      const lanes = initialised();
      const attachments = TestBed.inject(ComposerAttachments);
      const gif = (size: number) => {
        const file = new File(['x'], 'a.gif', { type: 'image/gif' });
        Object.defineProperty(file, 'size', { value: size });
        return file;
      };
      const animated = staged('g', { mimeType: 'image/png', animated: true });

      mediaApi.stageFile.mockReturnValueOnce(of(animated));
      attachments.addFiles([gif(LIMITS.maxAnimatedBytes)], 9);
      expect(lanes.primary().mediaWarning()).toBeNull();

      attachments.remove(attachments.items()[0].key);
      mediaApi.stageFile.mockReturnValueOnce(of(animated));
      attachments.addFiles([gif(LIMITS.maxAnimatedBytes + 1)], 9);
      expect(lanes.primary().mediaWarning()).toEqual({
        key: 'social.composer.media.animatedTooLarge',
      });

      attachments.remove(attachments.items()[0].key);
      mediaApi.stageUrl.mockReturnValueOnce(of(animated));
      attachments.addUrl('https://example.com/a.gif').subscribe();
      expect(lanes.primary().mediaWarning()).toBeNull();
    });

    it('offers the largest limit among its active lanes', () => {
      api.context.mockReturnValue(of(context({ media: LIMITS })));
      expect(initialised().attachLimit()).toBe(2);
    });
  });

  describe('a video', () => {
    const VIDEO_LIMITS: VideoLimitsDto = {
      mimeTypes: ['video/mp4'],
      maxBytes: 60_000_000,
      maxDurationMs: 180_000,
      maxPixels: 2_000_000,
    };
    const limits = (video: VideoLimitsDto | null): MediaLimitsDto => ({
      maxAttachments: 4,
      mimeTypes: ['image/jpeg'],
      maxBytes: 1_000_000,
      maxAnimatedBytes: 5_000_000,
      maxPixels: 1,
      maxAltText: 5,
      takesAnimatedGif: false,
      video,
    });
    const FACTS: VideoFacts = { width: 1000, height: 1000, durationMs: 60_000, preview: null };
    const STAGED: StagedMediaDto = {
      id: 'v',
      mediaType: 'video',
      mimeType: 'video/mp4',
      width: 1000,
      height: 1000,
      animated: false,
      preview: null,
    };

    interface Clip {
      size?: number;
      facts?: Partial<VideoFacts>;
      staged?: Partial<StagedMediaDto>;
    }

    async function attach({ size = 1, facts, staged }: Clip = {}): Promise<ComposerAttachments> {
      jest.mocked(readVideoFacts).mockResolvedValue({ ...FACTS, ...facts });
      mediaApi.stageVideo.mockReturnValue(of(new HttpResponse({ body: { ...STAGED, ...staged } })));
      const file = new File(['x'], 'a.mp4', { type: 'video/mp4' });
      Object.defineProperty(file, 'size', { value: size });
      const attachments = TestBed.inject(ComposerAttachments);
      attachments.addVideo(file);
      await new Promise((resolve) => setTimeout(resolve));
      return attachments;
    }

    const warningFor = async (video: VideoLimitsDto | null, clip: Clip = {}) => {
      api.context.mockReturnValue(of(context({ media: limits(video) })));
      const lanes = initialised();
      await attach(clip);
      return lanes.primary().mediaWarning();
    };

    const twoLanes = (bluesky: number, mastodon: number): ComposerLanes => {
      api.context.mockImplementation((request: ComposeRequest) =>
        of(
          context({
            media: limits({
              ...VIDEO_LIMITS,
              maxBytes: request.network === 'bluesky' ? bluesky : mastodon,
            }),
          }),
        ),
      );
      const lanes = initialised(LINK, BOTH);
      lanes.toggle('bluesky');
      return lanes;
    };

    it('takes the largest video cap of its active lanes, none without video', () => {
      const lanes = twoLanes(30_000_000, 40_000_000);
      expect(lanes.videoCap()).toBe(40_000_000);

      lanes.toggle('mastodon');
      expect(lanes.videoCap()).toBe(30_000_000);
    });

    it('has no video cap while no lane takes video', () => {
      api.context.mockReturnValue(of(context({ media: limits(null) })));

      expect(initialised().videoCap()).toBe(0);
    });

    it('warns only the lane whose cap the video exceeds', async () => {
      const lanes = twoLanes(30_000_000, 60_000_000);

      await attach({ size: 30_000_001 });

      expect(laneOf(lanes, 'bluesky').mediaWarning()).toEqual({
        key: 'social.composer.media.videoTooLarge',
        params: { megabytes: 30 },
      });
      expect(laneOf(lanes, 'mastodon').mediaWarning()).toBeNull();
    });

    it('judges a video by the video limits alone, whatever the images may be', async () => {
      expect(await warningFor(VIDEO_LIMITS)).toBeNull();
    });

    it.each([
      { name: 'videoNone', video: null, clip: {} },
      { name: 'videoType', video: VIDEO_LIMITS, clip: { staged: { mimeType: 'video/webm' } } },
      {
        name: 'videoTooLarge',
        video: VIDEO_LIMITS,
        clip: { size: 60_000_001 },
        params: { megabytes: 60 },
      },
      {
        name: 'videoTooLong',
        video: VIDEO_LIMITS,
        clip: { facts: { durationMs: 180_001 } },
        params: { minutes: 3 },
      },
      { name: 'videoTooManyPixels', video: VIDEO_LIMITS, clip: { facts: { width: 2001 } } },
    ])('warns $name', async ({ name, video, clip, params }) => {
      expect(await warningFor(video, clip)).toEqual({
        key: `social.composer.media.${name}`,
        ...(params && { params }),
      });
    });

    it('rounds the limits down, so a warning never promises too much', async () => {
      const video = { ...VIDEO_LIMITS, maxBytes: 59_900_000, maxDurationMs: 179_000 };

      expect(await warningFor(video, { size: 60_000_000 })).toEqual(
        expect.objectContaining({ params: { megabytes: 59 } }),
      );
      TestBed.inject(ComposerAttachments).remove(
        TestBed.inject(ComposerAttachments).items()[0].key,
      );
      await attach({ facts: { durationMs: 180_000 } });
      expect(TestBed.inject(ComposerLanes).primary().mediaWarning()).toEqual(
        expect.objectContaining({ params: { minutes: 2 } }),
      );
    });

    it('warns about nothing it does not know', async () => {
      const unknown = { width: null, height: null, durationMs: null };

      expect(await warningFor(VIDEO_LIMITS, { facts: unknown })).toBeNull();
    });

    it("warns on a video's description over the lane's limit", async () => {
      api.context.mockReturnValue(of(context({ media: limits(VIDEO_LIMITS) })));
      const lanes = initialised();
      const attachments = await attach();

      attachments.writeAlt(attachments.items()[0].key, 'A long cat');

      expect(lanes.primary().mediaWarning()).toEqual({ key: 'social.composer.media.altTooLong' });
    });
  });
});
