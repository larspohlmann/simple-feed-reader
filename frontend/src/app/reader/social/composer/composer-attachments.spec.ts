import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ComposerAttachments, MAX_STAGED_BYTES } from './composer-attachments';
import { StagedMediaDto } from './composer-dto';
import { ComposerMediaApi } from './composer-media-api';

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
  let api: { stageFile: jest.Mock; stageUrl: jest.Mock };
  let attachments: ComposerAttachments;

  beforeEach(() => {
    api = { stageFile: jest.fn(), stageUrl: jest.fn() };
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
});
