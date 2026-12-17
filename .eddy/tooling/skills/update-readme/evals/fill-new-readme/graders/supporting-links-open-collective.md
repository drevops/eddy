---
type: regex
target: { source: file, path: README.md }
pattern: '## Supporting this project\n\n(?:(?!\n## )[\s\S])*opencollective\.com/session-notes'
match: contains
---
