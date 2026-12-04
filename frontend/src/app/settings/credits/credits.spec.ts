import { CREDIT_GROUPS } from './credits';

describe('CREDIT_GROUPS', () => {
  const credits = CREDIT_GROUPS.flatMap((group) => group.credits);

  it('lists 15 credits in four groups', () => {
    expect(CREDIT_GROUPS.length).toBe(4);
    expect(credits.length).toBe(15);
  });

  it('links every credit over https', () => {
    for (const credit of credits) {
      expect(credit.url).toMatch(/^https:\/\//);
    }
  });

  it('names every credit once', () => {
    const names = credits.map((credit) => credit.name);
    expect(new Set(names).size).toBe(names.length);
  });
});
