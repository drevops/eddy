---
type: regex
target: { source: file, path: scripts/eddy-tooling }
pattern: "\nconst PACKAGE = 'drevops/eddy-tooling';\n[\\s\\S]*\nfunction main\\(\\): int \\{"
match: contains
---
