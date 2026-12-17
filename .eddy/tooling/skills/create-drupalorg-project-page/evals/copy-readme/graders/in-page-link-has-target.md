---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: 'href="#keep-notes-for-longer"[\s\S]*<h4[^>]* id="keep-notes-for-longer"[^>]*>Keep notes for longer</h4>|<h4[^>]* id="keep-notes-for-longer"[^>]*>Keep notes for longer</h4>[\s\S]*href="#keep-notes-for-longer"'
match: contains
---
