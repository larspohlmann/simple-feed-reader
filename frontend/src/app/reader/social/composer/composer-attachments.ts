import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { TranslocoService } from '@jsverse/transloco';
import { Observable, Subscription, finalize } from 'rxjs';
import { parseProblem, problemText } from '../../../core/problem';
import { randomUuid } from '../../../shared/random-uuid';
import { ComposerMediaApi } from './composer-media-api';
import { MediaReferenceDto, StagedMediaDto } from './composer-dto';

export interface Attachment {
  key: string;
  status: 'uploading' | 'ready' | 'failed';
  staged: StagedMediaDto | null;
  altText: string;
  error: string | null;
  source: File | string;
  retryable: boolean;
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
  readonly failed = computed(() => this.list().some((item) => item.status === 'failed'));

  addFiles(files: File[], limit: number): number {
    const room = Math.max(0, limit - this.list().length);
    for (const file of files.slice(0, room)) this.stage(file);
    return Math.max(0, files.length - room);
  }

  /** Answers true once the address staged as an image; otherwise false, and it adds nothing. */
  addUrl(url: string): Observable<boolean> {
    return new Observable<boolean>((answer) => {
      this.stage(url, (accepted) => {
        answer.next(accepted);
        answer.complete();
      });
    });
  }

  remove(key: string): void {
    const staging = this.inFlight.get(key);
    this.inFlight.delete(key);
    staging?.unsubscribe();
    this.drop(key);
  }

  retry(key: string): void {
    const item = this.list().find((candidate) => candidate.key === key);
    if (item === undefined || item.status !== 'failed' || !item.retryable) return;
    this.update(key, { status: 'uploading', error: null, staged: null });
    this.request(key, item.source);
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

  private stage(source: File | string, settled?: Settled): void {
    const key = randomUuid();
    this.list.update((items) => [
      ...items,
      { key, status: 'uploading', staged: null, altText: '', error: null, source, retryable: true },
    ]);
    this.request(key, source, settled);
  }

  private request(key: string, source: File | string, settled?: Settled): void {
    if (source instanceof File && source.size > MAX_STAGED_BYTES) {
      this.update(key, {
        status: 'failed',
        error: this.i18n.translate('problem.social_media_too_large'),
      });
      return;
    }
    const staging = (
      typeof source === 'string' ? this.api.stageUrl(source) : this.api.stageFile(source)
    )
      .pipe(
        takeUntilDestroyed(this.destroyed),
        finalize(() => settled?.(this.isReady(key))),
      )
      .subscribe({
        next: (staged) => {
          this.inFlight.delete(key);
          const refusal = this.refusalFor(key, staged);
          if (refusal !== null) {
            this.update(key, { status: 'failed', staged: null, error: refusal, retryable: false });
            return;
          }
          this.update(key, { status: 'ready', staged, error: null });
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
          });
        },
      });
    if (!staging.closed) this.inFlight.set(key, staging);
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
