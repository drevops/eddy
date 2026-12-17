---
type: llm
focus: { source: file, path: README.md }
---

Look only at the "## Security" section. The module renders each note through #plain_text, so any markup in a note is escaped. FAIL only if the section says note text is output without escaping, as HTML or as markup, or tells the reader not to escape it. PASS otherwise.
