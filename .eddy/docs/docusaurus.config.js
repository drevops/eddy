// @ts-check
// @see https://docusaurus.io/docs/api/docusaurus-config

import {darkCodeTheme, lightCodeTheme} from './src/codeThemes.js';
import installer from './src/installer.js';
import {sidebarItemsGenerator} from './src/sidebar.js';

// The release workflow sets the version. Other builds, such as the Netlify
// development site and pull request previews, send no analytics and are not
// indexed.
const isRelease = Boolean(process.env.RELEASE_VERSION);

// The docs preset, the search theme and the 'llms.txt' plugin each read the
// pages from these, so their links agree.
const DOCS_PATH = 'content';
const DOCS_ROUTE_BASE_PATH = '/';

/** @type {import('@docusaurus/types').Config} */
const config = {
  title: 'Eddy',
  tagline: 'Template for contributed Drupal modules and themes',
  favicon: 'img/favicon.svg',
  noIndex: !isRelease,

  // The release workflow sets both from the GitHub Pages settings, so a
  // custom domain needs no change here. Other builds name the development
  // site, which serves from its root.
  url: process.env.DOCS_URL || 'https://drevops-eddy-docs.netlify.app',
  baseUrl: process.env.DOCS_BASE_URL || '/',

  // GitHub Pages serves '<page>.html' at '/<page>', without the redirect that
  // a '<page>/index.html' directory page needs.
  trailingSlash: false,

  organizationName: 'drevops',
  projectName: 'eddy',

  onBrokenLinks: 'throw',
  onBrokenAnchors: 'throw',
  // Pages and docs share the site root, so a doc slug can shadow a page.
  onDuplicateRoutes: 'throw',

  i18n: {
    defaultLocale: 'en',
    locales: ['en'],
  },

  presets: [
    [
      'classic',
      /** @type {import('@docusaurus/preset-classic').Options} */
      ({
        docs: {
          routeBasePath: DOCS_ROUTE_BASE_PATH,
          sidebarPath: './sidebars.js',
          sidebarItemsGenerator,
          path: DOCS_PATH,
          editUrl: 'https://github.com/drevops/eddy/edit/main/.eddy/docs/',
        },
        blog: false,
        theme: {
          customCss: './src/css/custom.css',
        },
        gtag: isRelease ? {trackingID: 'G-LZ472DBP7Z', anonymizeIP: true} : undefined,
      }),
    ],
  ],

  plugins: [
    // Serves the installer at '/install' in a development build only. A
    // release attaches its own installer as a release asset.
    [installer, {release: isRelease}],
    [
      'docusaurus-plugin-llms',
      {
        docsDir: [{path: DOCS_PATH, routeBasePath: DOCS_ROUTE_BASE_PATH}],
        description: 'Eddy is a template for maintaining a contributed Drupal module or theme on GitHub, with CI, a local Drupal site, coding standards checks and mirroring to Drupal.org.',
        excludeImports: true,
        removeDuplicateHeadings: true,
        // The plugin drops a component with its props, and 'CommandTabs'
        // holds the commands in its props.
        preserveComponents: ['CommandTabs'],
      },
    ],
    [
      '@docusaurus/plugin-client-redirects',
      {
        redirects: [
          {from: '/continuous-integration/code-scanning', to: '/continuous-integration/audit'},
        ],
      },
    ],
  ],

  markdown: {
    hooks: {
      onBrokenMarkdownLinks: 'throw',
    },
  },

  themes: [
    [
      '@easyops-cn/docusaurus-search-local',
      /** @type {import("@easyops-cn/docusaurus-search-local").PluginOptions} */
      ({
        // @see https://github.com/easyops-cn/docusaurus-search-local#theme-options
        docsDir: DOCS_PATH,
        docsRouteBasePath: DOCS_ROUTE_BASE_PATH,
        indexBlog: false,
        hashed: true,
        highlightSearchTermsOnTargetPage: true,
        explicitSearchResultPath: true,
        // The 'noindex' robots meta of a non-release build is meant for search
        // engines, and would otherwise leave the site's own index empty.
        forceIgnoreNoIndex: true,
      }),
    ],
  ],

  themeConfig:
  /** @type {import('@docusaurus/preset-classic').ThemeConfig} */
    ({
      image: 'img/social-card.png',
      metadata: [
        {name: 'keywords', content: 'drupal, module, theme, contrib, template, scaffold, github actions, drupal.org'},
      ],
      docs: {
        sidebar: {
          hideable: true,
          autoCollapseCategories: true,
        },
      },
      navbar: {
        logo: {
          alt: 'Eddy',
          src: 'img/logo.svg',
          srcDark: 'img/logo-dark.svg',
        },
        items: [
          {
            type: 'docSidebar',
            sidebarId: 'docs',
            label: 'Docs',
            position: 'left',
          },
          {
            label: 'Download',
            href: 'https://github.com/drevops/eddy/releases/latest',
            position: 'right',
            title: 'Download the latest release',
          },
          {
            href: 'https://github.com/drevops/eddy',
            label: 'GitHub',
            position: 'right',
            title: 'View source on GitHub',
          },
          {
            type: 'search',
            position: 'right',
          },
        ],
      },
      footer: {
        style: 'dark',
        links: [
          {
            title: 'Docs',
            items: [
              {label: 'Introduction', to: '/introduction'},
              {label: 'Installation', to: '/installation'},
              {label: 'Development', to: '/development'},
              {label: 'Updating', to: '/updating'},
              {label: 'Contributing', to: '/contributing'},
            ],
          },
          {
            title: 'Project',
            items: [
              {label: 'GitHub', href: 'https://github.com/drevops/eddy'},
              {label: 'Releases', href: 'https://github.com/drevops/eddy/releases'},
              {label: 'Issues', href: 'https://github.com/drevops/eddy/issues'},
            ],
          },
          {
            title: 'Related',
            items: [
              {label: 'Tooling package', href: 'https://github.com/drevops/eddy-tooling'},
              {label: 'Vortex', href: 'https://www.vortextemplate.com'},
            ],
          },
        ],
        copyright: `Eddy version: ${process.env.RELEASE_VERSION || 'development'}<br/>Drupal is a <a class="footer__copyright-link" href="https://www.drupal.org/about/trademark">registered trademark</a> of <a class="footer__copyright-link" href="https://dri.es/">Dries Buytaert</a>.<br/>Copyright ©${new Date().getFullYear()} <a class="footer__copyright-link" href="https://www.drevops.com/">DrevOps®</a>. Built with <a class="footer__copyright-link" href="https://docusaurus.io/">Docusaurus</a>.`,
      },
      prism: {
        theme: lightCodeTheme,
        darkTheme: darkCodeTheme,
        additionalLanguages: ['bash', 'json', 'php'],
      },
      colorMode: {
        defaultMode: 'light',
        disableSwitch: false,
        respectPrefersColorScheme: true,
      },
    }),
};

export default config;
