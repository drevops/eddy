---
type: regex
target: { source: file, path: .github/workflows/test.yml }
pattern: 'Lint code with Twig CS Fixer|Validate Single Directory Components|Run JavaScript tests'
match: not_contains
---
