import * as v8 from 'node:v8';

// jsdom's global scope lacks structuredClone, which fake-indexeddb needs to store records.
globalThis.structuredClone ??= <T>(value: T): T => v8.deserialize(v8.serialize(value)) as T;

import 'fake-indexeddb/auto';
import { IDBFactory } from 'fake-indexeddb';

/** Call before the describe's own `beforeEach`, so every test starts on an empty database. */
export function useFreshIndexedDatabase(): void {
  beforeEach(() => {
    (globalThis as unknown as { indexedDB: IDBFactory }).indexedDB = new IDBFactory();
  });
}
