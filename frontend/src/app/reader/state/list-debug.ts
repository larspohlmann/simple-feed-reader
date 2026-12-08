import { HttpHeaders } from '@angular/common/http';

export const LIST_SOURCES = [
  'cache',
  'database-cached',
  'database-not-stored',
  'database-uncached',
  'database-cache-off',
] as const;

export type ListSource = (typeof LIST_SOURCES)[number];

/** Where a list page came from and how long it took, for an account the admin's debug setting covers (#2797). */
export interface ListDebug {
  source: ListSource;
  builtAt: string | null;
  writtenAt: string | null;
  serverMs: number | null;
  totalMs: number;
}

/** The debug a list response carries in its headers; null when it names no known source. */
export function parseListDebug(headers: HttpHeaders, totalMs: number): ListDebug | null {
  const source = LIST_SOURCES.find((known) => known === headers.get('X-List-Source'));
  if (source === undefined) return null;
  return {
    source,
    builtAt: headers.get('X-List-Built-At'),
    writtenAt: headers.get('X-List-Written-At'),
    serverMs: parseAppDuration(headers.get('Server-Timing')),
    totalMs,
  };
}

const APP_DURATION = /(?:^|,)\s*app(?:;[^,]*?)?;\s*dur=(\d+(?:\.\d+)?)/;

function parseAppDuration(serverTiming: string | null): number | null {
  const duration = serverTiming?.match(APP_DURATION)?.[1];
  return duration === undefined ? null : Number(duration);
}
