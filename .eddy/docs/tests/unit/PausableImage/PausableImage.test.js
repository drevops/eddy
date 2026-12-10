import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import PausableImage from '../../../src/components/PausableImage';
import { isColorModeImage } from '../../../src/components/PausableImage/PausableImage';

const ANIMATED_SVG = '<svg><style>@keyframes i{0%{opacity:0}100%{opacity:1}}</style></svg>';
const STATIC_SVG = '<svg><rect width="1" height="1"/></svg>';

describe('PausableImage', () => {
  let reducedMotion;

  beforeEach(() => {
    reducedMotion = false;
    global.fetch = jest.fn();
    URL.createObjectURL = jest.fn(() => 'blob:still');
    URL.revokeObjectURL = jest.fn();
    window.matchMedia = jest.fn((query) => ({ matches: query === '(prefers-reduced-motion: reduce)' && reducedMotion }));
  });

  afterEach(() => {
    // Unmounts first, so the component releases its copy through the mocks.
    cleanup();
    delete global.fetch;
    delete URL.createObjectURL;
    delete URL.revokeObjectURL;
    delete window.matchMedia;
  });

  const respondWith = (body, ok = true) => global.fetch.mockResolvedValue({ ok, text: () => Promise.resolve(body) });

  // Lets the fetch and every state update after it run.
  const settle = () => act(() => new Promise((resolve) => {
    setTimeout(resolve, 0);
  }));

  test.each([
    { mode: 'light', src: '/assets/images/deploy-light-1a2b.svg#gh-light-mode-only', href: '/assets/images/deploy-light-1a2b.svg' },
    { mode: 'dark', src: '/assets/images/deploy-dark-1a2b.svg#gh-dark-mode-only', href: '/assets/images/deploy-dark-1a2b.svg' },
  ])('links a $mode mode diagram to its full size file', async ({ src, href }) => {
    render(<PausableImage src={src} alt="How CI deploys." />);
    await settle();

    const link = screen.getByRole('link', { name: 'How CI deploys. Opens the full size diagram.' });

    expect(link).toHaveAttribute('href', href);
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveClass('fullSize');
    expect(link.querySelector('img')).toHaveAttribute('src', src);
    expect(global.fetch).not.toHaveBeenCalled();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });

  test('renders an image that is not an SVG as it is', async () => {
    render(<PausableImage src="/img/photo.png" alt="Photo" />);
    await settle();

    expect(screen.getByRole('img', { name: 'Photo' })).toHaveAttribute('src', '/img/photo.png');
    expect(global.fetch).not.toHaveBeenCalled();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });

  test.each([
    { name: 'an SVG without animations', mock: () => respondWith(STATIC_SVG) },
    { name: 'an SVG that fails to load', mock: () => respondWith('Not found', false) },
    { name: 'an SVG that the network drops', mock: () => global.fetch.mockRejectedValue(new Error('offline')) },
  ])('adds no control to $name', async ({ mock }) => {
    mock();

    render(<PausableImage src="/assets/images/demo.svg" alt="Demo" />);
    await settle();

    expect(global.fetch).toHaveBeenCalledWith('/assets/images/demo.svg');
    expect(screen.getByRole('img', { name: 'Demo' })).toHaveAttribute('src', '/assets/images/demo.svg');
    expect(screen.getByRole('img', { name: 'Demo' }).parentElement).not.toHaveClass('terminal');
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
    expect(URL.createObjectURL).not.toHaveBeenCalled();
  });

  test('pauses an animated SVG on a still copy and plays it again', async () => {
    respondWith(ANIMATED_SVG);

    render(<PausableImage src="/assets/images/demo.svg?v=1" alt="Demo" />);

    const image = screen.getByRole('img', { name: 'Demo' });

    expect(image.parentElement).toHaveClass('pausableImage');
    expect(image.parentElement).not.toHaveClass('terminal');

    fireEvent.click(await screen.findByRole('button', { name: 'Pause animation' }));

    expect(image.parentElement).toHaveClass('pausableImage', 'terminal');

    expect(image).toHaveAttribute('src', 'blob:still');
    expect(URL.createObjectURL.mock.calls[0][0].type).toBe('image/svg+xml');

    fireEvent.click(screen.getByRole('button', { name: 'Play animation' }));

    expect(image).toHaveAttribute('src', '/assets/images/demo.svg?v=1');
  });

  test('starts paused when the reader prefers reduced motion', async () => {
    reducedMotion = true;
    respondWith(ANIMATED_SVG);

    render(<PausableImage src="/assets/images/demo.svg" alt="Demo" />);

    expect(await screen.findByRole('button', { name: 'Play animation' })).toBeInTheDocument();
    expect(screen.getByRole('img', { name: 'Demo' })).toHaveAttribute('src', 'blob:still');
  });

  test('releases the still copy once removed', async () => {
    respondWith(ANIMATED_SVG);

    const { unmount } = render(<PausableImage src="/assets/images/demo.svg" alt="Demo" />);

    await screen.findByRole('button', { name: 'Pause animation' });
    unmount();

    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:still');
  });

  test('makes no still copy once removed before the SVG loads', async () => {
    respondWith(ANIMATED_SVG);

    const { unmount } = render(<PausableImage src="/assets/images/demo.svg" alt="Demo" />);

    unmount();
    await settle();

    expect(URL.createObjectURL).not.toHaveBeenCalled();
    expect(URL.revokeObjectURL).not.toHaveBeenCalled();
  });
});

describe('isColorModeImage', () => {
  test.each([
    { src: '/img/build-light.svg#gh-light-mode-only', expected: true },
    { src: '/img/build-dark.svg#gh-dark-mode-only', expected: true },
    { src: '/img/build.svg', expected: false },
    { src: '/img/build.svg#gh-light-mode-only-x', expected: false },
    { src: undefined, expected: false },
  ])('returns $expected for $src', ({ src, expected }) => {
    expect(isColorModeImage(src)).toBe(expected);
  });
});
