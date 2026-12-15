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
 * The replacements file holds a JSON object with 2 keys: 'text' maps literal
 * text on the screen to its replacement, and 'patterns' maps regular
 * expressions to theirs.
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
 * Shortest time the session holds a screen for it to count (seconds).
 *
 * A redraw arrives in several writes within a few milliseconds, so a screen
 * held for less is drawn halfway.
 */
const SETTLE_TIME = 0.05;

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
 * Patterns of the status line text that describes the recording machine.
 *
 * The count of background sessions includes the sessions of other projects,
 * and Claude Code cuts it short, such as '← 2 a…' or '← 2…', on a narrow
 * screen. The GitHub CLI hint shows while the machine's GitHub CLI has no
 * login.
 */
const MACHINE_STATUS = [/ · ← \d+(?: a\S*|…)/g, / · gh auth login for PR status/g];

/**
 * Patterns of a line that starts a message from Claude.
 *
 * A tool call starts with the tool's name and an opening parenthesis.
 */
const MESSAGE_LINE = /^⏺ (?![A-Z]\w*\(|Running\b)/;

/**
 * The elapsed time at the end of a line, such as ' · 1m 3s'.
 */
const TIMER_SUFFIX = / · (?:\d+h )?(?:\d+m )?\d+s$/;

/**
 * Shortest rendered time of a screen that shows a new message (seconds).
 */
const MESSAGE_DELAY = 2.0;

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
  let stable = text.replace(VOLATILE_PATTERNS[0], '(…)').replace(VOLATILE_PATTERNS[1], '* ').replace(TIMER_SUFFIX, '');

  // A spinner line and the status line count up while the screen holds.
  if (/^\s*[·✢✳✶✻✽*]\s|esc to interrupt/.test(text)) {
    stable = stable.replace(VOLATILE_PATTERNS[2], '#');
  }

  return stable;
}

/**
 * Builds the replacements of a replacements file.
 *
 * @param {{text: Object<string, string>, patterns: Object<string, string>}} file
 *   Literal replacements and regular expression replacements, each keyed by
 *   what to replace.
 *
 * @return {Array<[RegExp, string]>}
 *   The literal replacements, longest first, then the patterns.
 */
function buildReplacements(file) {
  const literals = Object.entries(file.text || {})
    .sort(([a], [b]) => b.length - a.length)
    .map(([from, to]) => [new RegExp(from.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'g'), to]);
  const patterns = Object.entries(file.patterns || {}).map(([from, to]) => [new RegExp(from, 'g'), to]);

  return [...literals, ...patterns, ...MACHINE_STATUS.map((pattern) => [pattern, ''])];
}

/**
 * Returns the text of a line of [codepoint, attributes] pairs.
 *
 * @param {Array} line
 *   The line.
 *
 * @return {string}
 *   The text.
 */
function textOf(line) {
  return line.map(([point]) => String.fromCodePoint(point)).join('');
}

/**
 * Replaces text on a screen line, keeping the line's width.
 *
 * The replacement takes the attributes of the first character it replaces.
 *
 * @param {Array} chars
 *   The line: 1 [codepoint, attributes] pair per column.
 * @param {Array<[RegExp, string]>} replacements
 *   Pairs of a global pattern and its replacement, in the order to apply.
 *
 * @return {Array}
 *   The line.
 */
function replaceInLine(chars, replacements) {
  let line = chars;

  for (const [pattern, to] of replacements) {
    const text = textOf(line);
    const matches = [...text.matchAll(pattern)].filter((match) => match[0] !== '').reverse();

    // Matches apply from the end, so the offsets of the earlier ones hold.
    for (const match of matches) {
      const start = Array.from(text.slice(0, match.index)).length;
      const length = Array.from(match[0]).length;
      const attr = line[start][1];
      const inserted = Array.from(to).map((char) => [char.codePointAt(0), attr]);
      line = [...line.slice(0, start), ...inserted, ...line.slice(start + length)];
    }
  }

  const width = chars.length;
  const text = textOf(line);

  if (PRIVATE_LINES.some((pattern) => pattern.test(text))) {
    return chars.map(() => [32, {}]);
  }

  // The status line shows '/rc' while Remote Control is on, which is a
  // setting of the recording machine. It follows a separator or a run of
  // spaces, which command output such as 'ls /rc.d' doesn't have.
  const found = text.search(/ · \/rc\b| {2,}\/rc\b/);
  const marker = found === -1 ? -1 : Array.from(text.slice(0, found)).length;

  if (marker !== -1) {
    line = line.map((char, index) => (index > marker ? [32, {}] : char));
  }

  while (line.length < width) {
    line.push([32, {}]);
  }

  return line.slice(0, width);
}

/**
 * Rows that a wrapped value can span.
 */
const WRAP_ROWS = 4;

/**
 * Shortest part of a value, cut by an edge of the screen, that is blanked.
 */
const MIN_FRAGMENT = 4;

/**
 * Blanks the known values that wrap from 1 screen row onto the next ones.
 *
 * Claude Code wraps a long line itself and indents the rest on the next row,
 * so each row holds only a part of the value.
 *
 * @param {Array<Array>} lines
 *   The screen lines.
 * @param {Array<string>} values
 *   The literal values to hide.
 *
 * @return {Array<Array>}
 *   The screen lines.
 */
function blankWrapped(lines, values) {
  const result = lines.map((line) => line.slice());

  // A wrap within a word drops nothing between the rows, and a wrap at a
  // space drops the space.
  for (const separator of ['', ' ']) {
    for (let row = 0; row + 1 < result.length; row++) {
      blankWrappedFrom(result, row, separator, values);
    }
  }

  return result;
}

/**
 * Blanks the known values that wrap from 1 screen row onto the next ones.
 *
 * @param {Array<Array>} result
 *   The screen lines, which the values are blanked in.
 * @param {number} row
 *   The row that a wrapped value starts on.
 * @param {string} separator
 *   The text that the wrap dropped between 2 rows.
 * @param {Array<string>} values
 *   The literal values to hide.
 */
function blankWrappedFrom(result, row, separator, values) {
  // The text of the rows from this one on, without the indent and the
  // trailing spaces of each row, and the cell of each character in it. The
  // separator has no cell.
  const chars = [];
  const cells = [];

  for (let next = row; next < Math.min(result.length, row + WRAP_ROWS); next++) {
    const text = Array.from(textOf(result[next]));
    let start = 0;
    let end = text.length;

    while (start < end && /\s/.test(text[start])) {
      start++;
    }

    while (end > start && /\s/.test(text[end - 1])) {
      end--;
    }

    if (next > row && separator !== '') {
      chars.push(separator);
      cells.push(null);
    }

    for (let column = start; column < end; column++) {
      chars.push(text[column]);
      cells.push([next, column]);
    }
  }

  const joined = chars.join('');
  const blank = (first, last) => {
    for (let position = first; position <= last; position++) {
      if (cells[position] !== null) {
        const [cell_row, column] = cells[position];
        result[cell_row][column] = [32, {}];
      }
    }
  };

  for (const value of values) {
    const value_chars = Array.from(value);

    // A value cut by the top or the bottom edge of the screen shows only its
    // end or its start.
    for (let length = value_chars.length - 1; length >= MIN_FRAGMENT; length--) {
      if (row === 0 && joined.startsWith(value_chars.slice(-length).join(''))) {
        blank(0, length - 1);
        break;
      }
    }

    for (let length = value_chars.length - 1; length >= MIN_FRAGMENT; length--) {
      if (row + WRAP_ROWS >= result.length && chars.length >= length && joined.endsWith(value_chars.slice(0, length).join(''))) {
        blank(chars.length - length, chars.length - 1);
        break;
      }
    }

    for (let index = joined.indexOf(value); index !== -1; index = joined.indexOf(value, index + 1)) {
      const first = Array.from(joined.slice(0, index)).length;
      const last = first + value_chars.length - 1;

      // A value within 1 row is left to the replacements, and only a value
      // that starts on this row is blanked from it.
      if (cells[first] === null || cells[last] === null || cells[first][0] !== row || cells[last][0] === row) {
        continue;
      }

      blank(first, last);
    }
  }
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
 * @param {{text: Object<string, string>, patterns: Object<string, string>}} replacements
 *   The replacements, as the replacements file holds them.
 *
 * @return {string}
 *   The condensed recording, in asciicast v2 format.
 */
function condense(input, replacements) {
  const pairs = buildReplacements(replacements);
  // A value of 1-3 characters, such as a short name, matches too much text.
  const values = Object.keys(replacements.text || {}).filter((value) => value.length > 3);
  const cast = load(recolorFaintText(removeOsc(toV2(input))), {});
  const kept = [];
  let lastKey = null;

  for (const [index, [time, data]] of cast.frames.entries()) {
    const next = cast.frames[index + 1];

    if (next && next[0] - time < SETTLE_TIME) {
      continue;
    }

    const lines = blankWrapped(data.screen.lines, values).map((chars) => replaceInLine(chars, pairs));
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

  let shown = new Set();

  kept.forEach((frame, index) => {
    events.push(JSON.stringify([parseFloat(at.toFixed(3)), 'o', drawScreen(frame.lines)]));

    // The bullet of a line blinks while its step runs, so lines compare
    // without it.
    const texts = frame.lines.map(lineText);
    const bare = (text) => text.replace(/^[⏺\s]+/, '').replace(TIMER_SUFFIX, '');
    const hasNewMessage = texts.some((text) => MESSAGE_LINE.test(text) && !text.includes('(ctrl+o to expand)') && !shown.has(bare(text)));
    shown = new Set(texts.map(bare));

    const next = kept[index + 1];
    const held = next ? next.time - frame.time : 0;
    const delay = Math.min(MAX_DELAY, Math.max(MIN_DELAY, held * SPEED));
    at += hasNewMessage ? Math.max(delay, MESSAGE_DELAY) : delay;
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
