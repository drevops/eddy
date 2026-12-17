---
type: llm
focus: { source: file, path: README.md }
---

The module has exactly these capabilities: a user with the "Add session notes" permission adds a private note to a node in its full view, through a form below the content; only the author sees their notes, which render as plain text; cron deletes notes older than a number of days, 30 by default; a settings form at /admin/config/content/session-notes, behind the "Administer session notes" permission, sets that number and the maximum note length, 500 characters by default. FAIL only if the README claims a capability the module lacks, such as sharing a note with other users, editing or deleting a note by hand, notes on users, terms or other entities, a Views integration, notifications, an API or REST endpoint, or a default value other than 30 days or 500 characters. Rewording, the requirements, the recommended modules, the links, the installation commands and the security paragraph are all fine and must not cause a FAIL. PASS otherwise.
