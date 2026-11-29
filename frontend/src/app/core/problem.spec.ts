import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { TranslocoService } from '@jsverse/transloco';
import { provideTranslocoTesting } from '../../testing/transloco-testing';
import {
  Problem,
  REQUEST_TOO_LARGE,
  fieldProblemMessage,
  parseProblem,
  parseProblemAsync,
  problemMessage,
  problemText,
} from './problem';

describe('parseProblem', () => {
  it('reads a validation_error problem+json body', () => {
    const error = new HttpErrorResponse({
      status: 422,
      error: {
        type: 'validation_error',
        title: 'Validation failed',
        status: 422,
        errors: { email: ['Not a valid address'] },
      },
    });
    const problem = parseProblem(error);
    expect(problem.type).toBe('validation_error');
    expect(problem.errors?.['email']?.[0]).toBe('Not a valid address');
  });

  it('carries accountStatus through for account_not_active', () => {
    const error = new HttpErrorResponse({
      status: 403,
      error: {
        type: 'account_not_active',
        title: 'x',
        status: 403,
        detail: 'nope',
        accountStatus: 'suspended',
      },
    });
    expect(parseProblem(error).accountStatus).toBe('suspended');
  });

  it('reads the service a problem names', () => {
    const error = new HttpErrorResponse({
      status: 502,
      error: {
        type: 'social_network_unavailable',
        title: 'x',
        status: 502,
        serviceName: 'lemmy.world',
      },
    });

    expect(parseProblem(error).serviceName).toBe('lemmy.world');
  });

  it('falls back to a generic problem when the body is not JSON', () => {
    const error = new HttpErrorResponse({ status: 0, error: 'Network down' });
    const problem = parseProblem(error);
    expect(problem.status).toBe(0);
    expect(problem.title.length).toBeGreaterThan(0);
  });

  // nginx refuses an oversized body itself, so what arrives is its HTML error
  // page -- never problem+json. Classifying it is the only way a feature can
  // tell "too large" apart from every other unparseable failure (#458).
  it('classifies an oversized body from the raw 413 the web server returns', () => {
    const error = new HttpErrorResponse({
      status: 413,
      error: '<html><head><title>413 Request Entity Too Large</title></head></html>',
    });
    const problem = parseProblem(error);
    expect(problem.type).toBe(REQUEST_TOO_LARGE);
    expect(problem.status).toBe(413);
  });

  it('lets the backend keep its own type when it answers 413 with problem+json', () => {
    const error = new HttpErrorResponse({
      status: 413,
      error: { type: 'backup_too_large', title: 'Too large', status: 413 },
    });
    expect(parseProblem(error).type).toBe('backup_too_large');
  });

  it('does not mistake a Blob MIME type for a problem type', () => {
    const error = new HttpErrorResponse({
      status: 500,
      error: new Blob(['server error'], { type: 'text/html' }),
    });

    expect(parseProblem(error).type).toBe('about:blank');
  });

  it('reads a problem+json body delivered as a Blob', async () => {
    const body = new Blob([], { type: 'application/problem+json' });
    body.text = jest.fn().mockResolvedValue(
      JSON.stringify({
        type: 'backup_export_failed',
        title: 'The backup could not be created',
        status: 500,
        detail: 'The server could not read one account record.',
      }),
    );
    const error = new HttpErrorResponse({ status: 500, error: body });

    const problem = await parseProblemAsync(error);

    expect(problem.type).toBe('backup_export_failed');
    expect(problem.detail).toBe('The server could not read one account record.');
  });

  it('uses the safe fallback when a Blob does not contain JSON', async () => {
    const body = new Blob([], { type: 'text/html' });
    body.text = jest.fn().mockResolvedValue('<html>Server error</html>');
    const error = new HttpErrorResponse({ status: 500, error: body });

    await expect(parseProblemAsync(error)).resolves.toEqual({
      type: 'about:blank',
      title: 'The server answered with an unexpected reply (HTTP 500).',
      status: 500,
    });
  });

  // Strato's firewall answers with its Apache 503 page under HTTP 200, so Angular
  // fails JSON.parse and hands the body over as { error, text } (#1112, #1638).
  it('says the web host blocked the request when a 2xx body is an HTML page', () => {
    const error = new HttpErrorResponse({
      status: 200,
      error: {
        error: new SyntaxError('Unexpected token <'),
        text: '<html><head>\n<title>503 Service Unavailable</title>\n</head><body></body></html>',
      },
    });

    expect(parseProblem(error)).toEqual({
      type: 'about:blank',
      title:
        'The web host blocked this request before it reached the app (it answered "503 Service Unavailable").',
      status: 200,
    });
  });

  it('names the web server page title when a non-2xx body is an HTML page', () => {
    const error = new HttpErrorResponse({
      status: 502,
      error: '<html><head><title>  502   Bad\nGateway </title></head></html>',
    });

    expect(parseProblem(error).title).toBe(
      'The web server answered "502 Bad Gateway" instead of the app. Try again in a minute.',
    );
  });

  it('names the web server page title when a Blob body is an HTML page', async () => {
    const body = new Blob([], { type: 'text/html' });
    body.text = jest
      .fn()
      .mockResolvedValue('<html><head><title>504 Gateway Time-out</title></head></html>');
    const error = new HttpErrorResponse({ status: 504, error: body });

    await expect(parseProblemAsync(error)).resolves.toEqual({
      type: 'about:blank',
      title:
        'The web server answered "504 Gateway Time-out" instead of the app. Try again in a minute.',
      status: 504,
    });
  });

  it('carries the HTTP status when a non-HTML body is not a problem document', () => {
    const error = new HttpErrorResponse({ status: 502, error: 'upstream connect error' });

    expect(parseProblem(error)).toEqual({
      type: 'about:blank',
      title: 'The server answered with an unexpected reply (HTTP 502).',
      status: 502,
    });
  });

  it('carries the HTTP status when an HTML body has no title', () => {
    const error = new HttpErrorResponse({
      status: 200,
      error: { text: '<html><body>x</body></html>' },
    });

    expect(parseProblem(error).title).toBe(
      'The server answered with an unexpected reply (HTTP 200).',
    );
  });

  it('keeps "Could not reach the server" for a dropped connection', () => {
    const error = new HttpErrorResponse({ status: 0, error: '<html><title>x</title></html>' });

    expect(parseProblem(error).title).toBe('Could not reach the server');
  });
});

describe('problemMessage', () => {
  const base: Problem = { type: 'about:blank', title: 'Title', status: 422 };

  it('prefers the first field message', () => {
    const problem = {
      ...base,
      detail: 'Detail',
      errors: { url: ['Bad url', 'Other'], name: ['x'] },
    };

    expect(problemMessage(problem)).toBe('Bad url');
  });

  it('falls back to the detail when no field has a message', () => {
    expect(problemMessage({ ...base, detail: 'Detail', errors: {} })).toBe('Detail');
    expect(problemMessage({ ...base, detail: 'Detail', errors: { url: [] } })).toBe('Detail');
  });

  it('falls back to the title without detail or fields', () => {
    expect(problemMessage(base)).toBe('Title');
  });
});

describe('fieldProblemMessage', () => {
  const base: Problem = { type: 'about:blank', title: 'Title', status: 422 };

  it('takes the first message of the named field, ignoring the others', () => {
    const problem = {
      ...base,
      detail: 'Detail',
      errors: { name: ['Taken', 'Other'], url: ['Bad'] },
    };

    expect(fieldProblemMessage(problem, 'name')).toBe('Taken');
  });

  it('falls back to the detail when the field has no message', () => {
    expect(
      fieldProblemMessage({ ...base, detail: 'Detail', errors: { url: ['Bad'] } }, 'name'),
    ).toBe('Detail');
    expect(fieldProblemMessage({ ...base, detail: 'Detail', errors: { name: [] } }, 'name')).toBe(
      'Detail',
    );
  });

  it('falls back to the title without detail or field messages', () => {
    expect(fieldProblemMessage(base, 'name')).toBe('Title');
  });
});

describe('problemText', () => {
  let i18n: TranslocoService;

  beforeEach(() => {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    i18n = TestBed.inject(TranslocoService);
  });

  it('translates a problem type the dictionary knows', () => {
    const problem = { type: 'not_a_feed', title: 'Not a feed', status: 422, detail: 'raw' };
    expect(problemText(problem, i18n)).toBe('No feed could be read at that address.');
  });

  it('falls back to the problem message for a type it does not know', () => {
    const problem = { type: 'other', title: 'Other', status: 400, detail: 'The detail.' };
    expect(problemText(problem, i18n)).toBe('The detail.');
  });
});
