/**
 * @file
 * Tests that Jest runs the tests of a bundled theme.
 */

describe('force_crystal_admin', () => {
  it('should run the tests of a bundled theme', () => {
    expect(['force_crystal_admin']).toContain('force_crystal_admin');
  });
});
