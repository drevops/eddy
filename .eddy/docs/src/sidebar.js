export const OVERVIEW_LABEL = 'Overview';

// A category linked to its index doc opens that doc on a click of its label
// but only expands on a click of its caret. Moving the doc into the category
// as its first item makes every category label expand only.
export const withOverviews = (items) => items.map((item) => {
  if (item.type !== 'category') {
    return item;
  }

  const { link, ...category } = item;
  const children = withOverviews(item.items);

  if (link?.type !== 'doc') {
    return { ...item, items: children };
  }

  return { ...category, items: [{ type: 'doc', id: link.id, label: OVERVIEW_LABEL }, ...children] };
});

export const sidebarItemsGenerator = async ({ defaultSidebarItemsGenerator, ...args }) => withOverviews(await defaultSidebarItemsGenerator(args));
