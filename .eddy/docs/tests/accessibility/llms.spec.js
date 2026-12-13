import fs from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { builtPages } from './helpers';

const CONTENT_DIR = path.join(__dirname, '..', '..', 'content');

const contentPages = () => fs.readdirSync(CONTENT_DIR, { recursive: true }).filter((file) => file.endsWith('.mdx'));

const countCommandTabs = (text) => (text.match(/<CommandTabs\b/g) || []).length;

test('llms.txt links every page to a built page', async ({ request }) => {
  const response = await request.get('/llms.txt');

  expect(response.status()).toBe(200);

  const links = [...(await response.text()).matchAll(/^- \[[^\]]+\]\(([^)]+)\)/gm)].map((match) => new URL(match[1]).pathname);
  const pages = builtPages();

  expect(links.filter((link) => !pages.includes(link))).toEqual([]);
  expect(new Set(links).size).toBe(contentPages().length);
});

test('llms-full.txt keeps every CommandTabs block', async ({ request }) => {
  const response = await request.get('/llms-full.txt');

  expect(response.status()).toBe(200);

  const expected = contentPages().reduce((sum, file) => sum + countCommandTabs(fs.readFileSync(path.join(CONTENT_DIR, file), 'utf8')), 0);

  expect(countCommandTabs(await response.text())).toBe(expected);
});
