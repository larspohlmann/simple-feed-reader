import { Signal, WritableSignal, computed, linkedSignal, signal } from '@angular/core';
import { toggled } from '../../core/toggled-set';

export interface ChecklistOption<K> {
  readonly key: K;
  readonly name: string;
  readonly detail?: string;
}

export class Checklist<K, O extends ChecklistOption<K>> {
  readonly filter = signal('');
  private readonly picked: WritableSignal<ReadonlySet<K>>;

  readonly visible: Signal<readonly O[]> = computed(() => {
    const needle = this.filter().trim().toLocaleLowerCase();
    if (needle === '') return this.options();

    return this.options().filter((option) =>
      [option.name, option.detail ?? ''].some((text) => text.toLocaleLowerCase().includes(needle)),
    );
  });

  readonly chips: Signal<readonly O[]> = computed(() => {
    const byKey = new Map(this.options().map((option) => [option.key, option]));

    return [...this.picked()]
      .map((key) => byKey.get(key) ?? this.unlisted(key))
      .filter((option) => option !== null);
  });

  readonly hasPick = computed(() => this.chips().length > 0);

  constructor(
    private readonly options: Signal<readonly O[]>,
    initialPicks: () => readonly K[],
    private readonly unlisted: (key: K) => O | null,
  ) {
    this.picked = linkedSignal<ReadonlySet<K>>(() => new Set(initialPicks()));
  }

  isPicked(key: K): boolean {
    return this.picked().has(key);
  }

  toggle(key: K): void {
    this.picked.update((picked) => toggled(picked, key));
  }

  keys(): K[] {
    return this.chips().map((chip) => chip.key);
  }
}
