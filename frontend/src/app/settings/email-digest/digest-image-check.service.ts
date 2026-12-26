import { Injectable, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { Observable, Subject, of, startWith, switchAll } from 'rxjs';
import { DIGEST_WRITER, DigestImageCheckResult } from '../../core/preferences/digest-writer';

export type DigestImageCheckStatus = DigestImageCheckResult | 'running';

/** The latest check of the image address; a newer one replaces it. */
@Injectable()
export class DigestImageCheck {
  private readonly writer = inject(DIGEST_WRITER);
  private readonly checks = new Subject<Observable<DigestImageCheckStatus | null>>();

  readonly status = toSignal(this.checks.pipe(switchAll()), { initialValue: null });

  start(imageBaseUrl: string | null): void {
    this.checks.next(
      this.writer
        .checkImageAddress(imageBaseUrl)
        .pipe(startWith<DigestImageCheckStatus>('running')),
    );
  }

  clear(): void {
    this.checks.next(of(null));
  }
}
