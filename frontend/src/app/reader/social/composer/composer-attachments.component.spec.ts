import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse, HttpEventType, HttpResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ComposerAttachments } from './composer-attachments';
import { ComposerAttachmentsComponent } from './composer-attachments.component';
import { StagedMediaDto } from './composer-dto';
import { ComposerMediaIntake } from './composer-media-intake';
import { ComposerLanes } from './composer-lanes';
import { ComposerLane } from './composer-lane';
import { ComposerMediaApi } from './composer-media-api';
import { VideoFacts, readVideoFacts } from './video-facts';

jest.mock('./video-facts');

const staged: StagedMediaDto = {
  id: 'one',
  mediaType: 'image',
  mimeType: 'image/png',
  width: 10,
  height: 10,
  animated: false,
  preview: 'data:image/png;base64,one',
};
const file = new File(['x'], 'a.png', { type: 'image/png' });

@Component({
  imports: [ComposerAttachmentsComponent],
  template: '<app-composer-attachments [lanes]="lanes()" />',
  providers: [
    ComposerAttachments,
    ComposerMediaIntake,
    {
      provide: ComposerLanes,
      useValue: { active: () => [], attachLimit: () => 4, videoCap: () => 0 },
    },
  ],
})
class Host {
  readonly lanes = signal<ComposerLane[]>([]);
}

describe('ComposerAttachmentsComponent', () => {
  let api: { stageFile: jest.Mock; stageUrl: jest.Mock; stageVideo: jest.Mock };

  function mount(lanes: unknown[] = []) {
    api = { stageFile: jest.fn(), stageUrl: jest.fn(), stageVideo: jest.fn() };
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: ComposerMediaApi, useValue: api }],
    });
    const fixture = TestBed.createComponent(Host);
    fixture.componentInstance.lanes.set(lanes as ComposerLane[]);
    fixture.detectChanges();
    const attachments = fixture.debugElement.injector.get(ComposerAttachments);
    const root = fixture.nativeElement as HTMLElement;
    return { fixture, attachments, root };
  }

  const lane = (maxAltText: number | null) => ({
    network: 'mastodon',
    context: () => ({ media: { maxAltText } }),
  });

  it('shows a spinner while uploading, then the preview', () => {
    const { fixture, attachments, root } = mount();
    const answer = new Subject<StagedMediaDto>();
    api.stageFile.mockReturnValue(answer);

    attachments.addFiles([file], 4);
    fixture.detectChanges();
    expect(root.querySelector('app-spinner')).not.toBeNull();

    answer.next(staged);
    fixture.detectChanges();
    expect(root.querySelector('img')!.getAttribute('src')).toBe(staged.preview);
  });

  it('marks a missing description and removes the marker once one is written', () => {
    const { fixture, attachments, root } = mount();
    api.stageFile.mockReturnValue(of(staged));
    attachments.addFiles([file], 4);
    fixture.detectChanges();
    expect(root.querySelector('.missing')).not.toBeNull();
    expect(root.querySelector('textarea')!.getAttribute('placeholder')).toBe('Describe the image');

    const alt = root.querySelector('textarea')!;
    alt.value = 'A cat';
    alt.dispatchEvent(new Event('input'));
    fixture.detectChanges();

    expect(attachments.references()).toEqual([{ id: 'one', altText: 'A cat' }]);
    expect(root.querySelector('.missing')).toBeNull();
  });

  it('counts the description against each lane that has a limit', () => {
    const { fixture, attachments, root } = mount([lane(1500), lane(null)]);
    api.stageFile.mockReturnValue(of(staged));
    attachments.addFiles([file], 4);
    attachments.writeAlt(attachments.items()[0].key, 'Cat');
    fixture.detectChanges();

    const counters = root.querySelectorAll('.counter');
    expect(counters).toHaveLength(1);
    expect(counters[0].textContent).toContain('3 / 1500');
  });

  it('shows the error with a retry on a failed upload', () => {
    const { fixture, attachments, root } = mount();
    api.stageFile.mockReturnValueOnce(
      throwError(() => new HttpErrorResponse({ status: 413, error: { title: 'Too big' } })),
    );
    attachments.addFiles([file], 4);
    fixture.detectChanges();
    expect(root.querySelector('.error')).not.toBeNull();

    api.stageFile.mockReturnValue(of(staged));
    (root.querySelector('app-button button') as HTMLButtonElement).click();
    fixture.detectChanges();

    expect(attachments.items()[0].status).toBe('ready');
  });

  it('removes an attachment', () => {
    const { fixture, attachments, root } = mount();
    api.stageFile.mockReturnValue(of(staged));
    attachments.addFiles([file], 4);
    fixture.detectChanges();

    (root.querySelector('.remove') as HTMLButtonElement).click();
    fixture.detectChanges();

    expect(root.querySelectorAll('.attachment')).toHaveLength(0);
  });

  it('an animated gif shows its badge', () => {
    const { fixture, attachments, root } = mount();
    api.stageFile.mockReturnValue(of({ ...staged, animated: true }));
    attachments.addFiles([file], 4);
    fixture.detectChanges();
    expect(root.querySelector('.gif-badge')?.textContent?.trim()).toBe('GIF');

    api.stageFile.mockReturnValue(of(staged));
    attachments.remove(attachments.items()[0].key);
    attachments.addFiles([file], 4);
    fixture.detectChanges();
    expect(root.querySelector('.gif-badge')).toBeNull();
  });

  it('a gif conflict offers remove, not retry', () => {
    const { fixture, attachments, root } = mount();
    api.stageFile
      .mockReturnValueOnce(of(staged))
      .mockReturnValueOnce(of({ ...staged, id: 'g', animated: true }));
    attachments.addFiles([file, file], 4);
    fixture.detectChanges();

    expect(root.querySelector('.error')).not.toBeNull();
    expect(root.querySelector('.details app-button')).toBeNull();
    expect(root.querySelector('.remove')).not.toBeNull();
  });

  describe('a video', () => {
    const FRAME = 'data:image/jpeg;base64,frame';
    const video = new File(['0123456789'], 'a.mp4', { type: 'video/mp4' });
    const stagedVideo: StagedMediaDto = {
      ...staged,
      mediaType: 'video',
      mimeType: 'video/mp4',
      preview: null,
    };
    const facts = (overrides: Partial<VideoFacts> = {}): VideoFacts => ({
      width: 640,
      height: 360,
      durationMs: 42_000,
      preview: FRAME,
      ...overrides,
    });
    const settle = () => new Promise((resolve) => setTimeout(resolve));

    async function attach(read: VideoFacts) {
      jest.mocked(readVideoFacts).mockResolvedValue(read);
      const mounted = mount();
      const answer = new Subject<unknown>();
      api.stageVideo.mockReturnValue(answer);
      mounted.attachments.addVideo(video);
      mounted.fixture.detectChanges();
      const render = async () => {
        await settle();
        mounted.fixture.detectChanges();
      };
      await render();
      const progress = async (loaded: number) => {
        answer.next({ type: HttpEventType.UploadProgress, loaded });
        await render();
      };
      const finish = async () => {
        answer.next(new HttpResponse({ body: stagedVideo }));
        answer.complete();
        await render();
      };
      return { ...mounted, progress, finish };
    }

    const bar = (root: HTMLElement) => root.querySelector('[role="progressbar"]');

    it('shows the frame, the share while uploading and then the length', async () => {
      const { root, progress, finish } = await attach(facts());
      expect(root.querySelector('img')!.getAttribute('src')).toBe(FRAME);
      expect(root.querySelector('.thumb app-spinner')).not.toBeNull();
      expect(bar(root)).toBeNull();

      await progress(6);
      expect(root.querySelector('.thumb app-spinner')).toBeNull();
      expect(bar(root)!.getAttribute('aria-valuenow')).toBe('60');
      expect(bar(root)!.getAttribute('aria-label')).toBe('Uploading video, 60 %');
      expect(root.querySelector('.length-badge')).toBeNull();

      await finish();
      expect(bar(root)).toBeNull();
      const length = root.querySelector('.length-badge')!;
      expect(length.textContent!.trim()).toBe('0:42');
      expect(length.getAttribute('aria-label')).toBe('Video, 0:42');
      expect(root.querySelector('textarea')!.getAttribute('placeholder')).toBe(
        'Describe the video',
      );
    });

    it('shows a film icon for a video the browser cannot draw', async () => {
      const { root, progress, finish } = await attach(facts({ preview: null, durationMs: null }));
      await progress(5);
      expect(root.querySelector('.thumb app-icon')!.textContent!.trim()).toBe('movie');

      await finish();
      expect(root.querySelector('.thumb app-icon')!.textContent!.trim()).toBe('movie');
      expect(root.querySelector('img')).toBeNull();
      expect(root.querySelector('.length-badge')).toBeNull();
    });
  });
});
