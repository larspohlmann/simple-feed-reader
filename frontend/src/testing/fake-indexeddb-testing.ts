import 'fake-indexeddb/auto';
import { IDBFactory } from 'fake-indexeddb';

/** Call before the describe's own `beforeEach`, so every test starts on an empty database. */
export function useFreshIndexedDatabase(): void {
  beforeEach(() => {
    (globalThis as unknown as { indexedDB: IDBFactory }).indexedDB = new IDBFactory();
  });
}

/** Counts the value reads a store serves from now on; the spies go with `jest.restoreAllMocks()`. */
export function countValueReads(storeName: string): () => number {
  let reads = 0;
  for (const method of ['get', 'getAll', 'openCursor'] as const) {
    const original = IDBObjectStore.prototype[method] as (...args: unknown[]) => unknown;
    jest.spyOn(IDBObjectStore.prototype, method).mockImplementation(function (
      this: IDBObjectStore,
      ...args: unknown[]
    ) {
      if (this.name === storeName) reads++;
      return original.apply(this, args);
    } as never);
  }
  return () => reads;
}
