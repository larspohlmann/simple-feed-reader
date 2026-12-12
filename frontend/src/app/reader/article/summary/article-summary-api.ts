import { HttpClient, HttpErrorResponse, HttpEvent, HttpEventType } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, catchError, defer, filter, mergeMap, throwError } from 'rxjs';
import { API_BASE_URL } from '../../../core/api';
import { Problem } from '../../../core/problem';
import { ServerEvent, ServerEventReader } from './server-events';
import { SavedSummary, SummaryStreamEvent, SummaryTarget } from './summary.models';

/** Never shown: a problem the reader is told of is worded by its type. */
const MALFORMED_STREAM: Problem = { type: 'malformed_stream', title: '', status: 0 };

/** Generating an article summary: the answer streams in as server-sent events. */
@Injectable({ providedIn: 'root' })
export class ArticleSummaryApi {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);

  generate(target: SummaryTarget, text: string): Observable<SummaryStreamEvent> {
    return defer(() => {
      const reader = new ServerEventReader();

      return this.http
        .request('POST', this.urlOf(target), {
          body: this.bodyOf(target, text),
          observe: 'events',
          reportProgress: true,
          responseType: 'text',
        })
        .pipe(
          mergeMap((event) => this.streamEventsOf(event, reader)),
          filter((event): event is SummaryStreamEvent => event !== null),
          catchError((error: unknown) => throwError(() => this.withParsedBody(error))),
        );
    });
  }

  private urlOf(target: SummaryTarget): string {
    return target.kind === 'entry'
      ? `${this.base}/api/entries/${target.entryId}/summary`
      : `${this.base}/api/reader/summary`;
  }

  private bodyOf(target: SummaryTarget, text: string): object {
    return target.kind === 'entry'
      ? { text, source: target.source }
      : { url: target.url, token: target.token, text };
  }

  private streamEventsOf(
    event: HttpEvent<string>,
    reader: ServerEventReader,
  ): (SummaryStreamEvent | null)[] {
    const textSoFar =
      event.type === HttpEventType.DownloadProgress
        ? event.partialText
        : event.type === HttpEventType.Response
          ? event.body
          : null;

    return reader.read(textSoFar ?? '').map((serverEvent) => this.toStreamEvent(serverEvent));
  }

  private withParsedBody(error: unknown): unknown {
    if (!(error instanceof HttpErrorResponse) || typeof error.error !== 'string') {
      return error;
    }
    try {
      return new HttpErrorResponse({
        error: JSON.parse(error.error),
        headers: error.headers,
        status: error.status,
        statusText: error.statusText,
        url: error.url ?? undefined,
      });
    } catch {
      return error;
    }
  }

  private toStreamEvent(serverEvent: ServerEvent): SummaryStreamEvent | null {
    try {
      switch (serverEvent.event) {
        case 'delta':
          return { type: 'delta', text: (JSON.parse(serverEvent.data) as { text: string }).text };
        case 'done':
          return { type: 'done', summary: JSON.parse(serverEvent.data) as SavedSummary };
        case 'error':
          return { type: 'error', problem: JSON.parse(serverEvent.data) as Problem };
        default:
          return null;
      }
    } catch {
      return { type: 'error', problem: MALFORMED_STREAM };
    }
  }
}
