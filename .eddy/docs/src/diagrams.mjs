import fs from 'node:fs';
import path from 'node:path';

// An <img> doesn't follow the site's color mode toggle, so each diagram is
// exported once per mode and the page shows the matching file.
export const THEMES = ['light', 'dark'];

export const exportName = (source, theme) => `${path.basename(source, '.drawio')}-${theme}.svg`;

export const sources = (sourceDir) => fs.readdirSync(sourceDir).filter((file) => file.endsWith('.drawio')).sort();

export const exportCommands = (sourceDir, outputDir, binary) => sources(sourceDir).flatMap((source) => THEMES.map((theme) => [binary, ['--export', '--format', 'svg', '--theme', theme, '--output', path.join(outputDir, exportName(source, theme)), path.join(sourceDir, source)]]));

export const exportDiagrams = (sourceDir, outputDir, binary, run) => {
  const commands = exportCommands(sourceDir, outputDir, binary);

  if (commands.length === 0) {
    throw new Error(`${sourceDir} holds no .drawio file.`);
  }

  fs.mkdirSync(outputDir, { recursive: true });

  for (const [command, args] of commands) {
    run(command, args, { stdio: 'inherit' });
  }

  return commands.length;
};
