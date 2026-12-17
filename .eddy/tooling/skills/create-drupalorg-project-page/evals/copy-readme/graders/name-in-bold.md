---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: '(?<!<strong>)Session Notes(?!</strong>)'
match: not_contains
---
