"use strict";

(() =>
{
  const backend = window.RylvaBackend;
  if (!backend)
  {
    return;
  }

  async function read(path, options)
  {
    try
    {
      return await backend.request(path, null, options);
    }
    catch (error)
    {
      const codes =
      {
        401: "login",
        403: "denied",
        404: "notFound",
        422: "invalid",
        429: "rateLimit",
        503: "service"
      };
      error.code = codes[error.status] || error.code || "loadError";
      if (error.retryAt > Date.now())
      {
        error.retryAfter = Math.ceil((error.retryAt - Date.now()) / 1000);
      }
      throw error;
    }
  }

  window.RylvaMyOrdersAdapter =
  {
    isPreview: false,
    getPage(query, options)
    {
      return read("/api/orders?" + new URLSearchParams(query), options);
    }
  };
  window.RylvaOrderDetailAdapter =
  {
    isPreview: false,
    getSnapshot()
    {
      const orderId = new URLSearchParams(location.search).get("orderId") || "";
      return read("/api/orders/detail?orderId=" + encodeURIComponent(orderId));
    },
    payment(operation)
    {
      const orderId = new URLSearchParams(location.search).get("orderId");
      return backend.request("/api/checkout/payment", { orderId, operation });
    },
    async perform(action, payload, version)
    {
      if (!["confirmReceipt", "cancel", "requestCancel"].includes(action))
      {
        throw Object.assign(new Error("Tindakan belum tersedia."), { code: "validation" });
      }
      try
      {
        const orderId = new URLSearchParams(location.search).get("orderId");
        return action === "confirmReceipt" ? await backend.request("/api/orders/complete", { orderId, version })
          : await backend.request("/api/orders/aftercare", { order: orderId, version, action, reason: payload.reason });
      }
      catch (error)
      {
        error.code = ({ 401: "login", 403: "denied", 404: "notFound", 409: "conflict", 422: "validation" })[error.status] || error.code;
        throw error;
      }
    }
  };
})();
