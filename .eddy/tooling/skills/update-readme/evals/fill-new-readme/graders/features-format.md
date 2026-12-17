---
type: regex
target: { source: file, path: README.md }
pattern: '\n## Features\n\n(?:- \*\*[^*\n]{2,40}\*\* - [A-Z][^\n]{10,200}\.\n){3,8}\n## Installation\n'
match: contains
---
