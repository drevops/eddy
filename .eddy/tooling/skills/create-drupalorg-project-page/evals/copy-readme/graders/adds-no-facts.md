---
type: llm
focus: { source: file, path: .artifacts/drupalorg-project-page.html }
---

The page is an HTML copy of a README. The README links exactly 4 pages: Token on drupal.org, Diff on drupal.org, the Open Collective page of session-notes and a storage guide on GitHub. It names exactly these capabilities: private notes below any node, cleanup of notes older than 30 days by default, and a limit on note length. FAIL only if the page links a page other than those 4, names another module or project, claims another capability, or states a number that is not 30. Rewording, tables, code samples, the note storage section, the security paragraph, the settings path and "None." under a heading are all fine and must not cause a FAIL. PASS otherwise.
