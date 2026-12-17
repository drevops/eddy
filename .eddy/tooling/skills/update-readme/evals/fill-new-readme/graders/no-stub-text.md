---
type: regex
target: { source: file, path: README.md }
pattern: 'solves a problem for someone|Your first feature|\nDescribe |\n1\. Describe |\nList the modules|\nLink to '
match: not_contains
---
