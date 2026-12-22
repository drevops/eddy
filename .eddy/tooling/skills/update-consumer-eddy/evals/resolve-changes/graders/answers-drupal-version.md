---
type: regex
target: { source: file, path: .github/workflows/test.yml }
pattern: '^(?=[\s\S]*\n *(?:- +)?drupal-version: [''"]?11)(?![\s\S]*\n *(?:- +)?drupal-version: [''"]?12)'
match: contains
---
