---
name: update-consumer-eddy
description: Use when updating this Drupal extension project to the latest version of Eddy. Triggers include "update scaffold", "update Eddy" or "update the template".
user-invocable: true
---

# Update Eddy

The steps of the update live in the Eddy repository rather than here. They have to know about the release the project updates to, which is newer than the tooling that installed this copy.

1. Create the directory for the steps if it doesn't exist:

   ```bash
   mkdir -p .logs/update-consumer-eddy
   ```

2. Download the steps:

   ```bash
   curl -fsSL -o .logs/update-consumer-eddy/SKILL.md https://raw.githubusercontent.com/drevops/eddy/main/.eddy/skills/update-consumer-eddy/SKILL.md
   ```

3. Read `.logs/update-consumer-eddy/SKILL.md` and follow its steps, passing on what the user asked for, such as a version or a Drupal major to add.

Download the steps to `.logs/`, never over this file: the tooling replaces this copy on every install, and treats a changed copy as the project's own.
