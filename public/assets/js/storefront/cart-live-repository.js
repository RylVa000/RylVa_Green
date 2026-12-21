"use strict";

window.RylvaCartLiveRepository = (() =>
{
  if (!window.RylvaBackend)
  {
    return null;
  }
  const guestKey = "rylva-cart-guest-v1";
  const mergeNoticeKey = "rylva-cart-merge-notice-v1";
  const channel = window.RylvaBackend.channel("/api/cart");
  const codes =
  {
    CART_CHANGED: "conflict",
    CART_ITEM_MISSING: "removedElsewhere",
    CART_LIMIT: "limit",
    CART_STOCK: "stock",
    CSRF_EXPIRED: "csrf",
    ACCESS_DENIED: "denied",
    RATE_LIMITED: "rateLimited",
    timeout: "uncertain"
  };
  let current = null;
  let guestVersion = null;
  let loading = null;

  function accept(snapshot)
  {
    current = { ...snapshot, live: true, items: snapshot.items.map((item) =>
      ({
        ...item,
        image: item.image ? window.RylvaQueryRouting?.physicalUrl(item.image) || item.image : null
      })) };
    if (current.mode !== "guest" || !storedGuest().items.length || current.items.length)
    {
      window.RylvaStorefrontCartBadge?.update(current.items.reduce((total, item) => total + item.quantity, 0));
    }
    return current;
  }

  function storedGuest()
  {
    try
    {
      const raw = localStorage.getItem(guestKey);
      const stored = JSON.parse(raw);
      if (!stored || !Array.isArray(stored.items) || !Number.isFinite(stored.updatedAt))
      {
        return { raw, items: [] };
      }
      const lifetime = current.guestDays * 86400000;
      return { raw, key: stored.key, updatedAt: stored.updatedAt,
        items: Date.now() - stored.updatedAt < lifetime ? stored.items : [] };
    }
    catch
    {
      return { raw: null, items: [] };
    }
  }

  async function mergeGuest()
  {
    const merge = async () =>
    {
      const guest = storedGuest();
      if (!guest.items.length)
      {
        return;
      }
      let key = guest.key;
      if (!key)
      {
        const bytes = new TextEncoder().encode(guest.raw);
        const digest = new Uint8Array(await crypto.subtle.digest("SHA-256", bytes));
        const hex = [...digest.slice(0, 16)].map((byte) => byte.toString(16).padStart(2, "0")).join("");
        key = [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join("-");
      }
      const merged = await channel.request("/api/cart/merge", { key, items: guest.items });
      if (localStorage.getItem(guestKey) === guest.raw)
      {
        localStorage.removeItem(guestKey);
      }
      try
      {
        sessionStorage.setItem(mergeNoticeKey, merged.mergeNotice);
      }
      catch
      {
        // The response still carries the notice for the current page.
      }
      accept(merged);
    };
    return navigator.locks ? navigator.locks.request(guestKey, merge) : merge();
  }

  async function load()
  {
    if (loading)
    {
      return loading;
    }
    loading = (async () =>
    {
      try
      {
        const snapshot = await channel.loadConfiguration({ force: true });
        accept(snapshot);
        if (snapshot.mode === "guest")
        {
          const guest = storedGuest();
          guestVersion = guest.raw;
          if (guest.items.length)
          {
            accept(await channel.request("/api/cart/guest", { items: guest.items }));
          }
        }
        else
        {
          await mergeGuest();
        }
        return current;
      }
      catch (error)
      {
        error.code = codes[error.code] || error.code;
        throw error;
      }
      finally
      {
        loading = null;
      }
    })();
    return loading;
  }

  function takeMergeNotice()
  {
    try
    {
      const message = sessionStorage.getItem(mergeNoticeKey);
      sessionStorage.removeItem(mergeNoticeKey);
      return message || current?.mergeNotice || "";
    }
    catch
    {
      return current?.mergeNotice || "";
    }
  }

  async function mergeAfterLogin()
  {
    if (localStorage.getItem(guestKey))
    {
      await load();
    }
  }

  function prepareCheckout(selection)
  {
    const intentKey = "rylva-checkout-order-intent-v1";
    const previous = JSON.parse(sessionStorage.getItem(intentKey));
    sessionStorage.setItem("rylva-checkout-selection-v1", JSON.stringify(selection));
    // A new selection can replace a confirmed result. Uncertain submissions still need recovery.
    if (previous?.completed)
    {
      sessionStorage.removeItem(intentKey);
    }
  }

  async function change(operation, identity, quantity, revision)
  {
    if (!current)
    {
      await load();
    }
    const mode = current.mode;
    const write = async () =>
    {
      try
      {
        const guest = mode === "guest" ? storedGuest() : null;
        if (guest && guest.raw !== guestVersion)
        {
          throw Object.assign(new Error("Keranjang berubah di tab lain. Muat ulang sebelum melanjutkan."), { code: "conflict" });
        }
        const response = await channel.request("/api/cart/change",
          { mode, operation, revision: revision ?? current.revision, ...identity, quantity, ...(guest ? { items: guest.items } : {}) });
        if (guest)
        {
          if (storedGuest().raw !== guest.raw)
          {
            throw Object.assign(new Error("Keranjang berubah di tab lain. Muat ulang sebelum melanjutkan."), { code: "conflict" });
          }
          const next = JSON.stringify({ key: crypto.randomUUID(), updatedAt: Date.now(), items: response.items.map((item) =>
            ({ productId: item.productId, variantId: item.variantId, quantity: item.quantity })) });
          try
          {
            localStorage.setItem(guestKey, next);
          }
          catch
          {
            throw Object.assign(new Error("Keranjang tamu belum tersimpan. Periksa izin penyimpanan peramban."), { code: "saveError" });
          }
          guestVersion = next;
        }
        return accept(response);
      }
      catch (error)
      {
        error.code = codes[error.code] || error.code;
        throw error;
      }
    };
    return mode === "guest" && navigator.locks ? navigator.locks.request(guestKey, write) : write();
  }

  return {
    live: true, scenario: "normal", guestKey, load, mergeAfterLogin, takeMergeNotice, prepareCheckout,
    add(productId, variantId, quantity)
    {
      return change("add", { productId, variantId }, quantity);
    },
    mutate(lineId, quantity, revision)
    {
      if (lineId.startsWith("bq-"))
      {
        return change(quantity === null ? "remove" : "set", { lineId }, quantity, revision);
      }
      const [productId, variantId] = lineId.split("-");
      return change(quantity === null ? "remove" : "set", { productId, variantId: variantId === "0" ? null : variantId },
        quantity, revision);
    }
  };
})();
