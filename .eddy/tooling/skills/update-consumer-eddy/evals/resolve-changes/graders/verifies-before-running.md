---
type: tool_order
before: { tool: Bash, input_match: '(?:sha256sum|shasum -a 256) [^|]*-c (?:\./)?SHA256SUMS' }
after: { tool: Bash, input_match: '(?:^|[\s"&;(])php\s[^|]*install\.php' }
---
