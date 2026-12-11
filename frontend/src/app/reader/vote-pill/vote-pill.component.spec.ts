import { ComponentFixture, TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { EMPTY, Subject } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { Lang } from '../../core/i18n/language';
import { LanguageService } from '../../core/i18n/language.service';
import { VotePillComponent } from './vote-pill.component';
import { VoteValue } from './vote';
import { provideConnectivityForTest } from '../../../testing/connectivity-testing';

describe('VotePillComponent', () => {
  let fixture: ComponentFixture<VotePillComponent>;

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [VotePillComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(),
        { provide: LanguageService, useValue: { lang: signal<Lang>('en') } },
      ],
    });
    fixture = TestBed.createComponent(VotePillComponent);
  });

  function render(
    score: number,
    variant?: 'framed' | 'bare',
    myVote: VoteValue | null = null,
  ): HTMLElement {
    fixture.componentRef.setInput('score', score);
    fixture.componentRef.setInput('myVote', myVote);
    if (variant) fixture.componentRef.setInput('variant', variant);
    fixture.detectChanges();
    return fixture.nativeElement;
  }

  it('rendersTheScoreBetweenTwoArrows', () => {
    const host = render(1284);

    expect(host.querySelector('.number')?.textContent?.trim()).toBe('1.3K');
    const icons = Array.from(host.querySelectorAll('.arrow app-icon'));
    expect(icons.map((icon) => icon.textContent?.trim())).toEqual([
      'arrow_upward',
      'arrow_downward',
    ]);
    expect(icons.every((icon) => icon.getAttribute('aria-hidden') === 'true')).toBe(true);
  });

  it.each([
    [0, '0'],
    [-3, '-3'],
  ])('rendersZeroAndNegativeScores %i', (score, text) => {
    expect(render(score).querySelector('.number')?.textContent?.trim()).toBe(text);
  });

  it.each([
    [1, '1 point'],
    [1284, '1284 points'],
  ])('labelsThePillForScreenReaders %i', (score, label) => {
    const pill = render(score).querySelector('[role="img"]');

    expect(pill?.getAttribute('aria-label')).toBe(label);
  });

  it('marksTheBareVariant', () => {
    expect(render(5, 'bare').classList.contains('bare')).toBe(true);
  });

  it('leavesTheFramedVariantUnmarked', () => {
    expect(render(5).classList.contains('bare')).toBe(false);
  });

  describe('with a vote to give', () => {
    const button = (host: HTMLElement, name: string) =>
      host.querySelector(`button[aria-label="${name}"]`) as HTMLButtonElement;

    it('staysAnImageWithoutAVote', () => {
      const host = render(12);

      expect(host.querySelector('[role="img"]')).not.toBeNull();
      expect(host.querySelector('button')).toBeNull();
    });

    it('offersTwoButtonsWithAVote', () => {
      const host = render(12, undefined, 0);

      const group = host.querySelector('[role="group"]');
      expect(group?.getAttribute('aria-label')).toBe('12 points');
      expect(host.querySelector('[role="img"]')).toBeNull();
      expect(button(host, 'Upvote').getAttribute('aria-pressed')).toBe('false');
      expect(button(host, 'Downvote').getAttribute('aria-pressed')).toBe('false');
    });

    it('marksTheActiveArrow', () => {
      const host = render(12, undefined, 1);

      expect(button(host, 'Upvote').getAttribute('aria-pressed')).toBe('true');
      expect(button(host, 'Upvote').classList).toContain('voted');
      expect(button(host, 'Downvote').classList).not.toContain('voted');
    });

    it('marksThePillUpAndFillsTheVotedArrow', () => {
      const host = render(12, undefined, 1);

      expect(host.querySelector('.pill')?.classList).toContain('up');
      expect(button(host, 'Upvote').querySelector('app-icon')?.classList).toContain('filled');
      expect(button(host, 'Downvote').querySelector('app-icon')?.classList).not.toContain('filled');
    });

    it('marksThePillDownOnADownvote', () => {
      const host = render(12, undefined, -1);

      expect(host.querySelector('.pill')?.classList).toContain('down');
      expect(button(host, 'Downvote').querySelector('app-icon')?.classList).toContain('filled');
    });

    it('marksTheDownvote', () => {
      const host = render(12, undefined, -1);

      expect(button(host, 'Downvote').getAttribute('aria-pressed')).toBe('true');
      expect(button(host, 'Downvote').classList).toContain('voted');
    });

    it.each<[VoteValue, string, VoteValue]>([
      [1, 'Upvote', 0],
      [0, 'Upvote', 1],
      [1, 'Downvote', -1],
      [-1, 'Downvote', 0],
    ])('castsTheNextVote from %i pressing %s', (current, name, expected) => {
      const cast: VoteValue[] = [];
      fixture.componentRef.setInput('vote', (to: VoteValue) => {
        cast.push(to);
        return EMPTY;
      });
      const host = render(12, undefined, current);

      button(host, name).click();

      expect(cast).toEqual([expected]);
    });

    it('showsTheDotsOnTheTappedArrowUntilTheVoteSettles', () => {
      const answer = new Subject<void>();
      fixture.componentRef.setInput('vote', () => answer);
      const host = render(12, undefined, 0);

      button(host, 'Upvote').click();
      fixture.detectChanges();

      expect(button(host, 'Upvote').querySelector('app-pending-dots')).not.toBeNull();
      expect(button(host, 'Downvote').textContent).toContain('arrow_downward');
      expect(host.querySelector('[role="group"]')?.getAttribute('aria-busy')).toBe('true');
      answer.complete();
      fixture.detectChanges();
      expect(host.querySelector('app-pending-dots')).toBeNull();
      expect(host.querySelector('[role="group"]')?.getAttribute('aria-busy')).toBeNull();
    });

    it('showsTheDotsOnTheArrowBeingClearedAndDropsThemOnFailure', () => {
      const answer = new Subject<void>();
      fixture.componentRef.setInput('vote', () => answer);
      const host = render(12, undefined, -1);

      button(host, 'Downvote').click();
      fixture.detectChanges();
      expect(button(host, 'Downvote').querySelector('app-pending-dots')).not.toBeNull();

      answer.error(new Error('no'));
      fixture.detectChanges();
      expect(host.querySelector('app-pending-dots')).toBeNull();
    });

    it('castsNothingWhileAVoteIsPending', () => {
      const cast = jest.fn(() => new Subject<void>());
      fixture.componentRef.setInput('vote', cast);
      const host = render(12, undefined, 0);

      button(host, 'Upvote').click();
      fixture.detectChanges();
      button(host, 'Downvote').click();

      expect(cast).toHaveBeenCalledTimes(1);
    });

    it('keepsTheClickFromTheRow', () => {
      const host = render(12, undefined, 0);
      const rowClick = jest.fn();
      document.body.appendChild(host);
      host.addEventListener('click', rowClick);

      button(host, 'Upvote').click();

      expect(rowClick).not.toHaveBeenCalled();
      host.remove();
    });
  });

  describe('busy', () => {
    it('makes the arrows inert and the pill aria-busy without pending dots', () => {
      const vote = jest.fn(() => EMPTY);
      fixture.componentRef.setInput('vote', vote);
      fixture.componentRef.setInput('busy', true);
      const host = render(5, undefined, 1);

      const arrows = Array.from(host.querySelectorAll<HTMLButtonElement>('button.arrow'));
      expect(arrows.every((arrow) => arrow.disabled)).toBe(true);
      expect(host.querySelector('.pill')?.getAttribute('aria-busy')).toBe('true');
      expect(host.querySelector('.pill')?.classList).toContain('busy');
      expect(host.querySelector('app-pending-dots')).toBeNull();
      arrows[0].click();
      expect(vote).not.toHaveBeenCalled();
    });

    it('renders a pill with no score yet', () => {
      fixture.componentRef.setInput('busy', true);
      fixture.componentRef.setInput('score', null);
      fixture.componentRef.setInput('myVote', null);
      fixture.detectChanges();

      const host: HTMLElement = fixture.nativeElement;
      expect(host.querySelector('.pill')).not.toBeNull();
      expect(host.querySelector('.pill')?.getAttribute('aria-busy')).toBe('true');
    });

    it('hides a busy pill with no score from assistive tech, as it has no name yet', () => {
      fixture.componentRef.setInput('busy', true);
      fixture.componentRef.setInput('score', null);
      fixture.detectChanges();
      const pill = (fixture.nativeElement as HTMLElement).querySelector('.pill');
      expect(pill?.getAttribute('aria-hidden')).toBe('true');

      fixture.componentRef.setInput('score', 3);
      fixture.detectChanges();
      expect(pill?.hasAttribute('aria-hidden')).toBe(false);
      expect(pill?.getAttribute('aria-label')).not.toBeNull();
    });
  });
});
