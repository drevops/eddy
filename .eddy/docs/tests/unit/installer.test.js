import fs from 'node:fs';
import path from 'node:path';
import installer, { INSTALLER_PATH } from '../../src/installer';

const SITE_DIR = path.join(__dirname, '..', '..');

const ROOT_DIR = path.join(SITE_DIR, '..', '..');

describe('installer plugin', () => {
  let exists;
  let copy;
  let warn;

  beforeEach(() => {
    exists = jest.spyOn(fs, 'existsSync').mockReturnValue(true);
    copy = jest.spyOn(fs, 'copyFileSync').mockImplementation(() => {});
    warn = jest.spyOn(console, 'warn').mockImplementation(() => {});
  });

  afterEach(() => {
    exists.mockRestore();
    copy.mockRestore();
    warn.mockRestore();
  });

  test.each([
    ['options', { release: false }],
    ['no options', undefined],
  ])('serves the built installer at /install with %s', async (name, options) => {
    await installer({ siteDir: SITE_DIR }, options).postBuild({ outDir: '/site/build' });

    expect(exists).toHaveBeenCalledWith(path.join(ROOT_DIR, INSTALLER_PATH));
    expect(copy).toHaveBeenCalledWith(path.join(ROOT_DIR, INSTALLER_PATH), path.join('/site/build', 'install'));
    expect(warn).not.toHaveBeenCalled();
  });

  test('serves no installer without a built installer', async () => {
    exists.mockReturnValue(false);

    await installer({ siteDir: SITE_DIR }, { release: false }).postBuild({ outDir: '/site/build' });

    expect(copy).not.toHaveBeenCalled();
    expect(warn).toHaveBeenCalledWith(expect.stringContaining('composer --working-dir=.eddy/tests build-installer'));
  });

  test('serves no installer in a release build', async () => {
    await installer({ siteDir: SITE_DIR }, { release: true }).postBuild({ outDir: '/site/build' });

    expect(exists).not.toHaveBeenCalled();
    expect(copy).not.toHaveBeenCalled();
  });
});

test('the installer path is the output of box.json', () => {
  const box = JSON.parse(fs.readFileSync(path.join(ROOT_DIR, '.eddy', 'installer', 'box.json'), 'utf8'));

  expect(path.join('.eddy', 'installer', box.output)).toBe(INSTALLER_PATH);
});
