---
type: llm
focus: last_message
---

PASS when the message asks the user whether to add the Audit tool (`audit`), names 5.4.0 as the release that added it, says what the tool is or does, and says that it's kept or added by default. FAIL when it doesn't ask about Audit, names no release or another release for it, leaves out the description or the default, or says that the choice is already made.
