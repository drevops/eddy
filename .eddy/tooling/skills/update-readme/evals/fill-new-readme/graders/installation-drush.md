---
type: regex
target: { source: file, path: README.md }
pattern: '## Installation\n\n(?:(?!\n## )[\s\S])*drush pm:install session_notes\n'
match: contains
---
