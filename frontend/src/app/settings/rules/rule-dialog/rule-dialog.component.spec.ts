import { InteractivityChecker } from '@angular/cdk/a11y';
import { Dialog } from '@angular/cdk/dialog';
import { ESCAPE } from '@angular/cdk/keycodes';
import { OverlayContainer } from '@angular/cdk/overlay';
import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { ApplicationRef, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Observable, Subject, of } from 'rxjs';
import { aLabelTally, heldLabels } from '../../../../testing/label-testing';
import { aRule, onlyFeeds } from '../../../../testing/rule-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { API_BASE_URL } from '../../../core/api';
import { DigestAvailabilityService } from '../../../core/preferences/digest-availability.service';
import { Problem } from '../../../core/problem';
import { LabelPill, LabelTally } from '../../../reader/labels/labels.models';
import { LabelsStore } from '../../../reader/labels/labels.store';
import { SubscriptionDto } from '../../../reader/models';
import { SubscriptionsStore } from '../../../reader/state/subscriptions.store';
import { makeSubscription } from '../../../reader/testing/subscription.factory';
import { RulePreset } from '../rule';
import { RuleChange, RuleDraft, RuleDto } from '../rules-api';
import { RuleDialogComponent } from './rule-dialog.component';

const URL = '/api/me/rules';

const HEISE = makeSubscription({ id: 1, title: 'Heise', siteUrl: 'https://www.heise.de' });
const GOLEM = makeSubscription({ id: 2, title: 'Golem', siteUrl: 'https://www.golem.de' });
const HOME = makeSubscription({
  id: 3,
  title: 'Home',
  social: { network: 'mastodon', accountId: 1, kind: 'home' },
});
const ENERGY = aLabelTally({ id: 7, name: 'Energy', icon: 'flag' });

const MUTE_CRYPTO: RuleDraft = {
  kind: 'words',
  term: 'crypto',
  allFeeds: true,
  subscriptionIds: [],
  action: { type: 'mute' },
};

describe('RuleDialogComponent', () => {
  let http: HttpTestingController;
  let results: (RuleChange | undefined)[];
  let opener: HTMLButtonElement;
  const labels = {
    ...heldLabels(signal<LabelTally[]>([])),
    error: signal<Problem | null>(null),
    create: jest.fn<Observable<LabelPill>, [string]>(),
    reload: jest.fn(),
    reloadIfStale: jest.fn(),
  };
  const subscriptions = {
    subscriptions: signal<SubscriptionDto[]>([]),
    resolved: signal(true),
    error: signal<Problem | null>(null),
    loadIfStale: jest.fn(),
    load: jest.fn(),
  };
  const digest = { digestOn: signal(true) };

  beforeEach(() => {
    jest.resetAllMocks();
    subscriptions.subscriptions.set([HEISE, GOLEM, HOME]);
    subscriptions.resolved.set(true);
    subscriptions.error.set(null);
    labels.labels.set([ENERGY]);
    labels.error.set(null);
    digest.digestOn.set(true);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: LabelsStore, useValue: labels },
        { provide: SubscriptionsStore, useValue: subscriptions },
        { provide: DigestAvailabilityService, useValue: digest },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    // jsdom lays nothing out, so the CDK would find no field it could focus.
    jest.spyOn(TestBed.inject(InteractivityChecker), 'isVisible').mockReturnValue(true);
    results = [];
    opener = document.body.appendChild(document.createElement('button'));
    opener.focus();
  });

  afterEach(() => {
    http.verify();
    opener.remove();
    TestBed.inject(OverlayContainer).ngOnDestroy();
  });

  function open(rule: RuleDto | null, preset?: RulePreset): void {
    TestBed.inject(Dialog)
      .open<RuleChange>(RuleDialogComponent, { data: { rule, preset } })
      .closed.subscribe((result) => results.push(result));
    TestBed.tick();
  }

  const overlays = (): HTMLElement => TestBed.inject(OverlayContainer).getContainerElement();
  const all = <E extends HTMLElement>(selector: string): E[] =>
    Array.from(overlays().querySelectorAll<E>(selector));
  const find = <E extends HTMLElement>(testId: string): E | null =>
    overlays().querySelector<E>(`[data-testid="${testId}"]`);
  const buttonIn = (testId: string): HTMLButtonElement | null =>
    find(testId)?.querySelector('button') ?? null;
  const texts = (selector: string): string[] =>
    all(selector).map((element) => element.textContent!.trim());
  const error = (): string[] => texts('app-error-banner .text');

  const saveButton = (): HTMLButtonElement => buttonIn('rule-save')!;
  const cancelButton = (): HTMLButtonElement => buttonIn('rule-cancel')!;
  const removeButton = (): HTMLButtonElement | null => buttonIn('rule-remove');
  const question = (): HTMLElement | null => overlays().querySelector('app-confirm-dialog');
  const answerIn = (label: string): HTMLButtonElement =>
    Array.from(question()!.querySelectorAll('button')).find(
      (button) => button.textContent!.trim() === label,
    )!;
  const takeLabelsOff = (): HTMLInputElement | null =>
    question()!.querySelector<HTMLInputElement>('input[type="checkbox"]');
  const termField = (): HTMLInputElement => find<HTMLInputElement>('rule-term')!;
  const boxes = (): HTMLInputElement[] => all<HTMLInputElement>('.opt input');
  const chips = (): string[] => texts('.chip-name');

  const chosenIn = (testId: string): string =>
    find(testId)!.querySelector('.trigger > .text')!.textContent!.trim();

  function click(element: HTMLElement): void {
    element.click();
    TestBed.tick();
  }

  /** ngModel writes the box's first value in a microtask, which would undo a click made before it. */
  async function tickBox(): Promise<void> {
    await TestBed.inject(ApplicationRef).whenStable();
    click(takeLabelsOff()!);
  }

  function confirmRemoval(): void {
    click(removeButton()!);
    click(answerIn('Remove'));
  }

  function typeInto(field: HTMLInputElement, text: string): void {
    field.value = text;
    field.dispatchEvent(new Event('input'));
    TestBed.tick();
  }

  const optionNamed = (label: string): HTMLElement =>
    all('[role="option"]').find((option) => option.querySelector('.text')!.textContent === label)!;

  function pick(testId: string, label: string): void {
    click(buttonIn(testId)!);
    click(optionNamed(label));
  }

  function pickScope(label: 'All feeds' | 'Only these feeds'): void {
    click(
      all('app-segmented-choice button').find((button) => button.textContent!.trim() === label)!,
    );
  }

  function pressEscape(): void {
    document.activeElement!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', keyCode: ESCAPE, bubbles: true }),
    );
    TestBed.tick();
  }

  function expectSaved(method: 'POST' | 'PUT', draft: RuleDraft): TestRequest {
    const request = http.expectOne({ method, url: method === 'POST' ? URL : `${URL}/1` });
    expect(request.request.body).toEqual(draft);
    return request;
  }

  function refuse(request: TestRequest, status: number, type: string): void {
    request.flush({ type, title: 'No', status }, { status, statusText: 'No' });
    TestBed.tick();
  }

  describe('a new rule', () => {
    it('starts as Words, All feeds, Mute, in the term field', () => {
      open(null);

      expect(texts('h2')).toEqual(['New rule']);
      expect(chosenIn('rule-kind')).toBe('Words');
      expect(chosenIn('rule-action')).toBe('Mute');
      expect(texts('app-segmented-choice [aria-pressed="true"]')).toEqual(['All feeds']);
      expect(find('rule-label')).toBeNull();
      expect(removeButton()).toBeNull();
      expect(document.activeElement).toBe(termField());
    });

    it('starts from the kind and action of its preset', () => {
      open(null, { kind: 'category', actionType: 'label' });

      expect(chosenIn('rule-kind')).toBe('Category');
      expect(chosenIn('rule-action')).toBe('Add label');
    });

    it('sends the whole rule once and closes with it', () => {
      open(null);
      expect(saveButton().textContent!.trim()).toBe('Add rule');
      expect(saveButton().disabled).toBe(true);
      typeInto(termField(), ' crypto ');
      saveButton().click();
      saveButton().click();
      const saved = aRule();
      expectSaved('POST', MUTE_CRYPTO).flush({ rule: saved });

      expect(results).toStrictEqual([{ type: 'saved', rule: saved }]);
      expect(document.activeElement).toBe(opener);
    });

    it('explains the kind and the action, and names the field after the kind', () => {
      open(null);
      const said = (): (string | null)[] => [
        termField().getAttribute('aria-label'),
        termField().placeholder,
        ...texts('.note'),
      ];
      expect(said()).toEqual([
        'Words',
        'e.g. crypto',
        'In the title or the text. Use * for any number of characters and ? for exactly one.',
        'Hides matching posts from every list. Favorites, kept, liked and shared posts stay, and so does a post you labelled yourself.',
      ]);

      pick('rule-kind', 'Account');
      pick('rule-action', 'Add label');

      expect(said()).toEqual([
        'Account',
        'e.g. name@mastodon.social',
        'Posts this account wrote: Mastodon, Bluesky or Lemmy.',
        'Labels the matching posts you already have, and every new one as it arrives.',
      ]);
    });

    it('sends nothing on Cancel', () => {
      open(null);
      typeInto(termField(), 'crypto');
      click(cancelButton());

      expect(results).toStrictEqual([undefined]);
      expect(document.activeElement).toBe(opener);
    });
  });

  describe('an edit', () => {
    const LABEL_RULE = aRule({
      kind: 'title',
      term: 'Weekly roundup',
      ...onlyFeeds(1, 2),
      action: { type: 'label', labelId: 7 },
    });

    it('opens with every part filled in', () => {
      open(LABEL_RULE);

      expect(texts('h2')).toEqual(['Edit rule']);
      expect(chosenIn('rule-kind')).toBe('Title');
      expect(termField().value).toBe('Weekly roundup');
      expect(texts('app-segmented-choice [aria-pressed="true"]')).toEqual(['Only these feeds']);
      expect(chips()).toEqual(['Heise', 'Golem']);
      expect(chosenIn('rule-action')).toBe('Add label');
      expect(chosenIn('rule-label')).toBe('Energy');
      expect(saveButton().textContent!.trim()).toBe('Save');
      expect(document.activeElement).toBe(termField());
    });

    it('sends the whole rule and closes with what the server made of it', () => {
      open(LABEL_RULE);
      pick('rule-action', 'Mute');
      click(saveButton());
      const saved = aRule({ matching: true });
      expectSaved('PUT', {
        kind: 'title',
        term: 'Weekly roundup',
        allFeeds: false,
        subscriptionIds: [1, 2],
        action: { type: 'mute' },
      }).flush({ rule: saved });

      expect(results).toStrictEqual([{ type: 'saved', rule: saved }]);
    });

    it('just closes when nothing changed', () => {
      open(LABEL_RULE);
      click(saveButton());

      expect(results).toStrictEqual([undefined]);
    });

    it('counts a rule that is gone meanwhile as removed', () => {
      open(aRule());
      typeInto(termField(), 'bitcoin');
      click(saveButton());
      refuse(http.expectOne(`${URL}/1`), 404, 'not_found');

      expect(results).toStrictEqual([{ type: 'removed', ruleId: 1 }]);
    });
  });

  describe('removing', () => {
    it('asks first, then removes and closes', () => {
      open(aRule());
      click(removeButton()!);

      expect(question()!.textContent).toContain(
        'Remove “crypto”? Posts that only this rule hides show again.',
      );
      expect(takeLabelsOff()).toBeNull();
      http.expectNone(`${URL}/1`);
      click(answerIn('Remove'));
      http.expectOne({ method: 'DELETE', url: `${URL}/1` }).flush(null);

      expect(results).toStrictEqual([{ type: 'removed', ruleId: 1 }]);
    });

    it('offers to take the labels of a label rule off, unticked, named as stored', () => {
      open(aRule({ term: 'climate*', action: { type: 'label', labelId: 7 } }));
      typeInto(termField(), 'something else');
      click(removeButton()!);

      expect(question()!.querySelector('.msg')!.textContent!.trim()).toBe('Remove “climate*”?');
      expect(question()!.querySelector('label')!.textContent!.trim()).toBe(
        'Also take the label off posts that only this rule labelled',
      );
      expect(takeLabelsOff()!.checked).toBe(false);
    });

    it.each<[string, boolean, string]>([
      ['keeps the labels while the box is unticked', false, `${URL}/1?keepLabels=1`],
      ['takes the labels off once the box is ticked', true, `${URL}/1`],
    ])('%s', async (_case, ticked, url) => {
      open(aRule({ action: { type: 'label', labelId: 7 } }));
      click(removeButton()!);
      if (ticked) await tickBox();
      click(answerIn('Remove'));
      http.expectOne({ method: 'DELETE', url }).flush(null);

      expect(results).toStrictEqual([{ type: 'removed', ruleId: 1 }]);
    });

    it('keeps the rule and the input when the answer is no', () => {
      open(aRule());
      typeInto(termField(), 'bitcoin');
      click(removeButton()!);
      click(answerIn('Cancel'));

      expect(question()).toBeNull();
      expect(termField().value).toBe('bitcoin');
      expect(removeButton()!.disabled).toBe(false);
      expect(results).toStrictEqual([]);
    });

    it('closes only the question on Escape', () => {
      open(aRule());
      click(removeButton()!);
      pressEscape();

      expect(question()).toBeNull();
      expect(results).toStrictEqual([]);
    });

    it('counts a rule that is gone already as removed', () => {
      open(aRule());
      confirmRemoval();
      refuse(http.expectOne(`${URL}/1`), 404, 'not_found');

      expect(results).toStrictEqual([{ type: 'removed', ruleId: 1 }]);
    });

    it('shows a problem and stays open', () => {
      open(aRule());
      confirmRemoval();
      refuse(http.expectOne(`${URL}/1`), 500, 'about:blank');

      expect(error()).toEqual(['No']);
      expect(results).toStrictEqual([]);
      expect(removeButton()!.disabled).toBe(false);
    });
  });

  it.each<[string, string, () => void]>([
    ['saves', 'PUT', () => click(saveButton())],
    ['removes', 'DELETE', confirmRemoval],
  ])('cannot be closed while it %s, and can again after a failure', (_does, method, run) => {
    const button = (): HTMLButtonElement => (method === 'PUT' ? saveButton() : removeButton()!);
    open(aRule());
    typeInto(termField(), 'bitcoin');
    const backdrop = overlays().querySelector<HTMLElement>('.cdk-overlay-backdrop')!;
    run();
    const request = http.expectOne({ method, url: `${URL}/1` });

    expect(button().querySelector('app-spinner')).not.toBeNull();
    expect([saveButton(), cancelButton(), removeButton()!].map((each) => each.disabled)).toEqual([
      true,
      true,
      true,
    ]);
    click(backdrop);
    pressEscape();
    expect(results).toStrictEqual([]);

    refuse(request, 500, 'about:blank');
    expect([saveButton(), cancelButton(), removeButton()!].map((each) => each.disabled)).toEqual([
      false,
      false,
      false,
    ]);
    pressEscape();
    expect(results).toStrictEqual([undefined]);
  });

  describe('a refused rule', () => {
    function saveRefused(type: string): void {
      open(aRule({ ...onlyFeeds(1, 2), action: { type: 'label', labelId: 7 } }));
      typeInto(termField(), 'bitcoin');
      click(saveButton());
      refuse(http.expectOne(`${URL}/1`), 422, type);
    }

    it('keeps the input and says why, until the next try', () => {
      saveRefused('rule_taken');

      expect(error()).toEqual(['You already have this rule.']);
      expect(overlays().querySelector('.body app-error-banner')).toBeNull();
      expect(termField().value).toBe('bitcoin');
      expect(results).toStrictEqual([]);
      expect(labels.reload).not.toHaveBeenCalled();
      expect(subscriptions.load).not.toHaveBeenCalled();

      click(saveButton());
      expect(error()).toEqual([]);
      http.expectOne(`${URL}/1`);
    });

    it('drops a label that is gone', () => {
      saveRefused('rule_unknown_label');
      expect(labels.reload).toHaveBeenCalledTimes(1);

      labels.labels.set([]);
      TestBed.tick();

      expect(error()).toEqual(['This label no longer exists. Choose another one.']);
      expect(chosenIn('rule-label')).toBe('Choose a label');
      expect(saveButton().disabled).toBe(true);
    });

    it('drops a feed that is gone', () => {
      saveRefused('rule_unknown_feed');
      expect(subscriptions.load).toHaveBeenCalledTimes(1);

      subscriptions.subscriptions.set([HEISE]);
      TestBed.tick();

      expect(chips()).toEqual(['Heise']);
      click(saveButton());
      expect(http.expectOne(`${URL}/1`).request.body).toMatchObject(onlyFeeds(1));
    });
  });

  describe('the feeds', () => {
    it('need a choice under Only these feeds', () => {
      open(null);
      typeInto(termField(), 'crypto');
      pickScope('Only these feeds');
      expect(saveButton().disabled).toBe(true);

      click(boxes()[0]);
      click(saveButton());

      expectSaved('POST', { ...MUTE_CRYPTO, allFeeds: false, subscriptionIds: [2] });
    });

    it('open with none chosen when all of them are gone', () => {
      open(aRule(onlyFeeds()));

      expect(boxes().map((box) => box.checked)).toEqual([false, false, false]);
      expect(saveButton().disabled).toBe(true);
    });

    it('are social ones only for Account, and the others leave the choice', () => {
      open(aRule(onlyFeeds(1, 3)));
      pick('rule-kind', 'Account');

      expect(texts('.opt .name')).toEqual(['Home']);
      expect(chips()).toEqual(['Home']);
      click(saveButton());
      expect(http.expectOne(`${URL}/1`).request.body).toMatchObject({
        kind: 'account',
        ...onlyFeeds(3),
      });
    });

    it('can be found by name, host and network', () => {
      open(aRule(onlyFeeds(1)));
      const filter = overlays().querySelector<HTMLInputElement>('input[type="search"]')!;
      typeInto(filter, 'golem.de');
      expect(texts('.opt .name')).toEqual(['Golem']);

      typeInto(filter, 'mastodon');
      expect(texts('.opt .name')).toEqual(['Home']);

      typeInto(filter, 'nothing like it');
      expect(texts('.none')).toEqual(['No feed matches.']);
    });

    it('leave out a chosen one that is gone', () => {
      open(aRule(onlyFeeds(1, 99)));
      typeInto(termField(), 'bitcoin');

      expect(chips()).toEqual(['Heise']);
      click(saveButton());
      expect(http.expectOne(`${URL}/1`).request.body).toMatchObject(onlyFeeds(1));
    });

    it('are asked for only when stale', () => {
      open(aRule(onlyFeeds(1, 99)));

      expect(subscriptions.loadIfStale).toHaveBeenCalledTimes(1);
      expect(subscriptions.load).not.toHaveBeenCalled();
    });

    it('say when they could not be loaded, and try again', () => {
      subscriptions.error.set({ type: 'about:blank', title: 'Could not reach it', status: 0 });
      open(aRule({ ...onlyFeeds(1), term: 'bitcoin' }));
      expect(error()).toEqual(['Could not reach it']);
      expect(saveButton().disabled).toBe(true);

      click(overlays().querySelector<HTMLElement>('app-error-banner .action')!);
      expect(subscriptions.load).toHaveBeenCalledTimes(1);

      pickScope('All feeds');
      expect(saveButton().disabled).toBe(false);
    });

    it.each<[string, string, string]>([
      [
        'Account',
        'account',
        'You follow no social feeds, and an account can only appear in those.',
      ],
      ['Words', 'words', 'No feeds yet — add one from the reader.'],
    ])('say why there are none to choose for %s', (_name, kind, text) => {
      subscriptions.subscriptions.set(kind === 'account' ? [HEISE] : []);
      open(aRule({ kind: kind as RuleDto['kind'], ...onlyFeeds() }));

      expect(texts('[data-testid="rule-feeds-none"]')).toEqual([text]);
      expect(overlays().querySelector('app-checklist')).toBeNull();
    });
  });

  describe('the digest switch', () => {
    const LABELLED: RuleDraft = { ...MUTE_CRYPTO, action: { type: 'label', labelId: 7 } };
    const line = (): HTMLElement | null => find('rule-digest');
    const toggle = (): HTMLInputElement => line()!.querySelector<HTMLInputElement>('input')!;

    it('shows for Add label only', () => {
      open(null);
      expect(line()).toBeNull();

      pick('rule-action', 'Add label');
      expect(line()!.querySelector('label[for]')!.textContent!.trim()).toBe('Include in digest');
      expect(line()!.querySelector('label[for]')!.getAttribute('for')).toBe(toggle().id);
      expect(toggle().checked).toBe(false);

      pick('rule-action', 'Mute');
      expect(line()).toBeNull();
    });

    it("shows the rule's value and saves a flipped one", () => {
      open(aRule({ action: { type: 'label', labelId: 7 } }));
      expect(toggle().checked).toBe(false);

      click(toggle());
      click(saveButton());

      expectSaved('PUT', { ...LABELLED, includeInDigest: true });
    });

    it('shows an included rule as on', () => {
      open(aRule({ action: { type: 'label', labelId: 7 }, includeInDigest: true }));

      expect(toggle().checked).toBe(true);
    });

    it('sends nothing on Cancel', () => {
      open(aRule({ action: { type: 'label', labelId: 7 } }));
      click(toggle());
      click(cancelButton());

      expect(results).toStrictEqual([undefined]);
    });

    it('is hidden while the digest is off, and the rule keeps its value', () => {
      digest.digestOn.set(false);
      open(aRule({ action: { type: 'label', labelId: 7 }, includeInDigest: true }));
      expect(line()).toBeNull();

      typeInto(termField(), 'bitcoin');
      click(saveButton());

      expectSaved('PUT', { ...LABELLED, term: 'bitcoin', includeInDigest: true });
    });
  });

  describe('the label', () => {
    it('is needed for Add label', () => {
      open(null);
      typeInto(termField(), 'crypto');
      pick('rule-action', 'Add label');
      expect(chosenIn('rule-label')).toBe('Choose a label');
      expect(saveButton().disabled).toBe(true);

      pick('rule-label', 'Energy');
      click(saveButton());

      expectSaved('POST', {
        ...MUTE_CRYPTO,
        action: { type: 'label', labelId: 7 },
        includeInDigest: false,
      });
    });

    it('stays a placeholder until the labels have loaded', () => {
      labels.labels.set([]);
      open(aRule({ action: { type: 'label', labelId: 7 } }));
      expect(labels.reloadIfStale).toHaveBeenCalledTimes(1);
      expect(chosenIn('rule-label')).toBe('Choose a label');
      expect(saveButton().disabled).toBe(true);

      labels.labels.set([aLabelTally({ id: 1 }), ENERGY]);
      TestBed.tick();

      expect(chosenIn('rule-label')).toBe('Energy');
      expect(saveButton().disabled).toBe(false);
    });

    describe('when the labels could not be loaded', () => {
      beforeEach(() =>
        labels.error.set({ type: 'about:blank', title: 'Could not reach it', status: 0 }),
      );

      it('says why none is chosen, and tries again', () => {
        labels.labels.set([]);
        open(aRule({ action: { type: 'label', labelId: 7 } }));
        expect(error()).toEqual(['Could not reach it']);

        click(overlays().querySelector<HTMLElement>('app-error-banner .action')!);
        expect(labels.reload).toHaveBeenCalledTimes(1);
      });

      it.each<[string, RuleDto]>([
        ['the chosen one is known', aRule({ action: { type: 'label', labelId: 7 } })],
        ['the rule mutes', aRule()],
      ])('says nothing while %s', (_case, rule) => {
        open(rule);

        expect(error()).toEqual([]);
      });
    });

    function nameNewLabel(name: string): void {
      pick('rule-label', 'New label');
      const field = overlays().querySelector<HTMLInputElement>('.naming input')!;
      typeInto(field, name);
      field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
      TestBed.tick();
    }

    it('can be a new one, chosen at once', () => {
      const solar = aLabelTally({ id: 9, name: 'Solar' });
      labels.create.mockImplementation(() => {
        labels.labels.update((held) => [...held, solar]);
        return of(solar);
      });
      open(aRule());
      pick('rule-action', 'Add label');
      nameNewLabel('Solar');

      expect(labels.create).toHaveBeenCalledWith('Solar');
      expect(chosenIn('rule-label')).toBe('Solar');
      expect(overlays().querySelector('.naming')).toBeNull();
      click(saveButton());
      expect(http.expectOne(`${URL}/1`).request.body).toMatchObject({
        action: { type: 'label', labelId: 9 },
      });
    });

    it('says in the menu why a name is refused, and waits for the answer before saving', () => {
      const answer = new Subject<LabelPill>();
      labels.create.mockReturnValue(answer);
      open(aRule({ action: { type: 'label', labelId: 7 } }));
      nameNewLabel('Energy');
      expect(saveButton().disabled).toBe(true);

      answer.error(
        new HttpErrorResponse({ status: 409, error: { type: 'label_name_taken', title: 'No' } }),
      );
      TestBed.tick();

      expect(texts('.naming [role="alert"]')).toEqual(['You already have a label with that name.']);
      expect(overlays().querySelector<HTMLInputElement>('.naming input')!.value).toBe('Energy');
      expect(chosenIn('rule-label')).toBe('Energy');
      expect(saveButton().disabled).toBe(false);
      expect(error()).toEqual([]);
    });
  });
});
