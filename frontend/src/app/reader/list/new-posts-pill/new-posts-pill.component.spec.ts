import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { NewPosts } from '../../state/new-posts';
import { NewPostsPillComponent } from './new-posts-pill.component';

describe('NewPostsPillComponent', () => {
  let fixture: ComponentFixture<NewPostsPillComponent>;
  let shown: number;
  let dismissed: number;

  function mount(newPosts: NewPosts): void {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    fixture = TestBed.createComponent(NewPostsPillComponent);
    fixture.componentRef.setInput('newPosts', newPosts);
    shown = 0;
    dismissed = 0;
    fixture.componentInstance.show.subscribe(() => shown++);
    fixture.componentInstance.dismiss.subscribe(() => dismissed++);
    fixture.detectChanges();
  }

  function findButton(name: string): HTMLButtonElement {
    const buttons = [...(fixture.nativeElement as HTMLElement).querySelectorAll('button')];
    const button = buttons.find(
      (candidate) =>
        (candidate.getAttribute('aria-label') ??
          candidate.querySelector('.label')?.textContent?.trim()) === name,
    );
    if (!button) throw new Error(`No button named ${name}`);
    return button;
  }

  it('names several posts', () => {
    mount({ count: 12, more: false });
    expect(findButton('12 new posts')).toBeTruthy();
  });

  it('names one post', () => {
    mount({ count: 1, more: false });
    expect(findButton('1 new post')).toBeTruthy();
  });

  it('says more for a full page', () => {
    mount({ count: 100, more: true });
    expect(findButton('100+ new posts')).toBeTruthy();
  });

  it('asks for the posts', () => {
    mount({ count: 12, more: false });
    findButton('12 new posts').click();
    expect([shown, dismissed]).toEqual([1, 0]);
  });

  it('closes', () => {
    mount({ count: 12, more: false });
    findButton('Dismiss').click();
    expect([shown, dismissed]).toEqual([0, 1]);
  });

  it('is a polite status', () => {
    mount({ count: 12, more: false });
    const box = (fixture.nativeElement as HTMLElement).querySelector('[role="status"]');
    expect(box?.getAttribute('aria-live')).toBe('polite');
    expect(box?.querySelectorAll('button')).toHaveLength(2);
  });
});
