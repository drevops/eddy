import { render, screen, waitFor } from '@testing-library/react';
import SearchBar, { openMarkedDetails, patchSearchMarkup } from '../../../src/theme/SearchBar';

// Draws a <details> block whose summary records each click and opens the
// block, as the theme's Details component does.
const detailsBlock = (html, open = false) => {
  const details = document.createElement('details');
  const clicks = [];

  details.open = open;
  details.innerHTML = `<summary>More</summary>${html}`;
  details.querySelector('summary').addEventListener('click', (event) => {
    event.preventDefault();
    clicks.push(event);
    details.open = true;
  });

  return { details, clicks };
};

describe('SearchBar', () => {
  afterEach(() => {
    jest.restoreAllMocks();
  });

  test('fills the gaps in the markup of the search plugin', () => {
    render(<SearchBar />);

    expect(screen.getByRole('combobox', { name: 'Search' })).toHaveAttribute('aria-controls', 'listbox-1');
    expect(screen.getByRole('option', { name: 'See all results' })).toHaveAttribute('href', '/search?q=port');
    expect(screen.getByRole('button', { name: 'Clear search' })).toBeInTheDocument();
  });

  test('fills the gaps in markup that a query draws later', async () => {
    render(<SearchBar />);

    const link = document.createElement('a');

    link.href = '/search?q=webserver';
    link.textContent = 'See all 31 results';
    screen.getByRole('listbox').append(link);

    await waitFor(() => expect(link).toHaveAttribute('role', 'option'));
  });

  test('links the combobox once the widget names its listbox', async () => {
    render(<SearchBar />);

    const input = document.createElement('input');

    input.setAttribute('role', 'combobox');
    screen.getByRole('listbox').before(input);
    input.setAttribute('aria-owns', 'listbox-2');

    await waitFor(() => expect(input).toHaveAttribute('aria-controls', 'listbox-2'));
  });

  test('opens a collapsed block when the plugin highlights a term in it', async () => {
    render(<SearchBar />);

    const { details } = detailsBlock('<p>The signing key fingerprint</p>');

    document.body.append(details);

    const mark = document.createElement('mark');

    mark.textContent = 'fingerprint';
    details.querySelector('p').append(mark);

    await waitFor(() => expect(details.open).toBe(true));

    details.remove();
  });

  test('leaves collapsed blocks closed on other changes to the page', async () => {
    render(<SearchBar />);

    const { details, clicks } = detailsBlock('<p>The signing key</p>');

    document.body.append(details);
    details.querySelector('p').append(document.createElement('span'));

    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(clicks).toHaveLength(0);

    details.remove();
  });

  test('stops watching the markup and the page once removed', () => {
    const disconnect = jest.spyOn(MutationObserver.prototype, 'disconnect');
    const { unmount } = render(<SearchBar />);

    unmount();

    expect(disconnect).toHaveBeenCalledTimes(2);
  });
});

describe('openMarkedDetails', () => {
  test.each([
    { name: 'opens a closed block with a highlight', html: '<mark>key</mark>', open: false, expected: 1 },
    { name: 'leaves an open block alone', html: '<mark>key</mark>', open: true, expected: 0 },
    { name: 'leaves a closed block without a highlight alone', html: '<p>key</p>', open: false, expected: 0 },
    { name: 'opens a block once for several highlights', html: '<mark>key</mark> and <mark>key</mark>', open: false, expected: 1 },
  ])('$name', ({ html, open, expected }) => {
    const root = document.createElement('div');
    const { details, clicks } = detailsBlock(html, open);

    root.append(details);
    openMarkedDetails(root);

    expect(clicks).toHaveLength(expected);
  });

  test('opens every closed block around a highlight', () => {
    const root = document.createElement('div');
    const inner = detailsBlock('<mark>key</mark>');
    const outer = detailsBlock('');

    outer.details.append(inner.details);
    root.append(outer.details);
    openMarkedDetails(root);

    expect(inner.clicks).toHaveLength(1);
    expect(outer.clicks).toHaveLength(1);
  });

  test('skips a block without a summary', () => {
    const root = document.createElement('div');

    root.innerHTML = '<details><mark>key</mark></details>';

    expect(() => openMarkedDetails(root)).not.toThrow();
    expect(root.querySelector('details').open).toBe(false);
  });
});

describe('patchSearchMarkup', () => {
  test('marks the no-results message as a disabled option', () => {
    const root = document.createElement('div');

    root.innerHTML = '<span role="listbox"><span class="noResults_l6Q3"><span class="noResultsIcon_EBY5"></span><span>No results</span></span></span>';
    patchSearchMarkup(root);

    const message = root.querySelector('.noResults_l6Q3');

    expect(message).toHaveAttribute('role', 'option');
    expect(message).toHaveAttribute('aria-disabled', 'true');
    expect(root.querySelector('.noResultsIcon_EBY5')).not.toHaveAttribute('role');
  });

  test.each([
    { name: 'keeps an existing aria-controls', html: '<input role="combobox" aria-owns="a" aria-controls="b">', selector: 'input', attribute: 'aria-controls', expected: 'b' },
    { name: 'skips a combobox without a listbox', html: '<input role="combobox">', selector: 'input', attribute: 'aria-controls', expected: null },
    { name: 'keeps the role of a link that has one', html: '<div role="listbox"><a href="/" role="button">x</a></div>', selector: 'a', attribute: 'role', expected: 'button' },
    { name: 'skips a link outside a listbox', html: '<a href="/">x</a>', selector: 'a', attribute: 'role', expected: null },
    { name: 'skips a no-results message outside a listbox', html: '<span class="noResults_l6Q3">No results</span>', selector: 'span', attribute: 'role', expected: null },
    { name: 'keeps an existing clear button label', html: '<button class="searchClearButton_qk4g" aria-label="Reset">✕</button>', selector: 'button', attribute: 'aria-label', expected: 'Reset' },
    { name: 'skips other buttons', html: '<button class="searchHint">K</button>', selector: 'button', attribute: 'aria-label', expected: null },
  ])('$name', ({ html, selector, attribute, expected }) => {
    const root = document.createElement('div');

    root.innerHTML = html;
    patchSearchMarkup(root);

    expect(root.querySelector(selector).getAttribute(attribute)).toBe(expected);
  });
});
