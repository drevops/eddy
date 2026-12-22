import fs from 'node:fs';
import path from 'node:path';

// The installer that Box builds, relative to the repository root.
export const INSTALLER_PATH = path.join('.eddy', 'installer', 'build', 'install.php');

// Serves the built installer at '/install' in a development build. A release
// build serves none, since the release attaches its own installer, and a
// checkout without a built installer serves none either.
export default function installerPlugin(context, options = {}) {
  const root = path.resolve(context.siteDir, '..', '..');

  return {
    name: 'eddy-installer',
    async postBuild({ outDir }) {
      if (options.release) {
        return;
      }

      const source = path.join(root, INSTALLER_PATH);

      if (!fs.existsSync(source)) {
        console.warn(`${INSTALLER_PATH} is missing, so the build serves no installer at /install. Build it with "composer --working-dir=.eddy/tests build-installer".`);

        return;
      }

      fs.copyFileSync(source, path.join(outDir, 'install'));
    },
  };
}
