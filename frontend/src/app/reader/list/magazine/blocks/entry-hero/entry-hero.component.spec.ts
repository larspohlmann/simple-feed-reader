import { join } from 'node:path';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { OverlayContainer } from '@angular/cdk/overlay';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../../../../testing/transloco-testing';
import { EntryHeroComponent } from './entry-hero.component';
import { EntryDto, ImageRenditionDto } from '../../../../models';
import { ListItem, leadOf, storyOf } from '../../../../state/list-item';
import { EntryActionHandler } from '../../../../entry/entry-actions/entry-action-handler';
import { ImageProxyService } from '../../../../../shared/proxied-image/image-proxy.service';
import { neverRecoveringImageProxy } from '../../../../../../testing/image-proxy-testing';
import { anEntry, aStory, aStoryArticle } from '../../../../../../testing/entry-testing';
import { provideAccountIdentity } from '../../../../../../testing/account-identity-testing';
import { provideEntryActionsContext } from '../../../../../../testing/entry-actions-testing';
import { fittedTextOf } from '../../../../../../testing/fit-title-testing';
import { provideStoryContext } from '../../../../../../testing/story-context-testing';
import { provideSocialAccounts } from '../../../../../../testing/social-accounts-testing';
import { compileScssFile, declarationsMatching } from '../../../../../theme/sass-testing';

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
    title: 'Big headline',
    summary: 'A meaningful summary.',
    excerpt: 'A meaningful summary.',
    imageUrl: 'https://x/a.jpg',
    source: 'Src',
    ...over,
  });

function mount(item: ListItem) {
  TestBed.configureTestingModule({
    imports: [EntryHeroComponent, provideTranslocoTesting()],
    providers: [
      provideStoryContext(storyOf(item)).provider,
      provideSocialAccounts(),
      provideAccountIdentity(),
      ...provideEntryActionsContext(),
      { provide: EntryActionHandler, useValue: entryActions },
      { provide: ImageProxyService, useValue: imageProxy },
      provideRouter([]),
    ],
  });
  const fixture = TestBed.createComponent(EntryHeroComponent);
  fixture.componentRef.setInput('entry', leadOf(item));
  fixture.detectChanges();
  return fixture;
}

function loadAt(fixture: ComponentFixture<EntryHeroComponent>, naturalWidth: number): void {
  const img = fixture.nativeElement.querySelector('img.img') as HTMLImageElement;
  Object.defineProperty(img, 'naturalWidth', { configurable: true, value: naturalWidth });
  img.dispatchEvent(new Event('load'));
  fixture.detectChanges();
}

function failToLoad(fixture: ComponentFixture<EntryHeroComponent>): void {
  (fixture.nativeElement.querySelector('img.img') as HTMLImageElement).dispatchEvent(
    new Event('error'),
  );
  fixture.detectChanges();
}

const thumbnailLadder: ImageRenditionDto[] = [
  { url: 'https://x/a-50x50.jpg', width: 50 },
  { url: 'https://x/a-150x150.jpg', width: 150 },
];

const wideLadder: ImageRenditionDto[] = [
  { url: 'https://x/a-150.jpg', width: 150 },
  { url: 'https://x/a-1024.jpg', width: 1024 },
];

describe('EntryHeroComponent', () => {
  it('hides an image that fails to load, without a proxy retry', () => {
    const fixture = mount(entry());
    const element = fixture.nativeElement as HTMLElement;
    element.querySelector('img.img')!.dispatchEvent(new Event('error'));
    fixture.detectChanges();
    expect(element.querySelector('img.img')).toBeNull();
    expect(imageProxy.attempts).toEqual([]);
  });

  it('renders the headline, source and image', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.textContent).toContain('Big headline');
    expect(element.textContent).toContain('Src');
    expect(element.querySelector('img.img')).not.toBeNull();
  });

  it('shows a post its own text as the title and renders no dek', () => {
    const element = mount(entry({ titleDerived: true, title: 'Body', excerpt: 'Body and more' }))
      .nativeElement as HTMLElement;
    const title = element.querySelector('.title')!;
    expect(title.textContent).toContain('Body and more');
    expect(title.classList).toContain('post');
    expect(element.querySelector('.dek')).toBeNull();
  });

  it('keeps title and dek for an ordinary entry', () => {
    const element = mount(entry({ excerpt: 'A dek' })).nativeElement as HTMLElement;
    expect(element.querySelector('.title')!.classList).not.toContain('post');
    expect(element.querySelector('.dek')!.textContent).toContain('A dek');
  });

  it('fits its headline in two smaller sizes, and leaves the text of a post at its own (#3287)', () => {
    const css = compileScssFile(join(__dirname, 'entry-hero.component.scss'));
    const stepsOf = (selector: string) =>
      declarationsMatching(css, selector).map((rule) => rule['--title-steps']);

    expect(fittedTextOf(mount(entry()), '.title')).toBe('Big headline');
    expect(stepsOf('.title')).toContain('2');
    expect(stepsOf('.hero .title.post')).toEqual(['0']);
  });

  it('emits open on click', () => {
    const fixture = mount(entry());
    const open = jest.fn();
    entryActions.open.mockImplementation(open);
    (fixture.nativeElement.querySelector('.hero') as HTMLElement).click();
    expect(open).toHaveBeenCalled();
  });

  it('falls back to a text hero when the image errors', () => {
    const fixture = mount(entry());
    fixture.componentInstance.imgError.set(true);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('img.img')).toBeNull();
    expect((fixture.nativeElement as HTMLElement).textContent).toContain('Big headline');
  });

  it('demotes a tiny image (tracking pixel) to a text hero', () => {
    const fixture = mount(entry());
    loadAt(fixture, 100);
    expect(fixture.nativeElement.querySelector('img.img')).toBeNull();
  });

  it('demotes a hero whose widest rendition is tiny, whatever slot width the browser reports', () => {
    const fixture = mount(entry({ imageRenditions: thumbnailLadder }));
    loadAt(fixture, 680);
    expect(fixture.nativeElement.querySelector('img.img')).toBeNull();
  });

  it('keeps a hero whose widest rendition is large, though the browser picked a narrow one', () => {
    const fixture = mount(entry({ imageRenditions: wideLadder }));
    loadAt(fixture, 150);
    expect(fixture.nativeElement.querySelector('img.img')).not.toBeNull();
  });

  it('keeps a hero without renditions whose image loads wide', () => {
    const fixture = mount(entry());
    loadAt(fixture, 680);
    expect(fixture.nativeElement.querySelector('img.img')).not.toBeNull();
  });

  it('sets the aspect ratio from the declared dimensions', () => {
    const element = mount(
      entry({ imageUrl: 'https://i/a.jpg', imageWidth: 1232, imageHeight: 1232 }),
    ).nativeElement as HTMLElement;
    const img = element.querySelector('img.img') as HTMLImageElement;
    expect(img.style.aspectRatio).toBe('1232 / 1232');
    expect(img.getAttribute('width')).toBe('1232');
    expect(img.getAttribute('height')).toBe('1232');
  });

  it('falls back to 16 / 9 when the feed declared no dimensions', () => {
    const element = mount(entry({ imageUrl: 'https://i/a.jpg' })).nativeElement as HTMLElement;
    const img = element.querySelector('img.img') as HTMLImageElement;
    expect(img.style.aspectRatio).toBe('16 / 9');
    expect(img.getAttribute('width')).toBeNull();
  });

  it('carries the actions on the meta row, not on a row of its own', () => {
    const element = mount(entry()).nativeElement as HTMLElement;
    expect(element.querySelector('.actions')).toBeNull();
    expect(element.querySelectorAll('app-entry-meta app-entry-actions button').length).toBe(5);
  });

  it('emits favorite, keep and read from the meta row', () => {
    const fixture = mount(entry());
    const favorite = jest.fn();
    const keep = jest.fn();
    const read = jest.fn();
    entryActions.favorite.mockImplementation(favorite);
    entryActions.keep.mockImplementation(keep);
    entryActions.toggleRead.mockImplementation(read);

    const buttons = fixture.nativeElement.querySelectorAll('app-entry-actions button');
    (buttons[2] as HTMLElement).click();
    (buttons[3] as HTMLElement).click();
    (buttons[4] as HTMLElement).click();

    expect(favorite).toHaveBeenCalled();
    expect(keep).toHaveBeenCalled();
    expect(read).toHaveBeenCalled();
  });

  it('exposes its entry id on the host element', () => {
    const fixture = mount(entry({ id: 77 }));
    expect(fixture.nativeElement.getAttribute('data-entry-id')).toBe('77');
  });

  it('bubbles open for a duplicate copy through the footer', () => {
    const dup = entry({ id: 9, source: 'NDR SH' });
    const fixture = mount(entry({ duplicates: [dup] }));
    const opened = jest.fn();
    entryActions.open.mockImplementation(opened);
    (
      fixture.nativeElement.querySelector('app-entry-duplicates .also-entry') as HTMLElement
    ).click();
    fixture.detectChanges();
    const overlay = TestBed.inject(OverlayContainer).getContainerElement();
    (overlay.querySelector('.dup-popover app-entry-row .row') as HTMLElement).click();
    expect(opened).toHaveBeenCalledWith(dup);
    expect(opened).toHaveBeenCalledTimes(1);
  });

  it("opens a story's other outlet from its mini card, and not the hero", () => {
    const dup = aStoryArticle(entry({ id: 9, source: 'NDR SH' }));
    const fixture = mount(
      aStory({
        outletCount: 2,
        viewed: false,
        shareCount: 0,
        articles: [aStoryArticle(entry()), dup],
      }),
    );
    const element = fixture.nativeElement as HTMLElement;
    element.querySelector<HTMLButtonElement>('app-more-sources .toggle')!.click();
    fixture.detectChanges();

    element.querySelector<HTMLButtonElement>('app-more-sources .mini .face')!.click();

    expect(entryActions.open).toHaveBeenCalledWith(dup);
    expect(entryActions.open).toHaveBeenCalledTimes(1);
  });

  it('offers its renditions to the browser at the column width', () => {
    const renditions: ImageRenditionDto[] = [
      { url: 'https://x/a-424.jpg', width: 424 },
      { url: 'https://x/a-848.jpg', width: 848 },
    ];
    const element = mount(entry({ imageRenditions: renditions })).nativeElement as HTMLElement;
    const img = element.querySelector('img.img') as HTMLImageElement;
    expect(img.getAttribute('srcset')).toBe('https://x/a-424.jpg 424w, https://x/a-848.jpg 848w');
    expect(img.getAttribute('sizes')).toBe('(max-width: 728px) calc(100vw - 24px), 680px');
  });

  it('retries the plain src when a rendition fails, and hides the image when that fails too', () => {
    const fixture = mount(entry({ imageRenditions: wideLadder }));

    failToLoad(fixture);
    const img = fixture.nativeElement.querySelector('img.img') as HTMLImageElement;
    expect(img).not.toBeNull();
    expect(img.hasAttribute('srcset')).toBe(false);
    expect(img.hasAttribute('sizes')).toBe(false);

    failToLoad(fixture);
    expect(fixture.nativeElement.querySelector('img.img')).toBeNull();
  });

  it('judges the plain src it fell back to by its own width, not the dropped ladder', () => {
    const fixture = mount(entry({ imageRenditions: wideLadder }));
    failToLoad(fixture);

    loadAt(fixture, 100);

    expect(fixture.nativeElement.querySelector('img.img')).toBeNull();
  });

  it('keeps a wide plain src it fell back to, though the dropped ladder was tiny', () => {
    const fixture = mount(entry({ imageRenditions: thumbnailLadder }));
    failToLoad(fixture);

    loadAt(fixture, 680);

    expect(fixture.nativeElement.querySelector('img.img')).not.toBeNull();
  });
});
