---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: '\*\*|\]\(|```'
match: not_contains
---
