"use strict";

(() =>
{
  document.documentElement.classList.add("js");
  const currentSrc = document.currentScript?.src || "";
  const base = new URL(".", currentSrc);
  const versionSuffix = (currentSrc.match(/(\.v[A-Za-z0-9_-]+)\.js(?:[?#]|$)/) || [])[1] || "";
  const versioned = (name) => versionSuffix ? `${name}${versionSuffix}.js` : `${name}.js?v=20261231-promo-editorial-r1`;
  const load = (relative) => new Promise((resolve, reject) =>
  {
    const script = document.createElement("script");
    script.src = new URL(relative, base).href;
    script.onload = resolve;
    script.onerror = () => reject(new Error("Modul produk belum dapat dimuat. Muat ulang halaman."));
    document.head.append(script);
  });
  async function start()
  {
    const live = document.documentElement.dataset.backendEnabled === "true";
    const main = document.getElementById("queue-main");
    try
    {
      if (live)
      {
        window.RylvaProductsTemplate = main.cloneNode(true);
        main.classList.add("catalog-live");
        const status = document.createElement("p");
        status.textContent = "Memuat pengelolaan produk…";
        main.replaceChildren(status);
        await load("../../shared/admin-shell.js");
        await load(versioned("products-catalog-view"));
        await load(versioned("products-live-editor"));
        await load(versioned("products-editor"));
        await load(versioned("products-offers-workspace"));
        await load(versioned("products-backend"));
      }
      else
      {
        await load("taxonomy-data.js");
        await load("products.js");
        await load("products-editor.js?v=20261213-unit");
        document.dispatchEvent(new Event("rylva-products-preview-ready"));
      }
    }
    catch (error)
    {
      const status = document.createElement("p");
      status.textContent = error.message;
      status.setAttribute("role", "alert");
      main.replaceChildren(status);
    }
  }
  start();
})();
