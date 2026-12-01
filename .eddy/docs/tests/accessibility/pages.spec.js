import { expect, test } from '@playwright/test';
import { builtPages, COLOR_MODES, open, scan } from './helpers';

// With reduced motion, the home page shows every block at once and runs no
// entrance animation, so the scan checks each page in its final state.
test.use({ reducedMotion: 'reduce' });

for (const colorMode of COLOR_MODES) {
  test.describe(`${colorMode} mode`, () => {
    for (const url of builtPages()) {
      test(url, async ({ page }) => {
        await open(page, url, colorMode);

        expect(await scan(page)).toEqual([]);
      });
    }
  });
}
