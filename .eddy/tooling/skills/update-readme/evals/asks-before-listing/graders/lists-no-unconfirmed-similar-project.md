---
type: regex
target: { source: file, path: README.md }
pattern: '## Similar projects\n\n(?:(?!\n## )[\s\S])*\]\(https?://'
match: not_contains
---
