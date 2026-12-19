import { Dialog } from '@angular/cdk/dialog';
import { Location } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { Subject } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AuthService, CurrentUser } from '../../core/auth/auth.service';
import { ToastService } from '../../shared/toast/toast.service';
import { ShareChoiceDialogComponent } from '../share-target/share-choice-dialog.component';
import { ShareChoice, ShareRequest } from './share-request.service';

@Component({ template: '', providers: [ShareRequest] })
class ReaderStubComponent {
  readonly request = inject(ShareRequest);
}

const PAGE_URL = 'https://a.example/p';
const SHARED_TEXT = `/?tag=3&share_text=${encodeURIComponent(`Look ${PAGE_URL}`)}`;

describe('ShareRequest', () => {
  let open: jest.Mock;
  let closed: Subject<ShareChoice | undefined>;
  let show: jest.Mock;
  let navigate: jest.SpyInstance;
  let harness: RouterTestingHarness;
  let user: ReturnType<typeof signal<CurrentUser | null>>;

  const settle = async (): Promise<void> => {
    await harness.fixture.whenStable();
    harness.detectChanges();
    await harness.fixture.whenStable();
  };

  const visit = async (url: string): Promise<void> => {
    await harness.navigateByUrl(url, ReaderStubComponent);
    await settle();
  };

  const path = (): string => TestBed.inject(Location).path();
  const query = () => TestBed.inject(Router).parseUrl(path()).queryParams;

  beforeEach(async () => {
    closed = new Subject<ShareChoice | undefined>();
    open = jest.fn(() => ({ closed }));
    show = jest.fn();
    user = signal<CurrentUser | null>({ id: 1 } as CurrentUser);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideRouter([{ path: '', component: ReaderStubComponent }]),
        { provide: Dialog, useValue: { open } },
        { provide: ToastService, useValue: { show } },
        { provide: AuthService, useValue: { user } },
      ],
    });
    TestBed.inject(Router).initialNavigation();
    navigate = jest.spyOn(TestBed.inject(Router), 'navigate');
    harness = await RouterTestingHarness.create();
  });

  it('asks what to do with the shared address and drops the share from the history', async () => {
    await visit(SHARED_TEXT);

    expect(open).toHaveBeenCalledTimes(1);
    expect(open).toHaveBeenCalledWith(
      ShareChoiceDialogComponent,
      expect.objectContaining({ panelClass: 'app-dialog', data: { url: PAGE_URL } }),
    );
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({
        queryParams: { share_title: null, share_text: null, share_url: null },
        queryParamsHandling: 'merge',
        replaceUrl: true,
      }),
    );
    expect(path()).toBe('?tag=3');
  });

  it.each<ShareChoice>(['open', 'subscribe'])('hands the address to ?%s=', async (choice) => {
    await visit(SHARED_TEXT);

    closed.next(choice);
    await settle();

    expect(navigate).toHaveBeenLastCalledWith(
      [],
      expect.objectContaining({
        queryParams: { [choice]: PAGE_URL },
        queryParamsHandling: 'merge',
        replaceUrl: true,
      }),
    );
    expect(query()).toEqual({ tag: '3', [choice]: PAGE_URL });
  });

  it('does nothing more when the dialog closes without a choice', async () => {
    await visit(SHARED_TEXT);
    navigate.mockClear();

    closed.next(undefined);
    await settle();

    expect(navigate).not.toHaveBeenCalled();
    expect(path()).toBe('?tag=3');
  });

  it('reports a share without a web address and drops it', async () => {
    await visit('/?share_title=hello');

    expect(open).not.toHaveBeenCalled();
    expect(show).toHaveBeenCalledWith({ message: 'No web address was sent.' });
    expect(path()).toBe('');
  });

  it('does nothing without a share', async () => {
    await visit('/?tag=3');

    expect(open).not.toHaveBeenCalled();
    expect(show).not.toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();
  });

  it('keeps the share for the sign-in return until the session is proven', async () => {
    user.set(null);
    await visit(SHARED_TEXT);

    expect(open).not.toHaveBeenCalled();
    expect(query()).toEqual({ tag: '3', share_text: `Look ${PAGE_URL}` });

    user.set({ id: 1 } as CurrentUser);
    await settle();

    expect(open).toHaveBeenCalledWith(
      ShareChoiceDialogComponent,
      expect.objectContaining({ data: { url: PAGE_URL } }),
    );
    expect(path()).toBe('?tag=3');
  });

  it('opens the dialog once while the share is still in the address', async () => {
    navigate.mockResolvedValue(true);
    await visit(SHARED_TEXT);

    user.set({ id: 1 } as CurrentUser);
    await settle();

    expect(open).toHaveBeenCalledTimes(1);
  });

  it('opens the dialog once when an unrelated parameter joins the share', async () => {
    navigate.mockResolvedValue(true);
    await visit(SHARED_TEXT);

    await visit(`${SHARED_TEXT}&sort=new`);

    expect(open).toHaveBeenCalledTimes(1);
  });

  describe('pending', () => {
    it('is pending while the share is in the address and while its dialog is open', async () => {
      user.set(null);
      const reader = await harness.navigateByUrl(SHARED_TEXT, ReaderStubComponent);
      await settle();
      expect(reader.request.pending()).toBe(true);

      user.set({ id: 1 } as CurrentUser);
      await settle();
      expect(open).toHaveBeenCalledTimes(1);
      expect(reader.request.pending()).toBe(true);

      closed.next(undefined);
      await settle();
      expect(reader.request.pending()).toBe(false);
    });

    it('is no longer pending once a choice hands over to the address', async () => {
      const reader = await harness.navigateByUrl(SHARED_TEXT, ReaderStubComponent);
      await settle();
      expect(reader.request.pending()).toBe(true);

      closed.next('open');
      await settle();

      expect(reader.request.pending()).toBe(false);
    });

    it('is not pending after a share without an address', async () => {
      const reader = await harness.navigateByUrl(
        '/?share_text=no%20address%20here',
        ReaderStubComponent,
      );
      await settle();

      expect(reader.request.pending()).toBe(false);
    });

    it('drops a share still waiting for the account from the address, and is no longer pending', async () => {
      user.set(null);
      const reader = await harness.navigateByUrl(SHARED_TEXT, ReaderStubComponent);
      await settle();

      reader.request.dropShare();
      await settle();

      expect(query()).toEqual({ tag: '3' });
      expect(reader.request.pending()).toBe(false);
      expect(open).not.toHaveBeenCalled();
    });

    it('is not pending while nothing is shared', async () => {
      const reader = await harness.navigateByUrl('/', ReaderStubComponent);
      await settle();

      expect(reader.request.pending()).toBe(false);
    });
  });
});
