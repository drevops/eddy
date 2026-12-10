import { useEffect, useRef } from 'react';
import SearchBar from '@theme-original/SearchBar';

// The search plugin's autocomplete widget follows the ARIA 1.1 combobox
// pattern. Its "See all results" link and its "No results" message sit
// directly inside the listbox, and it names its clear button "✕".
export const patchSearchMarkup = (root) => {
  root.querySelectorAll('[role="combobox"][aria-owns]:not([aria-controls])').forEach((input) => {
    input.setAttribute('aria-controls', input.getAttribute('aria-owns'));
  });

  root.querySelectorAll('[role="listbox"] a[href]:not([role])').forEach((link) => {
    link.setAttribute('role', 'option');
  });

  root.querySelectorAll('[role="listbox"] [class*="noResults_"]:not([role])').forEach((message) => {
    message.setAttribute('role', 'option');
    message.setAttribute('aria-disabled', 'true');
  });

  root.querySelectorAll('[class*="searchClearButton_"]:not([aria-label])').forEach((button) => {
    button.setAttribute('aria-label', 'Clear search');
  });
};

// The plugin highlights the search terms of a result page with <mark>
// elements. A collapsed <details> block hides its highlights, so each closed
// block around one opens. A click on its summary keeps the theme's Details
// component in step, which an 'open' attribute alone doesn't.
export const openMarkedDetails = (root) => {
  const closed = new Set();

  root.querySelectorAll('details:not([open]) mark').forEach((mark) => {
    for (let details = mark.closest('details:not([open])'); details; details = details.parentElement?.closest('details:not([open])')) {
      closed.add(details);
    }
  });

  closed.forEach((details) => details.querySelector(':scope > summary')?.click());
};

const addsMark = (mutation) => Array.from(mutation.addedNodes).some((node) => node.nodeName === 'MARK');

const SearchBarWrapper = (props) => {
  const ref = useRef(null);

  useEffect(() => {
    const observer = new MutationObserver((mutations) => {
      if (mutations.some(addsMark)) {
        openMarkedDetails(document);
      }
    });

    observer.observe(document.body, { childList: true, subtree: true });

    return () => observer.disconnect();
  }, []);

  useEffect(() => {
    const root = ref.current;

    // The autocomplete widget redraws on every query, so the markup is
    // patched again after each change.
    const observer = new MutationObserver(() => patchSearchMarkup(root));

    patchSearchMarkup(root);
    observer.observe(root, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-owns'] });

    return () => observer.disconnect();
  }, []);

  return (
    <div ref={ref} style={{ display: 'contents' }}>
      <SearchBar {...props} />
    </div>
  );
};

export default SearchBarWrapper;
