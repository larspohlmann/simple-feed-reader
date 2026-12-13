import { TestBed } from '@angular/core/testing';
import { Injector } from '@angular/core';
import { anEntry } from '../../../../testing/entry-testing';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { RelatedEntryActions } from './related-entry-actions';
import { RelatedTrail } from './related-trail';

describe('RelatedEntryActions', () => {
  const calls: string[] = [];
  const shell = {
    open: jest.fn(() => calls.push('open')),
    favorite: jest.fn(),
  };
  const trail = { record: jest.fn(() => calls.push('record')) };

  function setUp(): RelatedEntryActions {
    calls.length = 0;
    jest.clearAllMocks();
    TestBed.configureTestingModule({
      providers: [
        { provide: EntryActionHandler, useValue: shell },
        { provide: RelatedTrail, useValue: trail },
      ],
    });
    const child = Injector.create({
      providers: [{ provide: EntryActionHandler, useClass: RelatedEntryActions }],
      parent: TestBed.inject(Injector),
    });
    return child.get(EntryActionHandler) as RelatedEntryActions;
  }

  it('records the trail before the shell opens the article', () => {
    const actions = setUp();
    const entry = anEntry({ id: 7 });

    actions.open(entry);

    expect(calls).toEqual(['record', 'open']);
    expect(shell.open).toHaveBeenCalledWith(entry);
  });

  it('hands every other action to the shell without recording', () => {
    const actions = setUp();
    const entry = anEntry({ id: 7 });

    actions.favorite(entry);

    expect(shell.favorite).toHaveBeenCalledWith(entry);
    expect(trail.record).not.toHaveBeenCalled();
  });
});
