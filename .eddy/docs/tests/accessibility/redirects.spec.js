import { expect, test } from '@playwright/test';
import { builtPages, redirectPages } from './helpers';

const REDIRECTS = [
  { url: '/continuous-integration/code-scanning/', target: '/continuous-integration/audit' },
];

test('the build holds exactly the expected redirect pages', () => {
  expect(redirectPages()).toEqual(REDIRECTS);
});

for (const { url, target } of REDIRECTS) {
  // Links to the old page have no trailing slash.
  const link = url.replace(/\/$/, '');

  test(`${link} redirects to ${target}`, async ({ page }) => {
    expect(builtPages()).toContain(target);

    await page.goto(link);

    await expect(page).toHaveURL(target);
    await expect(page.locator('html')).toHaveAttribute('data-has-hydrated', 'true');
  });
}
