---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: 'module-project--community-documentation[\s\S]*<h3[^>]*>Note storage</h3>[\s\S]*<h3[^>]*>Security</h3>'
match: contains
---
