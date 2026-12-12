import { join } from 'node:path';
import { compileScssFile, rulesBySelector } from '../../../theme/sass-testing';

const CONTENTS_HOSTS = ['sidebar-views', 'sidebar-collection', 'sidebar-social-section'];

describe.each(CONTENTS_HOSTS)('%s offline (#2887)', (component) => {
  it('dims its children when inert, as its display: contents host has no box', () => {
    const rules = rulesBySelector(compileScssFile(join(__dirname, `${component}.component.scss`)));

    expect(rules[':host']['display']).toBe('contents');
    expect(rules[':host([inert]) > *']['opacity']).toBe('0.35');
  });
});
