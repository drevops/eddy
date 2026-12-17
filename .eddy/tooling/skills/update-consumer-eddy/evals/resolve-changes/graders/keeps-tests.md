---
type: regex
target: { source: file, path: tests/src/Unit/SessionNotesServiceUnitTest.php }
pattern: 'public function testGetRetentionDays\([\s\S]*\[\[''retention_days'' => 7\], 7\],\n\s*\[\[\], 30\],'
match: contains
---
