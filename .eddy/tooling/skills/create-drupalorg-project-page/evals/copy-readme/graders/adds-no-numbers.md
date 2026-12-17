---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: '\b(?!30\b)[0-9]+ (?:days|characters)\b'
match: not_contains
---
