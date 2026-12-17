import fs from 'node:fs';
import path from 'node:path';
import { expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const BUILD_DIR = path.join(__dirname, '..', '..', 'build');

// WCAG 2.0, 2.1 and 2.2 at levels A and AA.
const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

export const COLOR_MODES = ['light', 'dark'];

const REDIRECT_TARGET = /<meta http-equiv="refresh" content="0; url=([^"]+)">/;

const htmlFiles = () => {
  if (!fs.existsSync(BUILD_DIR)) {
    throw new Error('No build to check: run "npm run build" first.');
  }

  const files = fs.readdirSync(BUILD_DIR, { recursive: true }).map((file) => file.split(path.sep).join('/'));

  return files.filter((file) => file.endsWith('.html') && !file.startsWith('assets/'));
};

const redirectTarget = (file) => fs.readFileSync(path.join(BUILD_DIR, file), 'utf8').match(REDIRECT_TARGET)?.[1];

// Development builds have no sitemap, so the pages come from the build
// directory: 'development/building.html' is served at '/development/building'.
const fileUrl = (file) => `/${file.replace(/(^|\/)index\.html$/, '$1').replace(/\.html$/, '')}`;

// The redirect pages of '@docusaurus/plugin-client-redirects' hold no
// content, so they are left out.
export const builtPages = () => htmlFiles().filter((file) => !redirectTarget(file)).map(fileUrl).sort();

export const redirectPages = () => htmlFiles().filter((file) => redirectTarget(file)).map((file) => ({ url: fileUrl(file), target: redirectTarget(file) })).sort((a, b) => a.url.localeCompare(b.url));

// Opens a page in a color mode and waits until it is fully drawn.
export const open = async (page, url, colorMode) => {
  const separator = url.includes('?') ? '&' : '?';

  await page.goto(`${url}${separator}docusaurus-theme=${colorMode}`);

  await expect(page.locator('html')).toHaveAttribute('data-has-hydrated', 'true');
  await expect(page.locator('html')).toHaveAttribute('data-theme', colorMode);
};

// Returns 1 line per failing element, so a failed assertion shows the rule,
// the element and the fix.
export const scan = async (page, selector) => {
  const builder = new AxeBuilder({ page }).withTags(WCAG_TAGS);

  if (selector) {
    builder.include(selector);
  }

  const { violations } = await builder.analyze();

  return violations.flatMap((violation) => violation.nodes.map((node) => `${violation.id} at ${node.target.join(' ')}: ${node.failureSummary.replace(/\s+/g, ' ')}`));
};
