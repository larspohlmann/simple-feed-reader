import { UNDO_OFFER_MS, UndoOffers } from './undo-offers';

describe('UndoOffers (#3192)', () => {
  let offers: UndoOffers;

  beforeEach(() => {
    jest.useFakeTimers();
    offers = new UndoOffers();
  });

  afterEach(() => jest.useRealTimers());

  it('waits without a time limit until it is armed', () => {
    offers.open(7);
    jest.advanceTimersByTime(UNDO_OFFER_MS);

    expect(offers.byId().get(7)).toEqual({ undo: null, expired: false });
  });

  it('expires once its time is up', () => {
    const undo = jest.fn();
    offers.open(7);
    offers.arm(7, undo);

    jest.advanceTimersByTime(UNDO_OFFER_MS - 1);
    expect(offers.byId().get(7)).toEqual({ undo, expired: false });
    jest.advanceTimersByTime(1);
    expect(offers.byId().get(7)).toEqual({ undo: null, expired: true });
  });

  it('gives each row its own time', () => {
    offers.open(7);
    offers.arm(7, jest.fn());
    jest.advanceTimersByTime(UNDO_OFFER_MS / 2);
    offers.open(8);
    offers.arm(8, jest.fn());
    jest.advanceTimersByTime(UNDO_OFFER_MS / 2);

    expect(offers.byId().get(7)?.expired).toBe(true);
    expect(offers.byId().get(8)?.expired).toBe(false);
  });

  it('a row hidden again is not expired by its first offer', () => {
    offers.open(7);
    offers.arm(7, jest.fn());
    offers.withdraw(7);
    offers.open(7);
    jest.advanceTimersByTime(UNDO_OFFER_MS);

    expect(offers.byId().get(7)?.expired).toBe(false);
  });

  it('arms nothing once the list dropped the offer', () => {
    offers.open(7);
    offers.clear();
    offers.arm(7, jest.fn());

    expect(offers.byId().size).toBe(0);
  });
});
