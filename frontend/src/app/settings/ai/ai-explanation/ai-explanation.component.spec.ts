import { TestBed } from '@angular/core/testing';
import { TranslocoService } from '@jsverse/transloco';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { AiExplanationComponent } from './ai-explanation.component';

describe('AiExplanationComponent', () => {
  function render(language = 'en'): HTMLElement {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    TestBed.inject(TranslocoService).setActiveLang(language);
    const fixture = TestBed.createComponent(AiExplanationComponent);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  it('explains what a provider is and that the other pages can pick their own model', () => {
    const paragraphs = Array.from(render().querySelectorAll('p')).map((each) => each.textContent);

    expect(paragraphs[0]).toContain('A provider is a service that runs AI models');
    expect(paragraphs[0]).toContain('Any OpenAI-compatible API works.');
    expect(paragraphs[1]).toContain('AI features use the one model you select here.');
    expect(paragraphs[1]).toContain('can each pick their own model on their settings pages');
  });

  it('walks through a scoring model in four steps', () => {
    const host = render();
    const steps = Array.from(host.querySelectorAll('ol > li')).map((step) => step.textContent);

    expect(host.querySelector('h3')?.textContent?.trim()).toBe('Use a scoring model');
    expect(host.querySelector('h3 + p')?.textContent).toContain('It needs an LLM');
    expect(steps).toHaveLength(4);
    expect(steps[0]).toContain('https://api.typesafe.ai/v1');
    expect(steps[1]).toContain('~typesafe/jev-latest');
    expect(steps[1]).toContain('cohere/rerank-4-fast');
    expect(steps[2]).toContain('Settings → For You');
    expect(steps[3]).toContain('carry a score but no reasons');
  });

  it('names no single scoring model in its German heading', () => {
    expect(render('de').querySelector('h3')?.textContent?.trim()).toBe(
      'Ein Bewertungsmodell verwenden',
    );
  });
});
