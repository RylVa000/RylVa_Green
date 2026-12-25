"use strict";

(() =>
{
  const backend = window.RylvaBackend;
  if (!backend)
  {
    return;
  }

  function encodePhoto(file)
  {
    return new Promise((resolve, reject) =>
    {
      const reader = new FileReader();
      reader.onload = () => resolve(reader.result.split(",")[1]);
      reader.onerror = () => reject(Object.assign(new Error("Foto tidak dapat dibaca."), { code: "validation" }));
      reader.readAsDataURL(file);
    });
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
    async getSnapshot()
    {
      const orderId = new URLSearchParams(location.search).get("orderId") || "";
      const detail = await read("/api/orders/detail?orderId=" + encodeURIComponent(orderId));
      if (detail?.orderNo && /^[1-9][0-9]{0,19}$/.test(orderId))
      {
        try
        {
          const current = new URL(location.href);
          current.searchParams.set("orderId", detail.orderNo);
          history.replaceState(history.state, "", current.pathname + current.search + current.hash);
        }
        catch
        {
          // Abaikan bila history.replaceState tidak tersedia.
        }
      }
      return detail;
    },
    payment(operation)
    {
      const orderId = new URLSearchParams(location.search).get("orderId");
      return backend.request("/api/checkout/payment", { orderId, operation });
    },
    async perform(action, payload, version)
    {
      if (!["confirmReceipt", "cancel", "requestCancel", "complain", "appeal"].includes(action))
      {
        throw Object.assign(new Error("Tindakan belum tersedia."), { code: "validation" });
      }
      try
      {
        const orderId = new URLSearchParams(location.search).get("orderId");
        if (action === "confirmReceipt")
        {
          return await backend.request("/api/orders/complete", { orderId, version });
        }
        const request = { order: orderId, version, action };
        if (action === "complain")
        {
          request.category = payload.category;
          request.description = payload.description;
          request.photos = [];
          for (const file of payload.photos)
          {
            const evidence = await encodePhoto(file);
            const { key, proof } = await backend.request("/api/orders/complaint-upload", { order: orderId, evidence });
            request.photos.push({ key, proof });
          }
        }
        else
        {
          request.reason = payload.reason;
        }
        return await backend.request("/api/orders/aftercare", request);
      }
      catch (error)
      {
        error.code = ({ 401: "login", 403: "denied", 404: "notFound", 409: "conflict", 413: "validation",
          422: "validation", 429: "rateLimit" })[error.status] || error.code;
        if (error.retryAt > Date.now())
        {
          error.retryAfter = Math.ceil((error.retryAt - Date.now()) / 1000);
        }
        throw error;
      }
    }
  };
})();
