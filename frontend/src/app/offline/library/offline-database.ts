import { Signal, signal } from '@angular/core';
import { openDatabase, settled, whenTransactionEnds } from '../../core/indexed-db';

export const STORE_NAMES = [
  'meta',
  'items',
  'bodies',
  'articles',
  'images',
  'imageSummaries',
  'linkArticles',
] as const;

export const LINK_ARTICLE_OWNERS = 'entryIds';

export type StoreName = (typeof STORE_NAMES)[number];

export interface RequestPlan<T> {
  name: StoreName;
  mode: IDBTransactionMode;
  action: (store: IDBObjectStore) => IDBRequest;
  fallback: T;
}

export interface TransactionPlan<T> {
  stores: StoreName | StoreName[];
  work: (tx: IDBTransaction) => void;
  outcome: () => T;
  fallback: T;
}

export class OfflineDatabase {
  private static readonly NAME = 'sfr-offline';
  private static readonly VERSION = 3;

  private readonly readyState = signal(false);
  /** True once the first open settled, with or without a database. */
  readonly ready: Signal<boolean> = this.readyState.asReadonly();

  private connection: Promise<IDBDatabase | null> | null = null;

  constructor(private readonly onOpened: (database: IDBDatabase) => Promise<void>) {}

  open(): Promise<IDBDatabase | null> {
    if (this.connection) return this.connection;
    this.connection = openDatabase({
      name: OfflineDatabase.NAME,
      version: OfflineDatabase.VERSION,
      upgrade: (database, oldVersion) => {
        if (oldVersion < 1) {
          database.createObjectStore('meta', { keyPath: 'key' });
          database.createObjectStore('items', { keyPath: 'entryId' });
          database.createObjectStore('bodies', { keyPath: 'entryId' });
          database.createObjectStore('articles', { keyPath: 'entryId' });
        }
        if (oldVersion < 2) {
          if (database.objectStoreNames.contains('images')) database.deleteObjectStore('images');
          database.createObjectStore('images', { keyPath: 'url' });
          database.createObjectStore('imageSummaries', { keyPath: 'url' });
        }
        if (oldVersion < 3) {
          database
            .createObjectStore('linkArticles', { keyPath: 'url' })
            .createIndex(LINK_ARTICLE_OWNERS, 'entryIds', { multiEntry: true });
        }
      },
      opened: (database) => {
        database.onclose = () => {
          this.connection = null;
        };
        return this.onOpened(database).catch(() => undefined);
      },
      released: () => {
        this.connection = null;
      },
    });
    void this.connection.then(() => this.readyState.set(true));
    return this.connection;
  }

  async read<T>(name: StoreName, key: IDBValidKey): Promise<T | null> {
    const record = await this.request<T | undefined>({
      name,
      mode: 'readonly',
      action: (store) => store.get(key),
      fallback: undefined,
    });
    return record ?? null;
  }

  async write(name: StoreName, ...records: unknown[]): Promise<void> {
    const database = await this.open();
    if (!database) return;
    try {
      const tx = database.transaction(name, 'readwrite');
      const store = tx.objectStore(name);
      for (const record of records) store.put(record);
      await whenTransactionEnds(tx);
    } catch {
      return;
    }
  }

  async request<T>(plan: RequestPlan<T>): Promise<T> {
    const { name, mode, action, fallback } = plan;
    const database = await this.open();
    if (!database) return fallback;
    try {
      const tx = database.transaction(name, mode);
      const request = action(tx.objectStore(name));
      return await settled(tx, () => request.result as T, fallback);
    } catch {
      return fallback;
    }
  }

  async transact<T>(plan: TransactionPlan<T>): Promise<T> {
    const { stores, work, outcome, fallback } = plan;
    const database = await this.open();
    if (!database) return fallback;
    try {
      const tx = database.transaction(stores, 'readwrite');
      work(tx);
      return await settled(tx, outcome, fallback);
    } catch {
      return fallback;
    }
  }
}
