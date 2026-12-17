---
type: regex
target: { source: file, path: README.md }
pattern: '\n---\n\n(?:!\[[^\n]*\]\([^\n]*\)\n\n)?\*\*Session Notes\*\* '
match: contains
---
