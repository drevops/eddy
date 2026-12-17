---
type: regex
target: { source: file, path: README.md }
pattern: '\n## (?:Requirements|Support|Documentation)\n'
match: not_contains
---
