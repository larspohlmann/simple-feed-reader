export interface ServerEvent {
  event: string;
  data: string;
}

const EVENT_END = /\r?\n\r?\n/;

/** Reads server-sent events out of a growing response text, handing out each event once it is complete. */
export class ServerEventReader {
  private consumed = 0;

  read(partialText: string): ServerEvent[] {
    const events: ServerEvent[] = [];
    let rest = partialText.slice(this.consumed);
    let end = EVENT_END.exec(rest);
    while (end !== null) {
      const event = this.parseEvent(rest.slice(0, end.index));
      if (event !== null) {
        events.push(event);
      }
      const length = end.index + end[0].length;
      this.consumed += length;
      rest = rest.slice(length);
      end = EVENT_END.exec(rest);
    }

    return events;
  }

  private parseEvent(block: string): ServerEvent | null {
    let event = 'message';
    const data: string[] = [];
    for (const line of block.split(/\r?\n/)) {
      if (line.startsWith('event:')) {
        event = line.slice('event:'.length).trim();
      } else if (line.startsWith('data:')) {
        data.push(line.slice('data:'.length).replace(/^ /, ''));
      }
    }

    return data.length === 0 ? null : { event, data: data.join('\n') };
  }
}
