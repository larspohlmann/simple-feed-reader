import { join } from 'node:path';
import { compileScssFile, rulesBySelector } from '../../theme/sass-testing';

const rules = rulesBySelector(compileScssFile(join(__dirname, '../../../styles/_lightbox.scss')));

describe('lightbox arrows', () => {
  it('sit at the middle of the picture, not of the viewport', () => {
    expect(rules['.app-lightbox .pswp__button--arrow']).toMatchObject({
      top: 'var(--lightbox-picture-middle, 50%)',
    });
  });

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
