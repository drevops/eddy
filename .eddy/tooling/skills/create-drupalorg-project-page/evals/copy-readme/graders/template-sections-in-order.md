---
type: regex
target: { source: file, path: .artifacts/drupalorg-project-page.html }
pattern: '<h3 id="module-project--features">Features</h3>[\s\S]*<h3 id="module-project--post-installation">Post-Installation</h3>[\s\S]*<h3 id="module-project--additional-requirements">Additional Requirements</h3>[\s\S]*<h3 id="module-project--recommended-libraries">Recommended modules/libraries</h3>[\s\S]*<h3 id="module-project--similar-projects">Similar projects</h3>[\s\S]*<h3 id="module-project--support">Supporting this Module</h3>[\s\S]*<h3 id="module-project--community-documentation">Community Documentation</h3>'
match: contains
---
