import { ErrorHandler, Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';

import { buildBookmarkletCode } from './bookmarklet-code';
import { BookmarkletHrefDirective } from './bookmarklet-href.directive';

@Component({
  imports: [BookmarkletHrefDirective],
  template: `<a [appBookmarkletHref]="code()">x</a>`,
})
class HostComponent {
  readonly code = signal(buildBookmarkletCode('https://example.org/?open='));
}

describe('BookmarkletHrefDirective', () => {
  const handleError = jest.fn();

  function render() {
    TestBed.configureTestingModule({
      providers: [{ provide: ErrorHandler, useValue: { handleError } }],
    });
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    const anchor: HTMLAnchorElement = fixture.nativeElement.querySelector('a');
    return { fixture, anchor };
  }

  beforeEach(() => handleError.mockReset());

  it('writes the code as the href, unsanitised', () => {
    const { fixture, anchor } = render();

    expect(anchor.getAttribute('href')).toBe(fixture.componentInstance.code());
    expect(anchor.getAttribute('href')).not.toMatch(/^unsafe:/);
  });

  it('follows a changed code', () => {
    const { fixture, anchor } = render();
    const next = buildBookmarkletCode('https://example.org/other?open=');

    fixture.componentInstance.code.set(next);
    fixture.detectChanges();

    expect(anchor.getAttribute('href')).toBe(next);
  });

  it('refuses any other javascript: value', () => {
    const { fixture, anchor } = render();
    handleError.mockReset();
    const before = anchor.getAttribute('href');

    fixture.componentInstance.code.set('javascript:alert(1)');
    try {
      fixture.detectChanges();
    } catch (error) {
      handleError(error);
    }

    expect(handleError).toHaveBeenCalledWith(
      expect.objectContaining({ message: 'Not a bookmarklet' }),
    );
    expect(anchor.getAttribute('href')).toBe(before);
  });
});
