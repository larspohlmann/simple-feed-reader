import { HttpErrorResponse, HttpEvent, HttpEventType } from '@angular/common/http';
import { DestroyRef, Injectable, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { TranslocoService } from '@jsverse/transloco';
import { Observable, Subscription, filter, finalize, from, map, of, switchMap, tap } from 'rxjs';
import { parseProblem, problemText } from '../../../core/problem';
import { randomUuid } from '../../../shared/random-uuid';
import { ComposerMediaApi } from './composer-media-api';
import { MediaReferenceDto, StagedMediaDto } from './composer-dto';
import { VideoFacts, readVideoFacts } from './video-facts';

export interface Attachment {
  key: string;
  kind: 'image' | 'video';
  status: 'uploading' | 'ready' | 'failed' | 'refused';
  staged: StagedMediaDto | null;
  altText: string;
  error: string | null;
  source: File | string;
  /** The part of an uploading video's bytes already sent, 0 to 1. */
  share: number | null;
  /** What the browser read from a video; its preview, as the server sends none. */
  facts: VideoFacts | null;
}

type Settled = (accepted: boolean) => void;

/** The staging endpoint's byte cap, checked here so a larger file is never sent. */
export const MAX_STAGED_BYTES = 20_000_000;

@Injectable()
export class ComposerAttachments {
  private readonly api = inject(ComposerMediaApi);
  private readonly i18n = inject(TranslocoService);
  private readonly destroyed = inject(DestroyRef);
  private readonly list = signal<readonly Attachment[]>([]);
  private readonly inFlight = new Map<string, Subscription>();

  readonly items = this.list.asReadonly();
  readonly uploading = computed(() => this.list().some((item) => item.status === 'uploading'));
  readonly hasVideo = computed(() => this.list().some((item) => item.kind === 'video'));
  readonly failed = computed(() =>
    this.list().some((item) => item.status === 'failed' || item.status === 'refused'),
  );

  addFiles(files: File[], limit: number): number {
    const room = Math.max(0, limit - this.list().length);
    for (const file of files.slice(0, room)) this.stage(file, 'image');
    return Math.max(0, files.length - room);
  }

  /** Answers true once the address staged as an image; otherwise false, and it adds nothing. */
  addUrl(url: string): Observable<boolean> {
    return new Observable<boolean>((answer) => {
      this.stage(url, 'image', (accepted) => {
        answer.next(accepted);
        answer.complete();
      });
    });
  }

  addVideo(file: File): void {
    this.stage(file, 'video');
  }

  remove(key: string): void {
    const staging = this.inFlight.get(key);
    this.inFlight.delete(key);
    staging?.unsubscribe();
    this.drop(key);
  }

  retry(key: string): void {
    const item = this.list().find((candidate) => candidate.key === key);
    if (item === undefined || item.status !== 'failed') return;
    this.update(key, { status: 'uploading', error: null, staged: null });
    this.request(item);
  }

  writeAlt(key: string, text: string): void {
    this.update(key, { altText: text });
  }

  markMissing(ids: string[]): void {
    const error = this.i18n.translate('social.composer.media.expired');
    for (const item of this.list()) {
      if (item.staged !== null && ids.includes(item.staged.id)) {
        this.update(item.key, { status: 'failed', error, staged: null });
      }
    }
  }

  references(): MediaReferenceDto[] {
    return this.list().flatMap((item) =>
      item.status === 'ready' && item.staged !== null
        ? [{ id: item.staged.id, altText: item.altText }]
        : [],
    );
  }

  private stage(source: File | string, kind: Attachment['kind'], settled?: Settled): void {
    const attachment: Attachment = {
      key: randomUuid(),
      kind,
      status: 'uploading',
      staged: null,
      altText: '',
      error: null,
      source,
      share: null,
      facts: null,
    };
    this.list.update((items) => [...items, attachment]);
    this.request(attachment, settled);
  }

  private request(attachment: Attachment, settled?: Settled): void {
    const { key } = attachment;
    if (this.isOverImageCap(attachment)) {
      this.update(key, {
        status: 'failed',
        error: this.i18n.translate('problem.social_media_too_large'),
      });
      return;
    }
    const staging = this.upload(attachment)
      .pipe(
        takeUntilDestroyed(this.destroyed),
        finalize(() => settled?.(this.isReady(key))),
      )
      .subscribe({
        next: (staged) => {
          this.inFlight.delete(key);
          const refusal = this.refusalFor(key, staged);
          if (refusal !== null) {
            this.update(key, { status: 'refused', staged: null, error: refusal, share: null });
            return;
          }
          this.update(key, { status: 'ready', staged, error: null, share: null });
        },
        error: (error: HttpErrorResponse) => {
          this.inFlight.delete(key);
          if (settled !== undefined) {
            this.drop(key);
            return;
          }
          this.update(key, {
            status: 'failed',
            error: problemText(parseProblem(error), this.i18n),
            share: null,
          });
        },
      });
    if (!staging.closed) this.inFlight.set(key, staging);
  }

  private isOverImageCap({ kind, source }: Attachment): boolean {
    return kind === 'image' && source instanceof File && source.size > MAX_STAGED_BYTES;
  }

  private upload(attachment: Attachment): Observable<StagedMediaDto> {
    const { kind, source } = attachment;
    if (typeof source === 'string') return this.api.stageUrl(source);
    return kind === 'video' ? this.uploadVideo(attachment, source) : this.api.stageFile(source);
  }

  private uploadVideo(attachment: Attachment, file: File): Observable<StagedMediaDto> {
    return this.readFacts(attachment, file).pipe(
      switchMap((facts) => this.api.stageVideo(file, facts)),
      tap((event) => this.showShare(attachment.key, event, file.size)),
      filter((event) => event.type === HttpEventType.Response),
      map((response) => response.body as StagedMediaDto),
    );
  }

  private readFacts({ key, facts }: Attachment, file: File): Observable<VideoFacts> {
    if (facts !== null) return of(facts);
    return from(readVideoFacts(file)).pipe(tap((read) => this.update(key, { facts: read })));
  }

  private showShare(key: string, event: HttpEvent<StagedMediaDto>, size: number): void {
    if (event.type !== HttpEventType.UploadProgress) return;
    this.update(key, { share: Math.min(1, event.loaded / Math.max(1, size)) });
  }

  private refusalFor(key: string, staged: StagedMediaDto): string | null {
    const others = this.list().filter((item) => item.key !== key && item.staged !== null);
    if (others.length === 0) return null;
    if (staged.animated) return this.i18n.translate('social.composer.media.animatedAlone');
    return others.some((item) => item.staged?.animated === true)
      ? this.i18n.translate('social.composer.media.besideAnimated')
      : null;
  }

  private isReady(key: string): boolean {
    return this.list().some((item) => item.key === key && item.status === 'ready');
  }

  private update(key: string, change: Partial<Attachment>): void {
    this.list.update((items) =>
      items.map((item) => (item.key === key ? { ...item, ...change } : item)),
    );
  }

  private drop(key: string): void {
    this.list.update((items) => items.filter((item) => item.key !== key));
  }
}
