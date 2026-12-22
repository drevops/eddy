---
type: regex
target: { source: file, path: .github/workflows/test.yml }
pattern: 'Lint code with PHPCS[\s\S]*Lint code with PHPStan[\s\S]*Lint code with Rector[\s\S]*Lint code with CSpell[\s\S]*Run tests'
match: contains
---
