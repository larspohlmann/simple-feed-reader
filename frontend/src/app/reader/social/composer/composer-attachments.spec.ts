import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse, HttpEventType, HttpResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ComposerAttachments, MAX_STAGED_BYTES } from './composer-attachments';
import { StagedMediaDto } from './composer-dto';
import { ComposerMediaApi } from './composer-media-api';
import { VideoFacts, readVideoFacts } from './video-facts';

jest.mock('./video-facts');

const staged = (id: string): StagedMediaDto => ({
  id,
  mediaType: 'image',
  mimeType: 'image/png',
  width: 10,
  height: 10,
  animated: false,
  preview: `data:image/jpeg;base64,${id}`,
});
const file = (name: string) => new File(['x'], name, { type: 'image/png' });
const problem = (status: number, type: string) =>
  new HttpErrorResponse({ status, error: { type, title: 'No', detail: 'Nope' } });

describe('ComposerAttachments', () => {
  let api: { stageFile: jest.Mock; stageUrl: jest.Mock; stageVideo: jest.Mock };
  let attachments: ComposerAttachments;

  beforeEach(() => {
    api = { stageFile: jest.fn(), stageUrl: jest.fn(), stageVideo: jest.fn() };
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [ComposerAttachments, { provide: ComposerMediaApi, useValue: api }],
    });
    attachments = TestBed.inject(ComposerAttachments);
  });

  it('adds files up to the limit and reports the rest', () => {
    api.stageFile.mockReturnValue(new Subject());

    const left = attachments.addFiles([file('a'), file('b'), file('c')], 2);

    expect(left).toBe(1);
    expect(attachments.items()).toHaveLength(2);
    expect(api.stageFile).toHaveBeenCalledTimes(2);
    expect(attachments.addFiles([file('d')], 2)).toBe(1);
  });

  it('a file shows uploading then ready with the staged preview', () => {
    const answer = new Subject<StagedMediaDto>();
    api.stageFile.mockReturnValue(answer);

    attachments.addFiles([file('a')], 4);
    expect(attachments.items()[0]).toMatchObject({ status: 'uploading', staged: null });
    expect(attachments.uploading()).toBe(true);

    answer.next(staged('a'));
    expect(attachments.items()[0]).toMatchObject({
      status: 'ready',
      staged: { preview: 'data:image/jpeg;base64,a' },
    });
    expect(attachments.uploading()).toBe(false);
  });

  it('a failed upload keeps the file for retry', () => {
    const source = file('a');
    api.stageFile.mockReturnValueOnce(throwError(() => problem(413, 'social_media_too_large')));
    attachments.addFiles([source], 4);
    expect(attachments.items()[0]).toMatchObject({ status: 'failed', source });
    expect(attachments.items()[0].error).not.toBeNull();

    api.stageFile.mockReturnValueOnce(of(staged('a')));
    attachments.retry(attachments.items()[0].key);

    expect(api.stageFile).toHaveBeenLastCalledWith(source);
    expect(attachments.items()[0].status).toBe('ready');
  });

  it('a url that is not an image resolves false and adds nothing', () => {
    api.stageUrl.mockReturnValue(throwError(() => problem(422, 'social_media_not_an_image')));
    const answers: boolean[] = [];

    attachments.addUrl('https://example.com/page').subscribe((accepted) => answers.push(accepted));

    expect(answers).toEqual([false]);
    expect(attachments.items()).toEqual([]);
  });

  it.each([
    [429, 'rate_limited'],
    [415, 'social_media_unsupported'],
    [502, 'about:blank'],
  ])('a url whose staging fails with %s resolves false and adds nothing', (status, type) => {
    api.stageUrl.mockReturnValue(throwError(() => problem(status, type)));
    const answers: boolean[] = [];

    attachments.addUrl('https://example.com/a.gif').subscribe((accepted) => answers.push(accepted));

    expect(answers).toEqual([false]);
    expect(attachments.items()).toEqual([]);
  });

  it('a url is staged only once its answer is subscribed to', () => {
    api.stageUrl.mockReturnValue(of(staged('u')));

    const answer = attachments.addUrl('https://example.com/a.png');
    expect(api.stageUrl).not.toHaveBeenCalled();

    answer.subscribe();
    expect(api.stageUrl).toHaveBeenCalledTimes(1);
  });

  it('removing a url while it loads cancels the request and resolves false', () => {
    const answer = new Subject<StagedMediaDto>();
    api.stageUrl.mockReturnValue(answer);
    const answers: boolean[] = [];
    attachments.addUrl('https://example.com/a.png').subscribe((accepted) => answers.push(accepted));

    attachments.remove(attachments.items()[0].key);

    expect(answer.observed).toBe(false);
    expect(answers).toEqual([false]);
    expect(attachments.items()).toEqual([]);
  });

  it('closing the composer while a url loads completes its answer with false', () => {
    const answer = new Subject<StagedMediaDto>();
    api.stageUrl.mockReturnValue(answer);
    const answers: boolean[] = [];
    let completed = false;
    attachments.addUrl('https://example.com/a.png').subscribe({
      next: (accepted) => answers.push(accepted),
      complete: () => (completed = true),
    });

    TestBed.resetTestingModule();

    expect(answer.observed).toBe(false);
    expect(answers).toEqual([false]);
    expect(completed).toBe(true);
  });

  it('a file over the staging limit fails without being sent', () => {
    const large = new File(['x'], 'huge.png', { type: 'image/png' });
    Object.defineProperty(large, 'size', { value: MAX_STAGED_BYTES + 1 });

    attachments.addFiles([large], 4);

    expect(api.stageFile).not.toHaveBeenCalled();
    expect(attachments.items()[0]).toMatchObject({ status: 'failed' });
    expect(attachments.items()[0].error).not.toBeNull();
    expect(attachments.failed()).toBe(true);
  });

  it('a url that is an image resolves true', () => {
    api.stageUrl.mockReturnValue(of(staged('u')));
    const answers: boolean[] = [];

    attachments.addUrl('https://example.com/a.png').subscribe((accepted) => answers.push(accepted));

    expect(answers).toEqual([true]);
    expect(attachments.items()[0].status).toBe('ready');
  });

  it('references carry ids and alt text in the order added, skipping what is not ready', () => {
    api.stageFile
      .mockReturnValueOnce(of(staged('a')))
      .mockReturnValueOnce(new Subject())
      .mockReturnValueOnce(of(staged('c')));
    attachments.addFiles([file('a'), file('b'), file('c')], 4);
    attachments.writeAlt(attachments.items()[2].key, 'Third');

    expect(attachments.references()).toEqual([
      { id: 'a', altText: '' },
      { id: 'c', altText: 'Third' },
    ]);
  });

  it('markMissing marks those items failed and keeps the others', () => {
    api.stageFile.mockReturnValueOnce(of(staged('a'))).mockReturnValueOnce(of(staged('b')));
    attachments.addFiles([file('a'), file('b')], 4);

    attachments.markMissing(['a']);

    expect(attachments.items().map((item) => item.status)).toEqual(['failed', 'ready']);
    expect(attachments.references()).toEqual([{ id: 'b', altText: '' }]);
  });

  it('remove drops an item, even while it uploads', () => {
    const answer = new Subject<StagedMediaDto>();
    api.stageFile.mockReturnValue(answer);
    attachments.addFiles([file('a')], 4);

    attachments.remove(attachments.items()[0].key);
    answer.next(staged('a'));

    expect(answer.observed).toBe(false);
    expect(attachments.items()).toEqual([]);
  });

  it('an animated gif cannot join other images', () => {
    api.stageFile
      .mockReturnValueOnce(of(staged('a')))
      .mockReturnValueOnce(of({ ...staged('g'), animated: true }));

    attachments.addFiles([file('a'), file('g')], 4);

    expect(attachments.items()[0]).toMatchObject({ status: 'ready' });
    expect(attachments.items()[1]).toMatchObject({
      status: 'refused',
      staged: null,
      error: 'An animated GIF can only be posted on its own.',
    });
    expect(attachments.references()).toEqual([{ id: 'a', altText: '' }]);
  });

  it('an image cannot join an animated gif', () => {
    api.stageFile
      .mockReturnValueOnce(of({ ...staged('g'), animated: true }))
      .mockReturnValueOnce(of(staged('a')));

    attachments.addFiles([file('g'), file('a')], 4);

    expect(attachments.items()[0]).toMatchObject({ status: 'ready' });
    expect(attachments.items()[1]).toMatchObject({
      status: 'refused',
      error: 'An animated GIF is attached, so no other image can join it.',
    });
  });

  it('retry ignores an attachment a conflict refused', () => {
    api.stageFile
      .mockReturnValueOnce(of(staged('a')))
      .mockReturnValueOnce(of({ ...staged('g'), animated: true }));
    attachments.addFiles([file('a'), file('g')], 4);
    const refused = attachments.items()[1];

    attachments.retry(refused.key);

    expect(api.stageFile).toHaveBeenCalledTimes(2);
    expect(attachments.items()[1]).toMatchObject({ status: 'refused', error: refused.error });
    expect(attachments.failed()).toBe(true);
  });

  describe('video', () => {
    const facts: VideoFacts = {
      width: 1920,
      height: 1080,
      durationMs: 42_000,
      preview: 'data:image/jpeg;base64,frame',
    };
    const stagedVideo: StagedMediaDto = {
      id: 'v',
      mediaType: 'video',
      mimeType: 'video/mp4',
      width: 1920,
      height: 1080,
      animated: false,
      preview: null,
      durationMs: 42_000,
      sizeBytes: 20_000_000,
    };
    const answered = new HttpResponse({ status: 201, body: stagedVideo });
    const progress = (loaded: number) => ({ type: HttpEventType.UploadProgress, loaded });
    const clip = (size = 20_000_000) => {
      const video = new File(['x'], 'clip.mp4', { type: 'video/mp4' });
      Object.defineProperty(video, 'size', { value: size });
      return video;
    };
    const factsRead = () => new Promise((resolve) => setTimeout(resolve));

    beforeEach(() => {
      jest.mocked(readVideoFacts).mockReset().mockResolvedValue(facts);
    });

    it('shows uploading while the facts are read, then sends the file with them', async () => {
      const source = clip(MAX_STAGED_BYTES + 1);
      api.stageVideo.mockReturnValue(of(answered));

      attachments.addVideo(source);

      expect(attachments.items()[0]).toMatchObject({
        kind: 'video',
        status: 'uploading',
        share: null,
        facts: null,
      });
      expect(attachments.hasVideo()).toBe(true);
      expect(api.stageVideo).not.toHaveBeenCalled();

      await factsRead();

      expect(api.stageVideo).toHaveBeenCalledWith(source, facts);
      expect(attachments.items()[0]).toMatchObject({
        status: 'ready',
        staged: stagedVideo,
        facts,
        share: null,
      });
      expect(attachments.references()).toEqual([{ id: 'v', altText: '' }]);
    });

    it('has no video while only images are attached', () => {
      api.stageFile.mockReturnValue(of(staged('a')));

      attachments.addFiles([file('a')], 4);

      expect(attachments.items()[0]).toMatchObject({ kind: 'image', share: null, facts: null });
      expect(attachments.hasVideo()).toBe(false);
    });

    it('reports the share of the bytes sent', async () => {
      const upload = new Subject();
      api.stageVideo.mockReturnValue(upload);
      attachments.addVideo(clip());
      await factsRead();

      upload.next({ type: HttpEventType.Sent });
      expect(attachments.items()[0].share).toBeNull();
      upload.next(progress(12_000_000));
      expect(attachments.items()[0]).toMatchObject({ status: 'uploading', share: 0.6 });
      upload.next(progress(20_000_100));
      expect(attachments.items()[0].share).toBe(1);
      upload.next(answered);

      expect(attachments.items()[0]).toMatchObject({ status: 'ready', share: null });
    });

    it('reports no share of an empty file as not a number', async () => {
      const upload = new Subject();
      api.stageVideo.mockReturnValue(upload);
      attachments.addVideo(clip(0));
      await factsRead();

      upload.next(progress(0));

      expect(attachments.items()[0].share).toBe(0);
    });

    it('shows the problem of a refused video', async () => {
      api.stageVideo.mockReturnValue(throwError(() => problem(413, 'social_video_too_large')));

      attachments.addVideo(clip());
      await factsRead();

      expect(attachments.items()[0]).toMatchObject({
        status: 'failed',
        error: 'This video is too large. Videos can be up to 60 MB.',
        share: null,
      });
    });

    it('sends the whole file again on retry', async () => {
      const source = clip();
      const first = new Subject();
      api.stageVideo.mockReturnValueOnce(first).mockReturnValueOnce(new Subject());
      attachments.addVideo(source);
      await factsRead();
      first.next(progress(12_000_000));
      first.error(problem(502, 'about:blank'));

      attachments.retry(attachments.items()[0].key);

      expect(attachments.items()[0]).toMatchObject({ status: 'uploading', share: null });
      expect(api.stageVideo).toHaveBeenCalledTimes(2);
      expect(api.stageVideo).toHaveBeenLastCalledWith(source, facts);
      expect(readVideoFacts).toHaveBeenCalledTimes(1);
    });

    it('stops the upload when the attachment is removed', async () => {
      const upload = new Subject();
      api.stageVideo.mockReturnValue(upload);
      attachments.addVideo(clip());
      await factsRead();

      attachments.remove(attachments.items()[0].key);

      expect(upload.observed).toBe(false);
      expect(attachments.items()).toEqual([]);
    });

    it('stops the upload when the composer closes', async () => {
      const upload = new Subject();
      api.stageVideo.mockReturnValue(upload);
      attachments.addVideo(clip());
      await factsRead();

      TestBed.resetTestingModule();

      expect(upload.observed).toBe(false);
    });

    it('sends nothing when removed while the facts are read', async () => {
      attachments.addVideo(clip());

      attachments.remove(attachments.items()[0].key);
      await factsRead();

      expect(api.stageVideo).not.toHaveBeenCalled();
      expect(attachments.items()).toEqual([]);
    });

    it('sends nothing when the composer closes while the facts are read', async () => {
      attachments.addVideo(clip());

      TestBed.resetTestingModule();
      await factsRead();

      expect(api.stageVideo).not.toHaveBeenCalled();
    });

    it('marks a lost video as failed and uploads it anew', async () => {
      api.stageVideo.mockReturnValue(of(answered));
      attachments.addVideo(clip());
      await factsRead();

      attachments.markMissing(['v']);
      expect(attachments.items()[0]).toMatchObject({ status: 'failed', staged: null });
      attachments.retry(attachments.items()[0].key);

      expect(api.stageVideo).toHaveBeenCalledTimes(2);
      expect(attachments.items()[0]).toMatchObject({ status: 'ready', staged: stagedVideo });
    });
  });
});
