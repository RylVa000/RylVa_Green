"use strict";

(() =>
{
  const data = window.RylvaBouquetPreviewData;
  const previewRepository = window.RylvaBouquetPreviewRepository;
  const live = Boolean(window.RylvaBackend && !previewRepository.workbench);
  const hasKonva = Boolean(window.RylvaBouquetKonvaStage && window.Konva);
  let liveRecipes = [];
  let liveRecipe = null;
  let liveRevision = "";
  let liveAuthenticated = false;
  let liveQuote = null;
  let lastSave = null;
  let konvaController = null;

  function inferGroupIcon(group, index)
  {
    const text = `${group.name || ""} ${group.id || ""}`.toLowerCase();
    if (/kartu|ucapan|card/.test(text) && !/pelengkap|hiasan|aksesori/.test(text)) return "card";
    if (/pelengkap|hiasan|aksesori|addon|boneka|cokelat|gift/.test(text)) return "addon";
    if (/kartu|ucapan|card/.test(text)) return "card";
    if (/kain|kertas|wrap|pembungkus|cellophane|kraft/.test(text)) return "paper-wrap";
    if (/pita|ribbon|tali/.test(text)) return "ribbon";
    if (/daun|foliage|pendamping|filler|hijau/.test(text)) return "foliage";
    if (/bunga|flower|utama/.test(text)) return "flower";
    return ["flower", "foliage", "paper-wrap", "ribbon", "card", "addon"][index % 6];
  }

  function applyLiveRecipe(recipe)
  {
    liveRecipe = recipe;
    data.groups.splice(0, data.groups.length, ...liveRecipe.groups.map((group, index) =>
      ({
        id: group.id,
        name: group.name,
        icon: inferGroupIcon(group, index),
        required: group.min > 0,
        mode: group.max === 1 ? "one" : "many",
        min: group.min,
        max: group.max
      })));
    data.options.splice(0, data.options.length, ...liveRecipe.groups.flatMap((group) => group.options.map((option) =>
    {
      const configuredMax = Number.isInteger(option.max) && option.max >= 1 ? option.max : 1;
      const availablePacks = Number.isInteger(option.availablePacks) ? option.availablePacks : configuredMax;
      const visualType = window.RylvaBouquetKonvaStage
        ? window.RylvaBouquetKonvaStage.inferVisualType(option, group)
        : (option.visualType || "auto");
      const visualColor = window.RylvaBouquetKonvaStage
        ? window.RylvaBouquetKonvaStage.inferColor(option, visualType)
        : (option.visualColor || "#375534");
      return {
        ...option,
        groupId: group.id,
        pack: option.pack || "1 pilihan",
        max: configuredMax,
        availablePacks,
        available: option.available !== false && availablePacks > 0,
        visualType,
        visualColor
      };
    })));
    data.emptyDraft = () => ({ productId: liveRecipe.id, selections: {}, quantity: 1, label: "", theme: "", message: "", sender: "", note: "" });
    data.price = (value) => liveRecipe.price + data.options.reduce((sum, option) => sum + option.price * (value.selections[option.id] || 0), 0);
    data.validate = (value, requireComplete = true) =>
    {
      const errors = [];
      if (value.productId !== liveRecipe.id || !Number.isInteger(value.quantity) || value.quantity < 1 || value.quantity > 20)
      {
        errors.push("Jumlah atau konfigurasi buket tidak valid.");
      }
      for (const [key, limit] of Object.entries(data.fields))
      {
        if (typeof value[key] !== "string" || Array.from(value[key]).length > limit)
        {
          errors.push("Catatan melampaui batas karakter.");
        }
      }
      for (const [id, quantity] of Object.entries(value.selections))
      {
        const option = data.options.find((entry) => entry.id === id);
        if (!option || !Number.isInteger(quantity) || quantity < 1 || quantity > option.max)
        {
          errors.push("Pilihan atau jumlah paket tidak valid.");
        }
        else if (!option.available || quantity > option.availablePacks)
        {
          errors.push(`${option.name}: stok bahan tidak mencukupi untuk ${quantity} paket.`);
        }
        else if (option.incompatible && value.selections[option.incompatible])
        {
          errors.push("Ada pilihan yang tidak dapat digabung.");
        }
      }
      for (const group of data.groups)
      {
        const count = data.options.filter((option) => option.groupId === group.id && value.selections[option.id]).length;
        if (count > group.max || (requireComplete && count < group.min))
        {
          errors.push(`${group.name}: pilih ${group.min === group.max ? group.min : group.min + "–" + group.max} jenis.`);
        }
      }
      return [...new Set(errors)];
    };
  }

  const liveRepository =
  {
    workbench: false,
    scenario: "normal",
    async load()
    {
      const response = await window.RylvaBackend.request("/api/bouquet");
      liveRecipes = response.recipes || [];
      liveAuthenticated = Boolean(response.authenticated);
      const query = new URLSearchParams(location.search);
      const edit = query.get("edit");
      const item = edit && liveAuthenticated
        ? response.cart.items.find((entry) => entry.lineId === edit && entry.configurationDraft)
        : null;
      if (edit && !liveAuthenticated)
      {
        throw Object.assign(new Error("Masuk dengan akun pelanggan untuk mengubah rakitan di keranjang."), { code: "guest" });
      }
      if (edit && !item)
      {
        throw Object.assign(new Error("Rakitan tidak tersedia di keranjang."), { code: "removed" });
      }
      const recipeId = item?.configurationDraft.productId || query.get("recipe");
      const productId = query.get("product");
      const chosen = liveRecipes.find((entry) => entry.id === recipeId)
        || (!recipeId ? (productId ? liveRecipes.find((entry) => entry.productId === productId || entry.slug === productId) : liveRecipes[0]) : null);
      if (!chosen)
      {
        throw Object.assign(new Error("Konfigurasi buket aktif belum tersedia."), { code: "unavailable" });
      }
      applyLiveRecipe(chosen);
      liveRevision = response.cart.revision || "";
      return {
        draft: item ? structuredClone(item.configurationDraft) : data.emptyDraft(),
        cart: response.cart,
        authenticated: liveAuthenticated,
        editLineId: item?.lineId || null,
        editRevision: item?.configurationRevision || null,
        groups: data.groups,
        options: data.options,
        previewAvailable: hasKonva
      };
    },
    async quote(value)
    {
      liveQuote = await window.RylvaBackend.request("/api/bouquet/quote", value);
      return liveQuote;
    },
    async save(value, lineId, revision, requestId)
    {
      const payload = {
        draft: value,
        lineId,
        revision: liveRevision,
        idempotencyKey: requestId,
        unitPrice: liveQuote.unitPrice,
        version: liveQuote.version
      };
      lastSave = payload;
      try
      {
        return await window.RylvaBackend.request("/api/bouquet/save", payload);
      }
      catch (error)
      {
        if (error.code === "BOUQUET_PRICE_CHANGED" && Number.isSafeInteger(error.newPrice))
        {
          throw Object.assign(error, {
            code: "priceChanged",
            oldPrice: Number.isSafeInteger(error.oldPrice) ? error.oldPrice : liveQuote.unitPrice,
            newPrice: error.newPrice,
            version: Number.isInteger(error.version) ? error.version : liveQuote.version
          });
        }
        if (error.status === 401)
        {
          throw Object.assign(error, { code: "session" });
        }
        if (error.code === "CART_ITEM_MISSING")
        {
          throw Object.assign(error, { code: "removed" });
        }
        if (error.code === "CART_CHANGED")
        {
          throw Object.assign(error, { code: "conflict" });
        }
        throw error;
      }
    },
    async reconcile()
    {
      return window.RylvaBackend.request("/api/bouquet/save", lastSave);
    },
    async refreshCart()
    {
      const cart = await window.RylvaCartLiveRepository.load();
      liveRevision = cart.revision;
      return cart;
    },
    recover()
    {
      window.RylvaBackend.recover();
    }
  };

  const repository = window.RylvaBouquetAdapter || (live ? liveRepository : previewRepository);
  const root = document.getElementById("bouquet-content");
  const dialog = document.getElementById("home-dialog");
  const dialogTitle = document.getElementById("home-dialog-title");
  const dialogBody = document.getElementById("home-dialog-body");
  const { escapeHtml, money } = window.RylvaProductCard;
  let model = null;
  let draft = null;
  let baseline = "";
  let groupId = "flowers";
  let filter = "";
  let quote = null;
  let quoteVersion = 0;
  let quotePending = false;
  let pending = false;
  let saved = false;
  let bypassLeave = false;
  let requestId = null;
  let uncertain = false;
  let priceChange = null;
  let dialogAction = null;
  let opener = null;
  let barObserver = null;
  let selectionObserver = null;
  let imageFailed = (live && !hasKonva) || repository.scenario === "brokenImage";
  let compositionLoading = !live;
  let imageRecoveryPending = false;
  let compositionImages = null;
  const STUDIO_STORAGE_KEY = "rylva:bouquet-studio:v1";
  const STUDIO_TTL_MS = 7 * 24 * 60 * 60 * 1000;
  const MAX_STUDIO_TABS = 6;
  let studioTabs = [];
  let activeTabId = "";
  let nextTabSeq = 1;
  let pendingInitialLayout = null;
  let thumbCaptureTimer = null;
  const spriteUrl = "/assets/images/bouquet/components.png";

  function usesStudioPersistence()
  {
    return Boolean(live && !repository.workbench && !model?.editLineId);
  }

  function cardOptionGroup()
  {
    if (!live || !model?.options?.length)
    {
      return null;
    }
    const cardOpt = model.options.find((option) => String(option.visualType || "").startsWith("card-"));
    return cardOpt ? (model.groups.find((g) => g.id === cardOpt.groupId) || null) : null;
  }

  function hasSelectedCard()
  {
    if (!live || !draft || !model?.options?.length)
    {
      return true;
    }
    return model.options.some((option) =>
      String(option.visualType || "").startsWith("card-") && Boolean(draft.selections?.[option.id]));
  }

  function cardTextLocked()
  {
    return Boolean(cardOptionGroup() && !hasSelectedCard());
  }

  function draftHasContent(candidate)
  {
    if (!candidate || typeof candidate !== "object")
    {
      return false;
    }
    if (Object.keys(candidate.selections || {}).length > 0)
    {
      return true;
    }
    if ((candidate.quantity || 1) > 1)
    {
      return true;
    }
    return ["label", "theme", "message", "sender", "note"].some((key) => String(candidate[key] || "").trim() !== "");
  }

  function sanitizeLayoutState(raw)
  {
    const clean = { offsets: {}, layers: {} };
    if (!raw || typeof raw !== "object")
    {
      return clean;
    }
    if (raw.offsets && typeof raw.offsets === "object")
    {
      let count = 0;
      for (const [key, point] of Object.entries(raw.offsets))
      {
        if (count >= 60) break;
        if (typeof key === "string" && key.length <= 120 && point && Number.isFinite(point.x) && Number.isFinite(point.y))
        {
          clean.offsets[key] = { x: Math.round(point.x), y: Math.round(point.y) };
          count++;
        }
      }
    }
    if (raw.layers && typeof raw.layers === "object")
    {
      let count = 0;
      for (const [key, value] of Object.entries(raw.layers))
      {
        if (count >= 60) break;
        if (typeof key === "string" && key.length <= 120 && Number.isFinite(value))
        {
          clean.layers[key] = Math.round(value);
          count++;
        }
      }
    }
    return clean;
  }

  function sanitizeDraftForRecipe(rawDraft, recipe)
  {
    const clean = {
      productId: recipe.id,
      selections: {},
      quantity: 1,
      label: "",
      theme: "",
      message: "",
      sender: "",
      note: ""
    };
    if (!rawDraft || typeof rawDraft !== "object")
    {
      return clean;
    }
    const qty = Number.parseInt(rawDraft.quantity, 10);
    if (Number.isInteger(qty) && qty >= 1 && qty <= 20)
    {
      clean.quantity = qty;
    }
    for (const [key, limit] of Object.entries(data.fields))
    {
      if (typeof rawDraft[key] === "string")
      {
        clean[key] = Array.from(rawDraft[key]).slice(0, limit).join("");
      }
    }
    const rawSelections = rawDraft.selections && typeof rawDraft.selections === "object" ? rawDraft.selections : {};
    for (const group of recipe.groups || [])
    {
      let picked = 0;
      for (const option of group.options || [])
      {
        if (picked >= group.max) break;
        const count = Number.parseInt(rawSelections[option.id], 10);
        const max = Number.isInteger(option.max) && option.max >= 1 ? option.max : 1;
        if (Number.isInteger(count) && count >= 1)
        {
          clean.selections[option.id] = Math.min(count, max);
          picked++;
        }
      }
    }
    return clean;
  }

  function getActiveStudioTab()
  {
    return studioTabs.find((tab) => tab.id === activeTabId) || null;
  }

  function nextDefaultTabTitle()
  {
    const used = new Set();
    studioTabs.forEach((tab) =>
    {
      const match = /^Buket (\d+)$/.exec((tab.title || "").trim());
      if (match)
      {
        used.add(Number.parseInt(match[1], 10));
      }
    });
    let num = 1;
    while (used.has(num))
    {
      num++;
    }
    return "Buket " + num;
  }

  function renumberDefaultTabTitles()
  {
    let seq = 1;
    studioTabs.forEach((tab) =>
    {
      if (/^Buket \d+$/.test((tab.title || "").trim()))
      {
        tab.title = "Buket " + seq;
      }
      seq++;
    });
    nextTabSeq = studioTabs.length + 1;
  }

  function createStudioTab(recipeId, initialDraft = null, overrides = {})
  {
    const seq = nextTabSeq++;
    const recipe = liveRecipes.find((entry) => entry.id === recipeId) || liveRecipe;
    const baseDraft = initialDraft
      ? sanitizeDraftForRecipe(initialDraft, recipe)
      : { productId: recipe.id, selections: {}, quantity: 1, label: "", theme: "", message: "", sender: "", note: "" };
    return {
      id: overrides.id || ("tab-" + Date.now().toString(36) + "-" + seq + "-" + Math.random().toString(36).slice(2, 6)),
      title: overrides.title || nextDefaultTabTitle(),
      recipeId: recipe.id,
      draft: baseDraft,
      layout: sanitizeLayoutState(overrides.layout),
      groupId: overrides.groupId || (recipe.groups?.[0]?.id || groupId),
      thumbnail: typeof overrides.thumbnail === "string" && overrides.thumbnail.startsWith("data:image/") ? overrides.thumbnail : "",
      savedToCart: Boolean(overrides.savedToCart),
      updatedAt: Date.now()
    };
  }

  function computeTabSummary(tab)
  {
    const recipe = liveRecipes.find((entry) => entry.id === tab.recipeId) || liveRecipe;
    if (!recipe)
    {
      return { selectedCount: 0, unitPrice: 0, subtotal: 0, isComplete: false, items: [] };
    }
    const optionMap = new Map();
    const groups = recipe.groups || [];
    groups.forEach((group) =>
    {
      (group.options || []).forEach((option) => optionMap.set(option.id, { option, group }));
    });
    let extra = 0;
    const items = [];
    for (const [optId, qty] of Object.entries(tab.draft?.selections || {}))
    {
      const found = optionMap.get(optId);
      if (!found || !Number.isInteger(qty) || qty < 1) continue;
      extra += (found.option.price || 0) * qty;
      items.push({
        name: found.option.name,
        pack: found.option.pack || "1 pilihan",
        qty,
        price: (found.option.price || 0) * qty,
        groupName: found.group.name
      });
    }
    const isComplete = groups.every((group) =>
    {
      const count = (group.options || []).filter((option) => tab.draft?.selections?.[option.id]).length;
      return count >= group.min && count <= group.max;
    });
    const quantity = Math.max(1, Math.min(20, Number.parseInt(tab.draft?.quantity, 10) || 1));
    const unitPrice = (recipe.price || 0) + extra;
    return {
      selectedCount: items.length,
      unitPrice,
      subtotal: unitPrice * quantity,
      quantity,
      isComplete,
      items
    };
  }

  function syncActiveTabFromEditor()
  {
    if (!usesStudioPersistence() || !draft)
    {
      return;
    }
    const current = getActiveStudioTab();
    if (!current)
    {
      return;
    }
    current.recipeId = liveRecipe?.id || current.recipeId;
    current.draft = structuredClone(draft);
    current.groupId = groupId;
    if (konvaController)
    {
      current.layout = sanitizeLayoutState(konvaController.getLayout());
    }
    current.updatedAt = Date.now();
  }

  function captureActiveTabThumbnail()
  {
    if (!usesStudioPersistence() || !konvaController || !draft)
    {
      return;
    }
    const current = getActiveStudioTab();
    if (!current)
    {
      return;
    }
    if (!draftHasContent(draft))
    {
      current.thumbnail = "";
      return;
    }
    try
    {
      current.thumbnail = konvaController.toDataURL({ mimeType: "image/jpeg", quality: 0.72, pixelRatio: 0.65 });
    }
    catch
    {
      // Keep existing thumbnail if canvas capture fails.
    }
  }

  function scheduleThumbCapture()
  {
    clearTimeout(thumbCaptureTimer);
    if (!usesStudioPersistence())
    {
      return;
    }
    thumbCaptureTimer = setTimeout(() =>
    {
      captureActiveTabThumbnail();
      persistStudioState(false);
    }, 450);
  }

  function clearStudioStorage()
  {
    try { localStorage.removeItem(STUDIO_STORAGE_KEY); } catch {}
    try { sessionStorage.removeItem(STUDIO_STORAGE_KEY); } catch {}
  }

  function readStudioStorage()
  {
    const parseFrom = (storage) =>
    {
      try
      {
        const raw = storage.getItem(STUDIO_STORAGE_KEY);
        if (!raw) return null;
        const parsed = JSON.parse(raw);
        if (!parsed || parsed.version !== 1 || !Array.isArray(parsed.tabs)) return null;
        if (!Number.isFinite(parsed.updatedAt) || (Date.now() - parsed.updatedAt) > STUDIO_TTL_MS)
        {
          storage.removeItem(STUDIO_STORAGE_KEY);
          return null;
        }
        return parsed;
      }
      catch
      {
        return null;
      }
    };
    return parseFrom(localStorage) || parseFrom(sessionStorage);
  }

  function persistStudioState(refreshBadge = true)
  {
    if (!usesStudioPersistence())
    {
      return;
    }
    syncActiveTabFromEditor();
    const unsavedTabs = studioTabs.filter((tab) => !tab.savedToCart);
    const hasAnything = unsavedTabs.length > 1
      || (unsavedTabs.length === 1 && (draftHasContent(unsavedTabs[0].draft)
        || Object.keys(unsavedTabs[0].layout?.offsets || {}).length > 0
        || Object.keys(unsavedTabs[0].layout?.layers || {}).length > 0));
    if (!hasAnything)
    {
      clearStudioStorage();
    }
    else
    {
      const resolvedActive = unsavedTabs.some((tab) => tab.id === activeTabId)
        ? activeTabId
        : unsavedTabs[0].id;
      const payload = {
        version: 1,
        updatedAt: Date.now(),
        activeTabId: resolvedActive,
        nextTabSeq,
        knownRecipeIds: liveRecipes.map((entry) => entry.id),
        tabs: unsavedTabs.map((tab) => ({
          id: tab.id,
          title: tab.title,
          recipeId: tab.recipeId,
          draft: tab.draft,
          layout: tab.layout,
          groupId: tab.groupId,
          thumbnail: tab.thumbnail || "",
          updatedAt: tab.updatedAt || Date.now()
        }))
      };
      const write = (storage, dataObj) =>
      {
        try
        {
          storage.setItem(STUDIO_STORAGE_KEY, JSON.stringify(dataObj));
          return true;
        }
        catch
        {
          return false;
        }
      };
      if (!write(localStorage, payload))
      {
        const compact = { ...payload, tabs: payload.tabs.map((tab) => ({ ...tab, thumbnail: "" })) };
        if (!write(localStorage, compact))
        {
          write(sessionStorage, compact);
        }
      }
    }
    if (refreshBadge)
    {
      const badge = document.getElementById("bouquet-autosave-badge");
      if (badge)
      {
        badge.textContent = hasAnything ? "✓ Tersimpan otomatis" : "Siap meracik";
      }
    }
  }

  const header = window.RylvaHomepageHeader.init(
  {
    readCart: () => repository.workbench
      ? Promise.resolve(model?.cart || { items: [], revision: 0, mode: "account", limits: { perProduct: 20, perOrder: 50 } })
      : window.RylvaCartPreviewRepository.load(),
    removeItem: async (lineId) =>
    {
      if (repository.workbench)
      {
        return { ...model.cart, items: model.cart.items.filter((item) => item.lineId !== lineId) };
      }
      const cart = await window.RylvaCartPreviewRepository.load();
      return window.RylvaCartPreviewRepository.mutate(lineId, null, cart.revision);
    },
    onCartChange: (cart) =>
    {
      updateCount(cart);
      if (model)
      {
        model.cart = cart;
      }
    },
    openDetail: (slug) =>
    {
      const depart = () =>
      {
        bypassLeave = true;
        window.RylvaProductNavigation.open(slug);
      };
      if (dirty())
      {
        confirmLeave(depart);
      }
      else
      {
        depart();
      }
    },
    openSaved: () => location.assign("/pages/customer/wishlist.html"),
    browseCollection: () => location.assign("/pages/public/catalog.html")
  });

  function updateCount(cart)
  {
    const count = cart.items.reduce((sum, item) => sum + item.quantity, 0);
    window.RylvaStorefrontCartBadge.update(count);
  }

  function dirty()
  {
    return draft && !saved && JSON.stringify(draft) !== baseline;
  }

  function action(name, label, secondary = false)
  {
    return '<button type="button" class="bq-button' + (secondary ? ' bq-secondary' : '')
      + '" data-bq-action="' + name + '">' + label + '</button>';
  }

  function showDialog(title, body, callback = null)
  {
    opener = document.activeElement;
    dialogAction = callback;
    dialogTitle.textContent = title;
    dialogBody.innerHTML = body;
    dialog.showModal();
    dialog.querySelector("button")?.focus();
  }

  dialog.addEventListener("close", () =>
  {
    dialog.classList.remove("is-compare");
    opener?.isConnected && opener.focus({ preventScroll: true });
    dialogAction = null;
  });

  function confirmLeave(callback)
  {
    if (usesStudioPersistence())
    {
      captureActiveTabThumbnail();
      persistStudioState(false);
      callback();
      return;
    }
    if (!dirty())
    {
      callback();
      return;
    }
    showDialog("Tinggalkan rakitan?", '<p>Perubahan ini belum ditambahkan ke keranjang. Tetap di sini untuk melanjutkan.</p>'
      + '<div class="bq-dialog-actions">' + action("close", "Tetap meracik", true)
      + action("confirm", "Buang perubahan") + "</div>", callback);
  }

  function state(title, description, code)
  {
    konvaController?.destroy();
    konvaController = null;
    root.setAttribute("aria-busy", "false");
    const access = ["guest", "session", "verification"].includes(code);
    const login = new URL("/pages/auth/customer-login.html", location.origin);
    login.searchParams.set("returnTo", location.pathname + location.search);
    root.innerHTML = '<section class="bq-state" aria-labelledby="bouquet-state-title">'
      + '<h1 id="bouquet-state-title">' + title + '</h1><p>' + escapeHtml(description) + '</p>'
      + '<div class="bq-dialog-actions">'
      + (access ? '<a class="bq-button" href="' + escapeHtml(login.pathname + login.search) + '">Masuk untuk meracik</a>'
        : ["notFound", "removed", "unavailable", "denied"].includes(code) ? "" : action("load", "Coba lagi"))
      + '<a class="bq-button bq-secondary" href="/pages/public/catalog.html">Kembali ke Katalog</a></div></section>';
  }

  function sprite(option, className = "")
  {
    return '<span class="bq-sprite bq-sprite-' + option.visual + " " + className + '" aria-hidden="true"></span>';
  }

  function optionVisualMark(option, className = "")
  {
    if (live)
    {
      if (window.RylvaBouquetKonvaStage?.getOptionThumbnailHtml)
      {
        return window.RylvaBouquetKonvaStage.getOptionThumbnailHtml(option, className);
      }
      return '<span class="bq-swatch ' + className + '" style="--bq-swatch:' + escapeHtml(option.visualColor || "#375534") + '" aria-hidden="true"></span>';
    }
    return imageFailed ? "" : sprite(option, className);
  }

  function incompatibleBlocker(option)
  {
    if (option.incompatible && draft.selections[option.incompatible])
    {
      return data.options.find((candidate) => candidate.id === option.incompatible) || null;
    }
    return data.options.find((candidate) => draft.selections[candidate.id] && candidate.incompatible === option.id) || null;
  }

  function buildLoginRecoveryUrl()
  {
    if (usesStudioPersistence())
    {
      captureActiveTabThumbnail();
      persistStudioState(false);
    }
    const target = new URL("/pages/auth/customer-login.html", location.origin);
    const returnUrl = new URL("/pages/customer/bouquet-customizer.html", location.origin);
    if (live && liveRecipe)
    {
      returnUrl.searchParams.set("recipe", liveRecipe.id);
    }
    try
    {
      const recoveryId = crypto.randomUUID();
      sessionStorage.setItem("rylva-bouquet-recovery-" + recoveryId, JSON.stringify(
      {
        version: 2,
        expiresAt: Date.now() + 30 * 60000,
        recipeId: live && liveRecipe ? liveRecipe.id : draft.productId,
        draft,
        layout: konvaController ? sanitizeLayoutState(konvaController.getLayout()) : null,
        editLineId: model.editLineId,
        editRevision: model.editRevision
      }));
      returnUrl.searchParams.set("recovery", recoveryId);
    }
    catch
    {
      // Fall back to returning directly to the recipe page without stored draft.
    }
    target.searchParams.set("returnTo", returnUrl.pathname + returnUrl.search);
    return target.pathname + target.search;
  }

  function renderTabsBar()
  {
    const bar = document.getElementById("bouquet-tabs-bar");
    if (!bar || !usesStudioPersistence())
    {
      return;
    }
    syncActiveTabFromEditor();
    const canAdd = studioTabs.length < MAX_STUDIO_TABS;
    const canDuplicate = canAdd && draftHasContent(draft);
    const unsavedHasContent = studioTabs.some((tab) => !tab.savedToCart && draftHasContent(tab.draft));
    bar.innerHTML = `
      <div class="bq-tabs-list" role="tablist" aria-label="Daftar tab rakitan buket">
        ${studioTabs.map((tab) =>
        {
          const isActive = tab.id === activeTabId;
          const summary = computeTabSummary(tab);
          const displayTitle = (tab.draft?.label || "").trim() || tab.title;
          const metaText = tab.savedToCart
            ? "✓ Masuk keranjang"
            : summary.selectedCount > 0
              ? `${summary.selectedCount} jenis · ${money(summary.subtotal)}`
              : "Belum dipilih";
          return `
            <div class="bq-tab ${isActive ? "is-active" : ""} ${tab.savedToCart ? "is-saved" : ""}">
              <button type="button" class="bq-tab-select" role="tab" aria-selected="${isActive}"
                data-bq-tab="${escapeHtml(tab.id)}" title="${escapeHtml(displayTitle)}">
                <span class="bq-tab-title">${escapeHtml(displayTitle)}</span>
                <span class="bq-tab-meta">${escapeHtml(metaText)}</span>
              </button>
              ${studioTabs.length > 1 ? `
                <button type="button" class="bq-tab-close" data-bq-close-tab="${escapeHtml(tab.id)}"
                  aria-label="Tutup ${escapeHtml(displayTitle)}" title="Tutup tab">×</button>` : ""}
            </div>`;
        }).join("")}
      </div>
      <div class="bq-tabs-actions">
        <button type="button" class="bq-tab-btn" data-bq-action="new-tab" ${canAdd ? "" : "disabled"}
          title="${canAdd ? "Buat tab buket baru" : `Maksimal ${MAX_STUDIO_TABS} tab perbandingan`}">+ Tab Baru</button>
        <button type="button" class="bq-tab-btn" data-bq-action="duplicate-tab" ${canDuplicate ? "" : "disabled"}
          title="Gandakan susunan tab aktif untuk dibandingkan">Duplikat</button>
        ${studioTabs.length >= 2 ? `
          <button type="button" class="bq-tab-btn is-primary" data-bq-action="compare-tabs">Bandingkan (${studioTabs.length})</button>` : ""}
        <span class="bq-autosave-badge" id="bouquet-autosave-badge" aria-live="polite">${unsavedHasContent ? "✓ Tersimpan otomatis" : "Siap meracik"}</span>
      </div>`;
  }

  function syncFormInputsFromDraft()
  {
    const qtyInput = document.getElementById("bouquet-quantity");
    if (qtyInput)
    {
      qtyInput.value = String(draft.quantity);
    }
    for (const [key, limit] of Object.entries(data.fields))
    {
      const el = document.getElementById("bouquet-" + key);
      if (el)
      {
        el.value = draft[key] || "";
        const len = Array.from(el.value).length;
        el.setAttribute("aria-invalid", String(len > limit));
        const counter = document.getElementById("bouquet-" + key + "-count");
        if (counter)
        {
          counter.textContent = len + "/" + limit;
        }
      }
    }
  }

  function switchToTab(targetId, { saveCurrent = true, force = false } = {})
  {
    if (!usesStudioPersistence() || pending || uncertain)
    {
      return;
    }
    const target = studioTabs.find((tab) => tab.id === targetId);
    if (!target || (!force && target.id === activeTabId))
    {
      return;
    }
    clearTimeout(thumbCaptureTimer);
    if (saveCurrent && activeTabId)
    {
      syncActiveTabFromEditor();
      captureActiveTabThumbnail();
      const previous = getActiveStudioTab();
      if (previous && previous.savedToCart && studioTabs.length > 1)
      {
        studioTabs = studioTabs.filter((tab) => tab.id !== previous.id);
        renumberDefaultTabTitles();
      }
    }
    activeTabId = target.id;
    const matchedRecipe = liveRecipes.find((entry) => entry.id === target.recipeId) || liveRecipe;
    if (matchedRecipe && matchedRecipe.id !== liveRecipe?.id)
    {
      applyLiveRecipe(matchedRecipe);
      model.groups = data.groups;
      model.options = data.options;
      const recipeSelect = document.getElementById("live-bouquet-recipe");
      if (recipeSelect)
      {
        recipeSelect.value = matchedRecipe.id;
      }
    }
    draft = sanitizeDraftForRecipe(target.draft, liveRecipe);
    groupId = model.groups.some((g) => g.id === target.groupId) ? target.groupId : (model.groups[0]?.id || groupId);
    filter = "";
    const filterInput = document.getElementById("bouquet-filter");
    if (filterInput) filterInput.value = "";
    saved = Boolean(target.savedToCart);
    requestId = null;
    priceChange = null;
    uncertain = false;
    baseline = JSON.stringify(draft);
    if (konvaController)
    {
      konvaController.setLayout(target.layout || { offsets: {}, layers: {} }, false);
    }
    else
    {
      pendingInitialLayout = sanitizeLayoutState(target.layout);
    }
    syncFormInputsFromDraft();
    renderTabsBar();
    renderCategories();
    renderOptions();
    renderSelection();
    renderPreview();
    feedback("");
    updateQuote();
    persistStudioState();
  }

  function createNewTab()
  {
    if (!usesStudioPersistence() || studioTabs.length >= MAX_STUDIO_TABS || pending || uncertain)
    {
      return;
    }
    syncActiveTabFromEditor();
    captureActiveTabThumbnail();
    const tab = createStudioTab(liveRecipe.id);
    studioTabs.push(tab);
    switchToTab(tab.id);
  }

  function duplicateActiveTab()
  {
    if (!usesStudioPersistence() || studioTabs.length >= MAX_STUDIO_TABS || !draftHasContent(draft) || pending || uncertain)
    {
      return;
    }
    syncActiveTabFromEditor();
    captureActiveTabThumbnail();
    const current = getActiveStudioTab();
    const baseName = ((current?.draft?.label || "").trim() || current?.title || "Buket");
    const clonedDraft = structuredClone(draft);
    if (clonedDraft.label)
    {
      clonedDraft.label = Array.from(`${clonedDraft.label} (Salinan)`).slice(0, data.fields.label).join("");
    }
    const tab = createStudioTab(liveRecipe.id, clonedDraft, {
      title: `${baseName} (Salinan)`,
      layout: current?.layout || {},
      groupId,
      thumbnail: current?.thumbnail || ""
    });
    studioTabs.push(tab);
    switchToTab(tab.id);
  }

  function performCloseTab(targetId)
  {
    clearTimeout(thumbCaptureTimer);
    const idx = studioTabs.findIndex((tab) => tab.id === targetId);
    if (idx === -1)
    {
      return;
    }
    const wasActive = studioTabs[idx].id === activeTabId;
    if (!wasActive)
    {
      syncActiveTabFromEditor();
      studioTabs.splice(idx, 1);
      renumberDefaultTabTitles();
      renderTabsBar();
      persistStudioState();
      return;
    }
    studioTabs.splice(idx, 1);
    renumberDefaultTabTitles();
    if (!studioTabs.length)
    {
      const fresh = createStudioTab(liveRecipe.id);
      studioTabs = [fresh];
      activeTabId = "";
      switchToTab(fresh.id, { saveCurrent: false });
      return;
    }
    const fallback = studioTabs[Math.max(0, idx - 1)];
    activeTabId = "";
    switchToTab(fallback.id, { saveCurrent: false });
  }

  function openCompareDialog()
  {
    if (!usesStudioPersistence() || studioTabs.length < 2)
    {
      return;
    }
    syncActiveTabFromEditor();
    captureActiveTabThumbnail();
    persistStudioState(false);
    const cardsHtml = studioTabs.map((tab) =>
    {
      const isCurrent = tab.id === activeTabId;
      const summary = computeTabSummary(tab);
      const displayTitle = (tab.draft?.label || "").trim() || tab.title;
      const statusLabel = tab.savedToCart
        ? "Di keranjang"
        : isCurrent
          ? "Sedang dibuka"
          : summary.isComplete
            ? "Siap pesan"
            : "Belum lengkap";
      const statusClass = !tab.savedToCart && !summary.isComplete ? "is-warn" : "";
      const listHtml = summary.items.length
        ? `<ul class="bq-compare-items">${summary.items.map((item) =>
          `<li>${escapeHtml(item.name)}${item.qty > 1 ? ` × ${item.qty}` : ""}</li>`).join("")}</ul>`
        : '<p class="bq-compare-thumb-empty">Belum ada bunga atau pembungkus dipilih.</p>';
      return `
        <article class="bq-compare-card ${isCurrent ? "is-current" : ""}">
          <div class="bq-compare-head">
            <strong title="${escapeHtml(displayTitle)}">${escapeHtml(displayTitle)}</strong>
            <span class="bq-compare-pill ${statusClass}">${escapeHtml(statusLabel)}</span>
          </div>
          <div class="bq-compare-thumb">
            ${tab.thumbnail
              ? `<img src="${tab.thumbnail}" alt="Pratinjau ${escapeHtml(displayTitle)}">`
              : '<span class="bq-compare-thumb-empty">Buka tab ini sebentar untuk memuat gambar pratinjau</span>'}
          </div>
          ${listHtml}
          <div class="bq-compare-price">
            <span>${summary.quantity} buket</span>
            <strong>${money(summary.subtotal)}</strong>
          </div>
          <button type="button" class="bq-button ${isCurrent ? "bq-secondary" : ""}" data-bq-compare-pick="${escapeHtml(tab.id)}">
            ${isCurrent ? "Lanjut edit tab ini" : "Pilih tab ini"}
          </button>
        </article>`;
    }).join("");
    dialog.classList.add("is-compare");
    showDialog(
      "Bandingkan Rakitan Buket",
      `<p class="bq-compare-intro">Bandingkan susunan, isi bahan, dan estimasi harga dari seluruh tab Anda sebelum memasukkan ke keranjang.</p>
       <div class="bq-compare-grid">${cardsHtml}</div>
       <div class="bq-dialog-actions">${action("close", "Tutup", true)}</div>`
    );
  }

  function renderEditor()
  {
    konvaController?.destroy();
    konvaController = null;
    root.setAttribute("aria-busy", "false");
    const useKonva = live && hasKonva;
    const referenceImage = live && liveRecipe?.image
      ? (window.RylvaQueryRouting?.physicalUrl(liveRecipe.image) || liveRecipe.image)
      : null;
    root.innerHTML = `
      <div class="bq-heading">
        <div>
          <h1>${model.editLineId ? "Ubah rakitan buket" : "Racik buket Anda"}</h1>
          <p>Pilih bunga, kain pembungkus, pita, kartu ucapan, dan pelengkap sesuai selera Anda.</p>
          ${live && !model.editLineId ? '<div class="bq-field bq-recipe-field"' + (liveRecipes.length <= 1 ? ' hidden' : '') + '><label for="live-bouquet-recipe">Pilih paket dasar buket</label><select id="live-bouquet-recipe">' + liveRecipes.map((recipe) => '<option value="' + escapeHtml(recipe.id) + '"' + (recipe.id === liveRecipe.id ? ' selected' : '') + '>' + escapeHtml(recipe.name + " · " + recipe.variant) + '</option>').join("") + '</select></div>' : ""}
        </div>
        <div class="bq-heading-actions">
          ${model.editLineId ? '<a class="bq-text-button" href="/pages/customer/cart.html">Batal & kembali ke Keranjang</a>' : ""}
          <button class="bq-text-button" type="button" data-bq-action="reset">Reset rakitan</button>
        </div>
      </div>
      ${usesStudioPersistence() ? '<section class="bq-tabs-bar" id="bouquet-tabs-bar" aria-label="Tab rakitan buket"></section>' : ""}
      <div class="bq-layout">
        <nav class="bq-categories" aria-label="Kategori pilihan buket" id="bouquet-categories"></nav>
        <div class="bq-center">
          <section class="bq-preview" aria-labelledby="bouquet-preview-title">
            <div class="bq-section-heading">
              <h2 id="bouquet-preview-title">Pratinjau buket</h2>
              <div class="bq-preview-actions">
                ${useKonva ? '<button type="button" class="bq-text-button" id="bouquet-tidy" data-bq-action="tidy-stage" hidden>Rapikan susunan</button>' : ""}
                <button type="button" class="bq-text-button" data-bq-action="zoom" ${live && !useKonva ? "hidden" : ""}>Perbesar</button>
              </div>
            </div>
            <div class="bq-stage" id="bouquet-stage" role="img" aria-label="Belum ada bunga dipilih"></div>
            <p class="bq-caption" id="bouquet-preview-caption" ${live && !useKonva ? "hidden" : ""}>${useKonva ? "Geser bunga, daun, pelengkap, atau kartu untuk menata posisi. Klik kanan elemen untuk mengatur lapisan (depan/belakang). Susunan ini menjadi patokan tata letak untuk florist." : "Susunan ilustratif otomatis. Hasil rangkaian florist dapat berbeda."}</p>
            ${referenceImage ? `
              <div class="bq-reference-bar">
                <span>Foto referensi produk ${escapeHtml(liveRecipe.name)}</span>
                <button type="button" class="bq-text-button" data-bq-action="view-reference">Lihat foto produk</button>
              </div>` : ""}
          </section>
          ${live && liveRecipe.baseMaterials?.length ? `
            <section class="bq-base-materials" aria-labelledby="bouquet-base-title">
              <div class="bq-section-heading">
                <h2 id="bouquet-base-title">Bahan dasar</h2>
                <span class="bq-tag">Tetap</span>
              </div>
              <p class="bq-caption">Sudah termasuk harga dasar. Bahan berikut selalu disertakan pada setiap buket dan tidak dapat diubah.</p>
              <ul>
                ${liveRecipe.baseMaterials.map((material) => `
                  <li>
                    <strong>${escapeHtml(material.name)}</strong>
                    <span>${new Intl.NumberFormat("id-ID", { maximumFractionDigits: 2 }).format(material.quantity)} ${escapeHtml(material.unit)} / buket</span>
                  </li>`).join("")}
              </ul>
            </section>` : ""}
          <section class="bq-selected" aria-labelledby="bouquet-selected-title">
            <div class="bq-section-heading">
              <h2 id="bouquet-selected-title">Pilihan Anda</h2>
              <div class="bq-selected-tools">
                <span class="bq-caption" id="bouquet-selected-count"></span>
                <div class="bq-carousel-controls" id="bouquet-selected-controls" hidden>
                  <button type="button" data-bq-action="selected-previous" aria-controls="bouquet-selected-list" aria-label="Geser pilihan sebelumnya">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                      <path d="m14 6-6 6 6 6"></path>
                    </svg>
                  </button>
                  <button type="button" data-bq-action="selected-next" aria-controls="bouquet-selected-list" aria-label="Geser pilihan berikutnya">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                      <path d="m10 6 6 6-6 6"></path>
                    </svg>
                  </button>
                </div>
              </div>
            </div>
            <div id="bouquet-selected"></div>
          </section>
          <details class="bq-notes" id="bouquet-notes">
            <summary>Pesan kartu &amp; catatan <span>Opsional</span></summary>
            <div class="bq-note-fields">
              ${noteField("label", "Nama rakitan", false, "Untuk memudahkan Anda mengenali buket ini.")}
              ${noteField("theme", "Tema atau acara", false, "Contoh: wisuda atau ulang tahun.")}
              <div class="bq-card-lock-note" id="bouquet-card-lock-note" hidden>
                <p>Pilih <strong>Model Kartu Ucapan</strong> terlebih dahulu untuk menulis pesan kartu &amp; nama pengirim.</p>
                <button type="button" class="bq-text-button" data-bq-action="goto-card-group">Pilih Kartu Ucapan</button>
              </div>
              ${noteField("message", "Pesan kartu", true, "Tampil langsung pada pratinjau kartu di buket.")}
              ${noteField("sender", "Nama pengirim", false, "Kosongkan bila tidak ingin dicantumkan.")}
              ${noteField("note", "Catatan untuk florist", true, "Ketersediaan bahan mengikuti pilihan yang tersedia.")}
            </div>
          </details>
        </div>
        <aside class="bq-options-panel" aria-label="Pilihan dan harga buket">
          <div class="bq-options-body">
            <div class="bq-section-heading">
              <h2 id="bouquet-group-title"></h2>
              <span class="bq-tag" id="bouquet-required"></span>
            </div>
            <p class="bq-caption" id="bouquet-group-help"></p>
            <label class="bq-search" for="bouquet-filter">
              <span>Cari pilihan</span>
              <input type="search" id="bouquet-filter" placeholder="Cari bunga, kain, pita, atau pelengkap…" autocomplete="off">
            </label>
            <div id="bouquet-options"></div>
            <div class="bq-group-navigation">
              <button class="bq-text-button" type="button" data-bq-action="previous-group">Sebelumnya</button>
              <button class="bq-text-button" type="button" data-bq-action="next-group">Berikutnya</button>
            </div>
          </div>
          <section class="bq-pricing" aria-labelledby="bouquet-price-title">
            <h2 id="bouquet-price-title">Ringkasan harga</h2>
            <details class="bq-price-details">
              <summary>Rincian harga per buket</summary>
              <dl id="bouquet-breakdown"></dl>
            </details>
            <div class="bq-quantity-line">
              <label for="bouquet-quantity">Jumlah buket</label>
              <div class="bq-stepper">
                <button type="button" data-bq-action="less-bouquets" aria-label="Kurangi jumlah buket">−</button>
                <input type="number" id="bouquet-quantity" min="1" max="20" step="1" value="${draft.quantity}" inputmode="numeric">
                <button type="button" data-bq-action="more-bouquets" aria-label="Tambah jumlah buket">+</button>
              </div>
            </div>
            <p class="bq-caption">Maksimal 20 buket per produk. Belum termasuk ongkir.</p>
            <p class="bq-stock-note" id="bouquet-stock-note" role="status" hidden></p>
            <div id="bouquet-validation" class="bq-validation" role="status"></div>
            ${live && !liveAuthenticated ? '<p class="bq-guest-hint">Anda dapat meracik dan melihat harga langsung. Masuk akun pelanggan saat menambahkan ke keranjang agar rakitan tersimpan otomatis.</p>' : ""}
            <div class="bq-purchase-bar" id="bouquet-purchase-bar">
              <div class="bq-total">
                <span>Subtotal</span>
                <strong id="bouquet-subtotal" role="status" aria-live="polite" aria-atomic="true">Menghitung…</strong>
              </div>
              <button class="bq-button" type="button" id="bouquet-submit" data-bq-action="save" disabled>
                ${live && !liveAuthenticated ? "Masuk & Tambah ke Keranjang" : (model.editLineId ? "Simpan perubahan" : "Tambah ke Keranjang")}
              </button>
            </div>
            <div class="bq-feedback" id="bouquet-feedback" role="status" tabindex="-1"></div>
          </section>
        </aside>
      </div>`;
    if (live)
    {
      document.getElementById("live-bouquet-recipe")?.addEventListener("change", (event) =>
      {
        const nextRecipeId = event.target.value;
        const targetRecipe = liveRecipes.find((entry) => entry.id === nextRecipeId);
        if (!targetRecipe || targetRecipe.id === liveRecipe?.id)
        {
          return;
        }
        if (usesStudioPersistence())
        {
          syncActiveTabFromEditor();
          captureActiveTabThumbnail();
          const existing = studioTabs.find((tab) => tab.recipeId === targetRecipe.id);
          if (existing)
          {
            switchToTab(existing.id, { saveCurrent: false });
          }
          else
          {
            const current = getActiveStudioTab();
            if (current && !draftHasContent(current.draft))
            {
              current.recipeId = targetRecipe.id;
              current.draft = sanitizeDraftForRecipe(null, targetRecipe);
              current.layout = { offsets: {}, layers: {} };
              current.groupId = targetRecipe.groups?.[0]?.id || groupId;
              current.thumbnail = "";
              switchToTab(current.id, { saveCurrent: false, force: true });
            }
            else if (studioTabs.length < MAX_STUDIO_TABS)
            {
              const fresh = createStudioTab(targetRecipe.id);
              studioTabs.push(fresh);
              switchToTab(fresh.id, { saveCurrent: false, force: true });
            }
            else if (current)
            {
              current.recipeId = targetRecipe.id;
              current.draft = sanitizeDraftForRecipe(null, targetRecipe);
              current.layout = { offsets: {}, layers: {} };
              current.groupId = targetRecipe.groups?.[0]?.id || groupId;
              current.thumbnail = "";
              switchToTab(current.id, { saveCurrent: false, force: true });
            }
          }
          persistStudioState();
          return;
        }
        const url = new URL(location.href);
        url.searchParams.set("recipe", nextRecipeId);
        url.searchParams.delete("recovery");
        const depart = () => { bypassLeave = true; location.assign(url.href); };
        if (dirty()) confirmLeave(depart);
        else depart();
      });
    }
    renderTabsBar();
    renderCategories();
    renderOptions();
    renderSelection();
    renderPreview();
    updateQuote();
    barObserver?.disconnect();
    barObserver = new ResizeObserver(() =>
    {
      const bar = document.getElementById("bouquet-purchase-bar");
      if (bar)
      {
        document.body.style.setProperty("--bouquet-bar-height", Math.ceil(bar.getBoundingClientRect().height) + "px");
      }
    });
    barObserver.observe(document.getElementById("bouquet-purchase-bar"));
    if (repository.scenario === "noResults")
    {
      filter = "Anggrek tidak tersedia";
      document.getElementById("bouquet-filter").value = filter;
      renderOptions();
    }
    if (repository.scenario === "success")
    {
      finish({ merged: false, cart: model.cart });
    }
  }

  function noteField(key, label, multiline, help)
  {
    const id = "bouquet-" + key;
    const attributes = ' id="' + id + '" data-bq-field="' + key + '" aria-describedby="' + id + '-help ' + id + '-count"';
    return '<div class="bq-field"><label for="' + id + '">' + label + '</label>'
      + (multiline ? "<textarea" + attributes + ' rows="3">' + escapeHtml(draft[key]) + "</textarea>"
        : '<input type="text"' + attributes + ' value="' + escapeHtml(draft[key]) + '">')
      + '<div class="bq-field-help"><small id="' + id + '-help">' + help + '</small><small id="' + id
      + '-count">' + Array.from(draft[key]).length + "/" + data.fields[key] + "</small></div></div>";
  }

  function renderCategories()
  {
    const container = document.getElementById("bouquet-categories");
    if (!container)
    {
      return;
    }
    const existing = [...container.querySelectorAll("[data-bq-group]")];
    const sameGroups = existing.length === model.groups.length
      && existing.every((el, idx) => el.dataset.bqGroup === model.groups[idx].id);
    if (sameGroups)
    {
      model.groups.forEach((group, idx) =>
      {
        const btn = existing[idx];
        const selected = model.options.filter((option) => option.groupId === group.id && draft.selections[option.id]).length;
        btn.setAttribute("aria-pressed", String(groupId === group.id));
        const meta = btn.querySelector("small");
        if (meta)
        {
          meta.textContent = `${group.required ? "Wajib" : "Opsional"} · ${selected} dipilih`;
        }
      });
      return;
    }
    const prevScroll = container.scrollTop;
    container.innerHTML = model.groups.map((group) =>
    {
      const selected = model.options.filter((option) => option.groupId === group.id && draft.selections[option.id]).length;
      const name = group.id === "foliage" ? "Pendamping" : group.name;
      return `
        <button type="button" class="bq-category" data-bq-group="${escapeHtml(group.id)}" aria-pressed="${groupId === group.id}">
          <span class="bq-category-icon" aria-hidden="true">
            <span class="bq-category-glyph" style="--category-icon: url('/assets/images/bouquet/${escapeHtml(group.icon)}.svg')"></span>
          </span>
          <span>
            ${escapeHtml(name)}
            <small>${group.required ? "Wajib" : "Opsional"} · ${selected} dipilih</small>
          </span>
        </button>`;
    }).join("");
    container.scrollTop = prevScroll;
  }

  function renderOptions()
  {
    const group = model.groups.find((candidate) => candidate.id === groupId);
    if (!group)
    {
      return;
    }
    document.getElementById("bouquet-group-title").textContent = group.name;
    document.getElementById("bouquet-required").textContent = group.required ? "Wajib" : "Opsional";
    document.getElementById("bouquet-group-help").textContent = "Pilih "
      + (group.min === group.max ? group.min : group.min + "–" + group.max) + " jenis. Jumlah paket dihitung per buket.";
    const options = model.options.filter((option) => option.groupId === groupId);
    const matches = options.filter((option) => (option.name + " " + option.pack).toLowerCase().includes(filter.toLowerCase().trim()));
    const count = options.filter((option) => draft.selections[option.id]).length;
    document.getElementById("bouquet-options").innerHTML = matches.length ? matches.map((option) =>
    {
      const quantity = draft.selections[option.id] || 0;
      const blocker = !quantity ? incompatibleBlocker(option) : null;
      const effectiveMax = live ? Math.min(option.max, option.availablePacks || option.max) : option.max;
      const disabled = (!quantity && (!option.available || Boolean(blocker)))
        || (!quantity && group.mode === "many" && count >= group.max);
      const statusText = !option.available
        ? "Stok bahan habis"
        : blocker
          ? `Tidak cocok dengan ${blocker.name}`
          : "";
      return `
        <div class="bq-option ${quantity ? "is-selected" : ""}">
          <label class="bq-option-choice">
            <input type="${group.mode === "one" && group.required ? "radio" : "checkbox"}" name="bq-${escapeHtml(groupId)}"
              data-bq-option="${escapeHtml(option.id)}" ${quantity ? "checked" : ""} ${disabled || pending || saved || uncertain ? "disabled" : ""}>
            ${optionVisualMark(option, "bq-option-image")}
            <span>
              <strong>${escapeHtml(option.name)}</strong>
              <small>${escapeHtml(option.pack)}${live && option.max > 1 ? ` · maks ${effectiveMax} paket` : ""}</small>
              <span class="bq-option-meta">
                <span class="bq-option-price">+${money(option.price)}</span>
                ${statusText ? `<span class="bq-option-status">· ${escapeHtml(statusText)}</span>` : ""}
              </span>
            </span>
          </label>
          ${quantity ? `
            <div class="bq-option-bottom">
              <span>Jumlah paket</span>
              <div class="bq-stepper">
                <button type="button" data-bq-option-step="${escapeHtml(option.id)}" data-step="-1"
                  aria-label="Kurangi paket ${escapeHtml(option.name)}" ${quantity <= 1 || pending || saved || uncertain ? "disabled" : ""}>−</button>
                <output aria-label="Jumlah paket ${escapeHtml(option.name)}">${quantity}</output>
                <button type="button" data-bq-option-step="${escapeHtml(option.id)}" data-step="1"
                  aria-label="Tambah paket ${escapeHtml(option.name)}" ${quantity >= effectiveMax || pending || saved || uncertain ? "disabled" : ""}>+</button>
              </div>
            </div>` : ""}
        </div>`;
    }).join("") : '<div class="bq-empty"><p>' + (options.length ? "Tidak ada pilihan yang cocok." : "Pilihan kategori ini belum tersedia.")
      + '</p>' + (filter ? action("reset-filter", "Reset pencarian", true) : action("next-group", "Lihat kategori lain", true)) + "</div>";
    const index = model.groups.indexOf(group);
    root.querySelector('[data-bq-action="previous-group"]').disabled = index === 0;
    root.querySelector('[data-bq-action="next-group"]').disabled = index === model.groups.length - 1;
    if (live)
    {
      window.RylvaBouquetKonvaStage?.hydrateOptionThumbnails?.(document.getElementById("bouquet-options"));
    }
  }

  function updateSelectionNavigation()
  {
    const list = document.getElementById("bouquet-selected-list");
    const controls = document.getElementById("bouquet-selected-controls");
    if (!controls)
    {
      return;
    }
    const overflow = list && list.scrollWidth > list.clientWidth + 2;
    controls.hidden = !overflow;
    if (!list)
    {
      return;
    }
    controls.querySelector('[data-bq-action="selected-previous"]').disabled = list.scrollLeft <= 2;
    controls.querySelector('[data-bq-action="selected-next"]').disabled = list.scrollLeft + list.clientWidth >= list.scrollWidth - 2;
  }

  function renderSelection()
  {
    const selected = data.options.filter((option) => draft.selections[option.id]);
    const previousScroll = document.getElementById("bouquet-selected-list")?.scrollLeft || 0;
    document.getElementById("bouquet-selected-count").textContent = selected.length + " jenis dipilih";
    document.getElementById("bouquet-selected").innerHTML = selected.length ? `
      <ul class="bq-selected-list" id="bouquet-selected-list" tabindex="0" aria-label="Pilihan buket, geser untuk melihat semua komponen">
        ${selected.map((option) => `
          <li>
            ${optionVisualMark(option, "bq-selected-image")}
            <div class="bq-selected-copy">
              <button type="button" class="bq-selected-edit" data-bq-edit-group="${escapeHtml(option.groupId)}"
                title="${escapeHtml(option.name)}" aria-label="Ubah ${escapeHtml(option.name)}">${escapeHtml(option.name)}</button>
              <p>${draft.selections[option.id]} × ${escapeHtml(option.pack)}</p>
              <strong>${money(option.price * draft.selections[option.id])}</strong>
            </div>
            <button type="button" class="bq-remove" data-bq-remove="${escapeHtml(option.id)}"
              aria-label="Hapus ${escapeHtml(option.name)}" ${pending || saved || uncertain ? "disabled" : ""}>
              <img src="/assets/images/bouquet/remove.svg" width="11" height="11" alt="">
            </button>
          </li>`).join("")}
      </ul>` : '<p class="bq-empty-copy">Mulai dengan bunga utama, kain pembungkus, pita, atau pelengkap. Pilihan Anda akan tersusun di sini.</p>';
    selectionObserver?.disconnect();
    const list = document.getElementById("bouquet-selected-list");
    if (list)
    {
      list.scrollLeft = previousScroll;
      list.addEventListener("scroll", updateSelectionNavigation, { passive: true });
      selectionObserver = new ResizeObserver(updateSelectionNavigation);
      selectionObserver.observe(list);
    }
    updateSelectionNavigation();
    if (live)
    {
      window.RylvaBouquetKonvaStage?.hydrateOptionThumbnails?.(document.getElementById("bouquet-selected"));
    }
  }

  function renderPreview()
  {
    const stage = document.getElementById("bouquet-stage");
    if (!stage)
    {
      return;
    }
    const selected = data.options.filter((option) => draft.selections[option.id]);
    const description = selected.map((option) => option.name + " " + draft.selections[option.id] + " paket").join(", ");
    stage.setAttribute("aria-label", description ? "Ilustrasi rakitan: " + description : "Belum ada bunga dipilih");

    if (live && hasKonva && !imageFailed && model.previewAvailable)
    {
      stage.setAttribute("role", "img");
      stage.setAttribute("aria-busy", "false");
      if (!konvaController)
      {
        konvaController = window.RylvaBouquetKonvaStage.create(stage,
        {
          onDragHint()
          {
            const tidy = document.getElementById("bouquet-tidy");
            if (tidy)
            {
              tidy.hidden = false;
            }
          },
          onLayoutChange()
          {
            if (usesStudioPersistence())
            {
              persistStudioState();
              scheduleThumbCapture();
            }
          }
        });
        if (konvaController && pendingInitialLayout)
        {
          konvaController.setLayout(pendingInitialLayout, false);
          pendingInitialLayout = null;
        }
      }
      if (konvaController)
      {
        const previewDraft = cardTextLocked() ? { ...draft, message: "", sender: "" } : draft;
        konvaController.update({
          groups: model.groups,
          options: data.options,
          selections: draft.selections,
          draft: previewDraft,
          baseMaterials: liveRecipe?.baseMaterials || []
        });
        const tidy = document.getElementById("bouquet-tidy");
        if (tidy)
        {
          tidy.hidden = !konvaController.hasCustomOffsets();
        }
        scheduleThumbCapture();
        return;
      }
    }

    stage.setAttribute("role", imageFailed || !model.previewAvailable ? "group" : "img");
    stage.setAttribute("aria-busy", String(compositionLoading));
    if (imageFailed || !model.previewAvailable)
    {
      stage.innerHTML = '<div class="bq-preview-fallback"><strong>Pratinjau gambar belum tersedia</strong><p>'
        + escapeHtml(description || "Pilih bunga untuk mulai meracik.") + '</p><p>Ringkasan pilihan dan harga tetap dapat digunakan.</p>'
        + (live ? "" : action("retry-image", "Coba muat gambar", true)) + "</div>";
      return;
    }
    if (compositionLoading)
    {
      stage.innerHTML = '<p class="bq-caption" role="status">Menyiapkan pratinjau rangkaian…</p>';
      return;
    }
    if (!selected.length)
    {
      stage.innerHTML = '<div class="bq-preview-empty"><span class="bq-category-glyph" style="--category-icon:url(/assets/images/bouquet/flower.svg)" aria-hidden="true"></span>'
        + "<strong>Buket Anda dimulai dari sini</strong><p>Pilih bunga utama, lalu pembungkus dan pita favorit Anda.</p></div>";
      return;
    }
    stage.innerHTML = window.RylvaBouquetComposition.render(data.options, draft.selections, sprite);
  }

  function renderPrice()
  {
    if (!draft)
    {
      return;
    }
    document.getElementById("bouquet-breakdown").innerHTML = '<div><dt>' + (live ? "Harga dasar" : "Harga dasar contoh") + '</dt><dd>' + money(live ? liveRecipe.price : 0) + "</dd></div>"
      + data.options.filter((option) => draft.selections[option.id]).map((option) =>
        '<div><dt>' + escapeHtml(option.name) + " × " + draft.selections[option.id] + "</dt><dd>"
        + money(option.price * draft.selections[option.id]) + "</dd></div>").join("")
      + (quote && quote.unitPrice !== data.price(draft)
        ? '<div><dt>Penyesuaian harga</dt><dd>' + money(quote.unitPrice - data.price(draft)) + '</dd></div>' : "")
      + '<div class="bq-unit-price"><dt>Harga per buket</dt><dd>' + (quote ? money(quote.unitPrice) : "Belum tersedia") + "</dd></div>";
    document.getElementById("bouquet-subtotal").textContent = quotePending ? "Menghitung…" : quote ? money(quote.subtotal) : "Belum tersedia";

    const stockNote = document.getElementById("bouquet-stock-note");
    const stockShortage = Boolean(live && quote && quote.stockSufficient === false);
    if (stockNote)
    {
      if (live && quote && Number.isInteger(quote.availableStock))
      {
        stockNote.hidden = false;
        stockNote.classList.toggle("is-warning", stockShortage);
        stockNote.textContent = stockShortage
          ? (quote.availableStock === 0
            ? "Stok bahan untuk komposisi ini sedang habis. Ubah pilihan atau coba nanti."
            : `Stok bahan saat ini cukup untuk maksimal ${quote.availableStock} buket. Kurangi jumlah buket atau sesuaikan pilihan.`)
          : `Stok bahan tersedia untuk hingga ${quote.availableStock} buket.`;
      }
      else
      {
        stockNote.hidden = true;
        stockNote.textContent = "";
      }
    }

    const errors = data.validate(draft);
    document.getElementById("bouquet-validation").textContent = errors.length ? errors.join(" ") : "";
    const submit = document.getElementById("bouquet-submit");
    submit.disabled = pending || saved || quotePending || !quote || errors.length > 0 || stockShortage || uncertain;
    submit.textContent = pending
      ? "Menyimpan…"
      : saved
        ? "Tersimpan di Keranjang"
        : (live && !liveAuthenticated)
          ? "Masuk & Tambah ke Keranjang"
          : (model.editLineId ? "Simpan perubahan" : "Tambah ke Keranjang");
    root.querySelector('[data-bq-action="less-bouquets"]').disabled = pending || saved || draft.quantity <= 1;
    root.querySelector('[data-bq-action="more-bouquets"]').disabled = pending || saved || draft.quantity >= 20;
    document.getElementById("bouquet-quantity").disabled = pending || saved || uncertain;
    const lockedCard = cardTextLocked();
    const lockNote = document.getElementById("bouquet-card-lock-note");
    if (lockNote)
    {
      lockNote.hidden = !lockedCard;
    }
    root.querySelectorAll("[data-bq-field]").forEach((field) =>
    {
      const isCardField = field.dataset.bqField === "message" || field.dataset.bqField === "sender";
      field.disabled = pending || saved || uncertain || (isCardField && lockedCard);
    });
    root.querySelector('[data-bq-action="reset"]').disabled = pending || saved;
  }

  function showBouquetToast(message, isError = false, withCart = false)
  {
    const toast = document.getElementById("home-toast");
    if (!toast || !message)
    {
      return;
    }
    const cartHref = window.RylvaQueryRouting?.physicalUrl("/pages/customer/cart.html") || "/pages/customer/cart.html";
    toast.setAttribute("role", isError ? "alert" : "status");
    toast.innerHTML = `
      <span>${escapeHtml(message)}</span>
      ${withCart ? `<a href="${escapeHtml(cartHref)}">Lihat Keranjang</a>` : ""}
      <button class="home-text-button" type="button" data-bq-toast-dismiss>Tutup</button>`;
    if (window.RylvaStorefrontToast)
    {
      window.RylvaStorefrontToast.present(toast, { isError, sticky: isError, duration: 6000 });
    }
    else
    {
      toast.hidden = false;
    }
  }

  document.addEventListener("click", (event) =>
  {
    if (event.target.closest?.("[data-bq-toast-dismiss]"))
    {
      const toast = document.getElementById("home-toast");
      if (toast)
      {
        window.RylvaStorefrontToast ? window.RylvaStorefrontToast.dismiss(toast) : (toast.hidden = true);
      }
    }
  });

  window.addEventListener("offline", () =>
  {
    showBouquetToast("Koneksi terputus. Susunan buket Anda tetap tersimpan otomatis; sambungkan kembali sebelum memasukkan ke keranjang.", true, false);
  });

  window.addEventListener("online", () =>
  {
    showBouquetToast("Koneksi kembali tersambung.", false, false);
  });

  function feedback(message, actions = "", alert = false)
  {
    const element = document.getElementById("bouquet-feedback");
    element.setAttribute("role", alert ? "alert" : "status");
    element.innerHTML = message ? '<p>' + escapeHtml(message) + "</p>" + (actions ? '<div class="bq-feedback-actions">' + actions + "</div>" : "") : "";
    if (message && !message.endsWith("…"))
    {
      showBouquetToast(message, alert, actions.includes("cart.html"));
    }
  }

  async function updateQuote()
  {
    const version = ++quoteVersion;
    const current = structuredClone(draft);
    quote = null;
    quotePending = true;
    renderPrice();
    try
    {
      const result = await repository.quote(current);
      if (version !== quoteVersion)
      {
        return;
      }
      if (!Number.isSafeInteger(result.unitPrice) || result.unitPrice < 0
        || !Number.isSafeInteger(result.subtotal) || result.subtotal < 0)
      {
        throw new Error("Harga belum valid. Hitung ulang sebelum menambahkan.");
      }
      quote = result;
    }
    catch (error)
    {
      if (version !== quoteVersion)
      {
        return;
      }
      feedback(error.message, action("quote", "Hitung ulang", true), true);
    }
    finally
    {
      if (version === quoteVersion)
      {
        quotePending = false;
        renderPrice();
      }
    }
  }

  function changed()
  {
    requestId = null;
    priceChange = null;
    saved = false;
    if (usesStudioPersistence())
    {
      const current = getActiveStudioTab();
      if (current) current.savedToCart = false;
    }
    renderTabsBar();
    renderCategories();
    renderOptions();
    renderSelection();
    renderPreview();
    feedback("");
    updateQuote();
    persistStudioState();
  }

  function finish(result)
  {
    uncertain = false;
    saved = true;
    pending = false;
    baseline = JSON.stringify(draft);
    if (usesStudioPersistence())
    {
      const current = getActiveStudioTab();
      if (current)
      {
        current.savedToCart = true;
      }
      persistStudioState();
      renderTabsBar();
    }
    if (result.cart)
    {
      model.cart = result.cart;
      updateCount(result.cart);
    }
    feedback((result.merged ? "Rakitan yang sama digabung" : model.editLineId ? "Perubahan rakitan tersimpan" : "Rakitan ditambahkan")
      + (live ? " ke keranjang Anda. " : " ke keranjang contoh. ") + (repository.workbench ? "Workbench ini tidak mengubah keranjang biasa." : ""),
      (repository.workbench ? "" : '<a class="bq-button" href="/pages/customer/cart.html">Lihat Keranjang</a>')
      + action("continue", "Racik buket lain", true));
    renderOptions();
    renderSelection();
    renderPrice();
    document.getElementById("bouquet-feedback").focus();
  }

  async function save(acceptPriceChange = false)
  {
    if (pending || saved || uncertain || !quote || data.validate(draft).length || (live && quote.stockSufficient === false))
    {
      return;
    }
    if (live && !liveAuthenticated)
    {
      bypassLeave = true;
      location.assign(buildLoginRecoveryUrl());
      return;
    }
    if (acceptPriceChange && priceChange && live)
    {
      liveQuote = {
        ...liveQuote,
        unitPrice: priceChange.newPrice,
        subtotal: priceChange.newPrice * draft.quantity,
        version: priceChange.version ?? liveQuote.version
      };
      requestId = null;
    }
    requestId ||= crypto.randomUUID();
    pending = true;
    renderOptions();
    renderSelection();
    renderPrice();
    feedback("Menyimpan rakitan…");
    try
    {
      const draftToSave = structuredClone(draft);
      if (cardTextLocked())
      {
        draftToSave.message = "";
        draftToSave.sender = "";
      }
      if (live && konvaController)
      {
        const layoutState = sanitizeLayoutState(konvaController.getLayout());
        let previewImage = "";
        try
        {
          previewImage = konvaController.toDataURL({ mimeType: "image/jpeg", quality: 0.80, pixelRatio: 0.9 });
        }
        catch
        {
          previewImage = "";
        }
        if (previewImage || Object.keys(layoutState.offsets).length || Object.keys(layoutState.layers).length)
        {
          draftToSave.layout = {
            ...(Object.keys(layoutState.offsets).length ? { offsets: layoutState.offsets } : {}),
            ...(Object.keys(layoutState.layers).length ? { layers: layoutState.layers } : {}),
            ...(previewImage ? { previewImage } : {})
          };
        }
      }
      finish(await repository.save(draftToSave, model.editLineId, model.editRevision, requestId, acceptPriceChange));
    }
    catch (error)
    {
      if (error.code === "priceChanged")
      {
        priceChange = error;
        quote = { ...quote, unitPrice: error.newPrice, subtotal: error.newPrice * draft.quantity };
        feedback("Harga berubah. Tinjau dan setujui harga terbaru sebelum menyimpan.");
        showDialog("Harga rakitan berubah", "<p>Harga per buket berubah dari <del>" + money(error.oldPrice)
          + "</del> menjadi <strong>" + money(error.newPrice) + "</strong>.</p><p>Tinjau perubahan ini sebelum melanjutkan.</p>"
          + '<div class="bq-dialog-actions">' + action("close", "Tinjau kembali", true)
          + action("accept-price", "Setujui harga & simpan") + "</div>");
      }
      else if (error.code === "timeout")
      {
        uncertain = true;
        feedback(error.message, action("reconcile", "Periksa hasil", true), true);
      }
      else if (error.code === "session")
      {
        const loginHref = buildLoginRecoveryUrl();
        feedback(error.message + " Pilihan Anda akan dipulihkan otomatis setelah masuk kembali di tab ini.",
          '<a class="bq-button bq-secondary" href="' + escapeHtml(loginHref) + '">Masuk kembali</a>', true);
      }
      else
      {
        const recovery = ["conflict", "removed"].includes(error.code)
          ? action("refresh-cart", "Perbarui keranjang", true) + action("as-new", "Tambahkan sebagai rakitan baru", true)
          : action("retry-save", "Coba lagi", true);
        feedback(error.message, recovery, true);
        if (error.retryAt)
        {
          const retry = root.querySelector('[data-bq-action="retry-save"]');
          retry.disabled = true;
          setTimeout(() =>
          {
            if (retry.isConnected)
            {
              retry.disabled = false;
            }
          }, Math.max(0, error.retryAt - Date.now()));
        }
      }
    }
    finally
    {
      pending = false;
      renderOptions();
      renderSelection();
      renderPrice();
    }
  }

  async function load()
  {
    root.setAttribute("aria-busy", "true");
    root.innerHTML = '<div class="bq-loading" role="status">Memuat pilihan buket…</div>';
    try
    {
      if (live)
      {
        document.getElementById("storefront-preview-note")?.setAttribute("hidden", "");
      }
      model = await repository.load();
      draft = model.draft;
      pendingInitialLayout = model.draft?.layout ? sanitizeLayoutState(model.draft.layout) : null;
      if (draft && "layout" in draft)
      {
        delete draft.layout;
      }
      if (live && model.groups.length)
      {
        groupId = model.groups[0].id;
      }
      let recoveredDraft = null;
      let recoveredLayout = null;
      let recoveredRecipeId = null;
      const urlParams = new URLSearchParams(location.search);
      const recoveryId = urlParams.get("recovery");
      if (recoveryId && /^[a-f0-9-]{36}$/.test(recoveryId))
      {
        try
        {
          const key = "rylva-bouquet-recovery-" + recoveryId;
          const stored = JSON.parse(sessionStorage.getItem(key));
          const validStored = stored && stored.expiresAt > Date.now()
            && (stored.version === 2 || stored.owner === "customer-example");
          if (validStored)
          {
            if (live && stored.recipeId && stored.recipeId !== liveRecipe?.id)
            {
              const matched = liveRecipes.find((entry) => entry.id === stored.recipeId);
              if (matched)
              {
                applyLiveRecipe(matched);
                model.groups = data.groups;
                model.options = data.options;
                if (model.groups.length) groupId = model.groups[0].id;
              }
            }
            if (!data.validate(stored.draft, false).length)
            {
              recoveredDraft = stored.draft;
              recoveredLayout = stored.layout ? sanitizeLayoutState(stored.layout) : null;
              recoveredRecipeId = stored.recipeId || liveRecipe?.id;
              draft = stored.draft;
              pendingInitialLayout = recoveredLayout;
              model.editLineId = stored.editLineId || null;
              model.editRevision = stored.editRevision || null;
            }
          }
          sessionStorage.removeItem(key);
        }
        catch
        {
          // The editor still opens with its valid initial draft.
        }
        try
        {
          const cleanUrl = new URL(location.href);
          cleanUrl.searchParams.delete("recovery");
          history.replaceState(null, "", cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
        }
        catch
        {
          // Keep current URL if history API is restricted.
        }
      }

      if (usesStudioPersistence())
      {
        const persisted = readStudioStorage();
        const explicitUrlRecipe = Boolean(urlParams.get("recipe") || urlParams.get("product"));
        const primaryRecipe = liveRecipes[0] || liveRecipe;
        const primaryOptionsCount = (primaryRecipe?.groups || []).reduce((sum, g) => sum + (g.options?.length || 0), 0);
        const primaryIsNewRichCatalog = Boolean(
          !explicitUrlRecipe
          && primaryRecipe
          && (primaryRecipe.groups?.length || 0) >= 3
          && primaryOptionsCount >= 10
          && (!Array.isArray(persisted?.knownRecipeIds) || !persisted.knownRecipeIds.includes(primaryRecipe.id))
        );

        studioTabs = [];
        nextTabSeq = Math.max(1, Number.parseInt(persisted?.nextTabSeq, 10) || 1);
        if (persisted?.tabs?.length)
        {
          for (const rawTab of persisted.tabs.slice(0, MAX_STUDIO_TABS))
          {
            const matched = liveRecipes.find((entry) => entry.id === rawTab.recipeId) || liveRecipe;
            if (!matched) continue;
            studioTabs.push({
              id: typeof rawTab.id === "string" && rawTab.id ? rawTab.id : ("tab-" + (nextTabSeq++)),
              title: typeof rawTab.title === "string" && rawTab.title.trim() ? rawTab.title.trim() : ("Buket " + (studioTabs.length + 1)),
              recipeId: matched.id,
              draft: sanitizeDraftForRecipe(rawTab.draft, matched),
              layout: sanitizeLayoutState(rawTab.layout),
              groupId: rawTab.groupId || matched.groups?.[0]?.id || groupId,
              thumbnail: typeof rawTab.thumbnail === "string" && rawTab.thumbnail.startsWith("data:image/") ? rawTab.thumbnail : "",
              savedToCart: false,
              updatedAt: Number.isFinite(rawTab.updatedAt) ? rawTab.updatedAt : Date.now()
            });
          }
          nextTabSeq = Math.max(nextTabSeq, studioTabs.length + 1);
          renumberDefaultTabTitles();
        }
        // Bila URL secara eksplisit meminta ?recipe= atau ?product=, pastikan resep yang diminta tampil aktif
        if (explicitUrlRecipe && liveRecipe)
        {
          const matchingTab = studioTabs.find((tab) => tab.recipeId === liveRecipe.id);
          if (matchingTab)
          {
            activeTabId = matchingTab.id;
          }
          else
          {
            const freshExplicit = createStudioTab(liveRecipe.id);
            studioTabs = studioTabs.length < MAX_STUDIO_TABS ? [...studioTabs, freshExplicit] : [freshExplicit, ...studioTabs.slice(1)];
            activeTabId = freshExplicit.id;
            renumberDefaultTabTitles();
          }
        }
        // Bila katalog resep lengkap baru (mis. Buket Kustom Signature 6 kategori / 45 pilihan) baru tersedia
        // sementara tab lama di localStorage hanya berasal dari resep lama yang sederhana, buka resep lengkap terbaru!
        else if (primaryIsNewRichCatalog && studioTabs.length && !studioTabs.some((tab) => tab.recipeId === primaryRecipe.id))
        {
          const allLegacySmall = studioTabs.every((tab) =>
          {
            const r = liveRecipes.find((entry) => entry.id === tab.recipeId);
            return !r || (r.groups?.length || 0) <= 2;
          });
          if (allLegacySmall)
          {
            const freshRich = createStudioTab(primaryRecipe.id);
            studioTabs = [freshRich];
            activeTabId = freshRich.id;
            renumberDefaultTabTitles();
          }
        }
        if (!studioTabs.length)
        {
          const initial = createStudioTab(
            recoveredRecipeId || liveRecipe.id,
            recoveredDraft || draft,
            { layout: recoveredLayout || {} }
          );
          studioTabs = [initial];
          activeTabId = initial.id;
        }
        else if (!activeTabId || !studioTabs.some((tab) => tab.id === activeTabId))
        {
          activeTabId = studioTabs.some((tab) => tab.id === persisted?.activeTabId)
            ? persisted.activeTabId
            : studioTabs[0].id;
          if (recoveredDraft)
          {
            const current = getActiveStudioTab();
            if (current && !draftHasContent(current.draft))
            {
              current.recipeId = recoveredRecipeId || current.recipeId;
              current.draft = sanitizeDraftForRecipe(recoveredDraft, liveRecipes.find((e) => e.id === current.recipeId) || liveRecipe);
              if (recoveredLayout) current.layout = recoveredLayout;
            }
          }
        }
        const active = getActiveStudioTab();
        if (active)
        {
          const activeRecipe = liveRecipes.find((entry) => entry.id === active.recipeId) || liveRecipe;
          if (activeRecipe && activeRecipe.id !== liveRecipe?.id)
          {
            applyLiveRecipe(activeRecipe);
            model.groups = data.groups;
            model.options = data.options;
          }
          draft = sanitizeDraftForRecipe(active.draft, liveRecipe);
          groupId = model.groups.some((g) => g.id === active.groupId) ? active.groupId : (model.groups[0]?.id || groupId);
          pendingInitialLayout = sanitizeLayoutState(active.layout);
        }
        if (primaryIsNewRichCatalog)
        {
          persistStudioState(false);
        }
      }

      baseline = JSON.stringify(draft);
      updateCount(model.cart);
      renderEditor();
      if (!live)
      {
        loadCompositionImages();
      }
      else
      {
        compositionLoading = false;
      }
    }
    catch (error)
    {
      if (window.RylvaBackend && !window.RylvaBouquetAdapter && !repository.workbench && error.status === 401)
      {
        state("Masuk untuk meracik buket", "Masuk dengan akun pelanggan untuk membuka Buket Kustom.", "guest");
        return;
      }
      const titles = { guest: "Masuk untuk meracik buket", session: "Sesi Anda berakhir", denied: "Akses tidak diizinkan",
        verification: "Verifikasi akun Anda", notFound: "Buket tidak ditemukan", unavailable: "Buket belum tersedia", removed: "Rakitan tidak ditemukan" };
      state(titles[error.code] || "Pilihan buket belum dapat dimuat", error.message, error.code);
    }
  }

  function goGroup(nextId)
  {
    groupId = nextId;
    filter = "";
    document.getElementById("bouquet-filter").value = "";
    renderCategories();
    renderOptions();
    document.getElementById("bouquet-options").scrollTop = 0;
    persistStudioState(false);
    if (window.innerWidth <= 960)
    {
      const heading = document.getElementById("bouquet-group-title");
      const position = heading.getBoundingClientRect();
      if (position.top < 16 || position.top > innerHeight - 160)
      {
        heading.tabIndex = -1;
        heading.scrollIntoView({ block: "start", behavior: "auto" });
        heading.focus({ preventScroll: true });
      }
    }
  }

  root.addEventListener("change", (event) =>
  {
    const id = event.target.dataset.bqOption;
    if (!id || pending || saved || uncertain)
    {
      return;
    }
    const option = model.options.find((candidate) => candidate.id === id);
    const group = model.groups.find((candidate) => candidate.id === option.groupId);
    if (group.mode === "one")
    {
      model.options.filter((candidate) => candidate.groupId === group.id).forEach((candidate) => delete draft.selections[candidate.id]);
    }
    if (event.target.checked)
    {
      draft.selections[id] = 1;
    }
    else
    {
      delete draft.selections[id];
    }
    changed();
    root.querySelector('[data-bq-option="' + id + '"]')?.focus({ preventScroll: true });
  });

  root.addEventListener("input", (event) =>
  {
    const target = event.target;
    if (target.id === "bouquet-filter")
    {
      filter = target.value;
      renderOptions();
    }
    else if (target.id === "bouquet-quantity" && !pending && !saved && !uncertain)
    {
      draft.quantity = Number(target.value);
      requestId = null;
      priceChange = null;
      renderTabsBar();
      updateQuote();
      persistStudioState();
    }
    else if (target.dataset.bqField && !pending && !saved && !uncertain)
    {
      const key = target.dataset.bqField;
      draft[key] = target.value;
      requestId = null;
      priceChange = null;
      const length = Array.from(target.value).length;
      target.setAttribute("aria-invalid", String(length > data.fields[key]));
      document.getElementById(target.id + "-count").textContent = length + "/" + data.fields[key];
      if (key === "label")
      {
        renderTabsBar();
      }
      if (live && hasKonva && (key === "message" || key === "sender"))
      {
        renderPreview();
      }
      renderPrice();
      persistStudioState();
    }
  });

  document.addEventListener("click", (event) =>
  {
    if (event.target.closest("[data-home-close]"))
    {
      dialog.close();
    }
  });

  document.addEventListener("click", async (event) =>
  {
    const target = event.target.closest("[data-bq-action], [data-bq-group], [data-bq-remove], [data-bq-edit-group], [data-bq-option-step], [data-bq-tab], [data-bq-close-tab], [data-bq-compare-pick]");
    if (!target || target.disabled)
    {
      return;
    }
    if ((pending || uncertain) && !["reconcile", "close"].includes(target.dataset.bqAction))
    {
      return;
    }
    if (target.dataset.bqTab)
    {
      switchToTab(target.dataset.bqTab);
      return;
    }
    if (target.dataset.bqComparePick)
    {
      const picked = target.dataset.bqComparePick;
      dialog.close();
      switchToTab(picked);
      return;
    }
    if (target.dataset.bqCloseTab)
    {
      event.stopPropagation();
      syncActiveTabFromEditor();
      const closeId = target.dataset.bqCloseTab;
      const tab = studioTabs.find((entry) => entry.id === closeId);
      if (!tab) return;
      if (tab.savedToCart || !draftHasContent(tab.draft))
      {
        performCloseTab(closeId);
      }
      else
      {
        const displayTitle = (tab.draft?.label || "").trim() || tab.title;
        showDialog(
          `Tutup ${displayTitle}?`,
          `<p>Susunan pada tab <strong>${escapeHtml(displayTitle)}</strong> belum dimasukkan ke keranjang dan akan dihapus.</p>`
            + '<div class="bq-dialog-actions">' + action("close", "Batal", true)
            + action("confirm", "Tutup tab") + "</div>",
          () => performCloseTab(closeId)
        );
      }
      return;
    }
    const actionName = target.dataset.bqAction;
    if (actionName === "new-tab")
    {
      createNewTab();
      return;
    }
    if (actionName === "duplicate-tab")
    {
      duplicateActiveTab();
      return;
    }
    if (actionName === "compare-tabs")
    {
      openCompareDialog();
      return;
    }
    if (actionName === "goto-card-group")
    {
      const cardGroup = cardOptionGroup();
      if (cardGroup)
      {
        goGroup(cardGroup.id);
      }
      return;
    }
    if (target.dataset.bqGroup || target.dataset.bqEditGroup)
    {
      goGroup(target.dataset.bqGroup || target.dataset.bqEditGroup);
      if (target.dataset.bqEditGroup)
      {
        document.getElementById("bouquet-filter").focus();
      }
    }
    else if (target.dataset.bqRemove && !saved)
    {
      const id = target.dataset.bqRemove;
      delete draft.selections[id];
      changed();
      document.getElementById("bouquet-selected-title").tabIndex = -1;
      document.getElementById("bouquet-selected-title").focus({ preventScroll: true });
    }
    else if (target.dataset.bqOptionStep && !saved)
    {
      const option = data.options.find((candidate) => candidate.id === target.dataset.bqOptionStep);
      const effectiveMax = live ? Math.min(option.max, option.availablePacks || option.max) : option.max;
      draft.selections[option.id] = Math.max(1, Math.min(effectiveMax, draft.selections[option.id] + Number(target.dataset.step)));
      changed();
      root.querySelector('[data-bq-option-step="' + option.id + '"][data-step="' + target.dataset.step + '"]')?.focus({ preventScroll: true });
    }
    else if (["selected-previous", "selected-next"].includes(actionName))
    {
      const list = document.getElementById("bouquet-selected-list");
      list.scrollBy(
      {
        left: (list.clientWidth + 12) * (actionName === "selected-next" ? 1 : -1),
        behavior: matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth"
      });
    }
    else if (actionName === "close")
    {
      dialog.close();
    }
    else if (actionName === "confirm")
    {
      const callback = dialogAction;
      dialog.close();
      callback?.();
    }
    else if (actionName === "load")
    {
      repository.recover();
      load();
    }
    else if (["next-group", "previous-group"].includes(actionName))
    {
      const index = model.groups.findIndex((group) => group.id === groupId);
      const next = model.groups[index + (actionName === "next-group" ? 1 : -1)];
      if (next)
      {
        goGroup(next.id);
        document.getElementById("bouquet-filter").focus({ preventScroll: true });
      }
    }
    else if (actionName === "reset-filter")
    {
      filter = "";
      document.getElementById("bouquet-filter").value = "";
      renderOptions();
      document.getElementById("bouquet-filter").focus();
    }
    else if (["more-bouquets", "less-bouquets"].includes(actionName))
    {
      draft.quantity = Math.max(1, Math.min(20, draft.quantity + (actionName === "more-bouquets" ? 1 : -1)));
      document.getElementById("bouquet-quantity").value = draft.quantity;
      requestId = null;
      renderTabsBar();
      updateQuote();
      persistStudioState();
    }
    else if (actionName === "reset")
    {
      const doReset = () =>
      {
        draft = data.emptyDraft();
        saved = false;
        requestId = null;
        priceChange = null;
        konvaController?.resetArrangement();
        if (usesStudioPersistence())
        {
          const current = getActiveStudioTab();
          if (current)
          {
            current.draft = structuredClone(draft);
            current.layout = { offsets: {}, layers: {} };
            current.thumbnail = "";
            current.savedToCart = false;
          }
          syncFormInputsFromDraft();
          renderTabsBar();
          renderCategories();
          renderOptions();
          renderSelection();
          renderPreview();
          feedback("");
          updateQuote();
          persistStudioState();
          return;
        }
        renderEditor();
      };
      if (usesStudioPersistence())
      {
        if (!draftHasContent(draft) && !konvaController?.hasCustomOffsets())
        {
          doReset();
        }
        else
        {
          showDialog(
            studioTabs.length > 1 ? "Reset rakitan di tab ini?" : "Reset rakitan buket?",
            `<p>${studioTabs.length > 1 ? "Hanya pilihan pada tab aktif yang akan dikosongkan; tab perbandingan lain tetap aman." : "Seluruh pilihan bunga, pembungkus, dan susunan pada tab ini akan dikosongkan."}</p>`
              + '<div class="bq-dialog-actions">' + action("close", "Batal", true)
              + action("confirm", "Kosongkan rakitan") + "</div>",
            doReset
          );
        }
      }
      else
      {
        confirmLeave(doReset);
      }
    }
    else if (actionName === "tidy-stage")
    {
      konvaController?.resetArrangement();
      const tidy = document.getElementById("bouquet-tidy");
      if (tidy)
      {
        tidy.hidden = true;
      }
      persistStudioState();
    }
    else if (actionName === "view-reference")
    {
      if (liveRecipe?.image)
      {
        const imgUrl = window.RylvaQueryRouting?.physicalUrl(liveRecipe.image) || liveRecipe.image;
        showDialog("Foto referensi produk", '<img class="bq-zoom-image" src="' + escapeHtml(imgUrl)
          + '" alt="' + escapeHtml(liveRecipe.name) + '"><p>Foto referensi katalog untuk ' + escapeHtml(liveRecipe.name) + '.</p>');
      }
    }
    else if (actionName === "continue")
    {
      model.editLineId = null;
      model.editRevision = null;
      requestId = null;
      saved = false;
      if (usesStudioPersistence())
      {
        clearTimeout(thumbCaptureTimer);
        const current = getActiveStudioTab();
        if (current)
        {
          studioTabs = studioTabs.filter((tab) => tab.id !== current.id);
        }
        renumberDefaultTabTitles();
        const fresh = createStudioTab(liveRecipe.id);
        studioTabs.push(fresh);
        activeTabId = "";
        switchToTab(fresh.id, { saveCurrent: false });
        return;
      }
      draft = data.emptyDraft();
      baseline = JSON.stringify(draft);
      history.replaceState(null, "", location.pathname + (repository.workbench ? "?preview=bouquet&state=normal" : ""));
      renderEditor();
    }
    else if (actionName === "zoom")
    {
      if (live && konvaController)
      {
        const dataUrl = konvaController.toDataURL();
        showDialog("Pratinjau rakitan", '<img class="bq-zoom-image" src="' + dataUrl
          + '" alt="Pratinjau buket rakitan Anda"><p>Patokan tata letak rangkaian untuk florist. Anda dapat menggeser elemen atau klik kanan untuk mengatur lapisan.</p>');
      }
      else
      {
        showDialog("Pratinjau rakitan", '<div class="bq-stage bq-zoom-stage">' + document.getElementById("bouquet-stage").innerHTML
          + "</div><p>Susunan ilustratif otomatis; hasil rangkaian florist dapat berbeda.</p>");
      }
    }
    else if (actionName === "retry-image")
    {
      if (imageRecoveryPending)
      {
        return;
      }
      imageRecoveryPending = true;
      document.querySelector('[data-bq-action="retry-image"]')?.setAttribute("disabled", "");
      try
      {
        await loadCompositionImages(true);
      }
      finally
      {
        imageRecoveryPending = false;
      }
    }
    else if (actionName === "quote")
    {
      repository.recover();
      feedback("");
      updateQuote();
    }
    else if (["save", "retry-save"].includes(actionName))
    {
      save();
    }
    else if (actionName === "accept-price")
    {
      dialog.close();
      if (priceChange)
      {
        save(true);
      }
    }
    else if (actionName === "reconcile")
    {
      target.disabled = true;
      try
      {
        finish(await repository.reconcile(requestId));
      }
      catch (error)
      {
        uncertain = false;
        feedback(error.message, action("retry-save", "Coba lagi", true), true);
        renderPrice();
      }
    }
    else if (actionName === "refresh-cart")
    {
      try
      {
        model.cart = await repository.refreshCart();
        feedback("Keranjang terbaru dimuat. Pilihan Anda di halaman ini tetap ada. Tambahkan sebagai rakitan baru untuk mempertahankan versi di keranjang.",
          action("as-new", "Tambahkan sebagai rakitan baru", true));
      }
      catch (error)
      {
        feedback(error.message, action("refresh-cart", "Coba lagi", true), true);
      }
    }
    else if (actionName === "as-new")
    {
      model.editLineId = null;
      model.editRevision = null;
      requestId = null;
      repository.recover();
      try
      {
        await repository.refreshCart();
        save();
      }
      catch (error)
      {
        feedback(error.message, action("refresh-cart", "Coba lagi", true), true);
      }
    }
  });

  document.addEventListener("click", (event) =>
  {
    if (usesStudioPersistence())
    {
      return;
    }
    if (bypassLeave || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey
      || event.shiftKey || event.altKey || !dirty())
    {
      return;
    }
    const link = event.target.closest("a[href]");
    const navigation = event.target.closest("[data-storefront-page]");
    if (navigation?.hasAttribute("data-header-wishlist-trigger"))
    {
      return;
    }
    if (link && (link.hash && new URL(link.href, location.href).pathname === location.pathname || link.target === "_blank"))
    {
      return;
    }
    if (!link && !navigation)
    {
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    confirmLeave(() =>
    {
      bypassLeave = true;
      if (link)
      {
        location.assign(link.href);
      }
      else
      {
        navigation.click();
      }
    });
  }, true);

  window.addEventListener("pagehide", () =>
  {
    if (usesStudioPersistence())
    {
      captureActiveTabThumbnail();
      persistStudioState(false);
    }
  });

  document.addEventListener("visibilitychange", () =>
  {
    if (document.visibilityState === "hidden" && usesStudioPersistence())
    {
      captureActiveTabThumbnail();
      persistStudioState(false);
    }
  });

  window.addEventListener("beforeunload", (event) =>
  {
    if (usesStudioPersistence())
    {
      captureActiveTabThumbnail();
      persistStudioState(false);
      return;
    }
    if (dirty() && !bypassLeave)
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });

  async function loadCompositionImages(recover = false)
  {
    if (recover && compositionLoading && compositionImages)
    {
      await compositionImages;
    }
    if (compositionImages && !recover)
    {
      return compositionImages;
    }
    compositionLoading = true;
    document.querySelector('[data-bq-action="retry-image"]')?.setAttribute("disabled", "");
    const urls = [spriteUrl, ...window.RylvaBouquetComposition.assetUrls];
    compositionImages = Promise.all(urls.map((url) => new Promise((resolve, reject) =>
    {
      const image = new Image();
      image.onload = resolve;
      image.onerror = () => reject(new Error("Aset rangkaian belum dapat dimuat."));
      image.src = url;
    }))).then(() =>
    {
      if (recover)
      {
        imageFailed = false;
        model.previewAvailable = true;
        renderOptions();
        renderSelection();
      }
    }).catch(() =>
    {
      imageFailed = true;
    }).finally(() =>
    {
      compositionLoading = false;
      if (draft)
      {
        renderPreview();
      }
    });
    return compositionImages;
  }

  document.getElementById("storefront-search")?.addEventListener("submit", (event) =>
  {
    event.preventDefault();
    event.stopImmediatePropagation();
    const search = document.getElementById("storefront-search-input").value.trim();
    if (search)
    {
      confirmLeave(() =>
      {
        bypassLeave = true;
        location.assign("/pages/public/catalog.html?q=" + encodeURIComponent(search));
      });
    }
  }, true);
  load();
})();
