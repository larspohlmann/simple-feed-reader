import { Injectable, Injector } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { anEntry } from '../../../../testing/entry-testing';
import { LabelPill } from '../../labels/labels.models';
import { EntryActionHandler } from './entry-action-handler';
import { DelegatingEntryActionHandler } from './delegating-entry-action-handler';

@Injectable()
class PassingActions extends DelegatingEntryActionHandler {}

describe('DelegatingEntryActionHandler', () => {
  const entry = anEntry({ id: 7 });
  const label: LabelPill = { id: 3, name: 'Later', color: null, icon: null };
  const parent = {
    open: jest.fn(),
    favorite: jest.fn(),
    like: jest.fn(() => of(undefined)),
    vote: jest.fn(() => of(undefined)),
    keep: jest.fn(),
    unshare: jest.fn(),
    toggleRead: jest.fn(),
    deletePost: jest.fn(),
    attachLabel: jest.fn(),
    detachLabel: jest.fn(),
    createLabel: jest.fn(() => of(undefined)),
  };

  function setUp(): EntryActionHandler {
    jest.clearAllMocks();
    TestBed.configureTestingModule({
      providers: [{ provide: EntryActionHandler, useValue: parent }],
    });
    return Injector.create({
      providers: [{ provide: EntryActionHandler, useClass: PassingActions }],
      parent: TestBed.inject(Injector),
    }).get(EntryActionHandler);
  }

  it.each<[keyof typeof parent, (actions: EntryActionHandler) => unknown, unknown[]]>([
    ['open', (actions) => actions.open(entry), [entry]],
    ['favorite', (actions) => actions.favorite(entry), [entry]],
    ['like', (actions) => actions.like(entry), [entry]],
    ['vote', (actions) => actions.vote(entry, 1), [entry, 1]],
    ['keep', (actions) => actions.keep(entry), [entry]],
    ['unshare', (actions) => actions.unshare(entry), [entry]],
    ['toggleRead', (actions) => actions.toggleRead(entry), [entry]],
    ['deletePost', (actions) => actions.deletePost(entry), [entry]],
    ['attachLabel', (actions) => actions.attachLabel(entry, label), [entry, label]],
    ['detachLabel', (actions) => actions.detachLabel(entry, label), [entry, label]],
    ['createLabel', (actions) => actions.createLabel(entry, 'Later'), [entry, 'Later']],
  ])('hands %s to the handler above', (method, call, expected) => {
    const actions = setUp();

    call(actions);

    expect(parent[method]).toHaveBeenCalledWith(...expected);
  });
});
