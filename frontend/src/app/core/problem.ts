import { HttpErrorResponse } from '@angular/common/http';
import { TranslocoService } from '@jsverse/transloco';
import { translationOf } from './i18n/translation-of';

export interface Problem {
  type: string;
  title: string;
  status: number;
  detail?: string;
  errors?: Record<string, string[]>;
  accountStatus?: string;
  serviceName?: string;
  /** Set only on the 409 a passkey relying-party id change raises while
   *  credentials still exist -- the count the confirmation prompt quotes
   *  (RelyingPartyChangeRequiresConfirmationException, #624). */
  invalidatedPasskeyCount?: number;
  /** Set only by `PasskeyService.toProblem()`'s `DOMException`/local-`Error`
   *  branch (#624), never by `parseProblem()`/`fallbackProblem()`. Needed
   *  because `status: 0` alone is ambiguous: both a rejected ceremony and a
   *  genuine dropped connection produce it, but `title` differs -- raw
   *  `DOMException.message` in the first, this app's translated "Could not
   *  reach the server" in the second -- so a caller hiding one must not hide
   *  the other. (`outcomeIsUnproven()` below reads
   *  plain `status === 0` differently, confirming the status alone cannot be
   *  the discriminator here.) */
  ceremonyRejected?: true;
}

/** The most specific message a problem carries: its first field message, else its detail, else its title. */
export function problemMessage(problem: Problem): string {
  return Object.values(problem.errors ?? {})[0]?.[0] ?? problem.detail ?? problem.title;
}

/** The message a problem carries for one request field, else its detail, else its title. */
export function fieldProblemMessage(problem: Problem, field: string): string {
  return problem.errors?.[field]?.[0] ?? problem.detail ?? problem.title;
}

/** The problem in the reader's language when `problem.<type>` is translated, else its most specific message. */
export function problemText(problem: Problem, i18n: TranslocoService): string {
  return translationOf(i18n, `problem.${problem.type}`) ?? problemMessage(problem);
}

/** A request whose outcome the response cannot prove: a dropped connection
 *  (status 0) or a 5xx -- gateway timeout, OOM-killed worker -- may have run
 *  server-side before it failed. Callers that must not act as if the server
 *  refused (a wipe, an irreversible browser signal) branch on this. */
export function outcomeIsUnproven(problem: Problem): boolean {
  return problem.status === 0 || problem.status >= 500;
}

/** An oversized request body, refused by the web server before the app ran;
 *  features that upload a file match on this to offer their own wording (#458). */
export const REQUEST_TOO_LARGE = 'request_too_large';

/** Map any HttpErrorResponse to the backend's problem+json contract, with a
 *  fallback that names what the response contained when the body is missing
 *  or not problem+json (network errors, gateways, web-server pages). */
export function parseProblem(error: HttpErrorResponse): Problem {
  return (
    problemFromBody(error.error, error.status) ?? fallbackProblem(error, responseText(error.error))
  );
}

/** Read an error body that Angular delivered as a Blob before mapping it. */
export async function parseProblemAsync(error: HttpErrorResponse): Promise<Problem> {
  if (!(error.error instanceof Blob)) return parseProblem(error);

  const text = await error.error.text().catch(() => '');
  return problemFromBody(parseJsonOrNull(text), error.status) ?? fallbackProblem(error, text);
}

function problemFromBody(body: unknown, status: number): Problem | null {
  if (!isProblemBody(body)) return null;

  return {
    type: String(body['type'] ?? 'about:blank'),
    title: String(body['title'] ?? 'Request failed'),
    status: numberField(body, 'status') ?? status,
    detail: stringField(body, 'detail'),
    errors: (body['errors'] as Record<string, string[]> | undefined) ?? undefined,
    accountStatus: stringField(body, 'accountStatus'),
    serviceName: stringField(body, 'serviceName'),
    invalidatedPasskeyCount: numberField(body, 'invalidatedPasskeyCount'),
  };
}

function isProblemBody(body: unknown): body is Record<string, unknown> {
  return !!body && !(body instanceof Blob) && typeof body === 'object' && 'type' in body;
}

function stringField(fields: Record<string, unknown>, key: string): string | undefined {
  const value = fields[key];
  return typeof value === 'string' ? value : undefined;
}

function numberField(fields: Record<string, unknown>, key: string): number | undefined {
  const value = fields[key];
  return typeof value === 'number' ? value : undefined;
}

function parseJsonOrNull(text: string): unknown {
  try {
    return JSON.parse(text);
  } catch {
    return null;
  }
}

/** A 2xx body that failed JSON.parse arrives as Angular's `{ error, text }`;
 *  a non-2xx body it could not parse stays a plain string. */
function responseText(body: unknown): string {
  if (typeof body === 'string') return body;
  if (body && typeof body === 'object' && 'text' in body && typeof body.text === 'string') {
    return body.text;
  }
  return '';
}

function fallbackProblem(error: HttpErrorResponse, text: string): Problem {
  if (error.status === 413) {
    return {
      type: REQUEST_TOO_LARGE,
      title: 'The file is too large for this server to accept',
      status: error.status,
    };
  }
  if (error.status === 0) {
    return { type: 'about:blank', title: 'Could not reach the server', status: error.status };
  }
  return { type: 'about:blank', title: unexpectedReplyTitle(error, text), status: error.status };
}

function unexpectedReplyTitle(error: HttpErrorResponse, text: string): string {
  const pageTitle = htmlPageTitle(text);
  if (pageTitle === null) {
    return `The server answered with an unexpected reply (HTTP ${error.status}).`;
  }
  if (isSuccessStatus(error.status)) {
    return `The web host blocked this request before it reached the app (it answered "${pageTitle}").`;
  }

  return `The web server answered "${pageTitle}" instead of the app. Try again in a minute.`;
}

/** The app never answers a 2xx with HTML, so such a page comes from a host-level filter. */
function isSuccessStatus(status: number): boolean {
  return status >= 200 && status < 300;
}

function htmlPageTitle(text: string): string | null {
  const title = /<title[^>]*>([^<]*)<\/title>/i.exec(text)?.[1]?.replace(/\s+/g, ' ').trim();
  return title ? title : null;
}
