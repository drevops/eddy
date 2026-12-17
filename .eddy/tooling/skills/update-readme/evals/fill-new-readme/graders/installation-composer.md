---
type: regex
target: { source: file, path: README.md }
pattern: '## Installation\n\n(?:(?!\n## )[\s\S])*composer require[^\n]* drupal/session_notes(?=[ \n])'
match: contains
---
