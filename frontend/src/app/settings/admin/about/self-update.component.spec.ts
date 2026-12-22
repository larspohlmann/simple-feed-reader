import { HttpErrorResponse } from '@angular/common/http';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Observable, Subject, of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { AdminApi } from '../../../admin/admin-api';
import { RedisDecision, SelfUpdatePhase, SelfUpdateStatusDto } from '../../../admin/admin.models';
import { AppUpdates } from '../../../offline/app-updates.service';
import { LatestRelease, VersionService } from '../../../core/version.service';
import { ConfirmOutcome } from '../../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../../shared/confirm-dialog/confirm.service';
import { SELF_UPDATE_POLL_INTERVAL_MS, SelfUpdateComponent } from './self-update.component';

function status(
  phase: SelfUpdatePhase,
  overrides: Partial<SelfUpdateStatusDto> = {},
): SelfUpdateStatusDto {
  return {
    updaterPresent: true,
    phase,
    startedAt: null,
    finishedAt: null,
    exitCode: null,
    log: '',
    redisChoice: 'enabled',
    ...overrides,
  };
}

describe('SelfUpdateComponent', () => {
  const updateStatus = jest.fn<Observable<SelfUpdateStatusDto>, []>();
  const requestUpdate = jest.fn<Observable<SelfUpdateStatusDto>, [RedisDecision?]>();
  const requestConfiguration = jest.fn<Observable<SelfUpdateStatusDto>, [RedisDecision]>();
  const ask = jest.fn<Observable<boolean>, [unknown]>();
  const askWithCheckbox = jest.fn<Observable<ConfirmOutcome>, [unknown]>();
  const reload = jest.fn();
  const checkNow = jest.fn<Observable<void>, []>();
  const updateAvailable = signal(false);
  const latest = signal<LatestRelease | null>(null);

  function mount(): ComponentFixture<SelfUpdateComponent> {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: AdminApi, useValue: { updateStatus, requestUpdate, requestConfiguration } },
        { provide: VersionService, useValue: { checkNow, updateAvailable, latest } },
        { provide: AppUpdates, useValue: { reloadOntoFreshFrontend: reload } },
        { provide: ConfirmService, useValue: { ask, askWithCheckbox } },
      ],
    });
    const fixture = TestBed.createComponent(SelfUpdateComponent);
    fixture.detectChanges();
    return fixture;
  }

  function element(fixture: ComponentFixture<SelfUpdateComponent>): HTMLElement {
    return fixture.nativeElement;
  }

  function buttonLabelled(
    fixture: ComponentFixture<SelfUpdateComponent>,
    label: string,
  ): HTMLButtonElement | null {
    const buttons = Array.from(element(fixture).querySelectorAll('button'));
    return buttons.find((candidate) => candidate.textContent?.includes(label)) ?? null;
  }

  function button(fixture: ComponentFixture<SelfUpdateComponent>): HTMLButtonElement | null {
    return buttonLabelled(fixture, 'Update to');
  }

  function checkButton(fixture: ComponentFixture<SelfUpdateComponent>): HTMLButtonElement | null {
    return buttonLabelled(fixture, 'Check for updates now');
  }

  function offerUpdate(): void {
    updateAvailable.set(true);
    latest.set({ version: 'v9.9.9', notesUrl: 'https://example.test/notes' });
  }

  function advancePoll(fixture: ComponentFixture<SelfUpdateComponent>): void {
    jest.advanceTimersByTime(SELF_UPDATE_POLL_INTERVAL_MS);
    fixture.detectChanges();
  }

  let visibility: DocumentVisibilityState = 'visible';

  function setTab(
    fixture: ComponentFixture<SelfUpdateComponent>,
    state: DocumentVisibilityState,
  ): void {
    visibility = state;
    document.dispatchEvent(new Event('visibilitychange'));
    fixture.detectChanges();
  }

  beforeEach(() => {
    jest.useFakeTimers();
    visibility = 'visible';
    Object.defineProperty(document, 'visibilityState', {
      configurable: true,
      get: () => visibility,
    });
    updateStatus.mockReset();
    requestUpdate.mockReset();
    requestConfiguration.mockReset();
    ask.mockReset();
    askWithCheckbox.mockReset();
    reload.mockReset();
    checkNow.mockReset();
    updateAvailable.set(false);
    latest.set(null);
  });

  afterEach(() => {
    jest.useRealTimers();
    Reflect.deleteProperty(document, 'visibilityState');
  });

  it('points to the host script when the updater is not installed', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('idle', { updaterPresent: false })));
    const fixture = mount();

    expect(element(fixture).querySelector('.manual')?.textContent).toContain('./scripts/update.sh');
    expect(button(fixture)).toBeNull();
  });

  it('keeps a running update and its log in view while the heartbeat is stale', () => {
    offerUpdate();
    updateStatus.mockReturnValue(
      of(status('running', { updaterPresent: false, log: 'Rebuilding the stack' })),
    );
    const fixture = mount();

    expect(element(fixture).querySelector('.manual')).toBeNull();
    expect(element(fixture).textContent).toContain('Updating…');
    expect(element(fixture).querySelector('pre.log')?.textContent).toContain(
      'Rebuilding the stack',
    );
  });

  it('shows how the last run ended even when the updater has gone', () => {
    updateStatus.mockReturnValue(of(status('failed', { updaterPresent: false, exitCode: 2 })));
    const fixture = mount();

    expect(element(fixture).querySelector('.manual')).toBeNull();
    expect(element(fixture).querySelector('.phase.failed')).not.toBeNull();
  });

  it('offers the newer release as an update', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('idle')));
    const fixture = mount();

    expect(button(fixture)?.textContent).toContain('Update to v9.9.9');
  });

  it('asks before requesting the update', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('idle')));
    ask.mockReturnValue(of(true));
    requestUpdate.mockReturnValue(of(status('requested')));
    const fixture = mount();

    button(fixture)?.click();

    expect(ask).toHaveBeenCalledWith(
      expect.objectContaining({
        title: 'Update this install?',
        message: expect.stringContaining('database dump'),
        confirmLabel: 'Update',
      }),
    );
    expect(requestUpdate).toHaveBeenCalledTimes(1);
    expect(requestUpdate).toHaveBeenCalledWith(undefined);
  });

  it('requests nothing when the admin backs out', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('idle')));
    ask.mockReturnValue(of(false));
    const fixture = mount();

    button(fixture)?.click();

    expect(ask).toHaveBeenCalledTimes(1);
    expect(requestUpdate).not.toHaveBeenCalled();
  });

  it('offers only the check when the install is current', () => {
    updateStatus.mockReturnValue(of(status('idle')));
    const fixture = mount();

    expect(updateStatus).toHaveBeenCalledTimes(1);
    expect(button(fixture)).toBeNull();
    expect(checkButton(fixture)).not.toBeNull();
    expect(element(fixture).querySelector('.phase')).toBeNull();
  });

  it('checks upstream on demand and says when nothing newer exists', () => {
    updateStatus.mockReturnValue(of(status('idle')));
    checkNow.mockReturnValue(of(undefined));
    const fixture = mount();
    expect(element(fixture).querySelector('.up-to-date')).toBeNull();

    checkButton(fixture)?.click();
    fixture.detectChanges();

    expect(checkNow).toHaveBeenCalledTimes(1);
    expect(element(fixture).querySelector('.up-to-date')?.textContent).toContain(
      'No newer release found.',
    );
  });

  it('offers the release a check turns up', () => {
    updateStatus.mockReturnValue(of(status('idle')));
    checkNow.mockImplementation(() => {
      offerUpdate();
      return of(undefined);
    });
    const fixture = mount();

    checkButton(fixture)?.click();
    fixture.detectChanges();

    expect(button(fixture)?.textContent).toContain('Update to v9.9.9');
    expect(element(fixture).querySelector('.up-to-date')).toBeNull();
  });

  it('says so when the check fails', () => {
    updateStatus.mockReturnValue(of(status('idle')));
    checkNow.mockReturnValue(throwError(() => new HttpErrorResponse({ status: 502 })));
    const fixture = mount();

    checkButton(fixture)?.click();
    fixture.detectChanges();

    expect(element(fixture).querySelector('.phase.failed')?.textContent).toContain(
      'Could not check for updates.',
    );
    expect(element(fixture).querySelector('.up-to-date')).toBeNull();
  });

  it('offers the check without an updater too', () => {
    updateStatus.mockReturnValue(of(status('idle', { updaterPresent: false })));
    const fixture = mount();

    expect(checkButton(fixture)).not.toBeNull();
  });

  it('folds a finished update behind a closed last-update toggle', () => {
    updateStatus.mockReturnValue(
      of(status('succeeded', { finishedAt: '2026-11-01T14:02:00Z', log: 'Pulled images' })),
    );
    const fixture = mount();

    const details = element(fixture).querySelector('.last-update details') as HTMLDetailsElement;
    expect(details.open).toBe(false);
    expect(details.querySelector('summary')?.textContent).toContain('Last update · ');
    expect(details.querySelector('summary')?.textContent).toContain('2026');
    expect(details.querySelector('pre.log')?.textContent).toContain('Pulled images');
  });

  it('keeps a failure in view while folding its log away', () => {
    updateStatus.mockReturnValue(of(status('failed', { exitCode: 3, log: 'build failed' })));
    const fixture = mount();

    const failure = element(fixture).querySelector('.phase.failed');
    expect(failure?.closest('details')).toBeNull();
    expect(element(fixture).querySelector('.last-update pre.log')?.textContent).toContain(
      'build failed',
    );
  });

  it('keeps the log of a running update open and hides the check', () => {
    updateStatus.mockReturnValue(of(status('running', { log: 'Pulling images' })));
    const fixture = mount();

    expect(element(fixture).querySelector('pre.log')?.closest('details')).toBeNull();
    expect(checkButton(fixture)).toBeNull();
  });

  it.each(['requested', 'running'] as const)('spins beside the %s phase', (phase) => {
    updateStatus.mockReturnValue(of(status(phase)));
    const fixture = mount();

    expect(element(fixture).querySelectorAll('app-spinner')).toHaveLength(1);
    expect(element(fixture).querySelector('.underway app-spinner')).not.toBeNull();
  });

  it('spins only beside the restart notice while the app is unreachable', () => {
    updateStatus
      .mockReturnValueOnce(of(status('running')))
      .mockReturnValue(throwError(() => new HttpErrorResponse({ status: 502 })));
    const fixture = mount();

    advancePoll(fixture);

    expect(element(fixture).querySelectorAll('app-spinner')).toHaveLength(1);
    expect(element(fixture).querySelector('.reconnecting app-spinner')).not.toBeNull();
  });

  it('does not spin once the update has finished', () => {
    updateStatus.mockReturnValue(of(status('succeeded')));
    const fixture = mount();

    expect(element(fixture).querySelector('app-spinner')).toBeNull();
  });

  it('says the app is restarting while an update has it unreachable', () => {
    updateStatus
      .mockReturnValueOnce(of(status('running', { log: 'Updating the production stack' })))
      .mockReturnValueOnce(throwError(() => new HttpErrorResponse({ status: 502 })))
      .mockReturnValue(of(status('running', { log: 'Updating the production stack' })));
    const fixture = mount();
    expect(element(fixture).querySelector('.reconnecting')).toBeNull();

    advancePoll(fixture);
    expect(element(fixture).querySelector('.reconnecting')?.textContent).toContain(
      'The app is restarting',
    );

    advancePoll(fixture);
    expect(element(fixture).querySelector('.reconnecting')).toBeNull();
  });

  it('does not claim a restart when no update is under way', () => {
    updateStatus
      .mockReturnValueOnce(throwError(() => new HttpErrorResponse({ status: 502 })))
      .mockReturnValue(of(status('idle')));
    const fixture = mount();

    expect(element(fixture).querySelector('.reconnecting')).toBeNull();
  });

  it('asks only once while a start is under way', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('idle')));
    const answer = new Subject<boolean>();
    ask.mockReturnValue(answer);
    const pendingRequest = new Subject<SelfUpdateStatusDto>();
    requestUpdate.mockReturnValue(pendingRequest);
    const fixture = mount();

    button(fixture)?.click();
    fixture.detectChanges();
    button(fixture)?.click();
    answer.next(true);
    fixture.detectChanges();
    button(fixture)?.click();

    expect(ask).toHaveBeenCalledTimes(1);
    expect(requestUpdate).toHaveBeenCalledTimes(1);
  });

  it('offers the start again after the admin backs out', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('idle')));
    ask.mockReturnValue(of(false));
    const fixture = mount();

    button(fixture)?.click();
    fixture.detectChanges();
    button(fixture)?.click();

    expect(ask).toHaveBeenCalledTimes(2);
  });

  it('retries the first status read until one arrives', () => {
    offerUpdate();
    updateStatus
      .mockReturnValueOnce(throwError(() => new HttpErrorResponse({ status: 502 })))
      .mockReturnValue(of(status('idle')));
    const fixture = mount();
    expect(button(fixture)).toBeNull();

    advancePoll(fixture);
    expect(button(fixture)?.textContent).toContain('Update to v9.9.9');

    advancePoll(fixture);
    expect(updateStatus).toHaveBeenCalledTimes(2);
  });

  it('keeps retrying a failing first read while the tab is visible and holds it while hidden', () => {
    updateStatus.mockReturnValue(throwError(() => new HttpErrorResponse({ status: 502 })));
    const fixture = mount();

    advancePoll(fixture);
    advancePoll(fixture);
    expect(updateStatus).toHaveBeenCalledTimes(3);

    setTab(fixture, 'hidden');
    advancePoll(fixture);
    advancePoll(fixture);
    expect(updateStatus).toHaveBeenCalledTimes(3);

    setTab(fixture, 'visible');
    expect(updateStatus).toHaveBeenCalledTimes(4);
  });

  it('holds a due poll while the tab is hidden and reads once it is shown', () => {
    updateStatus.mockReturnValue(of(status('running')));
    const fixture = mount();

    setTab(fixture, 'hidden');
    advancePoll(fixture);
    advancePoll(fixture);
    expect(updateStatus).toHaveBeenCalledTimes(1);

    setTab(fixture, 'visible');
    expect(updateStatus).toHaveBeenCalledTimes(2);
  });

  it('reads nothing when the tab is shown again with no poll due', () => {
    updateStatus.mockReturnValue(of(status('idle')));
    const fixture = mount();

    setTab(fixture, 'hidden');
    advancePoll(fixture);
    setTab(fixture, 'visible');

    expect(updateStatus).toHaveBeenCalledTimes(1);
  });

  it('does not reload for an update that finished before the page opened', () => {
    updateStatus.mockReturnValue(of(status('succeeded')));
    const fixture = mount();

    expect(element(fixture).textContent).toContain('Update finished.');
    expect(reload).not.toHaveBeenCalled();
  });

  it('reports a failed update that left no exit code', () => {
    updateStatus.mockReturnValue(of(status('failed', { exitCode: null })));
    const fixture = mount();

    expect(element(fixture).querySelector('.phase')?.textContent?.trim()).toBe(
      'The update failed.',
    );
  });

  it('shows a running update with its log and polls again', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('running', { log: 'Pulling images' })));
    const fixture = mount();

    expect(element(fixture).textContent).toContain('Updating…');
    expect(element(fixture).querySelector('pre.log')?.textContent).toContain('Pulling images');
    expect(button(fixture)).toBeNull();

    advancePoll(fixture);

    expect(updateStatus).toHaveBeenCalledTimes(2);
  });

  it('scrolls the log of a running update along with its progress', () => {
    updateStatus.mockReturnValue(of(status('running', { log: 'Pulling' })));
    const fixture = mount();
    const log = element(fixture).querySelector('pre.log')!;
    Object.defineProperty(log, 'scrollHeight', { configurable: true, value: 640 });

    updateStatus.mockReturnValue(of(status('running', { log: 'Pulling\nStarting' })));
    advancePoll(fixture);

    expect(log.scrollTop).toBe(640);
  });

  it('stops polling once nothing is in progress', () => {
    updateStatus.mockReturnValue(of(status('idle')));
    const fixture = mount();

    advancePoll(fixture);

    expect(updateStatus).toHaveBeenCalledTimes(1);
  });

  it('polls a requested update after the request', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('idle')));
    ask.mockReturnValue(of(true));
    requestUpdate.mockReturnValue(of(status('requested')));
    const fixture = mount();

    button(fixture)?.click();
    fixture.detectChanges();
    expect(element(fixture).textContent).toContain('Update requested');

    advancePoll(fixture);

    expect(updateStatus).toHaveBeenCalledTimes(2);
  });

  it('reloads the page onto the new release once the update it watched succeeds', () => {
    updateStatus
      .mockReturnValueOnce(of(status('running')))
      .mockReturnValue(of(status('succeeded')));
    const fixture = mount();
    expect(reload).not.toHaveBeenCalled();

    advancePoll(fixture);
    advancePoll(fixture);

    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('stays on the page when the update it watched fails', () => {
    updateStatus
      .mockReturnValueOnce(of(status('running')))
      .mockReturnValue(of(status('failed', { exitCode: 3 })));
    const fixture = mount();

    advancePoll(fixture);

    expect(element(fixture).textContent).toContain('The update failed (exit code 3).');
    expect(reload).not.toHaveBeenCalled();
  });

  it('reports a failed update with its exit code and offers it again', () => {
    offerUpdate();
    updateStatus.mockReturnValue(of(status('failed', { exitCode: 3, log: 'build failed' })));
    const fixture = mount();

    expect(element(fixture).textContent).toContain('The update failed (exit code 3).');
    expect(element(fixture).querySelector('pre.log')?.textContent).toContain('build failed');
    expect(button(fixture)?.textContent).toContain('Update to v9.9.9');
  });

  it('keeps the last status and polls on while the API is down', () => {
    updateStatus
      .mockReturnValueOnce(of(status('running', { log: 'Rebuilding' })))
      .mockReturnValueOnce(throwError(() => new HttpErrorResponse({ status: 502 })))
      .mockReturnValue(of(status('running', { log: 'Rebuilding' })));
    const fixture = mount();

    advancePoll(fixture);
    expect(element(fixture).querySelector('pre.log')?.textContent).toContain('Rebuilding');

    advancePoll(fixture);
    expect(updateStatus).toHaveBeenCalledTimes(3);
  });

  it('shows why a request was refused and re-reads the status', () => {
    offerUpdate();
    updateStatus.mockReturnValueOnce(of(status('idle'))).mockReturnValue(of(status('running')));
    ask.mockReturnValue(of(true));
    requestUpdate.mockReturnValue(
      throwError(
        () =>
          new HttpErrorResponse({
            status: 409,
            error: {
              type: 'update_in_progress',
              title: 'Conflict',
              detail: 'An update is already running.',
            },
          }),
      ),
    );
    const fixture = mount();

    button(fixture)?.click();
    fixture.detectChanges();

    expect(element(fixture).querySelector('app-error-banner')?.textContent).toContain(
      'An update is already running.',
    );
    expect(updateStatus).toHaveBeenCalledTimes(2);
    expect(element(fixture).textContent).toContain('Updating…');
  });

  it('drops the refusal once the phase moves on', () => {
    offerUpdate();
    updateStatus
      .mockReturnValueOnce(of(status('idle')))
      .mockReturnValueOnce(of(status('running')))
      .mockReturnValue(of(status('succeeded')));
    ask.mockReturnValue(of(true));
    requestUpdate.mockReturnValue(
      throwError(
        () =>
          new HttpErrorResponse({
            status: 409,
            error: { type: 'update_in_progress', title: 'Conflict', detail: 'Already running.' },
          }),
      ),
    );
    const fixture = mount();

    button(fixture)?.click();
    fixture.detectChanges();
    expect(element(fixture).querySelector('app-error-banner')).not.toBeNull();

    advancePoll(fixture);

    expect(element(fixture).textContent).toContain('Update finished.');
    expect(element(fixture).querySelector('app-error-banner')).toBeNull();
  });

  describe('Redis', () => {
    const EXPERIMENTAL_NOTE =
      'Experimental: Redis list caching is new. You can turn it off any time in the instance settings.';

    function offer(fixture: ComponentFixture<SelfUpdateComponent>): HTMLElement | null {
      return element(fixture).querySelector('[data-testid="redis-offer"]');
    }

    it('offers Redis when the choice is undecided and the updater is present', () => {
      updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
      const fixture = mount();

      expect(offer(fixture)?.textContent).toContain('Faster lists with Redis');
      expect(offer(fixture)?.textContent).toContain('about 64 MB of RAM (256 MB with MySQL)');
      expect(buttonLabelled(fixture, 'Add Redis')).not.toBeNull();
      expect(buttonLabelled(fixture, 'Not for this instance')).not.toBeNull();
    });

    it('the offer warns that Redis list caching is experimental', () => {
      updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
      const fixture = mount();

      expect(offer(fixture)?.textContent).toContain(EXPERIMENTAL_NOTE);
    });

    it.each([
      ['enabled', status('idle', { redisChoice: 'enabled' })],
      ['declined', status('idle', { redisChoice: 'declined' })],
      ['no updater', status('idle', { redisChoice: 'undecided', updaterPresent: false })],
      ['a run in progress', status('running', { redisChoice: 'undecided' })],
      ['a run requested', status('requested', { redisChoice: 'undecided' })],
    ])('hides the offer for %s', (_label, current) => {
      updateStatus.mockReturnValue(of(current));
      const fixture = mount();

      expect(offer(fixture)).toBeNull();
    });

    it('adds Redis after confirming, then follows the run', () => {
      updateStatus
        .mockReturnValueOnce(of(status('idle', { redisChoice: 'undecided' })))
        .mockReturnValue(of(status('succeeded', { redisChoice: 'enabled' })));
      ask.mockReturnValue(of(true));
      requestConfiguration.mockReturnValue(of(status('requested', { redisChoice: 'undecided' })));
      const fixture = mount();

      buttonLabelled(fixture, 'Add Redis')?.click();
      fixture.detectChanges();

      expect(ask).toHaveBeenCalledWith(
        expect.objectContaining({ title: 'Add Redis?', confirmLabel: 'Add Redis' }),
      );
      expect(requestConfiguration).toHaveBeenCalledWith('add');
      expect(requestUpdate).not.toHaveBeenCalled();
      expect(element(fixture).querySelector('.underway')).not.toBeNull();

      advancePoll(fixture);
      expect(reload).toHaveBeenCalledTimes(1);
    });

    it('declines Redis after confirming, warning about the restart', () => {
      updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
      ask.mockReturnValue(of(true));
      requestConfiguration.mockReturnValue(of(status('requested', { redisChoice: 'undecided' })));
      const fixture = mount();

      buttonLabelled(fixture, 'Not for this instance')?.click();

      expect(ask).toHaveBeenCalledWith(
        expect.objectContaining({ message: expect.stringContaining('restarts briefly') }),
      );
      expect(requestConfiguration).toHaveBeenCalledWith('decline');
    });

    it.each(['Add Redis', 'Not for this instance'])(
      'sends nothing when the admin backs out of "%s"',
      (label) => {
        updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
        ask.mockReturnValue(of(false));
        const fixture = mount();

        buttonLabelled(fixture, label)?.click();

        expect(requestConfiguration).not.toHaveBeenCalled();
      },
    );

    it('shows a refusal when the configuration request fails', () => {
      updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
      ask.mockReturnValue(of(true));
      requestConfiguration.mockReturnValue(
        throwError(
          () =>
            new HttpErrorResponse({
              status: 409,
              error: { type: 'redis_already_decided', title: 'Conflict', detail: 'Decided.' },
            }),
        ),
      );
      const fixture = mount();

      buttonLabelled(fixture, 'Add Redis')?.click();
      fixture.detectChanges();

      expect(element(fixture).querySelector('app-error-banner')).not.toBeNull();
    });

    describe('in the update dialog', () => {
      beforeEach(() => {
        offerUpdate();
        requestUpdate.mockReturnValue(of(status('requested')));
      });

      it('offers a ticked "Also add Redis" checkbox while undecided', () => {
        updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
        askWithCheckbox.mockReturnValue(of('cancelled'));
        const fixture = mount();

        button(fixture)?.click();

        expect(askWithCheckbox).toHaveBeenCalledWith(
          expect.objectContaining({
            checkbox: {
              label: 'Also add Redis (experimental; faster lists, 64–256 MB RAM)',
              checked: true,
            },
          }),
        );
        expect(ask).not.toHaveBeenCalled();
        expect(requestUpdate).not.toHaveBeenCalled();
      });

      it("the update dialog's Redis checkbox comes with the experimental warning", () => {
        updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
        askWithCheckbox.mockReturnValue(of('cancelled'));
        const fixture = mount();

        button(fixture)?.click();

        expect(askWithCheckbox).toHaveBeenCalledWith(
          expect.objectContaining({ note: EXPERIMENTAL_NOTE }),
        );
      });

      it('adds Redis to the update when the box stays ticked', () => {
        updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
        askWithCheckbox.mockReturnValue(of('confirmedChecked'));
        const fixture = mount();

        button(fixture)?.click();

        expect(requestUpdate).toHaveBeenCalledWith('add');
      });

      it('declines Redis for the update when the box is unticked', () => {
        updateStatus.mockReturnValue(of(status('idle', { redisChoice: 'undecided' })));
        askWithCheckbox.mockReturnValue(of('confirmed'));
        const fixture = mount();

        button(fixture)?.click();

        expect(requestUpdate).toHaveBeenCalledWith('decline');
      });

      it.each(['enabled', 'declined'] as const)(
        'shows no checkbox and sends no decision once %s',
        (redisChoice) => {
          updateStatus.mockReturnValue(of(status('idle', { redisChoice })));
          ask.mockReturnValue(of(true));
          const fixture = mount();

          button(fixture)?.click();

          expect(askWithCheckbox).not.toHaveBeenCalled();
          expect(ask).toHaveBeenCalledWith(
            expect.not.objectContaining({ checkbox: expect.anything() }),
          );
          expect(ask).toHaveBeenCalledWith(
            expect.not.objectContaining({ note: expect.anything() }),
          );
          expect(requestUpdate).toHaveBeenCalledWith(undefined);
        },
      );
    });
  });
});
