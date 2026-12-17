---
type: regex
target: { source: file, path: README.md }
pattern: '## Features\n(?:[\s\S]*\n)?## Installation\n(?:[\s\S]*\n)?## Post-installation\n(?:[\s\S]*\n)?## Additional requirements\n(?:[\s\S]*\n)?## Recommended modules\n(?:[\s\S]*\n)?## Similar projects\n(?:[\s\S]*\n)?## Supporting this project\n(?:[\s\S]*\n)?## Community documentation\n(?:[\s\S]*\n)?## Contributing\n(?:[\s\S]*\n)?## Security\n'
match: contains
---
