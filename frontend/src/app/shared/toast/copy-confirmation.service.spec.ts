import { Clipboard } from '@angular/cdk/clipboard';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { CopyConfirmation } from './copy-confirmation.service';
import { CONFIRMATION_DURATION_MS, ToastService } from './toast.service';

const MESSAGES = {
  copied: 'settings.sendToReader.copied',
  failed: 'settings.sendToReader.copyFailed',
} as const;

describe('CopyConfirmation', () => {
  let copy: jest.Mock;
  let show: jest.Mock;

  beforeEach(() => {
    copy = jest.fn(() => true);
    show = jest.fn();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: Clipboard, useValue: { copy } },
        { provide: ToastService, useValue: { show } },
      ],
    });
  });

  it('copies the text and confirms it briefly', () => {
    TestBed.inject(CopyConfirmation).copy('https://reader.example/?open=', MESSAGES);

    expect(copy).toHaveBeenCalledWith('https://reader.example/?open=');
    expect(show).toHaveBeenCalledWith({
      message: 'Address copied',
      durationMs: CONFIRMATION_DURATION_MS,
    });
  });

  it('says so when the clipboard refuses the text', () => {
    copy.mockReturnValue(false);

    TestBed.inject(CopyConfirmation).copy('https://reader.example/?open=', MESSAGES);

    expect(show).toHaveBeenCalledWith({
      message: "Couldn't copy the address",
      durationMs: CONFIRMATION_DURATION_MS,
    });
  });
});
