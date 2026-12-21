import { join } from 'node:path';
import { compileScssFile } from './sass-testing';

const COARSE_POINTER_ROOT =
  /@media \(pointer: coarse\) and \(forced-colors: none\) \{\s*:root \{([^}]*)\}/;

describe('focus rings on a coarse pointer (#1723)', () => {
  const declarations =
    COARSE_POINTER_ROOT.exec(compileScssFile(join(__dirname, 'tokens.scss')))?.[1] ?? '';

  it.each(['--focus-ring', '--on-photo-focus-ring'])('draws no %s', (token) => {
    expect(declarations).toContain(` ${token}: none;`);
  });
});
