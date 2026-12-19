const fs = require('fs');
const path = require('path');

// Discover the js/ directory of each custom extension and of each extension
// that it bundles in its modules/ or themes/ directory.
const dirs = ['web/modules/custom', 'web/themes/custom'];
const bundledDirs = ['modules', 'themes'];
const roots = [];

const addJsDir = (extensionDir) => {
  const jsDir = path.join(extensionDir, 'js');
  if (fs.existsSync(jsDir)) {
    roots.push(jsDir);
  }
};

dirs.forEach((dir) => {
  if (fs.existsSync(dir)) {
    fs.readdirSync(dir).forEach((name) => {
      const extensionDir = path.resolve(dir, name);
      addJsDir(extensionDir);

      bundledDirs.forEach((bundledDir) => {
        const parentDir = path.join(extensionDir, bundledDir);
        if (fs.existsSync(parentDir) && fs.statSync(parentDir).isDirectory()) {
          fs.readdirSync(parentDir).forEach((bundledName) => {
            addJsDir(path.join(parentDir, bundledName));
          });
        }
      });
    });
  }
});

module.exports = {
  // V8 coverage tracks only files inside rootDir, and the sources load from
  // their real paths outside the build directory, so anchor at the project
  // root rather than the build directory.
  rootDir: path.resolve(__dirname, '..'),
  testEnvironment: 'jsdom',
  roots,
  testMatch: ['**/*.test.js'],
  testPathIgnorePatterns: ['/node_modules/', '/vendor/'],
  collectCoverage: true,
  coverageProvider: 'v8',
  coveragePathIgnorePatterns: ['/node_modules/', '/vendor/', '\\.test\\.js$'],
  coverageDirectory: path.resolve(__dirname, '../.logs/coverage/jest'),
  coverageReporters: [
    'text',
    ['html', { subdir: '.coverage-html' }],
    ['cobertura', { file: 'cobertura.xml' }],
  ],
  modulePaths: [path.resolve(__dirname, 'node_modules')],
};
