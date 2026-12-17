---
type: regex
target: { source: file, path: README.md }
pattern: '## Security\n\n(?:(?!\n## )[\s\S])*(?:plain text|#plain_text|escape)'
match: contains
---
