"use strict";

(() =>
{
  const bridge = window.RylvaCatalogPublishingPreview;
  const parameters = new URLSearchParams(location.search);
  const snapshotView = parameters.get("preview") === "staff-catalog";
  const draftView = parameters.get("preview") === "staff-draft" && document.documentElement.dataset.backendEnabled === "true";
  const slug = parameters.get("product") || "";
  if (!draftView && (!bridge?.enabled || (!snapshotView && !slug.startsWith("staff-"))))
  {
    return;
  }
  const snapshot = snapshotView ? bridge.read(parameters.get("snapshot")) : null;
  const draft = draftView ? bridge.readStaffDraft(parameters.get("snapshot")) : null;
  const cartPreview = window.RylvaCartPreviewRepository;
  const emptyCart = () => ({ items: [], revision: 0, mode: "guest", limits: window.RylvaCartPreviewData.limits });
  const unavailable = async () =>
  {
    throw Object.assign(new Error("Pratinjau publikasi tidak memproses pembelian atau kuotasi."), { code: "previewOnly" });
  };
  window.RylvaProductDetailAdapter =
  {
    isPublishingPreview: true,
    async load(requestedSlug)
    {
      if (draftView)
      {
        if (!draft)
        {
          return { product: null, cart: emptyCart(), preview: true };
        }
        const endpoint = "/staff/auth/session";
        const response = await fetch(window.RylvaQueryRouting?.physicalUrl(endpoint) || endpoint,
          { credentials: "same-origin", cache: "no-store", signal: AbortSignal.timeout(10000), headers: { Accept: "application/json" } });
        const session = response.ok ? await response.json() : null;
        const authorized = session?.isPreview === false && ["ADMIN", "SUPERADMIN"].includes(session.account?.role);
        return { product: authorized ? draft : null, cart: emptyCart(), preview: true };
      }
      if (snapshotView)
      {
        return { product: snapshot?.product || null, cart: emptyCart(), preview: true };
      }
      const saved = await bridge.readCatalog();
      const product = saved?.products.find((item) => item.slug === requestedSlug) || null;
      if (product)
      {
        product.gallery.forEach((image) => image.src = bridge.imageUrl(image));
      }
      return { product, cart: await this.readCart(), preview: true };
    },
    async readCart()
    {
      return snapshotView || draftView ? emptyCart() : cartPreview.load({ recover: true });
    },
    add: unavailable,
    inspect: unavailable,
    quote: unavailable,
    async remove(lineId)
    {
      if (snapshotView || draftView)
      {
        return emptyCart();
      }
      const cart = await this.readCart();
      return cartPreview.mutate(lineId, null, cart.revision);
    }
  };
  if (!snapshotView && !draftView)
  {
    return;
  }
  document.addEventListener("DOMContentLoaded", () =>
  {
    document.body.classList.add("product-publishing-preview");
    const existing = document.getElementById("storefront-preview-note");
    const banner = existing || document.createElement("aside");
    banner.className = "home-preview-note product-publishing-note";
    banner.hidden = false;
    banner.setAttribute("aria-label", "Konteks pratinjau publikasi");
    const description = document.createElement("span");
    description.textContent = draftView && draft ? "Pratinjau dari panel Admin. Perubahan draf belum disimpan. Pembelian dinonaktifkan." : snapshot
      ? "Pratinjau dari panel Admin. " + (snapshot.draft ? "Perubahan draf belum disimpan. " : "")
        + (snapshot.product.available ? "Produk aktif. " : "Produk nonaktif atau belum siap dijual. ")
        + "Stok mengikuti " + snapshot.locationName + ". Pembelian dinonaktifkan."
      : "Pratinjau tidak tersedia atau telah kedaluwarsa. Buka kembali pratinjau dari panel Produk.";
    const back = document.createElement("a");
    const rawReturnTo = typeof snapshot?.returnTo === "string" ? snapshot.returnTo.trim() : "";
    let returnTo = "/pages/staff/products.html";
    if (rawReturnTo.startsWith("/") && !rawReturnTo.startsWith("//") && !/[\u0000-\u001f\u007f\\]/.test(rawReturnTo))
    {
      try
      {
        const parsedReturn = new URL(rawReturnTo, location.origin);
        if (parsedReturn.origin === location.origin
          && (parsedReturn.pathname.startsWith("/pages/staff/") || parsedReturn.pathname.startsWith("/staf/")))
        {
          returnTo = parsedReturn.pathname + parsedReturn.search + parsedReturn.hash;
        }
      }
      catch
      {
        returnTo = "/pages/staff/products.html";
      }
    }
    back.href = window.RylvaQueryRouting?.physicalUrl(returnTo) || returnTo;
    back.textContent = "Buka Panel Produk";
    banner.replaceChildren(description, back);
    if (!existing)
    {
      document.querySelector("main").before(banner);
    }
  });
})();
