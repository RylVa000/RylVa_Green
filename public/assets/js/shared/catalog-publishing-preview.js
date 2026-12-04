"use strict";

// Browser storage for loopback catalog previews.
window.RylvaCatalogPublishingPreview = (() =>
{
  const enabled = ["localhost", "127.0.0.1", "[::1]"].includes(location.hostname)
    && document.documentElement.dataset.backendEnabled !== "true";
  const prefix = "rylva-catalog-design-v1:";
  const lifetime = 20 * 60000;
  const staffPrefix = "rylva-staff-catalog-draft:";
  const databaseName = "rylva-local-catalog";
  let database;

  function openDatabase()
  {
    database ||= new Promise((resolve, reject) =>
    {
      const request = indexedDB.open(databaseName, 1);
      request.onupgradeneeded = () => request.result.createObjectStore("catalog");
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    }).catch((error) =>
    {
      database = null;
      throw error;
    });
    return database;
  }

  async function readCatalog()
  {
    if (!enabled)
    {
      return null;
    }
    const connection = await openDatabase();
    return new Promise((resolve, reject) =>
    {
      const request = connection.transaction("catalog").objectStore("catalog").get("state");
      request.onsuccess = () => resolve(request.result || null);
      request.onerror = () => reject(request.error);
    });
  }

  async function saveCatalog(staff, products, expectedRevision)
  {
    if (!enabled)
    {
      throw new Error("Penyimpanan katalog ini hanya tersedia pada pengembangan lokal.");
    }
    const connection = await openDatabase();
    const revision = expectedRevision + 1;
    await new Promise((resolve, reject) =>
    {
      const transaction = connection.transaction("catalog", "readwrite");
      const catalog = transaction.objectStore("catalog");
      const current = catalog.get("state");
      let conflict = false;
      current.onsuccess = () =>
      {
        if ((current.result?.revision || 0) !== expectedRevision)
        {
          conflict = true;
          transaction.abort();
          return;
        }
        catalog.put({ staff, products, revision }, "state");
      };
      transaction.oncomplete = resolve;
      transaction.onabort = () => reject(new Error(conflict
        ? "Katalog sudah diubah di tab lain. Salin isian yang diperlukan, lalu muat ulang halaman."
        : "Penyimpanan browser gagal. Periksa ruang penyimpanan lalu coba lagi."));
    });
    if (typeof BroadcastChannel === "function")
    {
      const updates = new BroadcastChannel(databaseName);
      updates.postMessage("saved");
      updates.close();
    }
    return revision;
  }

  function onCatalogSaved(callback)
  {
    if (enabled && typeof BroadcastChannel === "function")
    {
      const updates = new BroadcastChannel(databaseName);
      updates.onmessage = callback;
    }
  }

  function imageUrl(image)
  {
    return image.file instanceof Blob ? URL.createObjectURL(image.file) : image.src;
  }

  function openStaffDraft(product)
  {
    const token = crypto.randomUUID();
    const storageKey = staffPrefix + token;
    const text = JSON.stringify({ product, createdAt: Date.now() });
    if (text.length > 131072)
    {
      throw new Error("Draf terlalu besar untuk pratinjau. Kurangi panjang deskripsinya.");
    }
    const tab = window.open("about:blank", "_blank");
    if (!tab)
    {
      throw new Error("Izinkan tab baru untuk membuka pratinjau.");
    }
    tab.opener = null;
    tab.sessionStorage.setItem(storageKey, text);
    const endpoint = "/pages/public/product-detail.html?preview=staff-draft&snapshot=" + token;
    tab.location.replace(window.RylvaQueryRouting?.physicalUrl(endpoint) || endpoint);
  }

  function readStaffDraft(token)
  {
    if (document.documentElement.dataset.backendEnabled !== "true" || !/^[a-f0-9-]{36}$/.test(token || ""))
    {
      return null;
    }
    try
    {
      const key = staffPrefix + token;
      const text = sessionStorage.getItem(key);
      if (!text || text.length > 131072)
      {
        return null;
      }
      const snapshot = JSON.parse(text);
      const product = snapshot.product;
      const age = Date.now() - snapshot.createdAt;
      if (!(age >= 0 && age <= lifetime) || !Array.isArray(product?.variants) || !product.variants.length
        || !Array.isArray(product.gallery) || !product.gallery.length || !Array.isArray(product.care))
      {
        sessionStorage.removeItem(key);
        return null;
      }
      for (const image of product.gallery)
      {
        const url = new URL(image.src, location.origin);
        const route = url.pathname === "/index.php" ? url.searchParams.get("route") : url.pathname;
        if (url.origin !== location.origin || url.username || url.password
          || (url.protocol !== "blob:" && route !== "/catalog/image"))
        {
          return null;
        }
      }
      return product;
    }
    catch
    {
      return null;
    }
  }

  function capture(snapshot)
  {
    if (!enabled)
    {
      throw new Error("Pratinjau katalog hanya tersedia pada pengembangan lokal.");
    }
    const key = crypto.randomUUID();
    const text = JSON.stringify({ ...snapshot, createdAt: Date.now(), kind: "catalog-design-preview" });
    if (text.length > 131072)
    {
      throw new Error("Pratinjau terlalu besar. Kurangi teks atau foto lalu coba lagi.");
    }
    const keys = Object.keys(localStorage).filter((item) => item.startsWith(prefix));
    for (const item of keys.slice(0, Math.max(0, keys.length - 4)))
    {
      localStorage.removeItem(item);
    }
    localStorage.setItem(prefix + key, text);
    return "/pages/public/product-detail.html?preview=staff-catalog&snapshot=" + key
      + "&product=" + encodeURIComponent(snapshot.product.slug);
  }

  function read(key)
  {
    if (!enabled || !/^[a-f0-9-]{36}$/.test(key || ""))
    {
      return null;
    }
    try
    {
      const text = localStorage.getItem(prefix + key);
      if (!text || text.length > 131072)
      {
        return null;
      }
      const snapshot = JSON.parse(text);
      if (snapshot.kind !== "catalog-design-preview" || !Number.isFinite(snapshot.createdAt)
        || Date.now() - snapshot.createdAt > lifetime || snapshot.createdAt > Date.now()
        || !snapshot.product || !Array.isArray(snapshot.product.variants)
        || !Array.isArray(snapshot.product.gallery) || !snapshot.product.gallery.length
        || !snapshot.product.variants.length || snapshot.product.variants.length > 100)
      {
        return null;
      }
      for (const image of snapshot.product.gallery)
      {
        const url = new URL(image.src, location.origin);
        if (url.origin !== location.origin || url.username || url.password
          || (!url.pathname.startsWith("/assets/") && url.protocol !== "blob:"))
        {
          return null;
        }
      }
      const back = new URL(snapshot.returnTo, location.origin);
      if (back.origin !== location.origin || back.pathname !== "/pages/staff/products.html")
      {
        return null;
      }
      return snapshot;
    }
    catch
    {
      return null;
    }
  }

  return { enabled, capture, read, readCatalog, saveCatalog, onCatalogSaved, imageUrl, openStaffDraft, readStaffDraft };
})();
