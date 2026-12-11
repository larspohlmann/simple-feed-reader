import 'fake-indexeddb/auto';
import { IDBFactory } from 'fake-indexeddb';

/** Call before the describe's own `beforeEach`, so every test starts on an empty database. */
export function useFreshIndexedDatabase(): void {
  beforeEach(() => {
    (globalThis as unknown as { indexedDB: IDBFactory }).indexedDB = new IDBFactory();
  });
}
