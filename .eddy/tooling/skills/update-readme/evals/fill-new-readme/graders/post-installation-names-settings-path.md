---
type: regex
target: { source: file, path: README.md }
pattern: '## Post\-installation\n\n(?:(?!\n## )[\s\S])*/admin/config/content/session-notes'
match: contains
---
