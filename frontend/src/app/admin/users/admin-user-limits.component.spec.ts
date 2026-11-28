import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { LanguageService } from '../../core/i18n/language.service';
import { formatLongDate } from '../../reader/format';
import { AdminUserDetailDto } from '../admin.models';
import { AdminUserLimitsComponent } from './admin-user-limits.component';

const dayMs = 86_400_000;
const createdAt = '2026-09-16T09:00:00+00:00';

function daysFromNow(days: number): string {
  return new Date(Date.now() + days * dayMs).toISOString();
}

function buildDetail(overrides: {
  status?: AdminUserDetailDto['user']['status'];
  limits?: Partial<AdminUserDetailDto['limits']>;
}): AdminUserDetailDto {
  return {
    user: {
      id: 88,
      email: 'reader@example.com',
      status: overrides.status ?? 'active',
      roles: ['ROLE_USER'],
      locale: 'en',
      createdAt,
      approvedAt: createdAt,
      lastLoginAt: null,
      identities: [],
    },
    footprint: {
      feedsCount: 196,
      tagsCount: 19,
      feedsLimit: 500,
      staleFeedsCount: 0,
      lastRefreshAt: null,
      dormant: false,
    },
    limits: { trialEndsAt: null, maxSubscriptions: null, ...overrides.limits },
  };
}

function mount(detail: AdminUserDetailDto) {
  TestBed.configureTestingModule({
    imports: [AdminUserLimitsComponent, provideTranslocoTesting()],
    providers: [{ provide: LanguageService, useValue: { lang: () => 'en' } }],
  });
  const fixture = TestBed.createComponent(AdminUserLimitsComponent);
  fixture.componentRef.setInput('detail', detail);
  fixture.detectChanges();
  return { fixture, root: fixture.nativeElement as HTMLElement };
}

function normalised(text: string | null | undefined): string {
  return (text ?? '').replace(/\s+/g, ' ').trim();
}

function row(root: HTMLElement, key: 'trial' | 'feed-limit'): HTMLElement {
  return root.querySelector(`app-settings-row[data-row="${key}"]`) as HTMLElement;
}

function buttonLabels(scope: HTMLElement): string[] {
  return Array.from(scope.querySelectorAll('app-button')).map((button) =>
    normalised(button.textContent),
  );
}

function clickButton(scope: HTMLElement, label: string): void {
  const button = Array.from(scope.querySelectorAll('app-button button')).find(
    (candidate) => normalised(candidate.textContent) === label,
  ) as HTMLButtonElement | undefined;
  if (!button) throw new Error(`No button labelled "${label}"`);
  button.click();
}

function typeInto(input: HTMLInputElement, value: string): void {
  input.value = value;
  input.dispatchEvent(new Event('input'));
}

describe('AdminUserLimitsComponent', () => {
  it('offers Start trial and no Make permanent when there is no trial', () => {
    const { root } = mount(buildDetail({}));
    const trial = row(root, 'trial');

    expect(normalised(trial.querySelector('.row-title')?.textContent)).toBe('Trial');
    expect(trial.querySelector('.pill')).toBeNull();
    expect(normalised(trial.querySelector('.row-desc')?.textContent)).toBe(
      'No trial — the account is permanent.',
    );
    expect(buttonLabels(trial)).toEqual(['Start trial']);
    const input = trial.querySelector('input') as HTMLInputElement;
    expect(input.value).toBe('14');
    expect(input.getAttribute('aria-label')).toBe('Trial length in days');
    expect(normalised(trial.querySelector('.unit')?.textContent)).toBe('days');
  });

  it('shows the days-left pill, the end date and Extend for an active trial', () => {
    const endsAt = daysFromNow(8.5);
    const { root } = mount(buildDetail({ limits: { trialEndsAt: endsAt } }));
    const trial = row(root, 'trial');

    const pill = trial.querySelector('.pill') as HTMLElement;
    expect(normalised(pill.textContent)).toBe('9 days left');
    expect(pill.getAttribute('data-tone')).toBe('warning');
    expect(normalised(trial.querySelector('.row-desc')?.textContent)).toBe(
      `Ends ${formatLongDate(endsAt, 'en')} — then the account is suspended.`,
    );
    expect(buttonLabels(trial)).toEqual(['Extend', 'Make permanent']);
  });

  it('shows Expired, "suspended by the trial" and Restart for a trial that suspended the account', () => {
    const endsAt = daysFromNow(-26);
    const { root } = mount(buildDetail({ status: 'suspended', limits: { trialEndsAt: endsAt } }));
    const trial = row(root, 'trial');

    const pill = trial.querySelector('.pill') as HTMLElement;
    expect(normalised(pill.textContent)).toBe('Expired');
    expect(pill.getAttribute('data-tone')).toBe('danger');
    expect(normalised(trial.querySelector('.row-desc')?.textContent)).toBe(
      `Ended ${formatLongDate(endsAt, 'en')} — suspended by the trial.`,
    );
    expect(buttonLabels(trial)).toEqual(['Restart', 'Make permanent']);
  });

  it('says only "Ended …" for an expired trial on an account that is not suspended', () => {
    const endsAt = daysFromNow(-3);
    const { root } = mount(buildDetail({ limits: { trialEndsAt: endsAt } }));

    expect(normalised(row(root, 'trial').querySelector('.row-desc')?.textContent)).toBe(
      `Ended ${formatLongDate(endsAt, 'en')}.`,
    );
  });

  it('emits trialStarted with the typed days', () => {
    const { fixture, root } = mount(buildDetail({}));
    const started: number[] = [];
    fixture.componentInstance.trialStarted.subscribe((days) => started.push(days));
    const trial = row(root, 'trial');

    typeInto(trial.querySelector('input') as HTMLInputElement, '30');
    fixture.detectChanges();
    clickButton(trial, 'Start trial');

    expect(started).toEqual([30]);
  });

  it('emits trialCleared from Make permanent', () => {
    const { fixture, root } = mount(buildDetail({ limits: { trialEndsAt: daysFromNow(5) } }));
    let cleared = 0;
    fixture.componentInstance.trialCleared.subscribe(() => cleared++);

    clickButton(row(root, 'trial'), 'Make permanent');

    expect(cleared).toBe(1);
  });

  it('shows the default description and a bare-number placeholder when no override is set', () => {
    const { root } = mount(buildDetail({}));
    const feedLimit = row(root, 'feed-limit');

    expect(normalised(feedLimit.querySelector('.row-title')?.textContent)).toBe('Feed limit');
    expect(feedLimit.querySelector('.pill')).toBeNull();
    expect(normalised(feedLimit.querySelector('.row-desc')?.textContent)).toBe(
      'Uses the instance default (500).',
    );
    const input = feedLimit.querySelector('input') as HTMLInputElement;
    expect(input.placeholder).toBe('500');
    expect(input.value).toBe('');
    expect(input.getAttribute('aria-label')).toBe('Feed limit');
    expect(buttonLabels(feedLimit)).toEqual(['Save']);
  });

  it('shows the custom pill and Reset to default when an override is set, and reset emits null', () => {
    const { fixture, root } = mount(buildDetail({ limits: { maxSubscriptions: 50 } }));
    const saved: (number | null)[] = [];
    fixture.componentInstance.limitSaved.subscribe((limit) => saved.push(limit));
    const feedLimit = row(root, 'feed-limit');

    const pill = feedLimit.querySelector('.pill') as HTMLElement;
    expect(normalised(pill.textContent)).toBe('custom');
    expect(pill.getAttribute('data-tone')).toBe('neutral');
    expect(normalised(feedLimit.querySelector('.row-desc')?.textContent)).toBe(
      'Overrides the instance default.',
    );
    const input = feedLimit.querySelector('input') as HTMLInputElement;
    expect(input.value).toBe('50');
    expect(input.placeholder).toBe('');
    expect(buttonLabels(feedLimit)).toEqual(['Save', 'Reset to default']);

    clickButton(feedLimit, 'Reset to default');

    expect(saved).toEqual([null]);
  });

  it('emits limitSaved with null when the field is emptied', () => {
    const { fixture, root } = mount(buildDetail({ limits: { maxSubscriptions: 50 } }));
    const saved: (number | null)[] = [];
    fixture.componentInstance.limitSaved.subscribe((limit) => saved.push(limit));
    const feedLimit = row(root, 'feed-limit');

    typeInto(feedLimit.querySelector('input') as HTMLInputElement, '');
    fixture.detectChanges();
    clickButton(feedLimit, 'Save');

    expect(saved).toEqual([null]);
  });

  it('emits limitSaved with the typed limit', () => {
    const { fixture, root } = mount(buildDetail({}));
    const saved: (number | null)[] = [];
    fixture.componentInstance.limitSaved.subscribe((limit) => saved.push(limit));
    const feedLimit = row(root, 'feed-limit');

    typeInto(feedLimit.querySelector('input') as HTMLInputElement, '120');
    fixture.detectChanges();
    clickButton(feedLimit, 'Save');

    expect(saved).toEqual([120]);
  });

  it.each(['', '0', '-3', '2.5', '3651'])(
    'disables the trial button and emits nothing for trial days "%s"',
    (typed) => {
      const { fixture, root } = mount(buildDetail({}));
      const started: number[] = [];
      fixture.componentInstance.trialStarted.subscribe((days) => started.push(days));
      const trial = row(root, 'trial');

      typeInto(trial.querySelector('input') as HTMLInputElement, typed);
      fixture.detectChanges();
      clickButton(trial, 'Start trial');

      expect(started).toEqual([]);
      expect((trial.querySelector('app-button button') as HTMLButtonElement).disabled).toBe(true);
    },
  );

  it.each(['0', '-3', '2.5'])('disables Save and emits nothing for feed limit "%s"', (typed) => {
    const { fixture, root } = mount(buildDetail({}));
    const saved: (number | null)[] = [];
    fixture.componentInstance.limitSaved.subscribe((limit) => saved.push(limit));
    const feedLimit = row(root, 'feed-limit');

    typeInto(feedLimit.querySelector('input') as HTMLInputElement, typed);
    fixture.detectChanges();
    clickButton(feedLimit, 'Save');

    expect(saved).toEqual([]);
    expect((feedLimit.querySelector('app-button button') as HTMLButtonElement).disabled).toBe(true);
  });

  it('keeps Save disabled and the override intact when the feed limit is unparseable', () => {
    const { fixture, root } = mount(buildDetail({ limits: { maxSubscriptions: 50 } }));
    const saved: (number | null)[] = [];
    fixture.componentInstance.limitSaved.subscribe((limit) => saved.push(limit));
    const feedLimit = row(root, 'feed-limit');
    const input = feedLimit.querySelector('input') as HTMLInputElement;
    Object.defineProperty(input, 'validity', { value: { badInput: true } });

    typeInto(input, '');
    fixture.detectChanges();
    clickButton(feedLimit, 'Save');

    expect(saved).toEqual([]);
    expect((feedLimit.querySelector('app-button button') as HTMLButtonElement).disabled).toBe(true);
  });

  it.each(['trial', 'feed-limit'] as const)(
    'never rewrites the %s field while it is typed into',
    (key) => {
      const { fixture, root } = mount(buildDetail({}));
      const input = row(root, key).querySelector('input') as HTMLInputElement;
      typeInto(input, '5');
      fixture.detectChanges();
      Object.defineProperty(input, 'valueAsNumber', { value: Number.NaN });

      input.dispatchEvent(new Event('input'));
      fixture.detectChanges();

      expect(input.value).toBe('5');
    },
  );

  it('re-seeds the feed-limit field when detail changes', () => {
    const { fixture, root } = mount(buildDetail({}));
    const input = row(root, 'feed-limit').querySelector('input') as HTMLInputElement;
    typeInto(input, '77');
    fixture.detectChanges();

    fixture.componentRef.setInput('detail', buildDetail({ limits: { maxSubscriptions: 120 } }));
    fixture.detectChanges();

    expect(input.value).toBe('120');
  });
});
