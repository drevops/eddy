import yml from 'eslint-plugin-yml';

export default [
  ...yml.configs['flat/base'],
  {
    files: ['.github/workflows/*.yml'],
    rules: {
      // A job ID with a '-' appears in the path as 'jobs["job-id"]'.
      'yml/sort-keys': ['error', {
        pathPattern: '^jobs(\\.[\\w$]+|\\["[^"]+"\\])\\.steps\\[\\d+\\]$',
        order: ['name', 'id', 'if', 'uses', 'with', 'shell', 'working-directory', 'run', 'timeout-minutes', 'continue-on-error', 'env'],
      }],
    },
  },
];
