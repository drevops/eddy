---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: '<h3[^>]*>Security</h3>\s*<p>[^<]*plain text'
match: contains
---
