---
type: regex
target: { source: file, path: README.md }
pattern: '## Recommended modules\n\n(?:(?!\n## )[\s\S])*Diff'
match: contains
---
