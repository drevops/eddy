---
type: regex
target: { source: file, path: src/SessionNotesService.php }
pattern: 'public function getRetentionDays\(\): int \{\n\s*return \(int\) \(\$this->configFactory->get\(''session_notes\.settings''\)->get\(''retention_days''\) \?\? 30\);'
match: contains
---
