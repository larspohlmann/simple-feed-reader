import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { WritableSignal, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { TranslocoService } from '@jsverse/transloco';
import { offeredModel } from '../../../../testing/ai-config-testing';
import { SCORING_RECOMMENDATION_CAPABILITIES } from '../../../../testing/recommendation-capabilities';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { API_BASE_URL } from '../../../core/api';
import { LanguageService } from '../../../core/i18n/language.service';
import { AiModel, AiSettingsService, ModelKind } from '../ai-settings.service';
import { ModelPickerComponent } from './model-picker.component';

const decisionModel = (id: string): AiModel =>
  offeredModel(id, {
    kind: 'scoring',
    family: 'decision',
    capabilities: SCORING_RECOMMENDATION_CAPABILITIES,
  });

const rerankerModel = (id: string): AiModel =>
  offeredModel(id, {
    kind: 'scoring',
    family: 'reranker',
    capabilities: SCORING_RECOMMENDATION_CAPABILITIES,
  });

describe('ModelPickerComponent', () => {
  let ai: {
    models: WritableSignal<readonly AiModel[]>;
    loadingModels: WritableSignal<boolean>;
    busy: WritableSignal<boolean>;
  };

  function mount(): ComponentFixture<ModelPickerComponent> {
    ai = {
      models: signal<readonly AiModel[]>([]),
      loadingModels: signal(false),
      busy: signal(false),
    };
    localStorage.clear();
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: AiSettingsService, useValue: ai },
      ],
    });
    const fixture = TestBed.createComponent(ModelPickerComponent);
    fixture.componentRef.setInput('provider', 'OpenRouter');
    fixture.componentRef.setInput('inputId', 'ai-model-1');
    fixture.componentRef.setInput('groupLabel', 'Change model');
    fixture.componentRef.setInput('saveLabel', 'Use model');
    fixture.componentRef.setInput('cancelLabel', 'Not now');
    fixture.detectChanges();
    return fixture;
  }

  /** Puts these models in the picker; the current model's kind decides the kind it opens on. */
  const openPicker = (
    fixture: ComponentFixture<ModelPickerComponent>,
    currentKind: ModelKind,
    models: readonly AiModel[],
  ): HTMLElement => {
    fixture.componentRef.setInput('currentKind', currentKind);
    ai.models.set(models);
    fixture.detectChanges();
    return (fixture.nativeElement as HTMLElement).querySelector('.model-picker') as HTMLElement;
  };

  const button = (host: HTMLElement, selector: string): HTMLButtonElement =>
    host.querySelector(`${selector} button`) as HTMLButtonElement;

  const kindButtons = (picker: HTMLElement): HTMLButtonElement[] =>
    Array.from(picker.querySelectorAll('.model-kind button'));

  /** Opens the picker's dropdown, reads each option's label and hint as rendered, and closes it. */
  const renderedOptions = (
    fixture: ComponentFixture<ModelPickerComponent>,
    picker: HTMLElement,
  ): { label: string; hint: string | undefined }[] => {
    const trigger = picker.querySelector('app-searchable-select .trigger') as HTMLButtonElement;
    trigger.click();
    fixture.detectChanges();
    const options = Array.from(picker.querySelectorAll('[role="option"]')).map((option) => {
      const hint = option.querySelector('.option-hint')?.textContent?.trim();
      const label = option.textContent?.replace(hint ?? '', '').trim() ?? '';
      return { label, hint };
    });
    trigger.click();
    fixture.detectChanges();
    return options;
  };

  const optionLabels = (
    fixture: ComponentFixture<ModelPickerComponent>,
    picker: HTMLElement,
  ): string[] => renderedOptions(fixture, picker).map((option) => option.label);

  it('marks a scoring model that would borrow its profile and write no reasons, and leaves an LLM bare', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      decisionModel('jev-latest'),
    ]);
    const hints = (): (string | undefined)[] =>
      renderedOptions(fixture, picker).map((option) => option.hint);

    expect(hints()).toEqual([undefined]);

    kindButtons(picker)[1].click();
    fixture.detectChanges();

    expect(hints()).toEqual([
      'scores articles, writes no reasons · takes its profile from Settings → For You',
    ]);
  });

  it("shows the family beside a scoring model's id, and keeps it and the hint once chosen", () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'scoring', [
      offeredModel('gpt-4o'),
      decisionModel('jev-latest'),
    ]);

    (picker.querySelector('app-searchable-select .trigger') as HTMLButtonElement).click();
    fixture.detectChanges();
    (picker.querySelectorAll('[role="option"]')[0] as HTMLElement).click();
    fixture.detectChanges();

    expect(picker.querySelector('app-searchable-select .current')?.textContent?.trim()).toBe(
      'jev-latest · Decision model',
    );
    expect(picker.querySelector('app-field .hint')?.textContent?.trim()).toBe(
      'scores articles, writes no reasons · takes its profile from Settings → For You',
    );

    kindButtons(picker)[0].click();
    fixture.detectChanges();
    fixture.componentInstance.chosenModel.set('gpt-4o');
    fixture.detectChanges();
    expect(picker.querySelector('app-searchable-select .current')?.textContent?.trim()).toBe(
      'gpt-4o',
    );
    expect(picker.querySelector('app-field .hint')).toBeNull();
  });

  it("opens on the kind of the row's model and lists only that kind", () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'scoring', [
      offeredModel('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);

    expect(kindButtons(picker).map((button) => button.textContent?.trim())).toEqual([
      'LLM',
      'Scoring model',
    ]);
    expect(kindButtons(picker).map((button) => button.getAttribute('aria-pressed'))).toEqual([
      'false',
      'true',
    ]);
    expect(optionLabels(fixture, picker)).toEqual(['~typesafe/jev-latest · Decision model']);
  });

  it('lists the other kind once it is picked, and drops the model picked under the first', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    expect(optionLabels(fixture, picker)).toEqual(['gpt-4o']);
    fixture.componentInstance.chosenModel.set('gpt-4o');

    kindButtons(picker)[1].click();
    fixture.detectChanges();

    expect(optionLabels(fixture, picker)).toEqual(['~typesafe/jev-latest · Decision model']);
    expect(fixture.componentInstance.chosenModel()).toBeNull();
  });

  it('disables a kind the provider offers none of, says so, and opens on the kind it offers', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [decisionModel('~typesafe/jev-latest')]);

    expect(kindButtons(picker).map((button) => button.disabled)).toEqual([true, false]);
    expect(kindButtons(picker).map((button) => button.getAttribute('aria-pressed'))).toEqual([
      'false',
      'true',
    ]);
    expect(picker.querySelector('.model-kind')?.textContent).toContain(
      'This provider offers no LLMs.',
    );
  });

  it('says so when the provider offers no scoring models, and ties the reason to the kind control', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [offeredModel('gpt-4o')]);
    const reason = picker.querySelector('.model-kind .hint') as HTMLElement;

    expect(kindButtons(picker).map((button) => button.disabled)).toEqual([false, true]);
    expect(reason.textContent?.trim()).toBe('This provider offers no scoring models.');
    expect(
      picker.querySelector('.model-kind [role="group"]')?.getAttribute('aria-describedby'),
    ).toBe(reason.id);
  });

  it('describes no reason on the kind control while the provider offers both kinds', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);

    expect(
      picker.querySelector('.model-kind [role="group"]')?.hasAttribute('aria-describedby'),
    ).toBe(false);
  });

  it("opens a new list on its current model's kind, whatever the last list showed", () => {
    const fixture = mount();
    openPicker(fixture, 'scoring', [offeredModel('gpt-4o'), decisionModel('~typesafe/jev-latest')]);
    expect(fixture.componentInstance.modelKind()).toBe('scoring');

    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);

    expect(fixture.componentInstance.modelKind()).toBe('llm');
    expect(optionLabels(fixture, picker)).toEqual(['gpt-4o']);
  });

  it('returns to the current kind when a new list arrives after the reader switched kinds', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    kindButtons(picker)[1].click();
    fixture.detectChanges();

    ai.models.set([offeredModel('gpt-4o'), decisionModel('~typesafe/jev-latest')]);
    fixture.detectChanges();

    expect(fixture.componentInstance.modelKind()).toBe('llm');
    expect(optionLabels(fixture, picker)).toEqual(['gpt-4o']);
  });

  it("explains a scoring model's score only while scoring models are listed", () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    expect(picker.querySelector('.scoring-hint')).toBeNull();

    kindButtons(picker)[1].click();
    fixture.detectChanges();

    expect(picker.querySelector('.scoring-hint')?.textContent?.trim()).toBe(
      'A scoring model rates every article for you instead of writing a list with reasons. ' +
        "A decision model's score is the probability that you want to read the article.",
    );
  });

  it('explains a reranker only where the provider lists one', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'scoring', [rerankerModel('cohere/rerank-4-fast')]);

    expect(picker.querySelector('.scoring-hint')?.textContent?.trim()).toBe(
      'A scoring model rates every article for you instead of writing a list with reasons. ' +
        "A reranker's score only ranks the articles of one run against each other.",
    );
  });

  it('explains both families, decision model first, where the provider lists both', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'scoring', [
      rerankerModel('cohere/rerank-4-fast'),
      decisionModel('~typesafe/jev-latest'),
    ]);

    expect(picker.querySelector('.scoring-hint')?.textContent?.trim()).toBe(
      'A scoring model rates every article for you instead of writing a list with reasons. ' +
        "A decision model's score is the probability that you want to read the article. " +
        "A reranker's score only ranks the articles of one run against each other.",
    );
  });

  it('explains each family again in the language the reader switches to', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      rerankerModel('cohere/rerank-4-fast'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    kindButtons(picker)[1].click();
    fixture.detectChanges();
    fixture.componentInstance.chosenModel.set('cohere/rerank-4-fast');

    TestBed.inject(TranslocoService).setActiveLang('de');
    fixture.detectChanges();

    expect(kindButtons(picker).map((button) => button.getAttribute('aria-pressed'))).toEqual([
      'false',
      'true',
    ]);
    expect(fixture.componentInstance.chosenModel()).toBe('cohere/rerank-4-fast');

    expect(picker.querySelector('.scoring-hint')?.textContent?.trim()).toBe(
      'Ein Bewertungsmodell bewertet jeden Artikel für dich, statt eine Liste mit Begründungen zu schreiben. ' +
        'Die Bewertung eines Entscheidungsmodells ist die Wahrscheinlichkeit, dass du den Artikel lesen willst. ' +
        'Die Bewertung eines Rerankers ordnet nur die Artikel eines Laufs untereinander.',
    );
  });

  it('tags each scoring model with its family again in the language the reader switches to', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      rerankerModel('cohere/rerank-4-fast'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    kindButtons(picker)[1].click();
    fixture.detectChanges();
    fixture.componentInstance.chosenModel.set('cohere/rerank-4-fast');

    TestBed.inject(LanguageService).set('de');
    fixture.detectChanges();

    expect(kindButtons(picker).map((button) => button.getAttribute('aria-pressed'))).toEqual([
      'false',
      'true',
    ]);
    expect(fixture.componentInstance.chosenModel()).toBe('cohere/rerank-4-fast');

    expect(optionLabels(fixture, picker)).toEqual([
      'cohere/rerank-4-fast · Reranker',
      '~typesafe/jev-latest · Entscheidungsmodell',
    ]);
  });

  it('tags each scoring model with its family beside its id', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'scoring', [
      offeredModel('gpt-4o'),
      rerankerModel('cohere/rerank-4-fast'),
      decisionModel('~typesafe/jev-latest'),
    ]);

    expect(optionLabels(fixture, picker)).toEqual([
      'cohere/rerank-4-fast · Reranker',
      '~typesafe/jev-latest · Decision model',
    ]);
  });

  it("keeps the reader's kind while a row is written", () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [
      offeredModel('gpt-4o'),
      decisionModel('~typesafe/jev-latest'),
    ]);
    kindButtons(picker)[1].click();
    fixture.detectChanges();
    (picker.querySelector('app-searchable-select .trigger') as HTMLButtonElement).click();
    fixture.detectChanges();
    (picker.querySelector('[role="option"]') as HTMLElement).click();
    fixture.detectChanges();

    for (const written of ['scoring', 'llm'] as const) {
      fixture.componentRef.setInput('currentKind', written);
      fixture.detectChanges();
    }

    expect(fixture.componentInstance.modelKind()).toBe('scoring');
    expect(fixture.componentInstance.chosenModel()).toBe('~typesafe/jev-latest');
  });

  it('drops the pick when a new list arrives', () => {
    const fixture = mount();
    openPicker(fixture, 'llm', [offeredModel('gpt-4o')]);
    fixture.componentInstance.chosenModel.set('gpt-4o');

    ai.models.set([offeredModel('gpt-4o')]);
    fixture.detectChanges();

    expect(fixture.componentInstance.chosenModel()).toBeNull();
  });

  it('is a group named by its host', () => {
    const picker = (mount().nativeElement as HTMLElement).querySelector('.model-picker');

    expect(picker?.getAttribute('role')).toBe('group');
    expect(picker?.getAttribute('aria-label')).toBe('Change model');
  });

  it('says it is asking while the list loads', () => {
    const fixture = mount();
    ai.loadingModels.set(true);
    fixture.detectChanges();
    const host = fixture.nativeElement as HTMLElement;

    expect(host.querySelector('.model-picker')?.textContent).toContain(
      'Asking OpenRouter for its models…',
    );
    expect(host.querySelector('app-spinner')).not.toBeNull();
    expect(host.querySelector('app-searchable-select')).toBeNull();
    expect(host.querySelector('.save-model')).toBeNull();
    expect(host.querySelector('.retry-models')).toBeNull();
  });

  it('announces through one status region that outlives its text', () => {
    const fixture = mount();
    ai.loadingModels.set(true);
    fixture.detectChanges();
    const status = (fixture.nativeElement as HTMLElement).querySelector('[role="status"]');
    expect(status?.textContent).toContain('Asking OpenRouter for its models…');

    ai.models.set([offeredModel('gpt-4o')]);
    ai.loadingModels.set(false);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('[role="status"]')).toBe(status);
    expect(status?.childElementCount).toBe(0);
    expect(status?.textContent).toBe('');

    ai.models.set([]);
    ai.loadingModels.set(true);
    fixture.detectChanges();
    expect(status?.textContent).toContain('Asking OpenRouter for its models…');
  });

  it('keeps the focus on something visible when the pressed retry goes away', () => {
    const fixture = mount();
    const host = fixture.nativeElement as HTMLElement;
    document.body.appendChild(host);
    fixture.componentRef.setInput('failure', 'The provider did not answer.');
    fixture.detectChanges();
    fixture.componentInstance.retry.subscribe(() => {
      fixture.componentRef.setInput('failure', null);
      ai.loadingModels.set(true);
    });

    button(host, '.retry-models').focus();
    button(host, '.retry-models').click();
    fixture.detectChanges();

    expect(host.querySelector('.retry-models')).toBeNull();
    expect(document.activeElement).toBe(host.querySelector('.model-picker'));

    ai.models.set([offeredModel('gpt-4o')]);
    fixture.detectChanges();

    expect(document.activeElement).toBe(host.querySelector('.model-picker'));
    expect(document.activeElement?.textContent).toContain('Use model');
    host.remove();
  });

  it('offers a retry when the list failed', () => {
    const fixture = mount();
    const host = fixture.nativeElement as HTMLElement;
    const retried = jest.fn();
    const dismissed = jest.fn();
    fixture.componentInstance.retry.subscribe(retried);
    fixture.componentInstance.dismiss.subscribe(dismissed);

    fixture.componentRef.setInput('failure', 'The provider did not answer.');
    fixture.detectChanges();

    expect(host.querySelector('app-error-banner')?.textContent).toContain(
      'The provider did not answer.',
    );
    expect(host.querySelector('app-spinner')).toBeNull();
    expect(button(host, '.retry-models').textContent?.trim()).toBe('Try again');
    button(host, '.retry-models').click();
    button(host, '.cancel-picker').click();
    expect(retried).toHaveBeenCalledTimes(1);
    expect(dismissed).toHaveBeenCalledTimes(1);
  });

  it('keeps the pick when the save failed', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [offeredModel('gpt-4o')]);
    fixture.componentInstance.chosenModel.set('gpt-4o');

    fixture.componentRef.setInput('failure', 'The model was refused.');
    fixture.detectChanges();

    expect(picker.querySelector('app-error-banner')?.textContent).toContain(
      'The model was refused.',
    );
    expect(picker.querySelector('app-searchable-select .current')?.textContent?.trim()).toBe(
      'gpt-4o',
    );
    expect(button(picker, '.save-model').disabled).toBe(false);
    expect(picker.querySelector('.retry-models')).toBeNull();
  });

  it('emits the pick', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [offeredModel('gpt-4o')]);
    const saved = jest.fn();
    fixture.componentInstance.save.subscribe(saved);
    expect(button(picker, '.save-model').textContent?.trim()).toBe('Use model');
    expect(button(picker, '.save-model').disabled).toBe(true);

    fixture.componentInstance.chosenModel.set('gpt-4o');
    ai.busy.set(true);
    fixture.detectChanges();
    expect(button(picker, '.save-model').disabled).toBe(true);

    ai.busy.set(false);
    fixture.detectChanges();
    button(picker, '.save-model').click();

    expect(saved).toHaveBeenCalledWith('gpt-4o');
  });

  it('cannot be cancelled while a pick is being saved', () => {
    const fixture = mount();
    const picker = openPicker(fixture, 'llm', [offeredModel('gpt-4o')]);
    expect(button(picker, '.cancel-picker').textContent?.trim()).toBe('Not now');

    ai.busy.set(true);
    fixture.detectChanges();

    expect(button(picker, '.cancel-picker').disabled).toBe(true);
  });

  it('can be cancelled while the list loads', () => {
    const fixture = mount();

    ai.busy.set(true);
    ai.loadingModels.set(true);
    fixture.detectChanges();

    expect(button(fixture.nativeElement as HTMLElement, '.cancel-picker').disabled).toBe(false);
  });
});
