"use strict";

(() =>
{
  if (!window.RylvaStaffSession)
  {
    return;
  }
  window.RylvaStaffSession.ready.then((account) =>
  {
    if (account?.role === "SUPERADMIN")
    {
      document.querySelector("#payment-metric-caption span:last-child").textContent = "dan rekonsiliasi";
      document.getElementById("payment-review-note").textContent =
        "Rekonsiliasi manual hanya oleh SuperAdmin dengan bukti dan audit.";
    }
  });
})();
