import { TestBed } from '@angular/core/testing';
import { SyncProgress } from './sync-progress.service';

describe('SyncProgress', () => {
  let progress: SyncProgress;

  const finishStep = (afterMs: number): void => {
    jest.advanceTimersByTime(afterMs);
    progress.stepDone();
  };

  beforeEach(() => {
    jest.useFakeTimers();
    jest.setSystemTime(1_000_000);
    progress = TestBed.inject(SyncProgress);
  });

  afterEach(() => jest.useRealTimers());

  it('is null until a phase starts, and after clear', () => {
    expect(progress.view()).toBeNull();
    progress.startPhase('texts', 3, {});
    expect(progress.view()).not.toBeNull();
    progress.clear();
    expect(progress.view()).toBeNull();
  });

  it('counts steps within a phase', () => {
    progress.startPhase('texts', 5, {});
    expect(progress.view()).toMatchObject({ phase: 'texts', done: 0, total: 5 });
    finishStep(100);
    expect(progress.view()?.done).toBe(1);
    finishStep(100);
    expect(progress.view()).toMatchObject({ done: 2, total: 5 });
  });

  it('gives no estimate before two finished steps', () => {
    progress.startPhase('texts', 5, {});
    expect(progress.view()?.remainingMs).toBeNull();
    finishStep(1000);
    expect(progress.view()?.remainingMs).toBeNull();
  });

  it('estimates the rest of the phase from its average step', () => {
    progress.startPhase('texts', 10, {});
    finishStep(1000);
    finishStep(1000);
    expect(progress.view()?.remainingMs).toBe(8000);
  });

  it('adds later phases at their last measured rate', () => {
    progress.startPhase('articles', 2, {});
    finishStep(2000);
    finishStep(2000);
    progress.clear();

    progress.startPhase('texts', 4, { articles: 3 });
    finishStep(500);
    finishStep(500);

    expect(progress.view()?.remainingMs).toBe(2 * 500 + 3 * 2000);
  });

  it('adds the images still to come to the articles phase at their rate from an earlier pass', () => {
    progress.startPhase('images', 2, {});
    finishStep(300);
    finishStep(300);
    progress.clear();

    progress.startPhase('articles', 3, { images: 4 });
    finishStep(1000);
    finishStep(1000);

    expect(progress.view()?.remainingMs).toBe(1000 + 4 * 300);
  });

  it('leaves out later phases never measured', () => {
    progress.startPhase('texts', 4, { images: 50 });
    finishStep(500);
    finishStep(500);
    expect(progress.view()?.remainingMs).toBe(1000);
  });

  it('caps the remaining steps by the limit', () => {
    progress.startPhase('images', 100, {});
    finishStep(1000);
    finishStep(1000);
    progress.limitRemaining(5);
    expect(progress.view()?.remainingMs).toBe(5000);
  });

  it('adds a running wait and leaves it out of the step average', () => {
    progress.startPhase('texts', 10, {});
    finishStep(1000);
    finishStep(1000);

    const until = Date.now() + 30_000;
    progress.waitUntil(until);
    expect(progress.view()?.waitingUntil).toBe(until);
    expect(progress.view()?.remainingMs).toBe(8000 + 30_000);

    jest.advanceTimersByTime(30_000);
    progress.waitUntil(null);
    finishStep(1000);

    expect(progress.view()?.waitingUntil).toBeNull();
    expect(progress.view()?.remainingMs).toBe(7000);
  });

  it('restarts at zero for a new phase', () => {
    progress.startPhase('texts', 4, {});
    finishStep(100);
    finishStep(100);
    progress.limitRemaining(1);

    progress.startPhase('articles', 6, {});

    expect(progress.view()).toEqual({
      phase: 'articles',
      done: 0,
      total: 6,
      remainingMs: null,
      waitingUntil: null,
    });
    finishStep(100);
    finishStep(100);
    expect(progress.view()?.remainingMs).toBe(400);
  });
});
