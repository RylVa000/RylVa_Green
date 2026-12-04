"use strict";

window.RylvaWishlistLiveRepository = (() =>
{
  if (!window.RylvaBackend)
  {
    return null;
  }

  const channel = window.RylvaBackend.channel("/api/wishlist");
  const codes = {
    AUTHENTICATION_REQUIRED: "session",
    ACCESS_DENIED: "denied",
    WISHLIST_SESSION_CHANGED: "session",
    CSRF_EXPIRED: "csrf",
    RATE_LIMITED: "rateLimited"
  };
  let previous = Promise.resolve();
  let initial = null;
  let revision = 0;

  function serialize(read)
  {
    const request = previous.then(read).then((result) => ({ ...result, revision: ++revision })).catch((error) =>
    {
      error.code = codes[error.code] || error.code;
      throw error;
    });
    previous = request.catch(() => {});
    return request;
  }

  async function getSession()
  {
    initial = await serialize(() => channel.loadConfiguration({ force: true }));
    return initial.owner ? { mode: "account", owner: initial.owner, preview: false }
      : { mode: "guest", owner: "guest", preview: false };
  }

  async function reconcile(_, operation)
  {
    const result = await serialize(() => channel.loadConfiguration({ force: true }));
    if (result.owner !== operation.owner)
    {
      throw Object.assign(new Error("Akun berubah. Muat ulang Wishlist."), { code: "session" });
    }
    const saved = new Set(result.items.map((item) => item.productId));
    const accepted = operation.items?.filter((item) => saved.has(item.productId)).map((item) => item.productId);
    return { ...result, outcome: "confirmed", accepted };
  }

  async function loadProducts()
  {
    const store = window.RylvaWishlistStore;
    await store.ready;
    const ids = store.snapshot().items.map((item) => item.productId);
    const products = [];
    const categoryNames = {};
    for (let offset = 0; offset < ids.length; offset += 24)
    {
      const subset = ids.slice(offset, offset + 24);
      const data = await window.RylvaPublicCatalog.request("/api/catalog?limit=24&ids=" + subset.join(","));
      products.push(...data.products.map((product) => ({ ...product,
        categories: product.primaryCategory ? [product.primaryCategory] : [],
        purchasable: true })));
      for (const category of data.metadata.categories)
      {
        categoryNames[category.slug] = category.name;
      }
    }
    return { products, categoryNames };
  }

  const cart = window.RylvaCartLiveRepository;
  return {
    live: true,
    scenario: "normal",
    guestKey: "rylva-wishlist-catalog-guest-v1",
    loadProducts,
    readCart: cart.load,
    add: (productId) => cart.add(productId, null, 1),
    remove: (lineId) => cart.mutate(lineId, null),
    adapter: {
      getSession,
      load: () => Promise.resolve(initial),
      reconcile,
      setSaved: ({ owner, productId, desired }) => serialize(() => channel.request("/api/wishlist/save", { owner, productId, desired })),
      mergeGuest: ({ owner, items }) => serialize(() => channel.request("/api/wishlist/merge",
        { owner, items: items.slice(0, 100).map(({ productId }) => productId) }))
    }
  };
})();
