---
type: regex
target: { source: file, path: session_notes.info.yml }
pattern: '(?:^|\n)core_version_requirement: [''"]?\^11\.5[''"]?[ \t]*(?:#[^\n]*)?(?:\n|$)'
match: contains
---
