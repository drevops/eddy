---
type: regex
target: { source: file, path: .github/workflows/test.yml }
pattern: '^(?=[\s\S]*Lint code with PHPCS\n)(?=[\s\S]*Lint code with PHPStan\n)(?=[\s\S]*Lint code with Rector\n)(?=[\s\S]*Lint code with CSpell\n)(?=[\s\S]*Run tests\n)'
match: contains
---
