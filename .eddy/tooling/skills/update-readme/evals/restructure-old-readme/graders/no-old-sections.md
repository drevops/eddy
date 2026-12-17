---
type: regex
target: { source: file, path: README.md }
pattern: '\n## (?:Use case|How it works|Requirements|Install|Maintenance|Issues)\n'
match: not_contains
---
