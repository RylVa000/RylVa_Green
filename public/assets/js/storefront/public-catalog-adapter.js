"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true")
  {
    return;
  }
  const emptyCart = () => ({ items: [], revision: 0, mode: "guest", limits: { perProduct: 20 } });
  const liveCart = window.RylvaCartLiveRepository;
  const unavailable = async () =>
  {
    throw new Error("Pembelian belum tersedia. Anda tetap dapat menjelajahi koleksi.");
  };
  async function request(endpoint, signal)
  {
    const url = window.RylvaQueryRouting?.physicalUrl(endpoint) || endpoint;
    try
    {
      const response = await fetch(url,
        {
          mode: "same-origin",
          credentials: "same-origin",
          cache: "no-store",
          signal: signal || AbortSignal.timeout(15000),
          headers: { Accept: "application/json" }
        });
      const data = await response.json().catch((error) =>
      {
        if (!(error instanceof SyntaxError))
        {
          throw error;
        }
        return null;
      });
      if (!response.ok || !data)
      {
        const message = response.status === 401
          ? "Muat ulang halaman dan masuk kembali dengan akun peninjau hosting."
          : "Koleksi belum dapat dimuat. Coba lagi.";
        throw Object.assign(new Error(data?.error?.message || message),
          { code: data?.error?.code, status: response.status });
      }
      for (const product of [...(data.products || []), ...(data.product ? [data.product] : [])])
      {
        product.image = window.RylvaQueryRouting?.physicalUrl(product.image) || product.image;
        for (const photo of product.gallery || [])
        {
          photo.src = window.RylvaQueryRouting?.physicalUrl(photo.src) || photo.src;
        }
      }
      return data;
    }
    catch (error)
    {
      if (error.name === "TimeoutError")
      {
        error.code = "timeout";
      }
      else if (!navigator.onLine)
      {
        error.code = "offline";
      }
      throw error;
    }
  }
  const groups =
  {
    plants: { domain: "TANAMAN_HIAS", name: "Tanaman Hias" },
    bouquet: { domain: "FLORIST_DAN_BUKET", name: "Buket Bunga" },
    pots: { domain: "POT_DAN_VAS", name: "Pot & Vas" },
    media: { domain: "MEDIA_TANAM", name: "Media Tanam" },
    nutrients: { domain: "PUPUK_DAN_PERAWATAN", name: "Pupuk & Nutrisi" },
    tools: { domain: "ALAT_BERKEBUN", name: "Alat Berkebun" },
    seeds: { domain: "BENIH_DAN_BIJI", name: "Benih & Bibit" },
    accessories: { domain: "PERLENGKAPAN_DEKORASI", name: "Aksesori Berkebun" }
  };
  let catalogCategories = [];
  function categoryUrl(id)
  {
    const alias = { indoor: "plants", outdoor: "plants", custom: "bouquet" }[id] || id;
    const group = groups[alias];
    let target = "/pages/public/category.html";
    if (group)
    {
      target += "?domain=" + group.domain;
    }
    else if (alias === "terrarium")
    {
      const category = catalogCategories.find((item) => /terrarium|moss/i.test(item.name || "") || /terrarium|moss/i.test(item.slug || ""));
      target = category ? target + "?category=" + encodeURIComponent(category.slug)
        : "/pages/public/catalog.html?q=terrarium";
    }
    else if (catalogCategories.some((item) => item.slug === id))
    {
      target += "?category=" + encodeURIComponent(id);
    }
    return window.RylvaQueryRouting?.physicalUrl(target) || target;
  }
  function updateHomeCategoryCircles()
  {
    const indoorCircle = document.querySelector('.home-category[data-home-collection="indoor"], .home-category[data-home-collection="plants"]');
    if (indoorCircle)
    {
      indoorCircle.dataset.homeCollection = "plants";
      indoorCircle.dataset.storefrontCategory = "plants";
      const titleEl = indoorCircle.querySelector(".home-category-title");
      const subEl = indoorCircle.querySelector(".home-category-subtitle");
      if (titleEl)
      {
        titleEl.textContent = "Tanaman Hias";
      }
      if (subEl)
      {
        subEl.textContent = "Indoor & outdoor";
      }
      if (indoorCircle.tagName === "A")
      {
        indoorCircle.href = categoryUrl("plants");
      }
    }
    const outdoorCircle = document.querySelector('.home-category[data-home-collection="outdoor"], .home-category[data-home-collection="tools"]');
    if (outdoorCircle)
    {
      outdoorCircle.dataset.homeCollection = "tools";
      outdoorCircle.dataset.storefrontCategory = "tools";
      const titleEl = outdoorCircle.querySelector(".home-category-title");
      const subEl = outdoorCircle.querySelector(".home-category-subtitle");
      const imgEl = outdoorCircle.querySelector(".home-category-picture img");
      if (titleEl)
      {
        titleEl.textContent = "Alat Berkebun";
      }
      if (subEl)
      {
        subEl.textContent = "Sekop, gunting, semprotan";
      }
      if (imgEl)
      {
        imgEl.src = "/assets/images/homepage/category-tools.webp";
      }
      if (outdoorCircle.tagName === "A")
      {
        outdoorCircle.href = categoryUrl("tools");
      }
    }
  }
  function applyMetadata(metadata)
  {
    catalogCategories = metadata.categories || [];
    const registry = window.RylvaStorefrontCategories;
    registry.url = categoryUrl;
    registry.navigation["Pupuk & Nutrisi"] = "nutrients";
    updateHomeCategoryCircles();
    document.querySelectorAll("[data-storefront-category], [data-category-choice]").forEach((link) =>
    {
      const id = link.dataset.homeCollection
        || (link.textContent.trim() === "Pupuk & Nutrisi" ? "nutrients"
          : link.dataset.storefrontCategory || link.dataset.categoryChoice);
      link.dataset.storefrontCategory = id;
      link.hidden = false;
      if (link.tagName === "A")
      {
        link.href = categoryUrl(id);
      }
    });
    document.querySelectorAll("a.home-category[data-home-collection]").forEach((link) =>
    {
      const id = link.dataset.homeCollection;
      if (id && id !== "all")
      {
        link.href = categoryUrl(id);
      }
    });
    document.querySelectorAll("[data-storefront-page]").forEach((link) =>
    {
      const id = registry.navigation[link.dataset.storefrontPage];
      if (id && link.tagName === "A")
      {
        link.href = categoryUrl(id);
      }
    });
  }
  applyMetadata({ categories: [] });
  const adapter = { request, applyMetadata, categoryUrl, groups, isLiveCatalog: true, commerceAvailable: Boolean(liveCart),
    readCart: liveCart ? liveCart.load : unavailable,
    remove: liveCart ? (lineId) => liveCart.mutate(lineId, null) : unavailable,
    add: liveCart ? (productId, variantId = null) => liveCart.add(productId, variantId, 1) : unavailable,
    inspect: unavailable, quote: unavailable,
    async load()
    {
      const [data, cart, offersResponse] = await Promise.all([
        request("/api/catalog?limit=12"),
        liveCart?.load().catch(() => null),
        request("/api/home-offers").catch(() => ({ offers: [] }))
      ]);
      applyMetadata(data.metadata);
      const offers = (offersResponse?.offers || []).map((offer) => ({
        ...offer,
        imageUrl: window.RylvaQueryRouting?.physicalUrl(offer.imageUrl) || offer.imageUrl,
        href: window.RylvaQueryRouting?.physicalUrl(offer.logicalHref || offer.href) || offer.href
      }));
      return { ...data, cart, offers };
    }
  };
  window.RylvaPublicCatalog = adapter;
  window.RylvaHomepageAdapter = adapter;
  const staffPublished = new URLSearchParams(location.search).get("preview") === "staff-published";
  window.RylvaProductDetailAdapter ||= {
    ...adapter,
    commerceAvailable: Boolean(liveCart) && !staffPublished,
    guestKey: liveCart?.guestKey,
    readCart: liveCart && !staffPublished ? liveCart.load : adapter.readCart,
    add: liveCart && !staffPublished
      ? (product, variantId, quantity) => liveCart.add(product.productId, product.hasVariants ? variantId : null, quantity)
      : unavailable,
    remove: liveCart && !staffPublished ? (lineId) => liveCart.mutate(lineId, null) : unavailable,
    async quote(postcode, { weightGrams, couriers, destinationId })
    {
      const fetchRate = (courier) =>
      {
        const query = new URLSearchParams({ action: "rates", postal_code: postcode, weight_gram: String(weightGrams), courier });
        if (destinationId)
        {
          query.set("destination_id", destinationId);
        }
        return request("/api_shipping.php?" + query);
      };
      const [first] = await Promise.allSettled([fetchRate(couriers[0])]);
      if (first.status === "fulfilled" && first.value.need_area_selection)
      {
        return first.value;
      }
      const outcomes = [first, ...await Promise.allSettled(couriers.slice(1).map(fetchRate))];
      const quotes = outcomes.filter((outcome) => outcome.status === "fulfilled");
      const selection = quotes.find(({ value }) => value.need_area_selection);
      if (selection)
      {
        return selection.value;
      }
      if (!quotes.length)
      {
        throw outcomes[0].reason;
      }
      return {
        services: quotes.flatMap(({ value }) => value.data.rates.map((rate) =>
        ({ name: rate.name + " · " + rate.service, eta: rate.eta, price: rate.cost }))),
        partial: quotes.length !== outcomes.length,
        expired: quotes.some(({ value }) => value.source === "cache_expired")
      };
    },
    async load(slug)
    {
      try
      {
        const data = await request("/api/catalog/product?slug=" + encodeURIComponent(slug));
        applyMetadata(data.metadata);
        const cart = liveCart && !staffPublished ? await liveCart.load().catch(() => null) : emptyCart();
        return { ...data, cart };
      }
      catch (error)
      {
        if (error.status === 404)
        {
          return { product: null, cart: emptyCart(), preview: false };
        }
        throw error;
      }
    }
  };
  const note = document.getElementById("storefront-preview-note");
  if (note)
  {
    note.hidden = true;
  }
  const title = document.getElementById("home-trending-title");
  if (title)
  {
    title.textContent = "Pilihan Koleksi RylVa";
    document.getElementById("home-recommendations-title").textContent = "Jelajahi Produk Lainnya";
    document.querySelectorAll('[data-home-filter]:not([data-home-filter="all"])').forEach((control) => control.hidden = true);
  }
  window.RylvaStorefrontCartBadge.update(0);
})();
