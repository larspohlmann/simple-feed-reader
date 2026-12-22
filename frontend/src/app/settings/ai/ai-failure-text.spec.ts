import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AiFailure } from './ai-failure';
import { AiFailureText } from './ai-failure-text';

describe('AiFailureText', () => {
  function describeFailure(failure: AiFailure): string {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    return TestBed.inject(AiFailureText).message(failure);
  }

  it('names a rejected field by its label', () => {
    expect(
      describeFailure({
        kind: 'validation',
        detail: 'One or more fields are invalid.',
        fieldErrors: [
          { field: 'apiKey', messages: ['This value is too short.'] },
          { field: 'baseUrl', messages: ['This value is not a valid URL.'] },
        ],
      }),
    ).toBe('API key: This value is too short. Address: This value is not a valid URL.');
  });

  it('names an unrecognised field by its raw path rather than dropping it', () => {
    expect(
      describeFailure({
        kind: 'validation',
        detail: null,
        fieldErrors: [{ field: 'somethingNew', messages: ['Nope.'] }],
      }),
    ).toBe('somethingNew: Nope.');
  });

  it.each([
    ['limit', 'You have reached the maximum number of saved models.'],
    ['rateLimited', 'Too many requests to the provider. Wait a few minutes and try again.'],
    ['notConfigured', 'Connect a provider first.'],
    [
      'unreadableKey',
      'The stored API key can no longer be read. Connect the provider again and delete its old models.',
    ],
  ] as const)(
    'keeps the translated message for %s, whose next move the server does not name',
    (kind, text) => {
      expect(
        describeFailure({ kind, detail: 'The sentence of the server.', fieldErrors: [] }),
      ).toBe(text);
    },
  );

  it('falls back to its own words when the provider gave no reason', () => {
    expect(describeFailure({ kind: 'provider', detail: null, fieldErrors: [] })).toBe(
      'The provider could not be used. Check the address and the key.',
    );
  });
});
