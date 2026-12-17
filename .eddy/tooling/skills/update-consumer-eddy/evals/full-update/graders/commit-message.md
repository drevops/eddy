---
type: regex
target: { source: file, path: .git/COMMIT_EDITMSG }
pattern: '^Updated scaffold to \d+\.\d+\.\d+\.(?:\n|$)'
match: contains
---
