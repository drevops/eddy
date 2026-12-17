---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: 'href="#keep-notes-for-longer"[\s\S]*id="keep-notes-for-longer"|id="keep-notes-for-longer"[\s\S]*href="#keep-notes-for-longer"'
match: contains
---
