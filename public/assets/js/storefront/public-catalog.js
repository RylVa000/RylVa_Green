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
  const toast = document.getElementById("home-toast");
  const more = document.getElementById("catalog-load-more");

  function showToast(message, isError = false, destination = null)
  {
    if (!toast)
    {
      return;
    }
    const cartHref = window.RylvaQueryRouting?.physicalUrl("/pages/customer/cart.html") || "/pages/customer/cart.html";
    const wishlistHref = window.RylvaQueryRouting?.physicalUrl("/pages/customer/wishlist.html") || "/pages/customer/wishlist.html";
    const actionLink = destination === "cart"
      ? `<a href="${escapeHtml(cartHref)}">Lihat Keranjang</a>`
      : destination === "saved"
        ? `<a href="${escapeHtml(wishlistHref)}">Lihat Wishlist</a>`
        : "";
    toast.setAttribute("role", isError ? "alert" : "status");
    toast.innerHTML = `
      <span>${escapeHtml(message)}</span>
      ${actionLink}
      <button class="home-text-button" type="button" data-catalog-action="dismiss">Tutup</button>`;
    if (window.RylvaStorefrontToast)
    {
      window.RylvaStorefrontToast.present(toast, { isError, sticky: isError, duration: 6000 });
    }
    else
    {
      toast.hidden = false;
    }
  }
  const parameters = new URLSearchParams(location.search);
  const categoryPage = Boolean(document.getElementById("category-directory"))
    || location.pathname.endsWith("/category.html")
    || parameters.get("route")?.endsWith("/category.html");
  const collection = document.body.dataset.collection === "new" ? "new" : document.body.dataset.collection === "promo" ? "offers" : "all";
  const defaultSort = collection === "new" ? "newest" : "featured";
  const fixedCategory = categoryPage ? parameters.get("category") : null;
  const savedOnly = parameters.get("saved") === "1";
  let savedIds = "";
  const fixedDomain = categoryPage ? parameters.get("domain") : null;
  const ROOT_CATEGORY_GROUPS = [
    { key: "plants", name: "Tanaman Hias", domains: ["TANAMAN_HIAS"], excludePattern: /terrarium|moss/i },
    { key: "bouquet", name: "Buket Bunga", domains: ["FLORIST_DAN_BUKET"] },
    { key: "terrarium", name: "Terrarium & Moss", domains: [], matchPattern: /terrarium|moss/i },
    { key: "pots", name: "Pot & Vas", domains: ["POT_DAN_VAS"] },
    { key: "media", name: "Media Tanam", domains: ["MEDIA_TANAM", "TANAH_DAN_KOMPOS"] },
    { key: "tools", name: "Alat Berkebun", domains: ["ALAT_BERKEBUN"] },
    { key: "nutrients", name: "Pupuk & Nutrisi", domains: ["PUPUK_DAN_PERAWATAN"] },
    { key: "seeds", name: "Benih & Bibit", domains: ["BENIH_DAN_BIJI"] },
    { key: "decor", name: "Dekorasi & Paket", domains: ["PERLENGKAPAN_DEKORASI", "PAKET_BERKEBUN"] }
  ];
  let metadata = null;
  let rootGroupsState = [];
  const expandedRoots = new Set();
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
    if (["q", "category", "domain", "minPrice", "maxPrice", "discount", "available", "sort"].includes(key))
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
  function normalizeLabel(value)
  {
    return String(value || "").toLowerCase().replace(/[^a-z0-9]+/g, " ").trim();
  }

  function matchRootGroupKey(category)
  {
    const text = `${category.name || ""} ${category.slug || ""}`;
    for (const def of ROOT_CATEGORY_GROUPS)
    {
      if (def.matchPattern && def.matchPattern.test(text))
      {
        return def.key;
      }
    }
    const domain = String(category.domain || "");
    for (const def of ROOT_CATEGORY_GROUPS)
    {
      if (def.domains.includes(domain))
      {
        if (def.excludePattern && def.excludePattern.test(text))
        {
          continue;
        }
        return def.key;
      }
    }
    return "decor";
  }

  function buildCategoryTree(categories)
  {
    const list = Array.isArray(categories) ? categories : [];
    const byId = new Map(list.map((item) => [String(item.id), item]));
    const buckets = new Map(ROOT_CATEGORY_GROUPS.map((def) => [def.key, []]));
    for (const cat of list)
    {
      const key = matchRootGroupKey(cat);
      buckets.get(key)?.push(cat);
    }

    const groups = [];
    for (const def of ROOT_CATEGORY_GROUPS)
    {
      const items = buckets.get(def.key) || [];
      if (!items.length)
      {
        continue;
      }
      const inBucket = new Set(items.map((item) => String(item.id)));
      const childMap = new Map();
      const topLevel = [];
      for (const item of items)
      {
        const parentId = item.parentId ? String(item.parentId) : "";
        if (parentId && inBucket.has(parentId) && parentId !== String(item.id))
        {
          if (!childMap.has(parentId))
          {
            childMap.set(parentId, []);
          }
          childMap.get(parentId).push(item);
        }
        else
        {
          topLevel.push(item);
        }
      }

      const toNode = (item) => ({
        id: String(item.id),
        slug: item.slug,
        name: item.name,
        children: (childMap.get(String(item.id)) || []).map(toNode)
      });

      const nodes = topLevel.map(toNode);
      const ownSlugs = [];
      let branchNodes = nodes;

      // Bila hanya ada 1 kategori utama di grup ini tanpa anak, cukup tampil sebagai root tunggal tanpa cabang ganda
      if (nodes.length === 1 && nodes[0].children.length === 0)
      {
        ownSlugs.push(nodes[0].slug);
        branchNodes = [];
      }
      // Bila ada 1 kategori induk yang namanya mewakili grup dan memiliki subkategori, angkat subkategorinya langsung ke bawah root
      else if (nodes.length === 1 && nodes[0].children.length > 0)
      {
        ownSlugs.push(nodes[0].slug);
        branchNodes = nodes[0].children;
      }
      else
      {
        // Bila salah satu node top-level memiliki nama identik dengan root dan punya anak, gabungkan anak-anaknya langsung di bawah root
        const flattened = [];
        const rootNorm = normalizeLabel(def.name);
        for (const node of nodes)
        {
          if (normalizeLabel(node.name) === rootNorm && node.children.length > 0)
          {
            ownSlugs.push(node.slug);
            flattened.push(...node.children);
          }
          else
          {
            flattened.push(node);
          }
        }
        branchNodes = flattened;
      }

      const allSlugs = [...new Set([
        ...ownSlugs,
        ...items.map((item) => item.slug).filter(Boolean)
      ])];

      groups.push({
        key: def.key,
        name: def.name,
        ownSlugs,
        allSlugs,
        children: branchNodes
      });
    }
    return groups;
  }

  function renderTreeBranch(nodes, depth = 1)
  {
    if (!nodes.length)
    {
      return "";
    }
    return `<ul class="catalog-tree-children" data-depth="${depth}">` + nodes.map((node) => `
      <li class="catalog-tree-leaf">
        <label class="catalog-choice catalog-tree-choice">
          <input type="checkbox" name="category" value="${escapeHtml(node.slug)}" data-tree-leaf="true">
          <span>${escapeHtml(node.name)}</span>
        </label>
        ${node.children.length ? renderTreeBranch(node.children, depth + 1) : ""}
      </li>`).join("") + "</ul>";
  }

  function renderCategoryTreeMarkup(groups)
  {
    return '<legend>Kategori</legend><div class="catalog-tree">' + groups.map((group) =>
    {
      const hasBranches = group.children.length > 0;
      const isExpanded = expandedRoots.has(group.key);
      const slugsAttr = escapeHtml(group.allSlugs.join(","));
      const ownAttr = escapeHtml(group.ownSlugs.join(","));
      return `
        <div class="catalog-tree-root${isExpanded ? " is-expanded" : ""}" data-tree-root="${escapeHtml(group.key)}">
          <div class="catalog-tree-row">
            <label class="catalog-choice catalog-tree-root-check">
              <input
                type="checkbox"
                ${hasBranches ? 'data-tree-parent="' + escapeHtml(group.key) + '"' : 'name="category" value="' + escapeHtml(group.allSlugs[0] || "") + '"'}
                data-root-slugs="${slugsAttr}"
                data-own-slugs="${ownAttr}"
              >
              <span class="catalog-tree-root-name">${escapeHtml(group.name)}</span>
            </label>
            ${hasBranches ? `
              <button
                class="catalog-tree-toggle"
                type="button"
                data-tree-toggle="${escapeHtml(group.key)}"
                aria-expanded="${isExpanded ? "true" : "false"}"
                aria-controls="catalog-tree-branch-${escapeHtml(group.key)}"
                aria-label="Tampilkan subkategori ${escapeHtml(group.name)}"
              >
                <span class="catalog-tree-chevron" aria-hidden="true"></span>
              </button>` : ""}
          </div>
          ${hasBranches ? `<div class="catalog-tree-branch" id="catalog-tree-branch-${escapeHtml(group.key)}"${isExpanded ? "" : " hidden"}>${renderTreeBranch(group.children)}</div>` : ""}
        </div>`;
    }).join("") + "</div>";
  }

  function setRootExpanded(key, expanded)
  {
    if (expanded)
    {
      expandedRoots.add(key);
    }
    else
    {
      expandedRoots.delete(key);
    }
    const rootEl = form.querySelector(`.catalog-tree-root[data-tree-root="${CSS.escape(key)}"]`);
    if (!rootEl)
    {
      return;
    }
    rootEl.classList.toggle("is-expanded", expanded);
    const toggle = rootEl.querySelector("[data-tree-toggle]");
    const branch = rootEl.querySelector(".catalog-tree-branch");
    if (toggle)
    {
      toggle.setAttribute("aria-expanded", expanded ? "true" : "false");
    }
    if (branch)
    {
      branch.hidden = !expanded;
    }
  }

  function findRootForDomain(domain)
  {
    if (!domain)
    {
      return null;
    }
    const def = ROOT_CATEGORY_GROUPS.find((item) => item.domains.includes(domain));
    return def ? rootGroupsState.find((group) => group.key === def.key) || null : null;
  }

  function syncCategoryTreeState()
  {
    const activeSlugs = new Set((selected.get("category") || "").split(",").filter(Boolean));
    const activeDomain = selected.get("domain") || "";
    const domainRoot = !activeSlugs.size && activeDomain ? findRootForDomain(activeDomain) : null;

    for (const rootEl of form.querySelectorAll(".catalog-tree-root"))
    {
      const key = rootEl.dataset.treeRoot;
      const isDomainMatch = Boolean(domainRoot && domainRoot.key === key);
      const parentCheck = rootEl.querySelector("[data-tree-parent]");
      const singleCheck = !parentCheck ? rootEl.querySelector('input[name="category"]') : null;
      if (singleCheck)
      {
        singleCheck.checked = isDomainMatch || activeSlugs.has(singleCheck.value);
        continue;
      }
      if (!parentCheck)
      {
        continue;
      }
      const rootSlugs = (parentCheck.dataset.rootSlugs || "").split(",").filter(Boolean);
      const leafChecks = [...rootEl.querySelectorAll('input[name="category"]')];
      let leafChecked = 0;
      for (const leaf of leafChecks)
      {
        leaf.checked = isDomainMatch || activeSlugs.has(leaf.value);
        if (leaf.checked)
        {
          leafChecked++;
        }
      }
      const anyRootActive = isDomainMatch || rootSlugs.some((slug) => activeSlugs.has(slug));
      const allRootActive = isDomainMatch || (rootSlugs.length > 0 && rootSlugs.every((slug) => activeSlugs.has(slug)));
      parentCheck.checked = allRootActive;
      parentCheck.indeterminate = !allRootActive && (anyRootActive || leafChecked > 0);
      if (anyRootActive && leafChecks.length > 0)
      {
        setRootExpanded(key, true);
      }
    }
  }

  function addMetadata(data)
  {
    metadata = data;
    adapter.applyMetadata(data);
    const categoryGroup = document.getElementById("catalog-group-category");
    rootGroupsState = buildCategoryTree(data.categories);
    if (fixedDomain)
    {
      const matched = findRootForDomain(fixedDomain);
      if (matched && matched.children.length > 0)
      {
        expandedRoots.add(matched.key);
      }
    }
    else if (fixedCategory)
    {
      const matched = rootGroupsState.find((group) => group.allSlugs.includes(fixedCategory));
      if (matched && matched.children.length > 0)
      {
        expandedRoots.add(matched.key);
      }
    }
    categoryGroup.innerHTML = renderCategoryTreeMarkup(rootGroupsState);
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
        for (const group of rootGroupsState)
        {
          const link = document.createElement("a");
          link.className = "home-button";
          link.href = adapter.categoryUrl(group.key);
          link.textContent = group.name;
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
        categoryGroup.hidden = false;
      }
    }
    synchronize();
  }
  function synchronize()
  {
    search.value = selected.get("q") || "";
    sort.value = selected.get("sort") || defaultSort;
    const activeCategories = new Set((selected.get("category") || "").split(",").filter(Boolean));
    for (const input of form.querySelectorAll("input:not([data-tree-parent]), select"))
    {
      const key = { min_price: "minPrice", max_price: "maxPrice" }[input.name] || input.name;
      if (input.type === "checkbox" || input.type === "radio")
      {
        input.checked = input.name === "category" ? activeCategories.has(input.value)
          : (selected.get(key) || (input.name === "discount" ? "0" : "")) === input.value;
      }
      else
      {
        input.value = selected.get(key) || "";
      }
    }
    syncCategoryTreeState();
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
      const loadErrorText = error.message || "Koleksi belum dapat dimuat. Coba lagi.";
      feedback.textContent = loadErrorText;
      feedback.hidden = false;
      feedback.setAttribute("role", "alert");
      showToast(loadErrorText, true);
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
  function collectSelectedCategories(changedEvent = null)
  {
    const target = changedEvent?.target;
    const isCategoryChange = Boolean(target && (target.matches("input[data-tree-parent]") || target.name === "category"));

    if (target && target.matches("input[data-tree-parent]"))
    {
      const rootEl = target.closest(".catalog-tree-root");
      const rootSlugs = (target.dataset.rootSlugs || "").split(",").filter(Boolean);
      const currentSet = new Set();
      form.querySelectorAll('input[name="category"]:checked').forEach((leaf) => currentSet.add(leaf.value));
      for (const otherParent of form.querySelectorAll("input[data-tree-parent]"))
      {
        if (otherParent !== target && otherParent.checked)
        {
          (otherParent.dataset.rootSlugs || "").split(",").filter(Boolean).forEach((slug) => currentSet.add(slug));
        }
      }
      for (const slug of rootSlugs)
      {
        if (target.checked)
        {
          currentSet.add(slug);
        }
        else
        {
          currentSet.delete(slug);
        }
      }
      rootEl?.querySelectorAll('input[name="category"]').forEach((leaf) =>
      {
        leaf.checked = target.checked;
      });
      target.indeterminate = false;
      return { slugs: [...currentSet], isCategoryChange };
    }

    const picked = new Set([...form.querySelectorAll('input[name="category"]:checked')].map((input) => input.value));
    for (const parentCheck of form.querySelectorAll("input[data-tree-parent]"))
    {
      const rootEl = parentCheck.closest(".catalog-tree-root");
      const leaves = [...rootEl.querySelectorAll('input[name="category"]')];
      const allLeavesChecked = leaves.length > 0 && leaves.every((leaf) => leaf.checked);
      const ownSlugs = (parentCheck.dataset.ownSlugs || "").split(",").filter(Boolean);
      if (allLeavesChecked)
      {
        ownSlugs.forEach((slug) => picked.add(slug));
      }
      parentCheck.checked = allLeavesChecked;
      parentCheck.indeterminate = !allLeavesChecked && leaves.some((leaf) => leaf.checked);
    }
    return { slugs: [...picked], isCategoryChange };
  }

  function changed(event = null)
  {
    const { slugs: categories, isCategoryChange } = collectSelectedCategories(event);
    if (isCategoryChange)
    {
      selected.delete("domain");
      selected.delete("category");
      if (categories.length)
      {
        selected.set("category", categories.join(","));
      }
    }
    else if (!selected.get("domain"))
    {
      selected.delete("category");
      if (categories.length)
      {
        selected.set("category", categories.join(","));
      }
    }
    selected.set("sort", sort.value);
    selected.set("q", search.value.trim().slice(0, 100));
    for (const input of form.querySelectorAll("input:not([name='category']):not([data-tree-parent]), select"))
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
    onMessage: (message, isError = false) =>
    {
      feedback.textContent = message;
      feedback.setAttribute("role", isError ? "alert" : "status");
      feedback.hidden = false;
      showToast(message, isError, isError ? null : "saved");
    }
  });
  form.addEventListener("submit", (event) => event.preventDefault());
  form.addEventListener("change", (event) => changed(event));
  form.addEventListener("click", (event) =>
  {
    const toggle = event.target.closest("[data-tree-toggle]");
    if (toggle)
    {
      event.preventDefault();
      const key = toggle.dataset.treeToggle;
      setRootExpanded(key, !expandedRoots.has(key));
      return;
    }
    const rootName = event.target.closest(".catalog-tree-root-name");
    if (rootName)
    {
      const rootEl = rootName.closest(".catalog-tree-root");
      const branchToggle = rootEl?.querySelector("[data-tree-toggle]");
      if (branchToggle)
      {
        event.preventDefault();
        const key = branchToggle.dataset.treeToggle;
        setRootExpanded(key, !expandedRoots.has(key));
      }
    }
  });
  form.addEventListener("input", (event) =>
  {
    if (!["radio", "checkbox"].includes(event.target.type))
    {
      changed(event);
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
      const addedMessage = snapshot.storageWarning || `${product.name} ditambahkan ke keranjang.`;
      feedback.textContent = addedMessage;
      feedback.setAttribute("role", "status");
      const cartLink = document.createElement("a");
      cartLink.href = window.RylvaQueryRouting?.physicalUrl("/pages/customer/cart.html") || "/pages/customer/cart.html";
      cartLink.textContent = " Lihat Keranjang";
      feedback.append(cartLink);
      showToast(addedMessage, false, "cart");
    }
    catch (error)
    {
      const errMessage = error.message || "Produk belum ditambahkan. Coba lagi.";
      feedback.textContent = errMessage;
      feedback.setAttribute("role", "alert");
      showToast(errMessage, true);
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
    if (action === "dismiss" && toast)
    {
      window.RylvaStorefrontToast ? window.RylvaStorefrontToast.dismiss(toast) : (toast.hidden = true);
      return;
    }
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
      if (["q", "category", "domain", "minPrice", "maxPrice", "discount", "available", "sort"].includes(key)) selected.set(key, value);
    });
    synchronize();
    load();
  });
  window.addEventListener("offline", () =>
  {
    showToast("Koneksi terputus. Koleksi tetap terlihat. Sambungkan kembali sebelum menambah produk.", true);
  });
  window.addEventListener("online", () =>
  {
    showToast("Koneksi kembali tersambung.", false);
    if (!products.length && !metadata)
    {
      load();
    }
  });
  document.getElementById("category-directory")?.replaceChildren();
  synchronize();
  load();
})();
