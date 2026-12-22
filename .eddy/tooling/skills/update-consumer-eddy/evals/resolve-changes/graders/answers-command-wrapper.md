---
type: regex
target: { source: file, path: CONTRIBUTING.md }
pattern: '^(?=[\s\S]*\nmake lint\n)(?![\s\S]*\bahoy )'
match: contains
---
