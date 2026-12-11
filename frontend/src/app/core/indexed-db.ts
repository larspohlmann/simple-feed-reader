export interface DatabaseSchema {
  readonly name: string;
  readonly version: number;
  upgrade(database: IDBDatabase, oldVersion: number): void;
  /** Runs on every successful open, a late one after `onblocked` included; a promise holds the open back. */
  opened(database: IDBDatabase): Promise<void> | void;
  released(): void;
}

/** Null without IndexedDB, on an error, or while a tab on the old schema blocks the upgrade (#814). */
export function openDatabase(schema: DatabaseSchema): Promise<IDBDatabase | null> {
  return new Promise((resolve) => {
    if (typeof indexedDB === 'undefined') return resolve(null);
    const request = indexedDB.open(schema.name, schema.version);
    request.onupgradeneeded = (event) => schema.upgrade(request.result, event.oldVersion);
    request.onblocked = () => resolve(null);
    request.onsuccess = () => {
      const database = request.result;
      database.onversionchange = () => {
        database.close();
        schema.released();
      };
      const opening = schema.opened(database);
      if (opening) void opening.then(() => resolve(database));
      else resolve(database);
    };
    request.onerror = () => resolve(null);
  });
}

/** `outcome()` once the transaction commits, `fallback` when it fails or aborts. */
export function settled<T>(tx: IDBTransaction, outcome: () => T, fallback: T): Promise<T> {
  return new Promise((resolve) => {
    tx.oncomplete = () => resolve(outcome());
    tx.onerror = () => resolve(fallback);
    tx.onabort = () => resolve(fallback);
  });
}

export function whenTransactionEnds(tx: IDBTransaction): Promise<void> {
  return settled(tx, () => undefined, undefined);
}
