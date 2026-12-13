import fs from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { builtPages } from './helpers';

const CONTENT_DIR = path.join(__dirname, '..', '..', 'content');

const contentPages = () => fs.readdirSync(CONTENT_DIR, { recursive: true }).map((file) => file.split(path.sep).join('/')).filter((file) => file.endsWith('.mdx'));

const readPage = (file) => fs.readFileSync(path.join(CONTENT_DIR, file), 'utf8');

// A 'slug' in the front matter replaces the route, and a folder's README is
// served at the folder's route.
const pageRoute = (file) => {
  const frontMatter = readPage(file).match(/^---\n([\s\S]*?)\n---/)?.[1] ?? '';
  const slug = frontMatter.match(/^slug:\s*(\S+)\s*$/m)?.[1];

  if (slug) {
    return slug;
  }

  return `/${file.replace(/\.mdx$/, '').replace(/(^|\/)README$/, '')}`.replace(/(.)\/$/, '$1');
};

const countCommandTabs = (text) => (text.match(/<CommandTabs\b/g) || []).length;

test('llms.txt links every page to its built page', async ({ request }) => {
  const response = await request.get('/llms.txt');

  expect(response.status()).toBe(200);

  const links = [...(await response.text()).matchAll(/^- \[[^\]]+\]\(([^)]+)\)/gm)].map((match) => new URL(match[1]).pathname);
  const pages = builtPages();

  expect(links.filter((link) => !pages.includes(link))).toEqual([]);
  expect([...links].sort()).toEqual(contentPages().map(pageRoute).sort());
});

test('llms-full.txt keeps every CommandTabs block', async ({ request }) => {
  const response = await request.get('/llms-full.txt');

  expect(response.status()).toBe(200);

  const expected = contentPages().reduce((sum, file) => sum + countCommandTabs(readPage(file)), 0);

  expect(countCommandTabs(await response.text())).toBe(expected);
});
