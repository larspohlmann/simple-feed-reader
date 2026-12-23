import { signal } from '@angular/core';
import { Checklist, ChecklistOption } from './checklist';

const OPTIONS: ChecklistOption<number>[] = [
  { key: 1, name: 'Heise', detail: 'https://heise.de/feed' },
  { key: 2, name: 'Tagesschau' },
];

describe('Checklist', () => {
  function build(
    picks: number[] = [],
    unlisted: (key: number) => ChecklistOption<number> | null = () => null,
  ): Checklist<number, ChecklistOption<number>> {
    return new Checklist(signal(OPTIONS), () => picks, unlisted);
  }

  function visibleNames(list: Checklist<number, ChecklistOption<number>>): string[] {
    return list.visible().map((option) => option.name);
  }

  it('shows the options whose name or detail contains the filter, ignoring case', () => {
    const list = build();

    list.filter.set(' TAGES ');
    expect(visibleNames(list)).toEqual(['Tagesschau']);

    list.filter.set('Heise.DE');
    expect(visibleNames(list)).toEqual(['Heise']);

    list.filter.set('');
    expect(visibleNames(list)).toEqual(['Heise', 'Tagesschau']);
  });

  it('shows a pick outside the options as the chip unlisted() answers with', () => {
    const list = build([9, 1], (key) => ({ key, name: `Feed ${key}` }));

    expect(list.chips().map((chip) => chip.name)).toEqual(['Feed 9', 'Heise']);
    expect(list.keys()).toEqual([9, 1]);
    expect(list.hasPick()).toBe(true);
  });

  it('leaves a pick unlisted() answers with null out of chips and keys', () => {
    const list = build([9, 1]);

    expect(list.chips().map((chip) => chip.name)).toEqual(['Heise']);
    expect(list.keys()).toEqual([1]);
  });

  it('has no pick when unlisted() answers the only one with null', () => {
    expect(build([9]).hasPick()).toBe(false);
  });
});
