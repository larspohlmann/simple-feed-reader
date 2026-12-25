import { TestBed } from '@angular/core/testing';
import { OrganiseFolders } from './organise-folders.service';

describe('OrganiseFolders (#3257)', () => {
  let folders: OrganiseFolders;

  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [OrganiseFolders] });
    folders = TestBed.inject(OrganiseFolders);
  });

  it('starts with every folder closed', () => {
    expect(folders.isOpen('tags')).toBe(false);
    expect(folders.openTags().size).toBe(0);
  });

  it('opens and closes one folder on its own', () => {
    folders.toggle('tags');
    expect(folders.isOpen('tags')).toBe(true);
    expect(folders.isOpen('feeds')).toBe(false);

    folders.toggle('tags');
    expect(folders.isOpen('tags')).toBe(false);
  });

  it('closes folders and tags together', () => {
    folders.toggle('kept');
    folders.setOpenTags(new Set([1]));
    expect([...folders.openTags()]).toEqual([1]);

    folders.closeAll();

    expect(folders.isOpen('kept')).toBe(false);
    expect(folders.openTags().size).toBe(0);
  });
});
