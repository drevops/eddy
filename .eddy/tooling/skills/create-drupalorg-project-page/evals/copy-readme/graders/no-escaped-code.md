---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: '-&gt;|&amp;&amp;'
match: not_contains
---
