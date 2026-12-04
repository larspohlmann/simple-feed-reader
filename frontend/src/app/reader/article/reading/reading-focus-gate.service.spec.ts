import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ReadingFocusService } from '../../../core/preferences/reading-focus.service';
import { prefersReducedMotion } from '../../../core/reduced-motion';
import { LayoutService } from '../../layout.service';
import { ReadingFocusGate } from './reading-focus-gate.service';

jest.mock('../../../core/reduced-motion');

describe('ReadingFocusGate', () => {
  const focusEnabled = signal(true);
  const wide = signal(false);

  function gate(): ReadingFocusGate {
    return TestBed.inject(ReadingFocusGate);
  }

  beforeEach(() => {
    focusEnabled.set(true);
    wide.set(false);
    jest.mocked(prefersReducedMotion).mockReturnValue(false);
    TestBed.configureTestingModule({
      providers: [
        { provide: ReadingFocusService, useValue: { enabled: focusEnabled } },
        { provide: LayoutService, useValue: { isWide: wide } },
      ],
    });
  });

  it('is active while reading focus is on, on a narrow screen, without reduced motion', () => {
    expect(gate().active()).toBe(true);
  });

  it('is inactive while reading focus is off', () => {
    focusEnabled.set(false);

    expect(gate().active()).toBe(false);
  });

  it('is inactive on a wide screen', () => {
    wide.set(true);

    expect(gate().active()).toBe(false);
  });

  it('is inactive when the reader prefers reduced motion', () => {
    jest.mocked(prefersReducedMotion).mockReturnValue(true);

    expect(gate().active()).toBe(false);
  });

  it('follows the setting live', () => {
    const subject = gate();

    focusEnabled.set(false);
    expect(subject.active()).toBe(false);

    focusEnabled.set(true);
    expect(subject.active()).toBe(true);
  });
});
