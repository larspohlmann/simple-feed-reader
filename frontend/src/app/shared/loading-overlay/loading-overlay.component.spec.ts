import { join } from 'node:path';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { compileScssFile, declarationsMatching } from '../../theme/sass-testing';
import { LoadingOverlayComponent } from './loading-overlay.component';

const APP = join(__dirname, '..', '..');
const declarationsFor = (file: string, selector: string) =>
  declarationsMatching(compileScssFile(join(APP, file), [join(APP, 'theme')]), selector);

describe('LoadingOverlayComponent', () => {
  function mount(): ComponentFixture<LoadingOverlayComponent> {
    const fixture = TestBed.createComponent(LoadingOverlayComponent);
    fixture.detectChanges();
    return fixture;
  }

  it('is decorative and hidden until shown', () => {
    const fixture = mount();
    const host = fixture.nativeElement as HTMLElement;
    expect(host.getAttribute('aria-hidden')).toBe('true');
    expect(host.classList).not.toContain('shown');
  });

  it('carries the shown class only while shown', () => {
    const fixture = mount();
    fixture.componentRef.setInput('shown', true);
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).classList).toContain('shown');

    fixture.componentRef.setInput('shown', false);
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).classList).not.toContain('shown');
  });

  it('renders the caption only when a label is given', () => {
    const fixture = mount();
    expect((fixture.nativeElement as HTMLElement).querySelector('.label')).toBeNull();

    fixture.componentRef.setInput('label', 'Loading…');
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).querySelector('.label')!.textContent).toContain(
      'Loading…',
    );
  });

  it('sizes the spinner from the input', () => {
    const fixture = mount();
    fixture.componentRef.setInput('spinnerSize', 42);
    fixture.detectChanges();
    const svg = (fixture.nativeElement as HTMLElement).querySelector('app-spinner svg')!;
    expect(svg.getAttribute('width')).toBe('42');
  });

  it('takes the clicks of what it covers only while blocking and shown', () => {
    const fixture = mount();
    expect((fixture.nativeElement as HTMLElement).classList).not.toContain('blocking');

    fixture.componentRef.setInput('blocking', true);
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).classList).toContain('blocking');
    expect(
      declarationsFor(
        'shared/loading-overlay/loading-overlay.component.scss',
        ':host(.blocking.shown)',
      ),
    ).toEqual([{ 'pointer-events': 'auto' }]);
  });

  describe('the card centres in the visible stretch below the header (#2963)', () => {
    it('holds the card on a stage inside the host', () => {
      const host = mount().nativeElement as HTMLElement;
      expect(host.querySelector(':scope > .stage > .card')).not.toBeNull();
    });

    it('sticks the stage below the header and sizes it to the screen, not the host', () => {
      expect(
        declarationsFor('shared/loading-overlay/loading-overlay.component.scss', '.stage'),
      ).toContainEqual(
        expect.objectContaining({
          position: 'sticky',
          top: 'var(--loading-overlay-top, 0)',
          height:
            'min(100%, 100dvh - var(--loading-overlay-top, 0rem) - ' +
            'var(--loading-overlay-bottom, 0rem))',
          'justify-content': 'center',
        }),
      );
    });

    it.each([
      'reader/list/entry-list/entry-list.component.scss',
      'reader/notifications/notification-list/notification-list.component.scss',
    ])("starts %s's overlay at the header's current edge, collapsed and retracted too", (file) => {
      expect(declarationsFor(file, 'app-loading-overlay')).toContainEqual({
        '--loading-overlay-inset':
          'calc(var(--app-bar-h, var(--bar-h)) + var(--list-bar-current-h) + ' +
          'var(--app-bar-shift, 0rem)) 0 0',
      });
    });

    it('keeps an article page clear of its chrome, as the page scrolls under the overlay', () => {
      expect(
        declarationsFor(
          'reader/article/article-page/article-page.component.scss',
          'app-loading-overlay',
        ),
      ).toContainEqual({
        '--loading-overlay-top': 'var(--reader-top)',
        '--loading-overlay-bottom': 'var(--audio-bar-h, 0rem)',
      });
    });
  });
});
