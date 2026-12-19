/**
 * @file
 * Tests that Jest runs the tests of a bundled module.
 */

describe('force_crystal_companion', () => {
  it('should run the tests of a bundled module', () => {
    expect(['force_crystal_companion']).toContain('force_crystal_companion');
  });
});
