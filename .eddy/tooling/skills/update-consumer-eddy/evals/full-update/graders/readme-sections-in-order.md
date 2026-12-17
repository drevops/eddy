---
type: regex
target: { source: file, path: README.md }
pattern: '(?:^|\n)## Features[ \t]*\n(?:[\s\S]*\n)?## Installation[ \t]*\n(?:[\s\S]*\n)?## Post-installation[ \t]*\n(?:[\s\S]*\n)?## Additional requirements[ \t]*\n(?:[\s\S]*\n)?## Recommended modules[ \t]*\n(?:[\s\S]*\n)?## Similar projects[ \t]*\n(?:[\s\S]*\n)?## Supporting this project[ \t]*\n(?:[\s\S]*\n)?## Community documentation[ \t]*\n(?:[\s\S]*\n)?## Contributing[ \t]*\n(?:[\s\S]*\n)?## Security[ \t]*(?:\n|$)'
match: contains
---
