import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../../../testing/transloco-testing';
import { provideRouter } from '@angular/router';
import { EntryCompactComponent } from './entry-compact.component';
import { EntryDto, SubscriptionTagDto } from '../../../../models';
import { EntryActionHandler } from '../../../../entry/entry-actions/entry-action-handler';
import {
  describeShortPill,
  SHORT_PLAYER_URL,
} from '../../../../../../testing/short-marking-testing';
import { anEntry } from '../../../../../../testing/entry-testing';
import { provideAccountIdentity } from '../../../../../../testing/account-identity-testing';
import { provideEntryActionsContext } from '../../../../../../testing/entry-actions-testing';
import { provideSocialAccounts } from '../../../../../../testing/social-accounts-testing';
import { INCLUDED_EVERYWHERE } from '../../../../tag-inclusion';

const entryActions = {
  favorite: jest.fn(),
  keep: jest.fn(),
  toggleRead: jest.fn(),
  open: jest.fn(),
};

beforeEach(() => {
  Object.values(entryActions).forEach((spy) => spy.mockReset());
});

const tag = (id: number, name: string): SubscriptionTagDto => ({
  id,
  name,
  color: null,
  icon: null,
  position: 0,
  parentId: null,
  ...INCLUDED_EVERYWHERE,
});

const entry = anEntry({
  id: 3,
  title: 'One-liner headline',
  source: 'Golem',
});

describe('EntryCompactComponent', () => {
  function mount(testEntry: EntryDto = entry) {
    TestBed.configureTestingModule({
      imports: [EntryCompactComponent, provideTranslocoTesting()],
      providers: [
        provideSocialAccounts(),
        provideAccountIdentity(),
        ...provideEntryActionsContext(),
        { provide: EntryActionHandler, useValue: entryActions },
        provideRouter([]),
      ],
    });
    const fixture = TestBed.createComponent(EntryCompactComponent);
    fixture.componentRef.setInput('entry', testEntry);
    fixture.detectChanges();
    return fixture;
  }

  function mountInDigest(testEntry: EntryDto) {
    const fixture = mount(testEntry);
    fixture.componentRef.setInput('showSource', false);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  describeShortPill((over) => mount({ ...entry, ...over }));

  it('marks a Short in a source digest with a pill on its kicker line', () => {
    const pill = mountInDigest({ ...entry, shortPlayerUrl: SHORT_PLAYER_URL }).querySelector(
      '.pill.short',
    );

    expect(pill).not.toBeNull();
    expect(pill!.closest('p.kicker')).not.toBeNull();
  });

  it('marks no other entry in a source digest', () => {
    expect(mountInDigest(entry).querySelector('.pill.short')).toBeNull();
  });

  it('carries no label pills, even on a labelled favorite (#2581)', () => {
    const labelled = {
      ...entry,
      isFavorite: true,
      labels: [{ id: 3, name: 'Work', color: null, icon: null }],
    };
    const element = mount(labelled).nativeElement as HTMLElement;

    expect(element.querySelector('app-entry-meta')).not.toBeNull();
    expect(element.querySelector('a.pill.label')).toBeNull();
  });

  it('renders the source and title', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(element.textContent).toContain('One-liner headline');
    expect(element.textContent).toContain('Golem');
  });

  it('shows a one-line dek when the entry has a summary (#515)', () => {
    TestBed.configureTestingModule({
      imports: [EntryCompactComponent, provideTranslocoTesting()],
      providers: [
        provideSocialAccounts(),
        provideAccountIdentity(),
        ...provideEntryActionsContext(),
        { provide: EntryActionHandler, useValue: entryActions },
        provideRouter([]),
      ],
    });
    const fixture = TestBed.createComponent(EntryCompactComponent);
    fixture.componentRef.setInput('entry', { ...entry, excerpt: 'A short description.' });
    fixture.detectChanges();
    const dek = (fixture.nativeElement as HTMLElement).querySelector('.dek');
    expect(dek).not.toBeNull();
    expect(dek!.textContent).toContain('A short description.');
  });

  it('stays title-only for a headline-only entry — no empty dek (#515)', () => {
    // The fixture carries excerpt: '', so snippet() is empty and the @if must
    // render no dek element at all.
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('.dek')).toBeNull();
  });

  it('hides the source when showSource is false', () => {
    TestBed.configureTestingModule({
      providers: [
        provideSocialAccounts(),
        provideAccountIdentity(),
        ...provideEntryActionsContext(),
        { provide: EntryActionHandler, useValue: entryActions },
      ],
      imports: [EntryCompactComponent, provideTranslocoTesting()],
    });
    const fixture = TestBed.createComponent(EntryCompactComponent);
    fixture.componentRef.setInput('entry', entry);
    fixture.componentRef.setInput('showSource', false);
    fixture.detectChanges();
    expect(
      (fixture.nativeElement as HTMLElement).querySelector('.kicker')!.textContent,
    ).not.toContain('Golem');
  });

  it('shows tag pills when standalone', () => {
    TestBed.configureTestingModule({
      imports: [EntryCompactComponent, provideTranslocoTesting()],
      providers: [
        provideSocialAccounts(),
        provideAccountIdentity(),
        ...provideEntryActionsContext(),
        { provide: EntryActionHandler, useValue: entryActions },
        provideRouter([]),
      ],
    });
    const fixture = TestBed.createComponent(EntryCompactComponent);
    fixture.componentRef.setInput('entry', entry);
    fixture.componentRef.setInput('tags', [tag(2, 'Tech')]);
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).querySelector('a.pill')!.textContent).toContain(
      'Tech',
    );
  });

  it('hides tag pills inside a source group (showSource=false)', () => {
    TestBed.configureTestingModule({
      imports: [EntryCompactComponent, provideTranslocoTesting()],
      providers: [
        provideSocialAccounts(),
        provideAccountIdentity(),
        ...provideEntryActionsContext(),
        { provide: EntryActionHandler, useValue: entryActions },
        provideRouter([]),
      ],
    });
    const fixture = TestBed.createComponent(EntryCompactComponent);
    fixture.componentRef.setInput('entry', entry);
    fixture.componentRef.setInput('tags', [tag(2, 'Tech')]);
    fixture.componentRef.setInput('showSource', false);
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).querySelector('a.pill')).toBeNull();
  });

  it('emits open on click and on Enter', () => {
    const fixture = mount();
    const open = jest.fn();
    entryActions.open.mockImplementation(open);
    const row = fixture.nativeElement.querySelector('.compact') as HTMLElement;
    row.click();
    row.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
    expect(open).toHaveBeenCalledTimes(2);
  });

  it('keeps standalone actions on the bottom meta row', () => {
    const element = mount().nativeElement as HTMLElement;
    const actions = element.querySelector('app-entry-actions');
    expect(actions).not.toBeNull();
    expect(actions!.closest('p.kicker')).toBeNull();
    expect(actions!.closest('app-entry-meta')).not.toBeNull();
  });

  it('moves grouped actions onto the kicker line', () => {
    const fixture = mount();
    fixture.componentRef.setInput('showSource', false);
    fixture.detectChanges();
    const actions = (fixture.nativeElement as HTMLElement).querySelector('app-entry-actions');

    expect(actions).not.toBeNull();
    expect(actions!.closest('p.kicker')).not.toBeNull();
    expect(actions!.closest('app-entry-meta')).toBeNull();
  });

  it('renders the four actions with showSource false and no tag pills to sit beside', () => {
    const fixture = mount();
    fixture.componentRef.setInput('showSource', false);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('app-entry-pills .pill')).toBeNull();
    expect(element.querySelectorAll('app-entry-actions button').length).toBe(4);
  });

  it('leads the kicker-line actions with the like', () => {
    const fixture = mount();
    fixture.componentRef.setInput('showSource', false);
    fixture.detectChanges();
    const actions = (fixture.nativeElement as HTMLElement).querySelector(
      'app-entry-kicker-line app-entry-actions',
    );

    expect(actions!.firstElementChild?.tagName).toBe('APP-ENTRY-LIKE');
  });

  it('emits keep without opening the entry', () => {
    const fixture = mount();
    const keep = jest.fn();
    const open = jest.fn();
    entryActions.keep.mockImplementation(keep);
    entryActions.open.mockImplementation(open);

    const buttons = fixture.nativeElement.querySelectorAll('app-entry-actions button');
    (buttons[2] as HTMLElement).click();

    expect(keep).toHaveBeenCalled();
    expect(open).not.toHaveBeenCalled();
  });
});
