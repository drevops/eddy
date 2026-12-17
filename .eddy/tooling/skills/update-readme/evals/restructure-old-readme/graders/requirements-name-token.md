---
type: regex
target: { source: file, path: README.md }
pattern: '## Additional requirements\n\n(?:(?!\n## )[\s\S])*Token'
match: contains
---
