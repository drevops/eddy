/**
 * @file
 * Export every draw.io diagram in 'diagrams/' to a light and a dark SVG in
 * 'static/img/diagrams/'.
 *
 * Needs the draw.io desktop app. Set DRAWIO to its binary when 'drawio' isn't
 * on PATH, such as '/Applications/draw.io.app/Contents/MacOS/draw.io'.
 *
 * Usage:
 *   node export-diagrams.mjs
 */

import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { exportDiagrams } from '../src/diagrams.mjs';

const siteDir = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');

exportDiagrams(path.join(siteDir, 'diagrams'), path.join(siteDir, 'static', 'img', 'diagrams'), process.env.DRAWIO || 'drawio', execFileSync);
