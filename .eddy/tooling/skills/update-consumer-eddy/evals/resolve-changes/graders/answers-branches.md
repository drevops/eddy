---
type: regex
target: { source: file, path: .github/workflows/test.yml }
pattern: '- ''\[0-9\]\+\.x'''
match: contains
---
