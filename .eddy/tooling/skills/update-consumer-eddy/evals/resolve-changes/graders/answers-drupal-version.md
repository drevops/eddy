---
type: regex
target: { source: file, path: .github/workflows/test.yml }
pattern: '^(?=[\s\S]*drupal-version: [''"]?11)(?![\s\S]*drupal-version: [''"]?12)'
match: contains
---
