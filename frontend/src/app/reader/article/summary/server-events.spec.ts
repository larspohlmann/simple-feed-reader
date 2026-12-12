import { ServerEventReader } from './server-events';

const DELTA = 'event: delta\ndata: {"text":"A"}\n\n';

describe('ServerEventReader', () => {
  it('reads one completed event', () => {
    expect(new ServerEventReader().read(DELTA)).toEqual([{ event: 'delta', data: '{"text":"A"}' }]);
  });

  it.each(Array.from({ length: DELTA.length + 1 }, (_, offset) => offset))(
    'yields exactly one event when the text arrives split at offset %i',
    (offset) => {
      const reader = new ServerEventReader();
      const events = [...reader.read(DELTA.slice(0, offset)), ...reader.read(DELTA)];

      expect(events).toEqual([{ event: 'delta', data: '{"text":"A"}' }]);
    },
  );

  it('returns two events completed in one chunk', () => {
    const text = DELTA + 'event: done\ndata: {"text":"B"}\n\n';

    expect(new ServerEventReader().read(text).map((event) => event.event)).toEqual([
      'delta',
      'done',
    ]);
  });

  it('returns only events completed since the last call', () => {
    const reader = new ServerEventReader();
    reader.read(DELTA);

    expect(reader.read(DELTA + 'event: done\ndata: {}\n\n')).toEqual([
      { event: 'done', data: '{}' },
    ]);
  });

  it('keeps an escaped newline in the data so JSON decodes it', () => {
    const [event] = new ServerEventReader().read('event: delta\ndata: {"text":"a\\nb"}\n\n');

    expect(JSON.parse(event.data)).toEqual({ text: 'a\nb' });
  });

  it('reads CRLF line endings', () => {
    expect(new ServerEventReader().read('event: delta\r\ndata: 1\r\n\r\n')).toEqual([
      { event: 'delta', data: '1' },
    ]);
  });

  it('defaults an unnamed event to message', () => {
    expect(new ServerEventReader().read('data: x\n\n')).toEqual([{ event: 'message', data: 'x' }]);
  });

  it('joins multi-line data with a newline', () => {
    expect(new ServerEventReader().read('event: x\ndata: a\ndata: b\n\n')).toEqual([
      { event: 'x', data: 'a\nb' },
    ]);
  });

  it('waits for a CRLF terminator split across chunks', () => {
    const reader = new ServerEventReader();

    expect(reader.read('event: x\r\ndata: 1\r\n\r')).toEqual([]);
    expect(reader.read('event: x\r\ndata: 1\r\n\r\n\r\n')).toEqual([{ event: 'x', data: '1' }]);
  });
});
