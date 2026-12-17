---
type: regex
target: { source: file, path: README.md }
pattern: '## Post\-installation\n\n(?:(?!\n## )[\s\S])*[Aa]dd session notes'
match: contains
---
