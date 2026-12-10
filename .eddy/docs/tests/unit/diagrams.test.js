import fs from 'node:fs';
import path from 'node:path';
import { THEMES, exportCommands, exportDiagrams, exportName, sources } from '../../src/diagrams.mjs';

const SITE_DIR = path.join(__dirname, '..', '..');

const DIAGRAMS_DIR = path.join(SITE_DIR, 'diagrams');

const EXPORTS_DIR = path.join(SITE_DIR, 'static', 'img', 'diagrams');

const CONTENT_DIR = path.join(SITE_DIR, 'content');

const TMP_DIR = path.join(SITE_DIR, '..', '..', '.artifacts', 'tmp');

const fixtureDirs = [];

const sourceDir = (files) => {
  fs.mkdirSync(TMP_DIR, { recursive: true });

  const dir = fs.mkdtempSync(path.join(TMP_DIR, 'diagrams-'));

  fixtureDirs.push(dir);

  for (const file of files) {
    fs.writeFileSync(path.join(dir, file), '<mxfile/>');
  }

  return dir;
};

afterAll(() => {
  for (const dir of fixtureDirs) {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

describe('exportName', () => {
  test.each([
    { source: 'deploy.drawio', theme: 'light', expected: 'deploy-light.svg' },
    { source: 'deploy.drawio', theme: 'dark', expected: 'deploy-dark.svg' },
    { source: 'a.b.drawio', theme: 'dark', expected: 'a.b-dark.svg' },
  ])('names the $theme export of $source', ({ source, theme, expected }) => {
    expect(exportName(source, theme)).toBe(expected);
  });
});

describe('sources', () => {
  test('lists the draw.io files in order and skips the rest', () => {
    expect(sources(sourceDir(['update.drawio', 'README.md', 'build.drawio', 'build.svg']))).toEqual(['build.drawio', 'update.drawio']);
  });
});

describe('exportCommands', () => {
  test('exports each diagram once per theme', () => {
    const dir = sourceDir(['build.drawio', 'deploy.drawio']);

    expect(exportCommands(dir, '/out', 'drawio')).toEqual([
      ['drawio', ['--export', '--format', 'svg', '--theme', 'light', '--output', path.join('/out', 'build-light.svg'), path.join(dir, 'build.drawio')]],
      ['drawio', ['--export', '--format', 'svg', '--theme', 'dark', '--output', path.join('/out', 'build-dark.svg'), path.join(dir, 'build.drawio')]],
      ['drawio', ['--export', '--format', 'svg', '--theme', 'light', '--output', path.join('/out', 'deploy-light.svg'), path.join(dir, 'deploy.drawio')]],
      ['drawio', ['--export', '--format', 'svg', '--theme', 'dark', '--output', path.join('/out', 'deploy-dark.svg'), path.join(dir, 'deploy.drawio')]],
    ]);
  });
});

describe('exportDiagrams', () => {
  test('runs every export command and creates the output directory', () => {
    const dir = sourceDir(['build.drawio']);
    const output = path.join(dir, 'out', 'diagrams');
    const run = jest.fn();

    expect(exportDiagrams(dir, output, '/bin/draw.io', run)).toBe(2);
    expect(fs.existsSync(output)).toBe(true);
    expect(run.mock.calls).toEqual(exportCommands(dir, output, '/bin/draw.io').map(([command, args]) => [command, args, { stdio: 'inherit' }]));
  });

  test('fails without a diagram', () => {
    const dir = sourceDir(['README.md']);
    const run = jest.fn();

    expect(() => exportDiagrams(dir, path.join(dir, 'out'), 'drawio', run)).toThrow(`${dir} holds no .drawio file.`);
    expect(run).not.toHaveBeenCalled();
  });
});

describe('the committed diagrams', () => {
  const diagrams = sources(DIAGRAMS_DIR);
  const pages = fs.readdirSync(CONTENT_DIR, { recursive: true }).filter((file) => file.endsWith('.mdx')).map((file) => fs.readFileSync(path.join(CONTENT_DIR, file), 'utf8')).join('\n');

  test('exist', () => {
    expect(diagrams.length).toBeGreaterThan(0);
  });

  test('match their exports one to one', () => {
    const expected = diagrams.flatMap((source) => THEMES.map((theme) => exportName(source, theme))).sort();

    expect(fs.readdirSync(EXPORTS_DIR).sort()).toEqual(expected);
  });

  // A page shows both exports, and the theme hides the one that doesn't
  // match the color mode.
  test.each(diagrams)('%s shows in both color modes on a page', (source) => {
    expect(pages).toContain(`/img/diagrams/${exportName(source, 'light')}#gh-light-mode-only)`);
    expect(pages).toContain(`/img/diagrams/${exportName(source, 'dark')}#gh-dark-mode-only)`);
  });
});
