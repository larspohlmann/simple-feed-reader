import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ComposerAttachments } from './composer-attachments';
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
    expect(attachments.items()[0]).toMatchObject({ status: 'uploading', preview: null });
    expect(attachments.uploading()).toBe(true);

    answer.next(staged('a'));
    expect(attachments.items()[0]).toMatchObject({
      status: 'ready',
      preview: 'data:image/jpeg;base64,a',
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

    expect(attachments.items()).toEqual([]);
  });
});
