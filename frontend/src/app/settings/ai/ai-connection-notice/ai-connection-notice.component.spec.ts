import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { aiConfig, usableAiConfig } from '../../../../testing/ai-config-testing';
import { aiSettingsStub } from '../../../../testing/ai-settings-stub';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ScopedAiFailure } from '../ai-failure';
import { AiConfig, AiSettingsService } from '../ai-settings.service';
import { AiConnectionNoticeComponent } from './ai-connection-notice.component';

describe('AiConnectionNoticeComponent', () => {
  let loaded: ReturnType<typeof signal<boolean>>;
  let failure: ReturnType<typeof signal<ScopedAiFailure | null>>;

  function mount(
    needs?: string,
    configs: readonly AiConfig[] = [],
  ): ComponentFixture<AiConnectionNoticeComponent> {
    const stub = aiSettingsStub();
    stub.configs.set(configs);
    ({ loaded, failure } = stub);
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [provideRouter([]), { provide: AiSettingsService, useValue: stub }],
    });
    const fixture = TestBed.createComponent(AiConnectionNoticeComponent);
    if (needs !== undefined) fixture.componentRef.setInput('needs', needs);
    fixture.detectChanges();
    return fixture;
  }

  const element = (fixture: ComponentFixture<AiConnectionNoticeComponent>): HTMLElement =>
    fixture.nativeElement;

  it('shows the banner and no hint when loading the connections failed', () => {
    const fixture = mount('Needs a connection.');
    failure.set({
      failure: { kind: 'provider', detail: 'The connections could not be read.', fieldErrors: [] },
      scope: { action: 'load' },
    });
    fixture.detectChanges();

    expect(element(fixture).querySelector('app-error-banner')?.textContent).toContain(
      'The connections could not be read.',
    );
    expect(element(fixture).querySelector('.needs-connection')).toBeNull();
  });

  it('shows no banner for a failure of another action', () => {
    const fixture = mount();
    failure.set({
      failure: { kind: 'provider', detail: 'Nope.', fieldErrors: [] },
      scope: { action: 'add' },
    });
    fixture.detectChanges();

    expect(element(fixture).querySelector('app-error-banner')).toBeNull();
  });

  it('shows nothing before the connections have loaded', () => {
    const fixture = mount('Needs a connection.');
    loaded.set(false);
    fixture.detectChanges();

    expect(element(fixture).querySelector('.needs-connection')).toBeNull();
    expect(element(fixture).querySelector('app-error-banner')).toBeNull();
  });

  it('shows the hint with a link to the AI page once loaded', () => {
    const fixture = mount('Needs a connection.');
    const hint = element(fixture).querySelector('.needs-connection') as HTMLElement;

    expect(hint.textContent).toContain('Needs a connection.');
    expect(hint.querySelector('a')?.textContent).toContain('Set up AI');
    expect(hint.querySelector('a')?.getAttribute('href')).toBe('/settings/ai');
  });

  it('shows nothing when loaded without a text to show', () => {
    const fixture = mount();

    expect(element(fixture).querySelector('.needs-connection')).toBeNull();
    expect(element(fixture).querySelector('app-error-banner')).toBeNull();
  });

  it.each([
    ['https://api.openai.com/v1', 'OpenAI'],
    ['https://api.example.test/v1', 'api.example.test'],
  ])('says what needs a model and names the provider at %s', (baseUrl, provider) => {
    const fixture = mount('Needs a model.', [aiConfig({ baseUrl, name: 'My pick' })]);
    const hint = element(fixture).querySelector('.needs-connection') as HTMLElement;

    expect(hint.textContent?.replace(/\s+/g, ' ')).toContain(
      `Needs a model. ${provider} is connected, but no model is chosen.`,
    );
    expect(hint.querySelector('a')?.textContent).toContain('Choose a model');
    expect(hint.querySelector('a')?.getAttribute('href')).toBe('/settings/ai');
  });

  it('says that no model is in use when one could be', () => {
    const fixture = mount('Needs a model.', [usableAiConfig()]);
    const hint = element(fixture).querySelector('.needs-connection') as HTMLElement;

    expect(hint.textContent).toContain('No AI model is in use.');
    expect(hint.querySelector('a')?.textContent).toContain('Select one');
    expect(hint.querySelector('a')?.getAttribute('href')).toBe('/settings/ai');
  });

  it('stays silent about a missing model without a text to show', () => {
    const fixture = mount(undefined, [aiConfig()]);

    expect(element(fixture).querySelector('.needs-connection')).toBeNull();
  });
});
