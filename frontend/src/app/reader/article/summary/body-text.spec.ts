import { plainTextOf, transcriptTextOf } from './body-text';

describe('body text', () => {
  it('turns html into collapsed plain text', () => {
    expect(plainTextOf('<p>Größe</p><p>two words</p>')).toBe('Größe two words');
  });

  it('reads a transcript as its paragraphs', () => {
    const transcript = {
      language: 'en',
      paragraphs: [
        { startSeconds: 0, speaker: 'Ada', text: ' Hello there. ' },
        { startSeconds: 5, speaker: null, text: '' },
        { startSeconds: 9, speaker: 'Bob', text: 'Hi.' },
      ],
    };

    expect(transcriptTextOf(transcript)).toBe('Hello there.\n\nHi.');
  });
});
