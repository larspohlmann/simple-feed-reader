import { useFreshIndexedDatabase } from '../../testing/fake-indexeddb-testing';
import { DatabaseSchema, openDatabase, settled, whenTransactionEnds } from './indexed-db';

describe('openDatabase', () => {
  useFreshIndexedDatabase();

  function schema(overrides: Partial<DatabaseSchema> = {}): DatabaseSchema {
    return {
      name: 'test-db',
      version: 1,
      upgrade: (database) => database.createObjectStore('things', { keyPath: 'id' }),
      opened: () => undefined,
      released: () => undefined,
      ...overrides,
    };
  }

  it('upgrades a new database and hands it over open', async () => {
    const opened = jest.fn();
    const database = await openDatabase(schema({ opened }));
    expect(database?.objectStoreNames.contains('things')).toBe(true);
    expect(opened).toHaveBeenCalledWith(database);
  });

  it('tells the upgrade which version it starts from', async () => {
    const upgrade = jest.fn();
    (await openDatabase(schema({ upgrade })))?.close();
    (await openDatabase(schema({ version: 2, upgrade })))?.close();
    expect(upgrade.mock.calls.map(([, oldVersion]) => oldVersion)).toEqual([0, 1]);
  });

  it('holds the open back until the opened hook settles', async () => {
    let finishLoad = (): void => undefined;
    const loaded = new Promise<void>((resolve) => (finishLoad = resolve));
    let settledOpen = false;
    const opening = openDatabase(schema({ opened: () => loaded })).then((database) => {
      settledOpen = true;
      return database;
    });
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(settledOpen).toBe(false);
    finishLoad();
    expect(await opening).not.toBeNull();
  });

  it('closes and releases the connection when a newer version asks for it', async () => {
    const released = jest.fn();
    const database = await openDatabase(schema({ released }));
    const newer = await openDatabase(schema({ version: 2, upgrade: () => undefined }));
    expect(released).toHaveBeenCalled();
    expect(newer).not.toBeNull();
    database?.close();
    newer?.close();
  });

  it('answers null while a connection that never lets go blocks the upgrade', async () => {
    const holder = await openDatabase(schema());
    if (holder) holder.onversionchange = null;
    expect(await openDatabase(schema({ version: 2, upgrade: () => undefined }))).toBeNull();
    holder?.close();
  });
});

describe('settled', () => {
  useFreshIndexedDatabase();

  async function openThings(): Promise<IDBDatabase> {
    const database = await openDatabase({
      name: 'settled-db',
      version: 1,
      upgrade: (opened) => opened.createObjectStore('things', { keyPath: 'id' }),
      opened: () => undefined,
      released: () => undefined,
    });
    if (database === null) throw new Error('no database');
    return database;
  }

  it('answers the outcome once the transaction commits', async () => {
    const database = await openThings();
    const tx = database.transaction('things', 'readwrite');
    const request = tx.objectStore('things').put({ id: 1 });
    expect(await settled(tx, () => request.result, 'failed')).toBe(1);
  });

  it('answers the fallback when the transaction aborts', async () => {
    const database = await openThings();
    const tx = database.transaction('things', 'readwrite');
    tx.objectStore('things').put({ id: 1 });
    const outcome = settled(tx, () => 'committed', 'aborted');
    tx.abort();
    expect(await outcome).toBe('aborted');
  });

  it('whenTransactionEnds resolves on an abort too', async () => {
    const database = await openThings();
    const tx = database.transaction('things', 'readwrite');
    const ended = whenTransactionEnds(tx);
    tx.abort();
    await expect(ended).resolves.toBeUndefined();
  });
});
