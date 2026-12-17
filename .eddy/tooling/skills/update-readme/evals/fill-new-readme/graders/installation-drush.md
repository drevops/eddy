---
type: regex
target: { source: file, path: README.md }
pattern: '## Installation\n\n(?:(?!\n## )[\s\S])*drush pm:install[^\n]* session_notes(?=[ \n])'
match: contains
---
