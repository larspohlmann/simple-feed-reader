import { HttpHeaders } from '@angular/common/http';

export const LIST_SOURCE_KEYS = {
  cache: 'reader.listSource.cache',
  'cache-patched': 'reader.listSource.cachePatched',
  'database-cached': 'reader.listSource.databaseCached',
  'database-not-stored': 'reader.listSource.databaseNotStored',
  'database-uncached': 'reader.listSource.databaseUncached',
  'database-cache-off': 'reader.listSource.databaseCacheOff',
} as const;

export type ListSource = keyof typeof LIST_SOURCE_KEYS;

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
  const source = headers.get('X-List-Source');
  if (!isListSource(source)) return null;
  return {
    source,
    builtAt: headers.get('X-List-Built-At'),
    writtenAt: headers.get('X-List-Written-At'),
    serverMs: parseAppDuration(headers.get('Server-Timing')),
    totalMs,
  };
}

const APP_DURATION = /(?:^|,)\s*app(?:;[^,]*?)?;\s*dur=(\d+(?:\.\d+)?)/;

function isListSource(value: string | null): value is ListSource {
  return value !== null && Object.hasOwn(LIST_SOURCE_KEYS, value);
}

function parseAppDuration(serverTiming: string | null): number | null {
  const duration = serverTiming?.match(APP_DURATION)?.[1];
  return duration === undefined ? null : Number(duration);
}
