"use strict";

(() =>
{
  const adapter = window.RylvaPublicCatalog;
  const grid = document.getElementById("catalog-products");
  if (!adapter || !grid)
  {
    return;
  }
  const { escapeHtml, render: card } = window.RylvaProductCard;
  const form = document.getElementById("catalog-filters");
  const search = document.getElementById("storefront-search-input");
  const sort = document.getElementById("catalog-sort");
  const count = document.getElementById("catalog-result-count");
  const feedback = document.getElementById("catalog-feedback");
  const more = document.getElementById("catalog-load-more");
  const parameters = new URLSearchParams(location.search);
  const categoryPage = location.pathname.endsWith("/category.html") || parameters.get("route")?.endsWith("/category.html");
  const collection = document.body.dataset.collection === "new" ? "new" : document.body.dataset.collection === "promo" ? "offers" : "all";
  const defaultSort = collection === "new" ? "newest" : "featured";
  const fixedCategory = categoryPage ? parameters.get("category") : null;
  const savedOnly = parameters.get("saved") === "1";
  let savedIds = "";
  const fixedDomain = categoryPage ? parameters.get("domain") : null;
  let metadata = null;
  let products = [];
  let adding = false;
  let page = 1;
  let total = 0;
  let hasMore = false;
  let version = 0;
  let timer;
  let controller;
  let restoreCount = Math.min(120, Math.max(6, Number(parameters.get("loaded")) || 6));
  const selected = new URLSearchParams();
  if (savedOnly)
  {
    document.getElementById("catalog-title").textContent = "Wishlist";
    document.title = "Wishlist | RylVa Green";
    document.querySelector(".catalog-heading p").textContent = "Produk yang Anda simpan sementara di tab ini.";
  }
  for (const [key, value] of parameters)
  {
    if (["q", "category", "domain", "minPrice", "maxPrice", "discount", "available", "sort"].includes(key) || /^attributes\[\d+\]$/.test(key))
    {
      selected.set(key, value);
    }
  }
  for (const [oldName, newName] of [["min_price", "minPrice"], ["max_price", "maxPrice"]])
  {
    if (parameters.has(oldName))
    {
      selected.set(newName, parameters.get(oldName));
    }
  }
  if (parameters.has("category"))
  {
    selected.set("category", [...new Set(parameters.getAll("category").flatMap((value) => value.split(",")))].join(","));
  }
  if (fixedCategory)
  {
    selected.set("category", fixedCategory);
  }
  const attributeGroup = document.createElement("fieldset");
  attributeGroup.id = "catalog-live-attributes";
  attributeGroup.dataset.filterGroup = "attributes";
  attributeGroup.innerHTML = "<legend>Spesifikasi produk</legend>";
  form.append(attributeGroup);
  const attributeSection = document.createElement("button");
  attributeSection.type = "button";
  attributeSection.dataset.filterSection = "attributes";
  attributeSection.setAttribute("aria-controls", attributeGroup.id);
  attributeSection.textContent = "Spesifikasi";
  document.querySelector(".catalog-filter-navigation").append(attributeSection);
  const controls = window.RylvaCatalogControls.init({ beforeNavigate: () => writeUrl(),
    onSort: (value) =>
    {
      sort.value = value;
      changed();
    }, onReset: () => reset() });
  const sentinel = document.getElementById("catalog-scroll-sentinel");
  const observer = typeof IntersectionObserver === "function" ? new IntersectionObserver((entries) =>
  {
    if (entries.some((entry) => entry.isIntersecting) && hasMore
      && grid.getAttribute("aria-busy") === "false" && !controls.isOpen())
    {
      load(true);
    }
  }, { rootMargin: "0px 0px 120px 0px" }) : null;
  window.RylvaHomepageHeader.init({ readCart: adapter.readCart, removeItem: adapter.remove,
    onCartChange: (snapshot) => window.RylvaStorefrontCartBadge.update(snapshot.items.reduce((total, item) => total + item.quantity, 0)), openDetail: (slug) => window.RylvaProductNavigation.open(slug),
    openSaved: () => undefined, browseCollection: () => reset() });
  function writeUrl()
  {
    const url = new URL(location.href);
    for (const key of [...url.searchParams.keys()])
    {
      if (["q", "category", "domain", "minPrice", "maxPrice", "min_price", "max_price", "discount", "available", "sort", "page", "loaded", "saved"].includes(key)
        || key.startsWith("attributes["))
      {
        url.searchParams.delete(key);
      }
    }
    selected.forEach((value, key) => url.searchParams.set(key, value));
    if (savedOnly)
    {
      url.searchParams.set("saved", "1");
    }
    if (products.length > 6)
    {
      url.searchParams.set("loaded", String(products.length));
    }
    history.replaceState(history.state, "", url);
    controls.rememberUrl();
  }
  function addMetadata(data)
  {
    metadata = data;
    adapter.applyMetadata(data);
    const categoryGroup = document.getElementById("catalog-group-category");
    categoryGroup.innerHTML = '<legend>Kategori</legend>' + data.categories.map((category) => `
      <label class="catalog-choice">
        <input type="checkbox" name="category" value="${escapeHtml(category.slug)}">
        <span>${escapeHtml(category.name)}</span>
      </label>`).join("");
    let attributes = document.getElementById("catalog-live-attributes");
    if (!attributes)
    {
      attributes = document.createElement("fieldset");
      attributes.id = "catalog-live-attributes";
      attributes.innerHTML = "<legend>Spesifikasi produk</legend>";
      form.append(attributes);
    }
    for (const attribute of data.attributes)
    {
      const label = document.createElement("label");
      label.className = "catalog-live-attribute";
      const caption = document.createElement("span");
      caption.textContent = attribute.name + (attribute.unit ? " (" + attribute.unit + ")" : "");
      const choices = attribute.options.length ? attribute.options : attribute.type === "BOOLEAN" ? [{ id: "1", name: "Ya" }, { id: "0", name: "Tidak" }] : null;
      const input = document.createElement(choices ? "select" : "input");
      input.name = `attributes[${attribute.id}]`;
      if (choices)
      {
        input.append(new Option("Semua", ""), ...choices.map((option) => new Option(option.name, option.id)));
      }
      else
      {
        input.type = "text";
        input.maxLength = 255;
        input.placeholder = attribute.type.startsWith("ANGKA") ? "Nilai tepat, misalnya 15" : "Nilai spesifikasi";
      }
      label.append(caption, input);
      attributes.append(label);
    }
    if (data.attributes.length === 0)
    {
      const message = document.createElement("p");
      message.textContent = "Belum ada filter spesifikasi tambahan.";
      attributes.append(message);
    }
    if (categoryPage)
    {
      const category = fixedDomain ? Object.values(adapter.groups).find((item) => item.domain === fixedDomain)
        : data.categories.find((item) => item.slug === fixedCategory);
      const directory = document.getElementById("category-directory");
      directory.replaceChildren();
      document.getElementById("category-image").hidden = true;
      if (!fixedCategory && !fixedDomain)
      {
        document.getElementById("catalog-title").textContent = "Kategori Produk";
        document.getElementById("category-description").textContent = "Pilih kategori untuk menjelajahi koleksi.";
        for (const category of data.categories)
        {
          const link = document.createElement("a");
          link.className = "home-button";
          link.href = window.RylvaQueryRouting?.physicalUrl("/pages/public/category.html?category=" + category.slug)
            || "/pages/public/category.html?category=" + category.slug;
          link.textContent = category.name;
          directory.append(link);
        }
        directory.hidden = false;
        document.getElementById("category-results").hidden = true;
      }
      else
      {
        document.body.classList.remove("category-directory-page");
        directory.hidden = true;
        document.getElementById("category-results").hidden = false;
        document.getElementById("catalog-filter-panel").hidden = false;
        document.querySelector(".catalog-sort").hidden = false;
        document.getElementById("catalog-title").textContent = category?.name || "Kategori tidak ditemukan";
        document.title = (category?.name || "Kategori tidak ditemukan") + " | RylVa Green";
        document.getElementById("category-description").textContent = category?.description || (category ? "Jelajahi produk dalam kategori " + category.name + "." : "Pilih kategori lain untuk melanjutkan.");
        document.getElementById("category-breadcrumb").textContent = category?.name || "Tidak tersedia";
        categoryGroup.hidden = true;
      }
    }
    synchronize();
  }
  function synchronize()
  {
    search.value = selected.get("q") || "";
    sort.value = selected.get("sort") || defaultSort;
    for (const input of form.querySelectorAll("input, select"))
    {
      const key = { min_price: "minPrice", max_price: "maxPrice" }[input.name] || input.name;
      if (input.type === "checkbox" || input.type === "radio")
      {
        input.checked = input.name === "category" ? (selected.get("category") || "").split(",").includes(input.value)
          : (selected.get(key) || (input.name === "discount" ? "0" : "")) === input.value;
      }
      else
      {
        input.value = selected.get(key) || "";
      }
    }
  }
  function render()
  {
    window.RylvaWishlistStore.registerProducts(products);
    const emptyWishlist = savedOnly && window.RylvaWishlistStore.snapshot().items.length === 0;
    const catalogUrl = window.RylvaQueryRouting?.physicalUrl("/pages/public/catalog.html") || "/pages/public/catalog.html";
    grid.innerHTML = products.length ? products.map((product) => card(product, { pending: adding })).join("")
      : emptyWishlist ? `<div class="home-empty"><h2>Wishlist masih kosong</h2><p>Simpan produk yang Anda suka lewat ikon hati.</p><a class="home-button" href="${escapeHtml(catalogUrl)}">Jelajahi Katalog</a></div>`
        : '<div class="home-empty"><h2>Belum ada produk yang sesuai</h2><p>Coba kata kunci lain atau kurangi filter.</p><button class="home-button" type="button" data-catalog-action="reset">Reset Pilihan</button></div>';
    window.RylvaWishlistStore.synchronize();
    count.textContent = total ? `Menampilkan ${products.length} dari ${total} produk` : "0 produk ditemukan";
    more.hidden = !hasMore;
    more.querySelector("button").disabled = false;
    sentinel.hidden = !hasMore;
    observer?.unobserve(sentinel);
    if (hasMore)
    {
      observer?.observe(sentinel);
    }
    document.getElementById("catalog-list-end").hidden = !products.length || hasMore;
    document.getElementById("catalog-load-more-status").textContent = "Tampilkan produk berikutnya.";
    controls.update({ count: total, filterCount: selected.size, sortValue: sort.value });
  }
  async function load(append = false)
  {
    const requestVersion = ++version;
    controller?.abort();
    controller = new AbortController();
    grid.setAttribute("aria-busy", "true");
    feedback.hidden = true;
    if (!append)
    {
      page = 1;
      products = [];
      more.hidden = true;
      sentinel.hidden = true;
      observer?.unobserve(sentinel);
      grid.innerHTML = '<div class="catalog-loading" role="status">Memuat produk…</div>';
      count.textContent = "Memuat produk…";
    }
    const query = new URLSearchParams(selected);
    if (savedOnly)
    {
      await window.RylvaWishlistStore.ready;
      savedIds = window.RylvaWishlistStore.snapshot().items.map((item) => item.productId).slice(0, 100).join(",");
      query.set("ids", savedIds);
    }
    query.set("limit", "6");
    query.set("page", String(append ? page + 1 : 1));
    query.set("collection", collection);
    try
    {
      const signal = AbortSignal.any([controller.signal, AbortSignal.timeout(15000)]);
      const data = await adapter.request("/api/catalog?" + query, signal);
      if (requestVersion !== version)
      {
        return;
      }
      if (!metadata)
      {
        addMetadata(data.metadata);
      }
      if (!append)
      {
        while (data.hasMore && data.products.length < restoreCount)
        {
          query.set("page", String(data.page + 1));
          const next = await adapter.request("/api/catalog?" + query, signal);
          if (requestVersion !== version)
          {
            return;
          }
          data.products.push(...next.products.filter((item) => !data.products.some((old) => old.productId === item.productId)));
          data.page = next.page;
          data.hasMore = next.hasMore;
        }
        restoreCount = 6;
      }
      products = append ? [...products, ...data.products.filter((item) => !products.some((old) => old.productId === item.productId))] : data.products;
      total = data.total;
      page = data.page;
      hasMore = data.hasMore;
      render();
      writeUrl();
      window.RylvaProductNavigation.restore();
    }
    catch (error)
    {
      if (requestVersion !== version)
      {
        return;
      }
      feedback.textContent = error.message || "Koleksi belum dapat dimuat. Coba lagi.";
      feedback.hidden = false;
      feedback.setAttribute("role", "alert");
      if (!append)
      {
        grid.innerHTML = '<div class="home-empty"><h2>Koleksi belum dapat dimuat</h2><button class="home-button" type="button" data-catalog-action="retry">Coba Lagi</button></div>';
        count.textContent = "Koleksi belum dimuat";
      }
    }
    finally
    {
      if (requestVersion === version)
      {
        grid.setAttribute("aria-busy", "false");
        more.querySelector("button").disabled = false;
      }
    }
  }
  function changed()
  {
    selected.delete("category");
    const categories = [...form.querySelectorAll('[name="category"]:checked')].map((input) => input.value);
    if (fixedCategory || categories.length)
    {
      selected.set("category", fixedCategory || categories.join(","));
    }
    selected.set("sort", sort.value);
    selected.set("q", search.value.trim().slice(0, 100));
    for (const input of form.querySelectorAll("input:not([name='category']), select"))
    {
      const key = { min_price: "minPrice", max_price: "maxPrice" }[input.name] || input.name;
      if ((input.type === "checkbox" || input.type === "radio") && !input.checked)
      {
        continue;
      }
      const value = input.value.trim().replace(key.endsWith("Price") ? /[.\s]/g : /$^/, "");
      value ? selected.set(key, value) : selected.delete(key);
    }
    if (!form.elements.available.checked)
    {
      selected.delete("available");
    }
    const minimum = selected.get("minPrice");
    const maximum = selected.get("maxPrice");
    const invalidPrice = [minimum, maximum].some((value) => value !== null && !/^\d{1,13}$/.test(value))
      || (minimum !== null && maximum !== null && Number(minimum) > Number(maximum));
    const priceError = document.getElementById("catalog-price-error");
    priceError.hidden = !invalidPrice;
    priceError.textContent = "Gunakan harga rupiah bulat dan minimum tidak melebihi maksimum.";
    clearTimeout(timer);
    if (invalidPrice)
    {
      return;
    }
    timer = setTimeout(() =>
    {
      writeUrl();
      load();
    }, 250);
  }
  function reset()
  {
    clearTimeout(timer);
    for (const key of [...selected.keys()])
    {
      selected.delete(key);
    }
    if (fixedCategory)
    {
      selected.set("category", fixedCategory);
    }
    if (fixedDomain)
    {
      selected.set("domain", fixedDomain);
    }
    synchronize();
    writeUrl();
    load();
  }
  window.RylvaWishlistStore.bind(
  {
    onChange: (state) =>
    {
      const currentIds = state.items.map((item) => item.productId).slice(0, 100).join(",");
      if (savedOnly && metadata && currentIds !== savedIds)
      {
        load();
      }
    },
    root: grid,
    onMessage: (message) =>
    {
      feedback.textContent = message;
      feedback.setAttribute("role", "status");
      feedback.hidden = false;
    }
  });
  form.addEventListener("submit", (event) => event.preventDefault());
  form.addEventListener("change", changed);
  form.addEventListener("input", (event) =>
  {
    if (!["radio", "checkbox"].includes(event.target.type))
    {
      changed();
    }
  });
  search.addEventListener("input", changed);
  sort.addEventListener("change", changed);
  document.addEventListener("rylva:before-search", (event) =>
  {
    event.preventDefault();
    changed();
  });
  async function addProduct(control)
  {
    const product = products.find((item) => item.slug === control.dataset.homeAdd);
    if (adding || !product || !window.RylvaProductCard.canBuy(product))
    {
      return;
    }
    adding = true;
    grid.querySelectorAll("[data-home-add]").forEach((button) => button.disabled = true);
    control.setAttribute("aria-busy", "true");
    try
    {
      const snapshot = await adapter.add(product.productId, product.variantId ?? null);
      window.RylvaStorefrontCartBadge.update(snapshot.items.reduce((sum, item) => sum + item.quantity, 0));
      feedback.textContent = snapshot.storageWarning || `${product.name} ditambahkan ke keranjang.`;
      feedback.setAttribute("role", "status");
      const cartLink = document.createElement("a");
      cartLink.href = window.RylvaQueryRouting?.physicalUrl("/pages/customer/cart.html") || "/pages/customer/cart.html";
      cartLink.textContent = " Lihat Keranjang";
      feedback.append(cartLink);
    }
    catch (error)
    {
      feedback.textContent = error.message || "Produk belum ditambahkan. Coba lagi.";
      feedback.setAttribute("role", "alert");
    }
    finally
    {
      feedback.hidden = false;
      adding = false;
      grid.querySelectorAll("[data-home-add]").forEach((button) =>
      {
        const item = products.find((candidate) => candidate.slug === button.dataset.homeAdd);
        button.disabled = !item || !window.RylvaProductCard.canBuy(item);
        button.removeAttribute("aria-busy");
      });
    }
  }

  document.addEventListener("click", (event) =>
  {
    const detail = event.target.closest("[data-home-detail]");
    if (detail)
    {
      event.preventDefault();
      clearTimeout(timer);
      writeUrl();
      const product = products.find((item) => item.slug === detail.dataset.homeDetail);
      window.RylvaProductNavigation.open(detail.dataset.homeDetail, product?.variantId);
    }
    const add = event.target.closest("[data-home-add]");
    if (add)
    {
      addProduct(add);
      return;
    }
    const action = event.target.closest("[data-catalog-action]")?.dataset.catalogAction;
    if (action === "reset") reset();
    if (action === "retry") load();
    if (action === "load-more" && grid.getAttribute("aria-busy") !== "true")
    {
      more.querySelector("button").disabled = true;
      load(true);
    }
  });
  window.addEventListener("popstate", () =>
  {
    for (const key of [...selected.keys()])
    {
      selected.delete(key);
    }
    new URLSearchParams(location.search).forEach((value, key) =>
    {
      if (["q", "category", "domain", "minPrice", "maxPrice", "discount", "available", "sort"].includes(key) || /^attributes\[\d+\]$/.test(key)) selected.set(key, value);
    });
    synchronize();
    load();
  });
  document.getElementById("category-directory")?.replaceChildren();
  synchronize();
  load();
})();
