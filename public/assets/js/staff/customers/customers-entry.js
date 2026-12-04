"use strict";

(() =>
{
  document.documentElement.classList.add("js");
  const script = document.createElement("script");
  const backendEnabled = document.documentElement.dataset.backendEnabled === "true";
  script.src = new URL(backendEnabled ? "customer-deletions.js" : "customers.js", document.currentScript.src).href;
  script.addEventListener("error", () =>
  {
    document.getElementById("customer-view").textContent = "Layanan pelanggan belum dimuat. Muat ulang halaman.";
  });
  document.head.append(script);
})();
