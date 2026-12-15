#!/usr/bin/env node
/**
 * Condenses a long terminal recording to the frames where the screen changes.
 *
 * The recording is replayed in svg-term's terminal emulator. A screen is kept
 * when its text differs from the last kept screen, ignoring the lines that
 * only count time, such as a spinner with its timer. Each kept screen plays
 * for a time that grows with how long the session held it, within fixed
 * bounds, so a long build shows as a pause rather than minutes.
 *
 * Each kept screen is written as 1 full redraw, so svg-term renders exactly
 * the kept screens.
 *
 * Usage:
 *   node condense-cast.js <input.cast> <output.cast> [replacements.json]
 *
 * The replacements file holds a JSON object of literal text to replace on
 * the screen, keyed by the text to replace.
 */

const fs = require('fs');
const {load} = require('load-asciicast');
const {toV2, recolorFaintText} = require('./svg-term-render.js');

/**
 * Rendered time per second that the session held a screen.
 */
const SPEED = 0.05;

/**
 * Shortest rendered time of a screen (seconds).
 */
const MIN_DELAY = 0.1;

/**
 * Longest rendered time of a screen (seconds).
 */
const MAX_DELAY = 2.0;

/**
 * Rendered pause on the last screen before the animation loops (seconds).
 */
const END_PAUSE = 5.0;

/**
 * Patterns of the screen lines that show the recording machine's account.
 *
 * Each matching line is drawn blank.
 */
const PRIVATE_LINES = [
  /\b(?:weekly|daily|session|usage) limit\b/i,
  /\bresets\b.*\bat\b/i,
  /claude\.ai\/code\/session/,
];

/**
 * Operating system commands, such as hyperlinks and window titles.
 *
 * A hyperlink holds its URL in the sequence, and a session link names the
 * recording machine's session.
 */
const OSC_SEQUENCE = /\x1b\][^\x07\x1b]*(?:\x07|\x1b\\)/g;

/**
 * Patterns of the text that changes while the screen otherwise holds still.
 */
const VOLATILE_PATTERNS = [
  // Elapsed time and token counts, such as '(1m 3s · ↓ 2.1k tokens)'.
  /\((?:[^()]*\d+\s*[ms]\b[^()]*|[^()]*tokens?[^()]*)\)/g,
  // A spinner glyph at the start of a line.
  /^\s*[·✢✳✶✻✽*⏺]\s/,
  // Any remaining number on a line that names the time or the interrupt key.
  /\d+/g,
];

/**
 * Returns the text of a screen line.
 *
 * @param {Array} chars
 *   The line: 1 [codepoint, attributes] pair per column.
 *
 * @return {string}
 *   The text, without trailing spaces.
 */
function lineText(chars) {
  return chars.map(([point]) => String.fromCodePoint(point)).join('').replace(/\s+$/, '');
}

/**
 * Returns the text of a screen line with its time-only parts masked.
 *
 * @param {string} text
 *   The line text.
 *
 * @return {string}
 *   The text to compare screens by.
 */
function stableText(text) {
  let stable = text.replace(VOLATILE_PATTERNS[0], '(…)').replace(VOLATILE_PATTERNS[1], '* ');

  if (/esc to interrupt|…/.test(stable)) {
    stable = stable.replace(VOLATILE_PATTERNS[2], '#');
  }

  return stable;
}

/**
 * Replaces literal text on a screen line, keeping the line's width.
 *
 * The replacement takes the attributes of the first character it replaces.
 *
 * @param {Array} chars
 *   The line: 1 [codepoint, attributes] pair per column.
 * @param {Array<[string, string]>} replacements
 *   Pairs of the text to replace and its replacement, longest first.
 *
 * @return {Array}
 *   The line.
 */
function replaceInLine(chars, replacements) {
  let line = chars;

  for (const [from, to] of replacements) {
    let text = line.map(([point]) => String.fromCodePoint(point)).join('');
    let index = text.indexOf(from);

    while (index !== -1) {
      const attr = line[index][1];
      const inserted = Array.from(to).map((char) => [char.codePointAt(0), attr]);
      line = [...line.slice(0, index), ...inserted, ...line.slice(index + Array.from(from).length)];
      text = line.map(([point]) => String.fromCodePoint(point)).join('');
      index = text.indexOf(from, index + inserted.length);
    }
  }

  const width = chars.length;
  const text = line.map(([point]) => String.fromCodePoint(point)).join('');

  if (PRIVATE_LINES.some((pattern) => pattern.test(text))) {
    return chars.map(() => [32, {}]);
  }

  while (line.length < width) {
    line.push([32, {}]);
  }

  return line.slice(0, width);
}

/**
 * Removes the operating system commands from a recording.
 *
 * @param {string} cast
 *   The recording, in asciicast v2 format.
 *
 * @return {string}
 *   The recording without them.
 */
function removeOsc(cast) {
  return cast.split('\n').map((line, index) => {
    if (index === 0 || line.trim() === '') {
      return line;
    }

    try {
      const event = JSON.parse(line);

      if (event[1] === 'o') {
        event[2] = event[2].replace(OSC_SEQUENCE, '');
      }

      return JSON.stringify(event);
    } catch (_) {
      return line;
    }
  }).join('\n');
}

/**
 * Returns the SGR parameters of a colour.
 *
 * @param {number|Array<number>} color
 *   An ANSI index or an [r, g, b] triple.
 * @param {number} base
 *   30 for the foreground, 40 for the background.
 *
 * @return {string}
 *   The parameters.
 */
function colorParams(color, base) {
  if (Array.isArray(color)) {
    return `${base + 8};2;${color.join(';')}`;
  }

  if (color < 8) {
    return String(base + color);
  }

  if (color < 16) {
    return String(base + 60 + color - 8);
  }

  return `${base + 8};5;${color}`;
}

/**
 * Returns the SGR sequence that sets the attributes of a character.
 *
 * @param {Object} attr
 *   The attributes, as the emulator reports them.
 *
 * @return {string}
 *   The sequence, which resets every attribute first.
 */
function sgr(attr) {
  const params = ['0'];

  if (attr.bold) {
    params.push('1');
  }
  if (attr.italic) {
    params.push('3');
  }
  if (attr.underline) {
    params.push('4');
  }
  if (attr.inverse) {
    params.push('7');
  }
  if (attr.fg !== undefined) {
    params.push(colorParams(attr.fg, 30));
  }
  if (attr.bg !== undefined) {
    params.push(colorParams(attr.bg, 40));
  }

  return `\x1b[${params.join(';')}m`;
}

/**
 * Draws a screen as 1 full redraw.
 *
 * @param {Array<Array>} lines
 *   The screen lines.
 *
 * @return {string}
 *   The output that draws the screen from any state.
 */
function drawScreen(lines) {
  let output = '\x1b[?25l';

  lines.forEach((chars, row) => {
    output += `\x1b[${row + 1};1H`;
    let current = null;

    for (const [point, attr] of chars) {
      const sequence = sgr(attr);

      if (sequence !== current) {
        output += sequence;
        current = sequence;
      }

      output += String.fromCodePoint(point);
    }
  });

  return output + '\x1b[0m';
}

/**
 * Condenses a recording.
 *
 * @param {string} input
 *   The recording, in asciicast v2 or v3 format.
 * @param {Object<string, string>} replacements
 *   Literal replacements keyed by the text to replace.
 *
 * @return {string}
 *   The condensed recording, in asciicast v2 format.
 */
function condense(input, replacements) {
  const pairs = Object.entries(replacements).sort(([a], [b]) => b.length - a.length);
  const cast = load(recolorFaintText(removeOsc(toV2(input))), {});
  const kept = [];
  let lastKey = null;

  for (const [time, data] of cast.frames) {
    const lines = data.screen.lines.map((chars) => replaceInLine(chars, pairs));
    const key = lines.map((chars) => stableText(lineText(chars))).join('\n');

    if (key === lastKey) {
      continue;
    }

    kept.push({time, lines});
    lastKey = key;
  }

  const header = {version: 2, width: cast.width, height: cast.height};
  const events = [JSON.stringify(header)];
  let at = 0;

  kept.forEach((frame, index) => {
    events.push(JSON.stringify([parseFloat(at.toFixed(3)), 'o', drawScreen(frame.lines)]));

    const next = kept[index + 1];
    const held = next ? next.time - frame.time : 0;
    at += Math.min(MAX_DELAY, Math.max(MIN_DELAY, held * SPEED));
  });

  const last = kept[kept.length - 1];

  if (last) {
    events.push(JSON.stringify([parseFloat((at + END_PAUSE).toFixed(3)), 'o', drawScreen(last.lines)]));
  }

  return events.join('\n') + '\n';
}

function main() {
  const args = process.argv.slice(2);

  if (args.length < 2) {
    console.log('Usage: node condense-cast.js <input.cast> <output.cast> [replacements.json]');
    process.exit(1);
  }

  const replacements = args[2] ? JSON.parse(fs.readFileSync(args[2], 'utf8')) : {};
  const output = condense(fs.readFileSync(args[0], 'utf8'), replacements);
  fs.writeFileSync(args[1], output, 'utf8');

  const frames = output.split('\n').length - 3;
  const duration = JSON.parse(output.trim().split('\n').pop())[0];
  console.log(`Condensed ${args[0]} to ${frames} frames, ${duration} s: ${args[1]}`);
}

if (require.main === module) {
  main();
}

module.exports = {condense, stableText, replaceInLine, drawScreen};
