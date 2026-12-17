---
type: regex
target: { source: file, path: session_notes.info.yml }
pattern: '\ncore_version_requirement: [''"]?\^11\.5[''"]?\n'
match: contains
---
