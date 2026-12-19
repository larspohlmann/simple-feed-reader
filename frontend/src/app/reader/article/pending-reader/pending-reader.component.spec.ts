import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { installMockResizeObserver } from '../../../../testing/resize-observer-testing';
import { provideArticlePageStubs } from '../../../../testing/article-page-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { NO_EMBED_DETAILS } from '../../../../testing/embed-details-testing';
import { ReaderContentService } from '../content/reader-content.service';
import { ReaderApi } from '../../reader-api';
import { PendingReaderComponent } from './pending-reader.component';

describe('PendingReaderComponent', () => {
  beforeEach(() => {
    installMockResizeObserver();
    TestBed.configureTestingModule({
      imports: [PendingReaderComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(signal(false)),
        provideAccountIdentity(),
        NO_EMBED_DETAILS,
        { provide: ReaderContentService, useValue: { findKeptSummary: () => null } },
        { provide: ReaderApi, useValue: {} },
        ...provideArticlePageStubs(),
      ],
    });
  });

  async function render(
    returnsTo: 'article' | 'list',
  ): Promise<ComponentFixture<PendingReaderComponent>> {
    const fixture = TestBed.createComponent(PendingReaderComponent);
    fixture.componentRef.setInput('returnsTo', returnsTo);
    fixture.detectChanges();
    return fixture;
  }

  it('draws the article placeholder and keeps it', async () => {
    const fixture = await render('list');
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.article-placeholder')).not.toBeNull();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(element.querySelector('.article-placeholder')).not.toBeNull();
    expect(element.querySelector('article')!.getAttribute('aria-busy')).toBe('true');
  });

  it('emits back from the page bar, labelled for where it returns', async () => {
    const fixture = await render('list');
    const back = jest.fn();
    fixture.componentInstance.back.subscribe(back);
    const button = (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>(
      'button.close',
    )!;

    button.click();

    expect(back).toHaveBeenCalled();
    expect(button.getAttribute('aria-label')).toBe('Back to list');
  });
});
