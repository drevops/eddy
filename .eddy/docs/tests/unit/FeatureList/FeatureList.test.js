import { render, screen } from '@testing-library/react';
import FeatureList, { Feature } from '../../../src/components/FeatureList';

describe('FeatureList', () => {
  test('renders each feature with its heading and body in order', () => {
    const { container } = render(
      <FeatureList>
        <Feature>
          <h3>Tests</h3>
          <p>PHPUnit and Jest.</p>
        </Feature>
        <Feature>
          <h3>Deployment</h3>
          <p>Mirrors to Drupal.org.</p>
        </Feature>
      </FeatureList>,
    );

    const list = container.firstChild;

    expect(list).toHaveClass('featureList');
    expect(list.children).toHaveLength(2);
    expect(Array.from(list.children).every((feature) => feature.classList.contains('feature'))).toBe(true);
    expect(screen.getAllByRole('heading', { level: 3 }).map((heading) => heading.textContent)).toEqual(['Tests', 'Deployment']);
    expect(list.children[1]).toHaveTextContent('Mirrors to Drupal.org.');
  });
});
