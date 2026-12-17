---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: 'href="https?://(?!www\.drupal\.org/project/(?:token|diff)"|opencollective\.com/session-notes"|github\.com/acme/session_notes/blob/HEAD/docs/storage\.md")'
match: not_contains
---
