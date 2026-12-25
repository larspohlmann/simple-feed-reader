import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { DigestSourceComponent, DigestSourceRow } from './digest-source.component';

@Component({
  imports: [DigestSourceComponent],
  template: `
    <app-digest-source
      kind="stories"
      icon="bookmark"
      title="Followed stories"
      emptyText="You follow no story."
      [rows]="rows()"
      [hasLoaded]="hasLoaded()"
      [error]="error()"
      (toggled)="onToggled($event)"
    />
  `,
})
class HostComponent {
  readonly rows = signal<readonly DigestSourceRow[]>([]);
  readonly hasLoaded = signal(true);
  readonly error = signal<string | null>(null);
  readonly onToggled = jest.fn(({ id, included }: { id: number; included: boolean }) =>
    this.rows.update((rows) =>
      rows.map((row) => (row.id === id ? { ...row, includeInDigest: included } : row)),
    ),
  );
}

const row = (id: number, over: Partial<DigestSourceRow> = {}): DigestSourceRow => ({
  id,
  title: `Story ${id}`,
  includeInDigest: false,
  ...over,
});

describe('DigestSourceComponent', () => {
  function mount(rows: readonly DigestSourceRow[], hasLoaded = true, error: string | null = null) {
    TestBed.configureTestingModule({ imports: [HostComponent, provideTranslocoTesting()] });
    const fixture = TestBed.createComponent(HostComponent);
    const host = fixture.componentInstance;
    host.rows.set(rows);
    host.hasLoaded.set(hasLoaded);
    host.error.set(error);
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;
    return {
      fixture,
      host,
      root,
      details: root.querySelector('details') as HTMLDetailsElement,
      count: () => root.querySelector('[data-testid="digest-stories-count"]'),
      checkbox: (id: number) => root.querySelector<HTMLInputElement>(`#digest-stories-${id}`)!,
    };
  }

  const some = [row(1, { includeInDigest: true }), row(2), row(3)];

  it('starts collapsed', () => {
    const { details } = mount(some);

    expect(details.open).toBe(false);
    expect(details.querySelector('summary')?.textContent).toContain('Followed stories');
  });

  it('counts the included rows of all', () => {
    const rows = Array.from({ length: 23 }, (_unused, index) =>
      row(index + 1, { includeInDigest: index === 0 }),
    );

    expect(mount(rows).count()?.textContent?.trim()).toBe('1 of 23');
  });

  it('counts again as a switch flips', () => {
    const { fixture, count, checkbox } = mount(some);

    checkbox(2).click();
    fixture.detectChanges();

    expect(count()?.textContent?.trim()).toBe('2 of 3');
  });

  it('shows no counter before the rows have loaded', () => {
    const { count, root } = mount([], false);

    expect(count()).toBeNull();
    expect(root.textContent).not.toContain('You follow no story.');
  });

  it.each([true, false])(
    'says the list is not loaded where the counter stands (hasLoaded: %s)',
    (hasLoaded) => {
      const { count, details } = mount([], hasLoaded, 'Bad gateway');

      expect(count()?.textContent?.trim()).toBe('Not loaded');
      expect(count()?.closest('summary')).not.toBeNull();
      expect(details.open).toBe(false);
    },
  );

  it('keeps the counter of rows loaded before when a later load fails', () => {
    const { fixture, host, count } = mount(some);

    host.error.set('Bad gateway');
    fixture.detectChanges();

    expect(count()?.textContent?.trim()).toBe('1 of 3');
  });

  it('lists each row with its switch, title and description', () => {
    const { root, checkbox } = mount([
      row(1, { includeInDigest: true, description: 'Words · Energy' }),
      row(2),
    ]);

    const listed = root.querySelectorAll('app-settings-row');
    expect(listed.length).toBe(2);
    expect(root.querySelector('[data-testid="digest-stories-1"]')?.textContent).toContain(
      'Story 1',
    );
    expect([checkbox(1).checked, checkbox(2).checked]).toEqual([true, false]);
    expect(checkbox(1).getAttribute('aria-label')).toBe('Story 1');
    const describedBy = checkbox(1).getAttribute('aria-describedby');
    expect(root.querySelector(`#${describedBy}`)?.textContent?.trim()).toBe('Words · Energy');
    expect(checkbox(2).hasAttribute('aria-describedby')).toBe(false);
  });

  it('emits the row and its new value', () => {
    const { host, checkbox } = mount(some);

    checkbox(2).click();

    expect(host.onToggled).toHaveBeenCalledWith({ id: 2, included: true });
  });

  it('says so when opened without rows', () => {
    const { root, count } = mount([]);

    expect(root.querySelector('details')?.textContent).toContain('You follow no story.');
    expect(count()?.textContent?.trim()).toBe('0 of 0');
  });

  it('shows the error in place of the empty text', () => {
    const { root } = mount([], true, 'Bad gateway');

    expect(root.querySelector('[role="alert"]')?.textContent).toContain('Bad gateway');
    expect(root.textContent).not.toContain('You follow no story.');
  });

  it('keeps the open section open when its rows change', () => {
    const { fixture, host, details } = mount(some);
    details.open = true;

    host.rows.set([row(4)]);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('details')).toBe(details);
    expect(details.open).toBe(true);
  });
});
