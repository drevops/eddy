---
type: llm
focus: { source: file, path: README.md }
---

The module lets a user with the "add session notes" permission add private notes to a node in its full view mode, through a form below the content. Only the author sees a note, rendered as plain text. Cron deletes notes older than a set number of days (30 by default), and a settings form at /admin/config/content/session-notes sets that number and the maximum note length (500 by default). It depends on Node and Token, and suggests Diff. PASS when every capability the README claims is in that description. FAIL when the README claims any capability, setting, permission, page or default value that the description lacks, such as sharing notes, editing or deleting a note, notes on entities other than nodes, or a Views integration.
