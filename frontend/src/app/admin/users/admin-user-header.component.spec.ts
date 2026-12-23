import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { LanguageService } from '../../core/i18n/language.service';
import { relativeTime } from '../../reader/format';
import { AdminUserDetailDto } from '../admin.models';
import { AdminUserHeaderComponent } from './admin-user-header.component';

const createdAt = '2026-09-16T09:00:00+00:00';

function buildDetail(overrides: {
  user?: Partial<AdminUserDetailDto['user']>;
  footprint?: Partial<AdminUserDetailDto['footprint']>;
}): AdminUserDetailDto {
  return {
    user: {
      id: 88,
      email: 'reader@example.com',
      status: 'active',
      roles: ['ROLE_USER'],
      locale: 'en',
      createdAt,
      approvedAt: createdAt,
      lastLoginAt: '2026-11-10T09:00:00+00:00',
      identities: [],
      ...overrides.user,
    },
    footprint: {
      feedsCount: 196,
      tagsCount: 19,
      feedsLimit: 500,
      staleFeedsCount: 0,
      lastRefreshAt: '2026-11-28T06:00:00+00:00',
      dormant: false,
      ...overrides.footprint,
    },
    limits: { trialEndsAt: null, maxSubscriptions: null },
  };
}

@Component({
  imports: [AdminUserHeaderComponent],
  template: `
    <app-admin-user-header [detail]="detail()">
      <button headerActions type="button">Suspend</button>
    </app-admin-user-header>
  `,
})
class HostComponent {
  readonly detail = signal(buildDetail({}));
}

function mount(detail: AdminUserDetailDto): HTMLElement {
  TestBed.configureTestingModule({
    imports: [HostComponent, provideTranslocoTesting()],
    providers: [{ provide: LanguageService, useValue: { lang: () => 'en' } }],
  });
  const fixture = TestBed.createComponent(HostComponent);
  fixture.componentInstance.detail.set(detail);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

function textOf(root: HTMLElement, selector: string): string {
  return (root.querySelector(selector)?.textContent ?? '').replace(/\s+/g, ' ').trim();
}

function statValue(root: HTMLElement, key: string): string {
  return textOf(root, `[data-stat="${key}"] .value`);
}

describe('AdminUserHeaderComponent', () => {
  it('shows the email, status and "Admin · German · joined …" for an admin with locale de', () => {
    const root = mount(buildDetail({ user: { roles: ['ROLE_USER', 'ROLE_ADMIN'], locale: 'de' } }));

    expect(textOf(root, '.email')).toBe('reader@example.com');
    expect(root.querySelector('.email')?.getAttribute('title')).toBe('reader@example.com');
    const badge = root.querySelector('.badge') as HTMLElement;
    expect(badge.classList).toContain('app-pill-success');
    expect(badge.textContent?.trim()).toBe('Active');
    const facts = textOf(root, '.facts');
    expect(facts).toContain('Admin');
    expect(facts).toContain('German');
    expect(facts).toContain(`joined ${relativeTime(createdAt, 'en')}`);
  });

  it('reads "User" when roles hold only ROLE_USER', () => {
    const root = mount(buildDetail({}));

    const facts = textOf(root, '.facts');
    expect(facts).toContain('User');
    expect(facts).not.toContain('Admin');
  });

  it('keys the status pill to a pending status so it takes the warning colours', () => {
    const root = mount(buildDetail({ user: { status: 'pending_approval' } }));

    const badge = root.querySelector('.badge') as HTMLElement;
    expect(badge.classList).toContain('app-pill-warning');
    expect(badge.textContent?.trim()).toBe('Pending approval');
  });

  it('shows used of limit and sizes the meter to the share', () => {
    const root = mount(buildDetail({}));

    expect(statValue(root, 'feeds')).toBe('196 / 500');
    expect(statValue(root, 'tags')).toBe('19');
    const meter = root.querySelector('.meter') as HTMLElement;
    expect(meter.getAttribute('aria-hidden')).toBe('true');
    expect((root.querySelector('.meter-fill') as HTMLElement).style.width).toBe('39.2%');
  });

  it('caps the meter at full when an account is over its limit', () => {
    const root = mount(buildDetail({ footprint: { feedsCount: 600, feedsLimit: 500 } }));

    expect((root.querySelector('.meter-fill') as HTMLElement).style.width).toBe('100%');
  });

  it('shows the stale line only when some feeds are stale', () => {
    expect(mount(buildDetail({})).querySelector('.stale')).toBeNull();

    TestBed.resetTestingModule();
    const root = mount(buildDetail({ footprint: { staleFeedsCount: 3 } }));
    expect(textOf(root, '.stale')).toBe('3 stale');
  });

  it('says never for a never-signed-in, never-refreshed account', () => {
    const root = mount(
      buildDetail({ user: { lastLoginAt: null }, footprint: { lastRefreshAt: null } }),
    );

    expect(statValue(root, 'last-login')).toBe('never');
    expect(statValue(root, 'last-refresh')).toBe('never');
  });

  it('shows the Dormant pill only when the footprint is dormant', () => {
    expect(mount(buildDetail({})).querySelector('.dormant')).toBeNull();

    TestBed.resetTestingModule();
    const root = mount(buildDetail({ footprint: { dormant: true } }));
    expect(textOf(root, '.dormant')).toBe('Dormant');
    expect(root.querySelector('.dormant')?.classList).toContain('app-pill-filled');
  });

  it('projects the headerActions content', () => {
    const root = mount(buildDetail({}));

    expect(textOf(root, '.actions button')).toBe('Suspend');
  });
});
