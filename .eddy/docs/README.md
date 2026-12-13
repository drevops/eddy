# Eddy documentation

The Eddy docs site is a [Docusaurus](https://docusaurus.io/) project. Its pages live in `content/`, and its home page in `src/pages/index.js`. Run these commands from this directory:

```bash
npm install                  # Install the dependencies
npm start                    # Serve the site locally, reloading on every change
npm run build                # Build the static site into build/
npm test                     # Run the unit tests with coverage and the spell check
npm run test:accessibility   # Check the built site for accessibility issues
npm run export-diagrams      # Export the diagrams to SVG
```

`npm run build` also writes `build/llms.txt` and `build/llms-full.txt`, an index of the pages for AI agents in the [llms.txt format](https://llmstxt.org/).

[Documentation](content/contributing/documentation.mdx) covers building, checking and publishing the site.
