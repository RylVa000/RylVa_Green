"use strict";

window.RylvaCheckoutAdapter = (() =>
{
  if (!window.RylvaBackend || !window.RylvaCartLiveRepository)
  {
    return null;
  }
  const channel = window.RylvaBackend.channel("/api/checkout");
  const intentKey = "rylva-checkout-order-intent-v1";
  const codes =
  {
    AUTHENTICATION_REQUIRED: "login", ACCESS_DENIED: "denied", CSRF_EXPIRED: "csrf",
    RATE_LIMITED: "rateLimited", ADDRESS_CHANGED: "addressChanged", CUTOFF_CHANGED: "cutoffChanged"
  };
  let account = null;
  let latestQuote = null;
  let storageAvailable = true;
  const onlineMethods =
  {
    qris: { name: "QRIS", detail: "Pindai kode QRIS untuk membayar", image: "qris.svg" },
    wallet: { name: "E-Wallet", detail: "Pilih dompet digital saat membayar", image: "gopay.png" },
    va: { name: "Virtual Account", detail: "Bayar dengan nomor virtual account dari bank pilihan", image: "bca.png" },
    transfer: { name: "Transfer Bank", detail: "Mandiri Bill Payment", image: "mandiri.png" },
    card: { name: "Kartu Kredit / Debit", detail: "Verifikasi mengikuti bank penerbit kartu", image: "card.svg" }
  };

  const providerChannels =
  {
    va: { bca: "bca_va", bni: "bni_va", bri: "bri_va", permata: "permata_va", danamon: "danamon_va", bsi: "bsi_va" },
    wallet: { gopay: "gopay", dana: "dana", ovo: "ovo", shopeepay: "shopeepay" }
  };

  function paymentOptions(id)
  {
    const method = { id, ...onlineMethods[id] };
    if (providerChannels[id])
    {
      const catalog = window.RylvaPaymentProviderCatalog.providersFor(id);
      method.providers = Object.entries(providerChannels[id]).map(([key, channel]) =>
        ({ ...catalog.find((provider) => provider.id === key), id: channel }));
    }
    return method;
  }

  function mapped(error)
  {
    error.code = codes[error.code] || error.code;
    return error;
  }

  function requestFor(context)
  {
    return {
      revision: context.revision, items: context.items.map(({ lineId, quantity, note }) => ({ lineId, quantity, note: note || "" })),
      addressId: context.addressId, date: context.date, slot: context.slot, serviceId: context.serviceId, method: context.method,
      ...(context.paymentProviderId ? { provider: context.paymentProviderId } : {}),
      ...(context.destinationId ? { destination_id: context.destinationId } : {}),
      gift: context.gift.enabled ? { message: context.gift.message, from: context.gift.from, anonymous: context.gift.anonymous } : {}
    };
  }

  function readIntent()
  {
    try
    {
      const value = JSON.parse(sessionStorage.getItem(intentKey));
      return account && value?.accountId === account.id ? value : null;
    }
    catch
    {
      storageAvailable = false;
      return null;
    }
  }

  function writeIntent(value)
  {
    if (value)
    {
      sessionStorage.setItem(intentKey, JSON.stringify(value));
    }
    else
    {
      sessionStorage.removeItem(intentKey);
    }
  }

  async function load()
  {
    try
    {
      await window.RylvaCartLiveRepository.load();
      const [data, profile] = await Promise.all([channel.loadConfiguration({ force: true }), window.RylvaBackend.request("/me")]);
      account = profile.account;
      const raw = JSON.parse(sessionStorage.getItem("rylva-checkout-selection-v1"));
      const selected = new Map((Array.isArray(raw) ? raw : []).map((entry) =>
        typeof entry === "string" ? [entry, null] : [entry?.lineId, entry?.quantity]));
      const items = data.cart.items.filter((item) => selected.has(item.lineId)).map((item) =>
      {
        const requested = selected.get(item.lineId);
        return {
          ...item,
          quantity: Number.isSafeInteger(requested) && requested > 0 ? Math.min(requested, item.quantity) : item.quantity,
          image: item.image && (window.RylvaQueryRouting?.physicalUrl(item.image) || item.image),
          note: ""
        };
      });
      const paymentMode = data.paymentMode || (data.sandboxPayment ? "sandbox" : null);
      const availableMethods = (data.paymentMethods ?? (paymentMode ? ["qris"] : []))
        .filter((id) => Object.hasOwn(onlineMethods, id));
      return {
        items, addresses: data.addresses, addressId: data.addresses[0]?.id ?? null,
        date: "", slot: "", serviceId: "", method: "", paymentProviderId: null, revision: data.cart.revision,
        gift: { enabled: false, message: "", from: "", to: "", anonymous: false },
        services: [], methods: [
          ...(data.codAvailable !== false ? [{ id: "cod", name: "Bayar di tempat", detail: "Bayar saat pesanan diterima", image: "cod.png" }] : []),
          ...availableMethods.map(paymentOptions)
        ],
        limits: { perProduct: data.cart.limits.perProduct, total: data.cart.limits.perOrder, addresses: data.addressLimit,
          gift: data.giftLimit, itemNote: 200 },
        schedule: data.schedule, mergeNotice: window.RylvaCartLiveRepository.takeMergeNotice()
      };
    }
    catch (error)
    {
      throw mapped(error);
    }
  }

  async function quote(context)
  {
    try
    {
      const request = requestFor(context);
      const result = await channel.request("/api/checkout/quote", request);
      return { ...result, request, at: Date.now() };
    }
    catch (error)
    {
      throw mapped(error);
    }
  }

  async function saveAddress(address)
  {
    const previous = new Set(account.addresses.map(({ id }) => id));
    try
    {
      const { account: updated } = await window.RylvaBackend.request("/me/addresses/save", { ...address, expectedVersion: account.version });
      account = updated;
      return account.addresses.find(({ id }) => address.id ? id === address.id : !previous.has(id));
    }
    catch (error)
    {
      throw mapped(error);
    }
  }

  async function removeAddress(id)
  {
    const { account: updated } = await window.RylvaBackend.request("/me/addresses/remove", { id, expectedVersion: account.version });
    account = updated;
    return account.addresses;
  }

  async function createOrder(context, key)
  {
    const checkout = requestFor(context);
    if (!latestQuote?.signature || JSON.stringify(checkout) !== JSON.stringify(latestQuote.request))
    {
      throw new Error("Rincian berubah. Perbarui kuotasi dan setujui kembali.");
    }
    const payload = { checkout, expires: latestQuote.expires, signature: latestQuote.signature, consent: true };
    try
    {
      writeIntent({ key, accountId: account.id });
    }
    catch
    {
      throw new Error("Identitas pesanan belum tersimpan di tab. Periksa izin penyimpanan sebelum mencoba lagi.");
    }
    try
    {
      const order = await channel.request("/api/checkout/place", payload, { idempotencyKey: key });
      markCompleted(key);
      return order;
    }
    catch (error)
    {
      if (error.status >= 500 || ["timeout", "offline", "service"].includes(error.code))
      {
        error.code = "uncertain";
      }
      else
      {
        writeIntent(null);
      }
      throw mapped(error);
    }
  }

  async function inspectIntent(key)
  {
    try
    {
      const order = await channel.request("/api/checkout/order?key=" + encodeURIComponent(key));
      markCompleted(key);
      return order;
    }
    catch (error)
    {
      if (error.status === 404)
      {
        error.code = "notCreated";
        writeIntent(null);
      }
      throw mapped(error);
    }
  }

  function markCompleted(key)
  {
    try
    {
      writeIntent({ key, accountId: account.id, completed: true });
    }
    catch
    {
      // The original intent can still be used to inspect the committed order.
    }
  }

  return {
    live: true, scenario: "normal", workbench: false, load, quote, createOrder, inspectIntent,
    refreshSchedule: async () => (await channel.loadConfiguration({ force: true })).schedule,
    payment: (orderId, operation) => channel.request("/api/checkout/payment", { orderId, operation }),
    acceptQuote: (quote) => latestQuote = quote,
    readIntent, saveAddress, removeAddress, addressBook: () => account.addresses,
    get storageAvailable() { return storageAvailable; },
    recover: () => { channel.recover(); window.RylvaBackend.recover(); },
    returnToCart: () => window.RylvaQueryRouting?.physicalUrl("/pages/customer/cart.html") || "/pages/customer/cart.html"
  };
})();
