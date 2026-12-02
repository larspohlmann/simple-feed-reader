import { join } from 'node:path';
import { compileScssFile, rulesBySelector } from '../../theme/sass-testing';

const rules = rulesBySelector(compileScssFile(join(__dirname, '../../../styles/_lightbox.scss')));

describe('lightbox arrows', () => {
  it('show on a touch screen, which PhotoSwipe hides them on', () => {
    expect(rules['.app-lightbox.pswp--touch .pswp__button--arrow']).toMatchObject({
      visibility: 'visible',
    });
  });

  it('still leave the first, the last and a single picture', () => {
    expect(
      rules[
        '.app-lightbox .pswp__button--arrow:disabled, .app-lightbox.pswp--one-slide .pswp__button--arrow'
      ],
    ).toMatchObject({ display: 'none' });
  });
});
