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
  const spies = (['get', 'getAll', 'openCursor'] as const).map((method) =>
    jest.spyOn(IDBObjectStore.prototype, method),
  );
  const readsOf = () =>
    spies.reduce(
      (total, spy) =>
        total +
        spy.mock.contexts.filter((store) => (store as IDBObjectStore).name === storeName).length,
      0,
    );
  const baseline = readsOf();
  return () => Math.max(0, readsOf() - baseline);
}
