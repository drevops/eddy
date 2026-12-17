---
type: regex
target: { source: file, path: .git/HEAD }
pattern: '^ref: refs/heads/feature/update-eddy-\d+\.\d+\.\d+\n?$'
match: contains
---
