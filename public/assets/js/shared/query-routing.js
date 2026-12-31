"use strict";

// Bidirectional URL adapter supporting pretty SEO URLs, directory-index URLs (/akun/),
// PATH_INFO (/index.php/...), and query fallback.
// Source UI scripts always inspect logical /pages/...html URLs and parameters transparently,
// while keeping the browser address bar clean, short, and SEO-friendly.
window.RylvaQueryRouting = (() =>
{
  const NativeUrl = window.URL;
  const nativeLocation = window.location;
  const nativeHistory = window.history;
  const currentScript = document.currentScript;
  const pagePath = currentScript?.dataset.logicalPage || "/pages/public/home.html";
  const SLUG_PATTERN = /^[a-z0-9]+(?:-[a-z0-9]+)*$/i;
  const NAV_CONTEXT_STORAGE_KEY = "rylva:clean-nav-ctx:v1";

  const CLEAN_TO_LOGICAL = Object.freeze({
    "/": "/pages/public/home.html",
    "/katalog": "/pages/public/catalog.html",
    "/produk": "/pages/public/product-detail.html",
    "/kategori": "/pages/public/category.html",
    "/panduan-perawatan": "/pages/public/care-guides.html",
    "/panduan-perawatan/detail": "/pages/public/care-guide-detail.html",
    "/koleksi-baru": "/pages/public/new-collection.html",
    "/promo-spesial": "/pages/public/special-offers.html",
    "/mitra-florist": "/pages/public/florist-partners.html",
    "/tentang-kami": "/pages/public/about.html",
    "/cara-memesan": "/pages/public/how-to-order.html",
    "/informasi-pengiriman": "/pages/public/shipping-information.html",
    "/pembatalan-refund": "/pages/public/cancellation-refund.html",
    "/faq": "/pages/public/faq.html",
    "/kontak": "/pages/public/contact.html",
    "/kebijakan-privasi": "/pages/public/privacy-policy.html",
    "/syarat-ketentuan": "/pages/public/terms-conditions.html",
    "/masuk": "/pages/auth/customer-login.html",
    "/daftar": "/pages/auth/customer-register.html",
    "/verifikasi-email": "/pages/auth/verify-email.html",
    "/lupa-sandi": "/pages/auth/forgot-password.html",
    "/reset-sandi": "/pages/auth/reset-password.html",
    "/akun": "/pages/customer/account.html",
    "/buket-kustom": "/pages/customer/bouquet-customizer.html",
    "/keranjang": "/pages/customer/cart.html",
    "/wishlist": "/pages/customer/wishlist.html",
    "/checkout": "/pages/customer/checkout.html",
    "/pembayaran": "/pages/customer/payment.html",
    "/pesanan-saya": "/pages/customer/my-orders.html",
    "/pesanan": "/pages/customer/order-detail.html",
    "/invoice": "/pages/customer/order-invoice.html",
    "/staf/masuk": "/pages/auth/staff-login.html",
    "/staf": "/pages/staff/admin-dashboard.html",
    "/staf/pesanan": "/pages/staff/orders-queue.html",
    "/staf/produk": "/pages/staff/products.html",
    "/staf/kategori": "/pages/staff/categories-attributes.html",
    "/staf/bahan": "/pages/staff/production-materials.html",
    "/staf/buket": "/pages/staff/bouquet-production.html",
    "/staf/pelanggan": "/pages/staff/customers.html",
    "/staf/kalender": "/pages/staff/closure-calendar.html",
    "/staf/laporan": "/pages/staff/operational-report.html",
    "/staf/profil": "/pages/staff/staff-profile.html",
    "/staf/notifikasi": "/pages/staff/staff-notifications.html",
    "/staf/bantuan": "/pages/staff/staff-help.html",
    "/staf/status": "/pages/staff/staff-status.html",
    "/staf/audit": "/pages/superadmin/audit-log.html",
    "/staf/keuangan": "/pages/superadmin/financial-report.html",
    "/staf/rekonsiliasi": "/pages/superadmin/payment-reconciliation.html",
    "/staf/persetujuan": "/pages/superadmin/sensitive-approvals.html",
    "/staf/akun-staf": "/pages/superadmin/staff-accounts.html",
    "/staf/pengaturan": "/pages/superadmin/system-parameters.html"
  });

  const LOGICAL_TO_CLEAN = Object.freeze(
    Object.fromEntries(Object.entries(CLEAN_TO_LOGICAL).map(([clean, logical]) => [logical, clean]))
  );

  const DYNAMIC_RULES = Object.freeze([
    { prefix: "/produk/", logical: "/pages/public/product-detail.html", param: "product", skipIfParams: ["preview"], reserved: [] },
    { prefix: "/kategori/", logical: "/pages/public/category.html", param: "category", skipIfParams: [], reserved: [] },
    { prefix: "/panduan-perawatan/", logical: "/pages/public/care-guide-detail.html", param: "guide", skipIfParams: [], reserved: ["detail"] }
  ]);

  const ALIASES = Object.freeze({
    "/beranda": "/",
    "/home": "/",
    "/catalog": "/katalog",
    "/bantuan": "/faq",
    "/pusat-bantuan": "/faq",
    "/hubungi-kami": "/kontak",
    "/contact": "/kontak",
    "/about": "/tentang-kami",
    "/login": "/masuk",
    "/register": "/daftar",
    "/account": "/akun",
    "/cart": "/keranjang",
    "/orders": "/pesanan-saya",
    "/staff": "/staf",
    "/staff/login": "/staf/masuk"
  });

  // Halaman yang menyimpan konteks navigasi kembali (returnTo/returnKey/from) di sessionStorage per-tab
  // agar URL di bilah alamat tetap ringkas, ramah SEO, dan tidak memuat jalur berkas /pages/... atau UUID panjang.
  const TRANSIENT_RETURN_PAGES = Object.freeze({
    "/pages/public/product-detail.html": "product",
    "/pages/public/care-guide-detail.html": "guide",
    "/pages/customer/order-detail.html": "orderId",
    "/pages/customer/order-invoice.html": "orderId",
    "/pages/customer/payment.html": "orderId",
    "/pages/customer/account.html": "",
    "/pages/auth/customer-login.html": "__auth__",
    "/pages/auth/customer-register.html": "__auth__",
    "/pages/auth/verify-email.html": "__auth__",
    "/pages/auth/forgot-password.html": "__auth__",
    "/pages/auth/reset-password.html": "__auth__"
  });

  const ORDER_REF_PAGES = new Set([
    "/pages/customer/order-detail.html",
    "/pages/customer/order-invoice.html",
    "/pages/customer/payment.html"
  ]);

  function detectMode()
  {
    const configured = (currentScript?.dataset.urlMode || "").trim().toLowerCase();
    if (configured === "pretty" || configured === "directory" || configured === "pathinfo" || configured === "query")
    {
      return configured;
    }
    if (nativeLocation.pathname === "/index.php" && new URLSearchParams(nativeLocation.search).has("route"))
    {
      return "query";
    }
    if (nativeLocation.pathname.startsWith("/index.php/"))
    {
      return "pathinfo";
    }
    return "query";
  }

  const activeMode = detectMode();
  const cleanUrlMode = activeMode === "pretty" || activeMode === "directory";

  function isSafeSlug(value)
  {
    return typeof value === "string" && value.length > 0 && value.length <= 120 && SLUG_PATTERN.test(value);
  }

  function normalizeCleanPath(pathname)
  {
    if (pathname.length > 1 && pathname.endsWith("/"))
    {
      return pathname.replace(/\/+$/, "");
    }
    return pathname || "/";
  }

  function readContextStore()
  {
    try
    {
      const parsed = JSON.parse(sessionStorage.getItem(NAV_CONTEXT_STORAGE_KEY) || "{}");
      return parsed && typeof parsed === "object" ? parsed : {};
    }
    catch
    {
      return {};
    }
  }

  function writeContextStore(store)
  {
    try
    {
      const entries = Object.entries(store);
      if (entries.length > 24)
      {
        entries.sort((a, b) => (a[1]?.ts || 0) - (b[1]?.ts || 0));
        while (entries.length > 24)
        {
          entries.shift();
        }
        store = Object.fromEntries(entries);
      }
      sessionStorage.setItem(NAV_CONTEXT_STORAGE_KEY, JSON.stringify(store));
    }
    catch
    {
      // Abaikan jika sessionStorage tidak tersedia pada mode privat ketat.
    }
  }

  function contextKeyFor(logicalPathname, searchParams)
  {
    const keyParam = TRANSIENT_RETURN_PAGES[logicalPathname];
    if (keyParam === "__auth__")
    {
      return "auth:returnTo";
    }
    if (keyParam !== undefined)
    {
      const id = keyParam ? (searchParams.get(keyParam) || "") : "";
      return logicalPathname + "|" + id;
    }
    return logicalPathname + "|list";
  }

  function saveNavContext(logicalPathname, searchParams, data)
  {
    const store = readContextStore();
    const key = contextKeyFor(logicalPathname, searchParams);
    const current = store[key] && typeof store[key] === "object" ? store[key] : {};
    const next = { ...current, ts: Date.now() };
    for (const field of ["returnTo", "returnKey", "restoreKey", "from"])
    {
      if (typeof data[field] === "string" && data[field] !== "")
      {
        next[field] = data[field];
      }
    }
    store[key] = next;
    writeContextStore(store);
  }

  function readNavContext(logicalPathname, searchParams)
  {
    const store = readContextStore();
    const entry = store[contextKeyFor(logicalPathname, searchParams)];
    return entry && typeof entry === "object" ? entry : null;
  }

  function mapCleanToLogical(url)
  {
    let path = normalizeCleanPath(url.pathname);
    if (ALIASES[path])
    {
      path = ALIASES[path];
    }
    if (CLEAN_TO_LOGICAL[path])
    {
      url.pathname = CLEAN_TO_LOGICAL[path];
      return url;
    }
    for (const rule of DYNAMIC_RULES)
    {
      if (path.startsWith(rule.prefix))
      {
        const rawSlug = path.slice(rule.prefix.length);
        let slug = rawSlug;
        try
        {
          slug = decodeURIComponent(rawSlug);
        }
        catch
        {
          slug = rawSlug;
        }
        if (slug && !slug.includes("/") && !rule.reserved.includes(slug) && isSafeSlug(slug))
        {
          url.pathname = rule.logical;
          url.searchParams.set(rule.param, slug);
          return url;
        }
      }
    }
    return url;
  }

  function isSafeLocalReturnTo(value)
  {
    if (typeof value !== "string")
    {
      return false;
    }
    const trimmed = value.trim();
    if (!trimmed || trimmed.length > 2048 || !trimmed.startsWith("/") || trimmed.startsWith("//")
      || /[\u0000-\u001f\u007f\\]/.test(trimmed))
    {
      return false;
    }
    try
    {
      const parsed = new NativeUrl(trimmed, nativeLocation.origin);
      return parsed.origin === nativeLocation.origin && !parsed.username && !parsed.password;
    }
    catch
    {
      return false;
    }
  }

  function decodeReturnToToLogical(rawValue)
  {
    if (!isSafeLocalReturnTo(rawValue))
    {
      return "";
    }
    try
    {
      const parsed = rawLogicalUrl(rawValue.trim(), nativeLocation.origin);
      if (parsed.origin !== nativeLocation.origin)
      {
        return "";
      }
      // Cegah penumpukan returnTo/returnKey bersarang di dalam returnTo.
      parsed.searchParams.delete("returnTo");
      parsed.searchParams.delete("returnKey");
      parsed.searchParams.delete("restoreKey");
      parsed.searchParams.delete("from");
      return parsed.pathname + parsed.search + parsed.hash;
    }
    catch
    {
      return "";
    }
  }

  function rawLogicalUrl(value, base)
  {
    const url = base === undefined ? new NativeUrl(value) : new NativeUrl(value, base);
    if (url.origin !== nativeLocation.origin)
    {
      return url;
    }
    if (url.pathname === "/index.php" && url.searchParams.has("route"))
    {
      const route = url.searchParams.get("route");
      if (route && route.startsWith("/") && !route.startsWith("//") && !/[?#\\\r\n]/.test(route))
      {
        url.pathname = route;
        url.searchParams.delete("route");
      }
    }
    else if (url.pathname.startsWith("/index.php/"))
    {
      url.pathname = url.pathname.slice("/index.php".length) || "/";
    }
    mapCleanToLogical(url);
    if (ORDER_REF_PAGES.has(url.pathname) && url.searchParams.has("order") && !url.searchParams.has("orderId"))
    {
      url.searchParams.set("orderId", url.searchParams.get("order"));
      url.searchParams.delete("order");
    }
    if (url.searchParams.has("returnTo"))
    {
      const safeReturnTo = decodeReturnToToLogical(url.searchParams.get("returnTo"));
      if (safeReturnTo)
      {
        url.searchParams.set("returnTo", safeReturnTo);
      }
      else
      {
        url.searchParams.delete("returnTo");
      }
    }
    return url;
  }

  function logicalUrl(value, base, hydrateCurrent = false)
  {
    const url = rawLogicalUrl(value, base);
    if (hydrateCurrent && cleanUrlMode && url.origin === nativeLocation.origin)
    {
      const saved = readNavContext(url.pathname, url.searchParams);
      if (saved)
      {
        if (TRANSIENT_RETURN_PAGES[url.pathname] !== undefined)
        {
          if (!url.searchParams.has("returnTo") && saved.returnTo)
          {
            url.searchParams.set("returnTo", decodeReturnToToLogical(saved.returnTo));
          }
          if (!url.searchParams.has("returnKey") && saved.returnKey)
          {
            url.searchParams.set("returnKey", saved.returnKey);
          }
          if (!url.searchParams.has("from") && saved.from)
          {
            url.searchParams.set("from", saved.from);
          }
        }
        if (!url.searchParams.has("restoreKey") && saved.restoreKey)
        {
          url.searchParams.set("restoreKey", saved.restoreKey);
        }
      }
    }
    return url;
  }

  class RoutingUrl extends NativeUrl
  {
    constructor(value, base)
    {
      const logicalBase = base === undefined ? undefined : logicalUrl(base).href;
      super(logicalUrl(value, logicalBase).href);
    }
  }

  function toCleanDestination(url)
  {
    const clean = new NativeUrl(url.href);
    const logicalPath = normalizeCleanPath(clean.pathname);
    let targetPath = LOGICAL_TO_CLEAN[logicalPath] || logicalPath;

    for (const rule of DYNAMIC_RULES)
    {
      if (logicalPath === rule.logical)
      {
        const shouldSkip = rule.skipIfParams.some((param) => Boolean(clean.searchParams.get(param)));
        const slug = clean.searchParams.get(rule.param) || "";
        if (!shouldSkip && isSafeSlug(slug) && !rule.reserved.includes(slug))
        {
          targetPath = rule.prefix + encodeURIComponent(slug);
          clean.searchParams.delete(rule.param);
        }
        break;
      }
    }
    clean.pathname = targetPath;
    return clean;
  }

  function encodeReturnToForMode(rawReturnTo)
  {
    if (!isSafeLocalReturnTo(rawReturnTo))
    {
      return "";
    }
    const safeRaw = rawReturnTo.trim();
    try
    {
      const logicalTarget = rawLogicalUrl(safeRaw, nativeLocation.origin);
      if (logicalTarget.origin !== nativeLocation.origin)
      {
        return "";
      }
      if (activeMode === "pretty")
      {
        const clean = toCleanDestination(logicalTarget);
        return clean.pathname + clean.search + clean.hash;
      }
      if (activeMode === "directory")
      {
        const logicalPath = normalizeCleanPath(logicalTarget.pathname);
        const cleanDir = LOGICAL_TO_CLEAN[logicalPath];
        if (cleanDir)
        {
          const dest = new NativeUrl(logicalTarget.href);
          dest.pathname = cleanDir === "/" ? "/" : cleanDir + "/";
          return dest.pathname + dest.search + dest.hash;
        }
      }
    }
    catch
    {
      return "";
    }
    return safeRaw;
  }

  function stripTransientParams(url, logicalPath, persistContext)
  {
    if (!cleanUrlMode)
    {
      return;
    }
    const isTransientPage = TRANSIENT_RETURN_PAGES[logicalPath] !== undefined;
    const saved = {};
    let shouldSave = false;

    if (isTransientPage)
    {
      if (url.searchParams.has("returnTo"))
      {
        const safeReturnTo = decodeReturnToToLogical(url.searchParams.get("returnTo"));
        if (safeReturnTo)
        {
          saved.returnTo = safeReturnTo;
          shouldSave = true;
        }
        url.searchParams.delete("returnTo");
      }
      if (url.searchParams.has("returnKey"))
      {
        saved.returnKey = url.searchParams.get("returnKey");
        url.searchParams.delete("returnKey");
        shouldSave = true;
      }
      if (url.searchParams.has("from"))
      {
        saved.from = url.searchParams.get("from");
        url.searchParams.delete("from");
        shouldSave = true;
      }
    }
    else if (url.searchParams.has("returnTo"))
    {
      // Pada halaman autentikasi (/masuk/, /daftar/, dll.), bersihkan nilai returnTo agar aman dan tidak menyebut /pages/...html
      const safeEncoded = encodeReturnToForMode(url.searchParams.get("returnTo"));
      if (safeEncoded)
      {
        url.searchParams.set("returnTo", safeEncoded);
      }
      else
      {
        url.searchParams.delete("returnTo");
      }
    }

    if (url.searchParams.has("restoreKey"))
    {
      saved.restoreKey = url.searchParams.get("restoreKey");
      url.searchParams.delete("restoreKey");
      shouldSave = true;
    }
    else if (persistContext)
    {
      const existing = readNavContext(logicalPath, url.searchParams);
      if (existing?.restoreKey)
      {
        const store = readContextStore();
        const key = contextKeyFor(logicalPath, url.searchParams);
        if (store[key])
        {
          delete store[key].restoreKey;
          writeContextStore(store);
        }
      }
    }

    if (shouldSave && persistContext)
    {
      saveNavContext(logicalPath, url.searchParams, saved);
    }

    // Pada halaman pesanan/pembayaran/invoice, tampilkan parameter singkat ?order=... alih-alih ?orderId=...
    if (ORDER_REF_PAGES.has(logicalPath) && url.searchParams.has("orderId"))
    {
      const ref = url.searchParams.get("orderId");
      url.searchParams.delete("orderId");
      if (ref)
      {
        url.searchParams.set("order", ref);
      }
    }
  }

  function physicalUrl(value, base = logicalUrl(nativeLocation.href, undefined, true).href, persistContext = false)
  {
    const url = logicalUrl(value, base, false);
    if (url.origin !== nativeLocation.origin || url.username || url.password
      || url.pathname.startsWith("/assets/"))
    {
      return url.href;
    }
    const logicalPath = normalizeCleanPath(url.pathname);
    if (activeMode === "pretty")
    {
      const working = new NativeUrl(url.href);
      stripTransientParams(working, logicalPath, persistContext);
      return toCleanDestination(working).href;
    }
    if (activeMode === "directory")
    {
      const cleanDir = LOGICAL_TO_CLEAN[logicalPath];
      if (cleanDir)
      {
        const destination = new NativeUrl(url.href);
        stripTransientParams(destination, logicalPath, persistContext);
        destination.pathname = cleanDir === "/" ? "/" : cleanDir + "/";
        return destination.href;
      }
      if (logicalPath === "/robots.txt" || logicalPath === "/sitemap.xml")
      {
        return url.href;
      }
      const fallback = new NativeUrl("/index.php", nativeLocation.origin);
      fallback.searchParams.set("route", url.pathname);
      url.searchParams.forEach((entry, key) =>
      {
        if (key !== "route")
        {
          fallback.searchParams.append(key, entry);
        }
      });
      fallback.hash = url.hash;
      return fallback.href;
    }
    if (activeMode === "pathinfo")
    {
      const clean = toCleanDestination(url);
      if (clean.pathname !== "/")
      {
        clean.pathname = "/index.php" + clean.pathname;
      }
      return clean.href;
    }
    const destination = new NativeUrl("/index.php", nativeLocation.origin);
    destination.searchParams.set("route", url.pathname);
    url.searchParams.forEach((entry, key) =>
    {
      if (key !== "route")
      {
        destination.searchParams.append(key, entry);
      }
    });
    destination.hash = url.hash;
    return destination.href;
  }

  // Bersihkan segera bilah alamat bila pengguna membuka tautan lama yang membawa returnTo=%2Fpages%2F... atau returnKey=...
  if (cleanUrlMode)
  {
    try
    {
      const initialParams = new URLSearchParams(nativeLocation.search);
      const hasMessyParams = initialParams.has("returnKey")
        || initialParams.has("restoreKey")
        || (initialParams.has("from") && TRANSIENT_RETURN_PAGES[pagePath] !== undefined)
        || (initialParams.has("orderId") && ORDER_REF_PAGES.has(pagePath))
        || (initialParams.has("returnTo") && (
          TRANSIENT_RETURN_PAGES[pagePath] !== undefined
          || (initialParams.get("returnTo") || "").startsWith("/pages/")
          || !isSafeLocalReturnTo(initialParams.get("returnTo") || "")
        ));
      if (hasMessyParams)
      {
        const cleaned = physicalUrl(nativeLocation.href, nativeLocation.origin, true);
        if (cleaned !== nativeLocation.href)
        {
          nativeHistory.replaceState(nativeHistory.state, "", cleaned);
        }
      }
    }
    catch
    {
      // Abaikan jika replaceState dibatasi oleh browser.
    }
  }

  const locationAdapter =
  {
    assign(value)
    {
      nativeLocation.assign(physicalUrl(value, logicalUrl(nativeLocation.href, undefined, true).href, true));
    },
    replace(value)
    {
      nativeLocation.replace(physicalUrl(value, logicalUrl(nativeLocation.href, undefined, true).href, true));
    },
    reload()
    {
      nativeLocation.reload();
    },
    toString()
    {
      return logicalUrl(nativeLocation.href, undefined, true).href;
    }
  };
  for (const property of ["href", "origin", "protocol", "host", "hostname", "port", "pathname", "search", "hash"])
  {
    Object.defineProperty(locationAdapter, property,
    {
      get: () => logicalUrl(nativeLocation.href, undefined, true)[property],
      set(value)
      {
        if (property === "hash")
        {
          nativeLocation.hash = value;
          return;
        }
        const destination = logicalUrl(nativeLocation.href, undefined, true);
        destination[property] = value;
        locationAdapter.assign(destination.href);
      }
    });
  }
  const historyAdapter = new Proxy(nativeHistory,
  {
    get(target, property)
    {
      if (["pushState", "replaceState"].includes(property))
      {
        return (state, title, url) => target[property](state, title,
          url === undefined || url === null ? url : physicalUrl(url, logicalUrl(nativeLocation.href, undefined, true).href, true));
      }
      const value = Reflect.get(target, property, target);
      return typeof value === "function" ? value.bind(target) : value;
    },
    set(target, property, value)
    {
      return Reflect.set(target, property, value, target);
    }
  });

  function adaptLink(link)
  {
    const href = link.getAttribute("href");
    if (!href || href.startsWith("#") || link.hasAttribute("download"))
    {
      return;
    }
    const base = new NativeUrl(pagePath, nativeLocation.origin);
    let destination;
    try
    {
      const parsedLogical = logicalUrl(href, base.href, false);
      if (cleanUrlMode && parsedLogical.origin === nativeLocation.origin)
      {
        const lp = normalizeCleanPath(parsedLogical.pathname);
        if (TRANSIENT_RETURN_PAGES[lp] !== undefined
          && (parsedLogical.searchParams.has("returnTo") || parsedLogical.searchParams.has("returnKey")))
        {
          link.dataset.rylvaRawHref = parsedLogical.href;
        }
      }
      destination = physicalUrl(href, base.href, false);
    }
    catch
    {
      return;
    }
    if (destination !== link.href)
    {
      link.setAttribute("href", destination);
    }
  }

  document.addEventListener("click", (event) =>
  {
    if (!cleanUrlMode)
    {
      return;
    }
    const link = event.target?.closest?.("a[data-rylva-raw-href]");
    if (link?.dataset.rylvaRawHref)
    {
      try
      {
        physicalUrl(link.dataset.rylvaRawHref, nativeLocation.origin, true);
      }
      catch
      {
        // Abaikan jika tautan tidak valid.
      }
    }
  }, true);

  const observer = new MutationObserver((records) =>
  {
    for (const record of records)
    {
      if (record.type === "attributes")
      {
        adaptLink(record.target);
      }
      for (const node of record.addedNodes)
      {
        if (node.nodeType === Node.ELEMENT_NODE)
        {
          if (node.matches("a[href], area[href]"))
          {
            adaptLink(node);
          }
          node.querySelectorAll("a[href], area[href]").forEach(adaptLink);
        }
      }
    }
  });
  observer.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ["href"] });
  document.querySelectorAll("a[href], area[href]").forEach(adaptLink);

  return {
    mode: activeMode,
    URL: RoutingUrl,
    location: locationAdapter,
    history: historyAdapter,
    physicalUrl: (value, base) => physicalUrl(value, base, false),
    logicalUrl: (value, base) => logicalUrl(value, base, false).href,
    get referrer()
    {
      return document.referrer ? logicalUrl(document.referrer, undefined, false).href : "";
    }
  };
})();
