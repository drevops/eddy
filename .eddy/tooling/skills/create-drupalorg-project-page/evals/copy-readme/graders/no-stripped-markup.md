---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: '<h1|<h2|<div|<img|<details|<summary|<html|<body| class=| style=| align='
match: not_contains
---
