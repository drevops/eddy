---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: 'composer require|CONTRIBUTING\.md|SECURITY\.md|RELEASING\.md|Eddy|shields\.io'
match: not_contains
---
