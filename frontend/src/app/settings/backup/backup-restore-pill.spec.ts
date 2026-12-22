import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router } from '@angular/router';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { ToastService } from '../../shared/toast/toast.service';
import { BackupRestorePill } from './backup-restore-pill';
import { BackupRestoreRun, RestoreRunOutcome } from './backup-restore-run';
import { RestoreProgressComponent } from './restore-progress.component';

describe('BackupRestorePill', () => {
  const running = signal(true);
  const outcome = signal<RestoreRunOutcome | null>(null);
  const toast = { show: jest.fn(), dismiss: jest.fn() };
  const navigateByUrl = jest.fn();
  let pill: BackupRestorePill;

  const stopped: RestoreRunOutcome = {
    kind: 'stopped',
    problem: { type: 'about:blank', title: 'failed', status: 502 },
    wiped: true,
  };

  function end(how: RestoreRunOutcome | null): void {
    outcome.set(how);
    running.set(false);
    TestBed.tick();
  }

  beforeEach(() => {
    jest.clearAllMocks();
    running.set(true);
    outcome.set(null);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: BackupRestoreRun, useValue: { running, outcome } },
        { provide: ToastService, useValue: toast },
        { provide: Router, useValue: { navigateByUrl } },
      ],
    });
    pill = TestBed.inject(BackupRestorePill);
    TestBed.tick();
  });

  it('shows the progress until the restore ends, with a way back to its page', () => {
    pill.follow();

    const shown = toast.show.mock.calls[0][0];
    expect(shown).toMatchObject({ content: RestoreProgressComponent, durationMs: null });
    shown.action();
    expect(navigateByUrl).toHaveBeenCalledWith('/settings/import');
  });

  it('shows nothing when no restore is running', () => {
    running.set(false);
    pill.follow();
    expect(toast.show).not.toHaveBeenCalled();
  });

  it('says that the restore finished', () => {
    pill.follow();
    end({
      kind: 'completed',
      loaded: { tags: 0, savedSearches: 0, feeds: 0, subscriptions: 0, entries: 0, entryStates: 0 },
    });
    expect(toast.show).toHaveBeenLastCalledWith(
      expect.objectContaining({ message: 'Backup restored.' }),
    );
  });

  it('keeps the news of a stopped restore up until it is closed', () => {
    pill.follow();
    end(stopped);
    expect(toast.show).toHaveBeenLastCalledWith(
      expect.objectContaining({ message: 'The backup restore stopped.', durationMs: null }),
    );
  });

  it('takes the pill down without a word when the account signed out', () => {
    pill.follow();
    end(null);
    expect(toast.show).toHaveBeenCalledTimes(1);
    expect(toast.dismiss).toHaveBeenCalledTimes(1);
  });

  it('stays silent about the end once the page is open again', () => {
    pill.follow();
    pill.unfollow();
    expect(toast.dismiss).toHaveBeenCalledTimes(1);
    end(stopped);
    expect(toast.show).toHaveBeenCalledTimes(1);
  });
});
