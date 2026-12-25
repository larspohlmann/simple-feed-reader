import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { anEntry } from '../../../testing/entry-testing';
import { aLabelTally, labelTallies } from '../../../testing/label-testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { LabelsStore } from './labels.store';
import { LabelTally } from './labels.models';
import { EntryRowCache } from '../state/entry-row-cache';
import { SIDEBAR_RELOAD_INTERVAL_MS } from '../state/sidebar-freshness';

const work = aLabelTally({ id: 3, favoriteCount: 2, keptCount: 1, articleCount: 3 });
const LABELS_URL = 'https://api.test/api/labels';

describe('LabelsStore (#2581)', () => {
  let store: LabelsStore;
  let ctrl: HttpTestingController;
  let rows: { restyleLabelLocally: jest.Mock; dropLabelLocally: jest.Mock };

  beforeEach(() => {
    rows = { restyleLabelLocally: jest.fn(), dropLabelLocally: jest.fn() };
    TestBed.configureTestingModule({
      providers: [
        { provide: EntryRowCache, useValue: rows },
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
      ],
    });
    store = TestBed.inject(LabelsStore);
    ctrl = TestBed.inject(HttpTestingController);
  });
  afterEach(() => {
    ctrl.verify();
    localStorage.clear();
  });

  const answerTallies = (
    labels: LabelTally[],
    unlabeled = { favoriteCount: 0, keptCount: 0 },
    labeledCount = 0,
  ) => ctrl.expectOne(LABELS_URL).flush(labelTallies({ labels, unlabeled, labeledCount }));

  it('holds the tallies the reload answers', () => {
    store.reload();
    answerTallies([work], { favoriteCount: 4, keptCount: 5 });

    expect(store.labels()).toEqual([work]);
    expect(store.unlabeled()).toEqual({ favoriteCount: 4, keptCount: 5 });
  });

  it('finds a label by its id, and none for an id it does not hold', () => {
    store.reload();
    answerTallies([aLabelTally({ id: 4, name: 'Home' }), work]);

    expect(store.byId(3)).toEqual(work);
    expect(store.byId(99)).toBeNull();
  });

  it('holds how many articles carry a label, until another account signs in (#3215)', () => {
    store.reload();
    answerTallies([work], undefined, 7);
    expect(store.labeledCount()).toBe(7);

    TestBed.inject(TokenStore).set('another-account');
    TestBed.tick();

    expect(store.labeledCount()).toBe(0);
  });

  describe('the unread counts (#3228)', () => {
    const home = aLabelTally({ id: 4, name: 'Home', articleCount: 8, unreadCount: 6 });
    const office: LabelTally = { ...work, articleCount: 9, unreadCount: 5 };
    const labelled = anEntry({ id: 9, labels: [office] });
    const labelledTwice = anEntry({ id: 9, labels: [office, home] });
    const read = { ...labelledTwice, isHidden: true };

    /** Work's, Home's and the total. */
    const unreadCounts = (): number[] => [
      ...store.labels().map((label) => label.unreadCount),
      store.unreadLabeledCount(),
    ];
    const answerUnread = (ofOffice: number, ofHome: number, total: number): void =>
      ctrl.expectOne(LABELS_URL).flush(
        labelTallies({
          labels: [
            { ...office, unreadCount: ofOffice },
            { ...home, unreadCount: ofHome },
          ],
          labeledCount: 12,
          unreadLabeledCount: total,
        }),
      );

    beforeEach(() => {
      store.reload();
      answerUnread(5, 6, 10);
    });

    it('are those the server answers, until another account signs in', () => {
      expect(unreadCounts()).toEqual([5, 6, 10]);

      TestBed.inject(TokenStore).set('another-account');
      TestBed.tick();

      expect(unreadCounts()).toEqual([0]);
    });

    it('fall by one for each label of a read post and by one in all, without a reload', () => {
      store.moveUnread(labelledTwice, read).onSaved();

      expect(unreadCounts()).toEqual([4, 5, 9]);
      expect(store.labels().map((label) => label.articleCount)).toEqual([9, 8]);
    });

    it('stay for a post already read and for one without a label', () => {
      const unlabelled = anEntry({ id: 8 });
      const shown = store.labels();

      store.moveUnread(read, read).onSaved();
      store.moveUnread(unlabelled, { ...unlabelled, isHidden: true }).onSaved();

      expect(unreadCounts()).toEqual([5, 6, 10]);
      expect(store.labels()).toBe(shown);
    });

    it('never fall below nothing', () => {
      store.markListRead();

      store.moveUnread(labelledTwice, read).onSaved();

      expect(unreadCounts()).toEqual([0, 0, 0]);
    });

    it('come back when the read is refused, and the server settles them', () => {
      const move = store.moveUnread(labelledTwice, read);

      move.onFailed();

      expect(unreadCounts()).toEqual([5, 6, 10]);
      answerUnread(5, 6, 10);
    });

    it('count an unread post in all once, whichever of its labels comes or goes', () => {
      store.moveUnread(labelled, labelledTwice).onSaved();
      expect(unreadCounts()).toEqual([5, 7, 10]);

      store.moveUnread(labelledTwice, labelled).onSaved();
      store.moveUnread(labelled, { ...labelled, labels: [] }).onSaved();
      expect(unreadCounts()).toEqual([4, 6, 9]);
    });

    it('drop an answer that crossed a read, and ask again once the read is saved', () => {
      store.reload();
      const crossed = ctrl.expectOne(LABELS_URL);
      const move = store.moveUnread(labelledTwice, read);

      expect(crossed.cancelled).toBe(true);
      expect(unreadCounts()).toEqual([4, 5, 9]);

      move.onSaved();
      answerUnread(4, 5, 9);
      expect(unreadCounts()).toEqual([4, 5, 9]);
    });

    it('ask once, after the last read is saved, for tallies wanted while reads are out', () => {
      const first = store.moveUnread(labelledTwice, read);
      const second = store.moveUnread(labelled, { ...labelled, isHidden: true });
      store.reload();
      expect(unreadCounts()).toEqual([3, 5, 8]);

      first.onSaved();
      store.reload();
      ctrl.expectNone(LABELS_URL);
      second.onSaved();

      answerUnread(3, 5, 8);
      expect(unreadCounts()).toEqual([3, 5, 8]);
    });

    it('do not ask again on each read after the tallies failed', () => {
      store.reload();
      ctrl.expectOne(LABELS_URL).flush(null, { status: 500, statusText: 'Server Error' });

      store.moveUnread(labelledTwice, read).onSaved();

      ctrl.expectNone(LABELS_URL);
      expect(unreadCounts()).toEqual([4, 5, 9]);
    });

    describe('once the tallies are stale', () => {
      beforeEach(() => {
        jest.spyOn(Date, 'now').mockReturnValue(Date.now() + SIDEBAR_RELOAD_INTERVAL_MS);
      });
      afterEach(() => jest.restoreAllMocks());

      it('wait for the last read before a poll tick asks', () => {
        const move = store.moveUnread(labelledTwice, read);
        store.reloadIfStale();
        ctrl.expectNone(LABELS_URL);

        move.onSaved();
        store.reloadIfStale();

        answerUnread(4, 5, 9);
      });

      it('let an answer go that a read crossed, and wait for the next window', () => {
        store.reloadIfStale();
        const crossed = ctrl.expectOne(LABELS_URL);

        store.moveUnread(labelledTwice, read).onSaved();
        store.reloadIfStale();

        expect(crossed.cancelled).toBe(true);
        ctrl.expectNone(LABELS_URL);
        expect(unreadCounts()).toEqual([4, 5, 9]);
      });
    });

    it('leave the next account alone when a read of the last one fails', () => {
      const move = store.moveUnread(labelledTwice, read);
      TestBed.inject(TokenStore).set('another-account');
      TestBed.tick();

      move.onFailed();

      expect(unreadCounts()).toEqual([0]);
    });

    it('fall to nothing for the one label marked read, the total waiting for the server', () => {
      store.markListRead(3);

      expect(unreadCounts()).toEqual([0, 6, 10]);
    });

    it('fall to nothing everywhere when all labels are marked read, past an answer on its way', () => {
      store.reload();
      const early = ctrl.expectOne(LABELS_URL);

      store.markListRead();

      expect(early.cancelled).toBe(true);
      expect(unreadCounts()).toEqual([0, 0, 0]);
    });
  });

  it('adopts the first tallies though a read crossed them, then asks again (#3228)', () => {
    store.reload();
    const entry = anEntry({ labels: [work] });
    const move = store.moveUnread(entry, { ...entry, isHidden: true });
    answerTallies([work]);
    expect(store.labels()).toEqual([work]);

    move.onSaved();

    answerTallies([work]);
  });

  it('asks again when a read begins and is saved while a poll tick waits for the first tallies (#3228)', () => {
    store.reloadIfStale();
    const crossed = ctrl.expectOne(LABELS_URL);
    const entry = anEntry({ labels: [work] });

    store.moveUnread(entry, { ...entry, isHidden: true }).onSaved();

    expect(crossed.cancelled).toBe(true);
    answerTallies([work]);
    expect(store.labels()).toEqual([work]);
  });

  it('reports loaded only once the first tallies have been adopted', () => {
    expect(store.loaded()).toBe(false);

    store.reload();
    expect(store.loaded()).toBe(false);
    answerTallies([work]);

    expect(store.loaded()).toBe(true);
  });

  it('keeps the order the server serves, not an alphabetical one', () => {
    const alpha: LabelTally = { ...work, id: 1, name: 'Alpha' };
    const beta: LabelTally = { ...work, id: 2, name: 'Beta' };
    store.reload();
    answerTallies([beta, alpha]);

    expect(store.labels().map((label) => label.name)).toEqual(['Beta', 'Alpha']);
    expect(store.order().get(2)).toBe(0);
    expect(store.order().get(1)).toBe(1);
  });

  it('shows a reorder at once, PATCHes the ids and reloads the tallies, after a 422 too', () => {
    const alpha: LabelTally = { ...work, id: 1, name: 'Alpha' };
    const beta: LabelTally = { ...work, id: 2, name: 'Beta' };
    store.reload();
    answerTallies([alpha, beta]);

    store.reorder('labeled', [2, 1]);

    expect(store.labels().map((label) => label.id)).toEqual([2, 1]);
    expect([...store.order()]).toEqual([
      [2, 0],
      [1, 1],
    ]);
    const patch = ctrl.expectOne({ method: 'PATCH', url: `${LABELS_URL}/reorder` });
    expect(patch.request.body).toEqual({ collection: 'labeled', labelIds: [2, 1] });
    patch.flush(null, { status: 204, statusText: 'No Content' });
    answerTallies([beta, alpha]);

    store.reorder('labeled', [1, 2]);
    ctrl
      .expectOne(`${LABELS_URL}/reorder`)
      .flush(null, { status: 422, statusText: 'Unprocessable Entity' });
    answerTallies([beta, alpha]);

    expect(store.labels().map((label) => label.id)).toEqual([2, 1]);
  });

  it('reorders one section and leaves the order of Labels and the other section (#3230)', () => {
    const at = (position: number) => ({ labeled: position, favorites: position, kept: position });
    store.reload();
    answerTallies([
      { ...work, id: 1, positions: at(0) },
      { ...work, id: 2, positions: at(1) },
    ]);

    store.reorder('favorites', [2, 1]);

    expect(store.labels().map((label) => label.positions)).toEqual([
      { labeled: 0, favorites: 1, kept: 0 },
      { labeled: 1, favorites: 0, kept: 1 },
    ]);
    expect(store.labels().map((label) => label.id)).toEqual([1, 2]);
    expect([...store.order()]).toEqual([
      [1, 0],
      [2, 1],
    ]);
    const patch = ctrl.expectOne({ method: 'PATCH', url: `${LABELS_URL}/reorder` });
    expect(patch.request.body).toEqual({ collection: 'favorites', labelIds: [2, 1] });
    patch.flush(null);
    answerTallies([]);
  });

  it('lists the labels by their place in Labels (#3230)', () => {
    store.reload();
    answerTallies([
      { ...work, id: 1, positions: { labeled: 1, favorites: 0, kept: 0 } },
      { ...work, id: 2, positions: { labeled: 0, favorites: 1, kept: 1 } },
    ]);

    expect(store.labels().map((label) => label.id)).toEqual([2, 1]);
  });

  it('does not let a poll tick GET the old order while the reorder is out', () => {
    jest.useFakeTimers({ now: new Date('2026-11-27T12:00:00Z') });
    try {
      store.reload();
      answerTallies([
        { ...work, id: 1 },
        { ...work, id: 2 },
      ]);
      jest.setSystemTime(Date.now() + SIDEBAR_RELOAD_INTERVAL_MS);

      store.reorder('labeled', [2, 1]);
      store.reloadIfStale();

      ctrl.expectNone(LABELS_URL);
      ctrl.expectOne({ method: 'PATCH', url: `${LABELS_URL}/reorder` }).flush(null);
      answerTallies([]);
    } finally {
      jest.useRealTimers();
    }
  });

  it('is not clobbered by a reload that was already out when the reorder happened', () => {
    const alpha: LabelTally = { ...work, id: 1, name: 'Alpha' };
    const beta: LabelTally = { ...work, id: 2, name: 'Beta' };
    store.reload();
    answerTallies([alpha, beta]);
    store.reload();
    const stale = ctrl.expectOne(LABELS_URL);

    store.reorder('labeled', [2, 1]);

    expect(stale.cancelled).toBe(true);
    expect(store.labels().map((label) => label.id)).toEqual([2, 1]);
    ctrl.expectOne({ method: 'PATCH', url: `${LABELS_URL}/reorder` }).flush(null);
    answerTallies([beta, alpha]);
  });

  it('reloads on a stale tick, not inside the freshness window nor while a load is out', () => {
    jest.useFakeTimers({ now: new Date('2026-11-27T12:00:00Z') });
    try {
      store.reloadIfStale();
      store.reloadIfStale();
      answerTallies([work]);

      store.reloadIfStale();
      ctrl.expectNone(LABELS_URL);

      jest.setSystemTime(Date.now() + SIDEBAR_RELOAD_INTERVAL_MS);
      store.reloadIfStale();
      answerTallies([]);
      expect(store.labels()).toEqual([]);
    } finally {
      jest.useRealTimers();
    }
  });

  it('keeps the last tallies when a reload fails', () => {
    store.reload();
    answerTallies([work]);

    store.reload();
    ctrl.expectOne(LABELS_URL).flush(null, { status: 500, statusText: 'Server Error' });

    expect(store.labels()).toEqual([work]);
  });

  it('creates a label and lists it at once, uncounted, without reloading the tallies', () => {
    const home: LabelTally = {
      ...work,
      id: 1,
      name: 'Home',
      positions: { labeled: 2, favorites: 5, kept: 0 },
    };
    store.reload();
    answerTallies([home]);
    let created: unknown = null;

    store.create('Work').subscribe((label) => (created = label));
    const request = ctrl.expectOne({ method: 'POST', url: LABELS_URL });
    expect(request.request.body).toEqual({ name: 'Work' });
    request.flush(
      { label: { id: 3, name: 'Work', color: null, icon: null } },
      { status: 201, statusText: 'Created' },
    );

    ctrl.expectNone(LABELS_URL);
    expect(created).toEqual({ id: 3, name: 'Work', color: null, icon: null });
    expect(store.labels()).toEqual([
      home,
      {
        id: 3,
        name: 'Work',
        color: null,
        icon: null,
        favoriteCount: 0,
        keptCount: 0,
        articleCount: 0,
        unreadCount: 0,
        ruleCount: 0,
        positions: { labeled: 6, favorites: 6, kept: 6 },
      },
    ]);
  });

  it('places the first label at the top of all three sections (#3230)', () => {
    store.create('Work').subscribe();
    ctrl
      .expectOne({ method: 'POST', url: LABELS_URL })
      .flush({ label: { id: 3, name: 'Work', color: null, icon: null } });

    expect(store.labels()[0].positions).toEqual({ labeled: 0, favorites: 0, kept: 0 });
  });

  describe('a label created while tallies are on their way', () => {
    const home: LabelTally = { ...work, id: 1, name: 'Home' };
    const answerCreation = (): void =>
      ctrl
        .expectOne({ method: 'POST', url: LABELS_URL })
        .flush({ label: { id: 3, name: 'Work', color: null, icon: null } });
    const names = (): string[] => store.labels().map((label) => label.name);

    it('is not lost to an answer read before it: the tallies are asked for again', () => {
      store.create('Work').subscribe();
      store.reload();
      const early = ctrl.expectOne({ method: 'GET', url: LABELS_URL });
      answerCreation();

      expect(early.cancelled).toBe(true);
      expect(names()).toEqual(['Work']);
      answerTallies([home, work]);
      expect(names()).toEqual(['Home', 'Work']);
    });

    it('is listed once when the tallies name it before its own answer', () => {
      store.create('Work').subscribe();
      store.reload();
      ctrl
        .expectOne({ method: 'GET', url: LABELS_URL })
        .flush(labelTallies({ labels: [home, work] }));
      answerCreation();

      expect(store.labels()).toEqual([home, work]);
    });
  });

  it('holds why the tallies could not be loaded, until the next try', () => {
    expect(store.error()).toBeNull();
    store.reload();
    ctrl
      .expectOne(LABELS_URL)
      .flush({ type: 'about:blank', title: 'No' }, { status: 502, statusText: 'Bad Gateway' });
    expect(store.error()?.title).toBe('No');

    store.reload();
    expect(store.error()).toBeNull();
    answerTallies([work]);
    expect(store.error()).toBeNull();
  });

  it('edits a label and reloads the tallies', () => {
    const change = { name: 'Job', color: '#ff8800', icon: 'restaurant' };
    store.edit(3, change).subscribe();
    const request = ctrl.expectOne({ method: 'PATCH', url: `${LABELS_URL}/3` });
    expect(request.request.body).toEqual(change);
    request.flush({ label: { id: 3, ...change } });
    answerTallies([{ ...work, ...change }]);

    expect(store.labels()[0].name).toBe('Job');
    expect(rows.restyleLabelLocally).toHaveBeenCalledWith({ id: 3, ...change });
  });

  it('removes a label and reloads the tallies', () => {
    store.remove(3).subscribe();
    ctrl.expectOne({ method: 'DELETE', url: `${LABELS_URL}/3` }).flush(null);
    answerTallies([]);

    expect(store.labels()).toEqual([]);
    expect(rows.dropLabelLocally).toHaveBeenCalledWith(3);
  });

  it('announces a deleted label while the rows still carry it (#3215)', () => {
    const rowsDroppedWhenTold: boolean[] = [];
    store.removed$.subscribe((id) => {
      expect(id).toBe(3);
      rowsDroppedWhenTold.push(rows.dropLabelLocally.mock.calls.length > 0);
    });

    store.remove(3).subscribe();
    expect(rowsDroppedWhenTold).toEqual([]);
    ctrl.expectOne({ method: 'DELETE', url: `${LABELS_URL}/3` }).flush(null);
    answerTallies([]);

    expect(rowsDroppedWhenTold).toEqual([false]);
  });

  it('leaves the rows alone when an edit or delete fails', () => {
    const announced = jest.fn();
    store.removed$.subscribe(announced);
    store.edit(3, { name: 'Job', color: null, icon: null }).subscribe({ error: jest.fn() });
    ctrl.expectOne(`${LABELS_URL}/3`).flush(null, { status: 409, statusText: 'Conflict' });
    store.remove(3).subscribe({ error: jest.fn() });
    ctrl.expectOne(`${LABELS_URL}/3`).flush(null, { status: 500, statusText: 'Server Error' });

    expect(rows.restyleLabelLocally).not.toHaveBeenCalled();
    expect(rows.dropLabelLocally).not.toHaveBeenCalled();
    expect(announced).not.toHaveBeenCalled();
  });

  it('attaches and detaches a label on an entry without touching the tallies', () => {
    store.attach(9, 3).subscribe();
    ctrl
      .expectOne({ method: 'PUT', url: 'https://api.test/api/entries/9/labels/3' })
      .flush(null, { status: 204, statusText: 'No Content' });
    let takenOffIds: number[] = [];
    store.detach(9, 3).subscribe((entryIds) => (takenOffIds = entryIds));
    ctrl
      .expectOne({ method: 'DELETE', url: 'https://api.test/api/entries/9/labels/3' })
      .flush({ entryIds: [9, 10] });

    expect(takenOffIds).toEqual([9, 10]);

    ctrl.expectNone(LABELS_URL);
  });
});
