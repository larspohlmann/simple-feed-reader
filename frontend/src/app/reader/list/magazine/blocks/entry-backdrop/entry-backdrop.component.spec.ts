import { join } from 'node:path';
import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../../../../testing/transloco-testing';
import { EntryBackdropComponent } from './entry-backdrop.component';
import { backdropSizes } from '../../../rendition-sizes';
import { EntryDto, ImageRenditionDto } from '../../../../models';
import { EntryActionHandler } from '../../../../entry/entry-actions/entry-action-handler';
import { ImageProxyService } from '../../../../../shared/proxied-image/image-proxy.service';
import { FitTitleDirective } from '../../../../../shared/fit-title/fit-title.directive';
import { neverRecoveringImageProxy } from '../../../../../../testing/image-proxy-testing';
import { anEntry } from '../../../../../../testing/entry-testing';
import { provideAccountIdentity } from '../../../../../../testing/account-identity-testing';
import { provideEntryActionsContext } from '../../../../../../testing/entry-actions-testing';
import { compileScssFile, declarationsMatching } from '../../../../../theme/sass-testing';
import { provideSocialAccounts } from '../../../../../../testing/social-accounts-testing';

const entryActions = {
  favorite: jest.fn(),
  keep: jest.fn(),
  toggleRead: jest.fn(),
  open: jest.fn(),
};

let imageProxy: ReturnType<typeof neverRecoveringImageProxy>;

beforeEach(() => {
  Object.values(entryActions).forEach((spy) => spy.mockReset());
  imageProxy = neverRecoveringImageProxy();
});

const entry = (over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    title: 'A medium headline',
    summary: 'A meaningful summary.',
    excerpt: 'A meaningful summary.',
    imageUrl: 'https://i/a.jpg',
    imageWidth: 700,
    imageHeight: 400,
    ...over,
  });

function mount(testEntry: EntryDto) {
  TestBed.configureTestingModule({
    imports: [EntryBackdropComponent, provideTranslocoTesting()],
    providers: [
      provideSocialAccounts(),
      provideAccountIdentity(),
      ...provideEntryActionsContext(),
      { provide: EntryActionHandler, useValue: entryActions },
      { provide: ImageProxyService, useValue: imageProxy },
      provideRouter([]),
    ],
  });
  const fixture = TestBed.createComponent(EntryBackdropComponent);
  fixture.componentRef.setInput('entry', testEntry);
  fixture.detectChanges();
  return fixture;
}

const compiledScss = compileScssFile(join(__dirname, 'entry-backdrop.component.scss'));

const renditions: ImageRenditionDto[] = [
  { url: 'https://i/a-424.jpg', width: 424 },
  { url: 'https://i/a-848.jpg', width: 848 },
];

describe('EntryBackdropComponent', () => {
  it('renders the image and the headline, but no summary', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('img.img')).not.toBeNull();
    expect(element.querySelector('h3.title')!.textContent).toContain('A medium headline');
    expect(element.textContent).not.toContain('A meaningful summary.');
  });

  it('fits its headline in two smaller sizes (#3287)', () => {
    const title = mount(entry()).debugElement.query(By.css('.title'));
    const fitTitle = title.injector.get(FitTitleDirective);
    expect(fitTitle.appFitTitle()).toBe(2);
    expect(fitTitle.appFitTitleText()).toBe('A medium headline');
  });

  it('shrinks to its text when the image fails, until it shows another entry', () => {
    const fixture = mount(entry());
    const element = fixture.nativeElement as HTMLElement;
    const card = element.querySelector('.backdrop')!;
    expect(card.classList).not.toContain('imageless');

    element.querySelector('img.img')!.dispatchEvent(new Event('error'));
    fixture.detectChanges();
    expect(element.querySelector('img.img')).toBeNull();
    expect(element.textContent).toContain('A medium headline');
    expect(card.classList).toContain('imageless');
    expect(imageProxy.attempts).toEqual([]);

    fixture.componentRef.setInput('entry', entry({ id: 2, imageUrl: 'https://i/b.jpg' }));
    fixture.detectChanges();
    expect(element.querySelector('img.img')).not.toBeNull();
    expect(card.classList).not.toContain('imageless');
  });

  it('falls back to the plain file when a rendition fails', () => {
    const fixture = mount(entry({ imageRenditions: renditions }));
    const element = fixture.nativeElement as HTMLElement;
    const image = element.querySelector<HTMLImageElement>('img.img')!;
    expect(image.hasAttribute('srcset')).toBe(true);

    image.dispatchEvent(new Event('error'));
    fixture.detectChanges();
    expect(element.querySelector('img.img')).toBe(image);
    expect(image.hasAttribute('srcset')).toBe(false);
    expect(image.getAttribute('src')).toBe('https://i/a.jpg');
  });

  it.each([
    ['its declared shape', { imageWidth: 800, imageHeight: 400 }, 2],
    ['3:2 when the shape is unknown', { imageWidth: null, imageHeight: null }, 1.5],
  ])('sizes the renditions by %s', (_shape, dimensions, ratio) => {
    const element = mount(entry({ imageRenditions: renditions, ...dimensions }))
      .nativeElement as HTMLElement;
    expect(element.querySelector('img.img')!.getAttribute('sizes')).toBe(backdropSizes(ratio));
  });

  it('opens the entry on click', () => {
    const testEntry = entry();
    const element = mount(testEntry).nativeElement as HTMLElement;
    element.querySelector('article')!.click();
    expect(entryActions.open).toHaveBeenCalledWith(testEntry);
  });

  it('carries its actions on its meta row, and they do not open the entry', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    const buttons = element.querySelectorAll<HTMLElement>(
      'app-entry-meta app-entry-actions button',
    );
    expect(buttons).toHaveLength(5);

    buttons[4].click();
    expect(entryActions.toggleRead).toHaveBeenCalled();
    expect(entryActions.open).not.toHaveBeenCalled();
  });

  it('clips without becoming a scroll container, so a long headline grows the card', () => {
    expect(declarationsMatching(compiledScss, '.backdrop')[0]['overflow']).toBe('clip');
  });

  it.each([
    ['--focus-ring', 'var(--on-photo-focus-ring)'],
    ['--accent', 'var(--on-photo-accent)'],
  ])('gives its controls the %s made for a picture', (token, value) => {
    expect(declarationsMatching(compiledScss, '.body')[0][token]).toBe(value);
  });

  it('leaves tag glyphs to the text colour, which already dims with the step', () => {
    expect(declarationsMatching(compiledScss, '.body')[0]['--user-colour-brightness']).toBe('1');
  });

  it('blurs nothing behind the text', () => {
    expect(compiledScss).not.toContain('backdrop-filter');
  });
});
