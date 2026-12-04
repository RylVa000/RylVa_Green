"use strict";

(() =>
{
  document.documentElement.classList.add("js");
  const script = document.createElement("script");
  script.src = new URL(document.documentElement.dataset.backendEnabled === "true"
    ? "audit-backend.js" : "audit-log.js", document.currentScript.src).href;
  script.addEventListener("error", () =>
  {
    document.getElementById("audit-view").textContent = "Riwayat belum dimuat. Muat ulang halaman.";
  });
  document.head.append(script);
})();
