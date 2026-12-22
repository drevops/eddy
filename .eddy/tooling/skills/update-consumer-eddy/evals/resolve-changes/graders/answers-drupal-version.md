---
type: regex
target: { source: file, path: .github/workflows/test.yml }
pattern: 'drupal-version: [''"]?12'
match: not_contains
---
