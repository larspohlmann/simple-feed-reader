import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import {
  NO_SUMMARY_AVAILABILITY,
  SummaryAvailabilityService,
} from '../../core/summary-availability.service';
import { API_BASE_URL } from '../../core/api';
import { summariesState } from '../../../testing/summaries-settings';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { ToastService } from '../../shared/toast/toast.service';
import { SummariesSectionComponent } from './summaries-section.component';
import { SummariesSettingsState } from './summaries-settings.service';

const ENDPOINT = '/api/me/ai/summaries';

describe('SummariesSectionComponent', () => {
  let http: HttpTestingController;
  const toast = { show: jest.fn() };

  function mount(
    state: SummariesSettingsState = summariesState(),
  ): ComponentFixture<SummariesSectionComponent> {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: ToastService, useValue: toast },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(SummariesSectionComponent);
    fixture.detectChanges();
    http.expectOne(ENDPOINT).flush(state);
    fixture.detectChanges();
    return fixture;
  }

  const byTestId = (
    fixture: ComponentFixture<SummariesSectionComponent>,
    id: string,
  ): HTMLElement =>
    (fixture.nativeElement as HTMLElement).querySelector(`[data-testid="${id}"]`) as HTMLElement;

  const expectPut = (body: object, answer: SummariesSettingsState): void => {
    const request = http.expectOne((each) => each.method === 'PUT' && each.url === ENDPOINT);
    expect(request.request.body).toEqual(body);
    request.flush(answer);
  };

  beforeEach(() => toast.show.mockClear());
  afterEach(() => http.verify());

  it('renders its group without a stack of its own', () => {
    const fixture = mount();

    expect((fixture.nativeElement as HTMLElement).querySelector('app-settings-stack')).toBeNull();
    expect(byTestId(fixture, 'summaries-enabled')).not.toBeNull();
    expect(byTestId(fixture, 'summaries-connection')).not.toBeNull();
  });

  it('turning summaries off saves enabled false', () => {
    const fixture = mount();

    byTestId(fixture, 'summaries-enabled').querySelector('input')!.click();

    expectPut({ connectionId: null, enabled: false }, summariesState({ enabled: false }));
    fixture.detectChanges();
    expect(toast.show).toHaveBeenCalledWith(
      expect.objectContaining({ message: 'Summary settings saved' }),
    );
  });

  it('turning summaries off tells the app they are no longer available', () => {
    const fixture = mount(summariesState({ connectionId: 7 }));
    const availability = TestBed.inject(SummaryAvailabilityService);
    expect(availability.summaries()).toEqual({ available: true, model: 'qwen3-14b' });

    byTestId(fixture, 'summaries-enabled').querySelector('input')!.click();
    expectPut(
      { connectionId: 7, enabled: false },
      summariesState({ connectionId: 7, enabled: false, availability: NO_SUMMARY_AVAILABILITY }),
    );
    fixture.detectChanges();

    expect(availability.summaries()).toEqual({ available: false, model: null });
  });

  it('takes the availability the server answers', () => {
    mount(
      summariesState({ connection: null, candidates: [], availability: NO_SUMMARY_AVAILABILITY }),
    );

    expect(TestBed.inject(SummaryAvailabilityService).summaries().available).toBe(false);
  });

  it('reloads and republishes availability when the connections change', () => {
    const fixture = mount(
      summariesState({ connection: null, candidates: [], availability: NO_SUMMARY_AVAILABILITY }),
    );
    const availability = TestBed.inject(SummaryAvailabilityService);
    expect(availability.summaries().available).toBe(false);

    fixture.componentRef.setInput('connections', [{ id: 1 }]);
    fixture.detectChanges();
    http.expectOne(ENDPOINT).flush(summariesState());
    fixture.detectChanges();

    expect(availability.summaries()).toEqual({ available: true, model: 'qwen3-14b' });
  });

  it('hides the connection select while summaries are off', () => {
    const fixture = mount(summariesState({ enabled: false }));

    expect(byTestId(fixture, 'summaries-enabled')).not.toBeNull();
    expect(byTestId(fixture, 'summaries-connection')).toBeNull();
  });

  it('offers the model in use first, on a row named Model', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    const select = byTestId(fixture, 'summaries-connection').querySelector('select')!;

    expect(select.options[0].textContent?.trim()).toBe('The model in use');
    expect(element.textContent).toContain('The LLM that writes summaries.');
    expect(
      byTestId(fixture, 'summaries-connection').closest('app-settings-row')!.textContent,
    ).toContain('Model');
  });

  it('choosing a connection saves its id', () => {
    const fixture = mount();
    const select = byTestId(fixture, 'summaries-connection').querySelector('select')!;

    select.value = '7';
    select.dispatchEvent(new Event('change'));

    expectPut({ connectionId: 7, enabled: true }, summariesState({ connectionId: 7 }));
  });

  it('disables the connection select while a save is in flight', () => {
    const fixture = mount();
    const select = byTestId(fixture, 'summaries-connection').querySelector('select')!;

    select.value = '7';
    select.dispatchEvent(new Event('change'));
    fixture.detectChanges();

    expect(select.disabled).toBe(true);
    expectPut({ connectionId: 7, enabled: true }, summariesState({ connectionId: 7 }));
    fixture.detectChanges();
    expect(select.disabled).toBe(false);
  });

  it('choosing the active connection saves null', () => {
    const fixture = mount(summariesState({ connectionId: 7 }));
    const select = byTestId(fixture, 'summaries-connection').querySelector('select')!;

    select.value = '';
    select.dispatchEvent(new Event('change'));

    expectPut({ connectionId: null, enabled: true }, summariesState());
  });

  it('a stored pick that is no candidate shows as unusable and disabled', () => {
    const fixture = mount(summariesState({ connectionId: 99 }));

    const option = byTestId(fixture, 'summaries-connection').querySelector(
      '[data-testid="connection-unusable"]',
    ) as HTMLOptionElement;
    expect(option.disabled).toBe(true);
    expect(option.textContent).toContain('A model that can no longer write text');
  });

  it('offers no unusable option for a stored pick that is a candidate', () => {
    const fixture = mount(summariesState({ connectionId: 7 }));

    expect(
      byTestId(fixture, 'summaries-connection').querySelector(
        '[data-testid="connection-unusable"]',
      ),
    ).toBeNull();
  });

  it('shows a rejected pick as the server explains it', () => {
    const fixture = mount();
    const select = byTestId(fixture, 'summaries-connection').querySelector('select')!;
    select.value = '7';
    select.dispatchEvent(new Event('change'));

    http
      .expectOne((each) => each.method === 'PUT')
      .flush(
        { type: 'about:blank', title: 'Rejected', detail: 'That connection cannot write text.' },
        {
          status: 422,
          statusText: 'Unprocessable',
          headers: { 'Content-Type': 'application/problem+json' },
        },
      );
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).textContent).toContain(
      'That connection cannot write text.',
    );
  });

  it('shows the failure when the settings cannot be loaded', () => {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        { provide: ToastService, useValue: toast },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(SummariesSectionComponent);
    fixture.detectChanges();
    http.expectOne(ENDPOINT).flush(
      { type: 'about:blank', title: 'Unavailable', detail: 'The settings could not be loaded.' },
      {
        status: 503,
        statusText: 'Unavailable',
        headers: { 'Content-Type': 'application/problem+json' },
      },
    );
    fixture.detectChanges();

    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelectorAll('app-error-banner').length).toBe(1);
    expect(element.textContent).toContain('The settings could not be loaded.');
  });
});
