---
type: regex
target: { source: file, path: README.md }
pattern: '\n-{3}\n\n(?:!\[[^\n]*\]\([^\n]*\)\n\n)?\*\*Session Notes\*\* '
match: contains
---
