import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { TranslocoService } from '@jsverse/transloco';
import { AsyncSubject, Observable } from 'rxjs';
import { parseProblem, problemText } from '../../../core/problem';
import { randomUuid } from '../../../shared/random-uuid';
import { ComposerMediaApi } from './composer-media-api';
import { MediaReferenceDto, StagedMediaDto } from './composer-dto';

export interface Attachment {
  key: string;
  status: 'uploading' | 'ready' | 'failed';
  preview: string | null;
  staged: StagedMediaDto | null;
  altText: string;
  error: string | null;
  source: File | string;
}

type Settled = (accepted: boolean) => void;

const NOT_AN_IMAGE = 'social_media_not_an_image';

/** The images of one open composer, shared by all its lanes; each is staged on the server as it is added. */
@Injectable()
export class ComposerAttachments {
  private readonly api = inject(ComposerMediaApi);
  private readonly i18n = inject(TranslocoService);
  private readonly destroyed = inject(DestroyRef);
  private readonly list = signal<readonly Attachment[]>([]);

  readonly items = this.list.asReadonly();
  readonly uploading = computed(() => this.list().some((item) => item.status === 'uploading'));

  /** Adds files up to the limit, in order; answers how many did not fit. */
  addFiles(files: File[], limit: number): number {
    const room = Math.max(0, limit - this.list().length);
    for (const file of files.slice(0, room)) this.stage(file);
    return Math.max(0, files.length - room);
  }

  /** Answers false, and adds nothing, when the address is not an image. */
  addUrl(url: string): Observable<boolean> {
    const answer = new AsyncSubject<boolean>();
    this.stage(url, (accepted) => {
      answer.next(accepted);
      answer.complete();
    });
    return answer.asObservable();
  }

  remove(key: string): void {
    this.drop(key);
  }

  retry(key: string): void {
    const item = this.list().find((candidate) => candidate.key === key);
    if (item === undefined || item.status !== 'failed') return;
    this.update(key, { status: 'uploading', error: null, staged: null, preview: null });
    this.request(key, item.source);
  }

  writeAlt(key: string, text: string): void {
    this.update(key, { altText: text });
  }

  /** Marks the images whose staging the server no longer holds, so the reader can send them again. */
  markMissing(ids: string[]): void {
    const error = this.i18n.translate('social.composer.media.expired');
    for (const item of this.list()) {
      if (item.staged !== null && ids.includes(item.staged.id)) {
        this.update(item.key, { status: 'failed', error, staged: null, preview: null });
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

  private stage(source: File | string, settled?: Settled): void {
    const key = randomUuid();
    this.list.update((items) => [
      ...items,
      { key, status: 'uploading', preview: null, staged: null, altText: '', error: null, source },
    ]);
    this.request(key, source, settled);
  }

  private request(key: string, source: File | string, settled?: Settled): void {
    const staging =
      typeof source === 'string' ? this.api.stageUrl(source) : this.api.stageFile(source);
    staging.pipe(takeUntilDestroyed(this.destroyed)).subscribe({
      next: (staged) => {
        this.update(key, { status: 'ready', staged, preview: staged.preview, error: null });
        settled?.(true);
      },
      error: (error: HttpErrorResponse) => {
        const problem = parseProblem(error);
        if (typeof source === 'string' && problem.type === NOT_AN_IMAGE) {
          this.drop(key);
          settled?.(false);
          return;
        }
        this.update(key, { status: 'failed', error: problemText(problem, this.i18n) });
        settled?.(true);
      },
    });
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
