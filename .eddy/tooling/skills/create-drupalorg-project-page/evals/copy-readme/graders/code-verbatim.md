---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: '<pre><code[^>]*>[^<]*->loadForNode\('
match: contains
---
