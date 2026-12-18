import { Location } from '@angular/common';
import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { injectReplaceQueryParameters } from './inject-replace-query-parameters';

@Component({ template: '' })
class PageStubComponent {
  readonly replaceQueryParameters = injectReplaceQueryParameters();
}

describe('injectReplaceQueryParameters', () => {
  let harness: RouterTestingHarness;

  beforeEach(async () => {
    TestBed.configureTestingModule({
      providers: [provideRouter([{ path: 'page', component: PageStubComponent }])],
    });
    harness = await RouterTestingHarness.create();
  });

  it('merges the parameters into the current address and replaces its history entry', async () => {
    await harness.navigateByUrl('/');
    const page = await harness.navigateByUrl('/page?tag=3&open=x', PageStubComponent);
    const navigate = jest.spyOn(TestBed.inject(Router), 'navigate');

    page.replaceQueryParameters({ open: null, entry: '5' });
    await harness.fixture.whenStable();

    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParamsHandling: 'merge', replaceUrl: true }),
    );
    expect(TestBed.inject(Location).path()).toBe('/page?tag=3&entry=5');
  });
});
