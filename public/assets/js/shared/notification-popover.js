"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true" || !window.RylvaBackend)
  {
    return;
  }

  function node(tag, className = "", text = null)
  {
    const element = document.createElement(tag);
    element.className = className;
    if (text !== null)
    {
      element.textContent = String(text);
    }
    return element;
  }

  function physical(target)
  {
    return window.RylvaQueryRouting?.physicalUrl(target) || target;
  }

  function bell()
  {
    const icon = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    const path = document.createElementNS(icon.namespaceURI, "path");
    icon.setAttribute("viewBox", "0 0 24 24");
    icon.setAttribute("aria-hidden", "true");
    icon.setAttribute("class", "notification-bell-icon");
    path.setAttribute("d", "M18 8a6 6 0 0 0-12 0c0 7-3 8-3 9h18c0-1-3-2-3-9ZM10 21h4");
    icon.append(path);
    return icon;
  }

  const staff = Boolean(window.RylvaStaffSession);
  const endpoint = staff ? "/api/staff/notifications" : "/api/customer/notifications";
  const client = staff ? window.RylvaBackend.channel("/staff/auth/config") : window.RylvaBackend;
  let counts = null;
  let group = "orders";
  let open = false;
  let timer = null;
  let version = 0;
  let activeSession = false;
  let sidebarUnread = null;

  function centerUrl(selected = group)
  {
    return staff ? `/pages/staff/staff-notifications.html?group=${selected}`
      : `/pages/customer/account.html?section=notifications&group=${selected}`;
  }

  function sidebar()
  {
    if (!staff)
    {
      return;
    }
    const help = document.querySelector(".sidebar-foot .help-block, .help-block");
    if (!help)
    {
      return;
    }
    const area = node("nav", "staff-priority-shortcuts");
    area.setAttribute("aria-label", "Prioritas operasional");
    area.append(node("strong", "staff-priority-heading", "Prioritas hari ini"));
    const entries = [
      ["Siap diproses", "/pages/staff/orders-queue.html?tab=ready", "ready"],
      ["Komplain terbuka", "/pages/staff/orders-queue.html?tab=attention&q=KP-", "complaints"],
      ["Notifikasi baru", centerUrl(), "unread"]
    ];
    for (const [label, target, key] of entries)
    {
      const link = node("a", "staff-priority-link");
      link.href = physical(target);
      const count = node("strong", "staff-priority-count", "—");
      count.dataset.priority = key;
      link.append(node("span", "", label), count);
      area.append(link);
      if (key === "unread")
      {
        sidebarUnread = count;
      }
    }
    help.replaceWith(area);
    const refresh = (summary) =>
    {
      for (const count of area.querySelectorAll("[data-priority]"))
      {
        const value = summary[count.dataset.priority];
        if (Number.isInteger(value))
        {
          count.textContent = String(value);
        }
      }
    };
    client.request("/api/staff/dashboard?summary=1").then(({ summary }) => refresh(summary)).catch(() => {});
    document.addEventListener("rylva-dashboard-summary", (event) => refresh(event.detail));
  }

  function initialize()
  {
    const cart = document.querySelector('header [data-storefront-page="Keranjang"]');
    const topbar = document.querySelector(".topbar-account");
    if ((staff && !topbar) || (!staff && !cart) || document.querySelector("[data-rylva-notification-trigger]"))
    {
      return;
    }
    const link = node("a", staff ? "notification-trigger notification-trigger--staff" : "storefront-account-action storefront-page-link notification-trigger");
    link.dataset.rylvaNotificationTrigger = "true";
    link.href = physical(centerUrl());
    link.setAttribute("aria-label", "Notifikasi");
    link.setAttribute("aria-expanded", "false");
    link.setAttribute("aria-controls", "rylva-notification-popover");
    const badge = node("span", "notification-unread-badge");
    badge.hidden = true;
    badge.setAttribute("aria-hidden", "true");
    const bellWrap = node("span", "notification-bell-wrap");
    bellWrap.append(bell(), badge);
    link.append(bellWrap);
    if (!staff)
    {
      link.append(node("span", "notification-trigger-label", "Notifikasi"));
      cart.after(link);
    }
    else
    {
      const existing = topbar.querySelector('[aria-label="Contoh notifikasi"]');
      if (existing)
      {
        existing.replaceWith(link);
      }
      else
      {
        topbar.insertBefore(link, topbar.querySelector("#preview-role") || topbar.lastElementChild);
      }
      sidebar();
    }
    const panel = node("section", "notification-popover");
    panel.id = "rylva-notification-popover";
    panel.hidden = true;
    panel.setAttribute("aria-label", "Ringkasan notifikasi");
    const heading = node("div", "notification-popover-heading");
    heading.append(node("h2", "", "Notifikasi"));
    const closeControl = node("button", "notification-popover-close", "×");
    closeControl.type = "button";
    closeControl.setAttribute("aria-label", "Tutup ringkasan notifikasi");
    heading.append(closeControl);
    const tabs = node("div", "notification-popover-tabs");
    const body = node("div", "notification-popover-body");
    const footer = node("div", "notification-popover-footer");
    const readAll = node("button", "notification-popover-text", "Tandai dibaca");
    readAll.type = "button";
    const all = node("a", "notification-popover-text", "Lihat semua");
    footer.append(readAll, all);
    panel.append(heading, tabs, body, footer);
    document.body.append(panel);

    function update(next)
    {
      counts = next;
      const unread = Number(next.unread) || 0;
      badge.hidden = unread === 0;
      badge.textContent = unread > 99 ? "99+" : String(unread);
      link.setAttribute("aria-label", unread > 0 ? `Notifikasi, ${unread} belum dibaca` : "Notifikasi");
      if (sidebarUnread)
      {
        sidebarUnread.textContent = String(unread);
      }
    }

    function position()
    {
      if (!open)
      {
        return;
      }
      const rect = link.getBoundingClientRect();
      panel.style.top = Math.max(8, Math.min(rect.bottom + 8, window.innerHeight - 250)) + "px";
      const availableRight = window.innerWidth - panel.offsetWidth - 10;
      panel.style.right = Math.max(10, Math.min(availableRight, window.innerWidth - rect.right)) + "px";
    }

    function close()
    {
      clearTimeout(timer);
      open = false;
      version++;
      panel.hidden = true;
      link.setAttribute("aria-expanded", "false");
    }

    async function load()
    {
      const current = ++version;
      tabs.replaceChildren();
      body.replaceChildren(node("p", "notification-popover-state", "Memuat notifikasi…"));
      all.href = physical(centerUrl());
      readAll.disabled = true;
      for (const [key, text, number] of [["orders", "Pesanan", counts?.unreadOrders], ["system", "Sistem", counts?.unreadSystem]])
      {
        const tab = node("button", "notification-popover-tab", number > 0 ? `${text} (${number})` : text);
        tab.type = "button";
        tab.setAttribute("aria-pressed", String(key === group));
        tab.addEventListener("click", () =>
        {
          group = key;
          load();
        });
        tabs.append(tab);
      }
      try
      {
        const data = await client.request(endpoint + "?group=" + group);
        if (!open || current !== version)
        {
          return;
        }
        activeSession = true;
        update(data.counts);
        body.replaceChildren();
        if (!data.items.length)
        {
          body.append(node("p", "notification-popover-state", "Belum ada notifikasi"));
        }
        for (const item of data.items.slice(0, 3))
        {
          const row = node("a", `notification-mini-item${item.read ? "" : " notification-mini-item--unread"}`);
          row.href = physical(item.target || centerUrl());
          row.append(node("strong", "", item.title), node("p", "", item.description),
            node("small", "", new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Jakarta" }).format(new Date(item.at)) + " WIB"));
          if (!item.read)
          {
            row.addEventListener("click", async (event) =>
            {
              if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey)
              {
                return;
              }
              event.preventDefault();
              try
              {
                await client.request(endpoint + "/read", { id: item.id, read: true });
              }
              finally
              {
                location.assign(row.href);
              }
            });
          }
          body.append(row);
        }
        readAll.disabled = (group === "orders" ? data.counts.unreadOrders : data.counts.unreadSystem) === 0;
      }
      catch (error)
      {
        if (current !== version || !open)
        {
          return;
        }
        body.replaceChildren(node("p", "notification-popover-state", error.status === 401 ? "Masuk untuk melihat notifikasi." : "Notifikasi belum dapat dimuat."));
        if (error.status === 401 && !staff)
        {
          activeSession = false;
          link.href = physical("/pages/auth/customer-login.html?returnTo=" + encodeURIComponent(centerUrl()));
          all.href = link.href;
        }
      }
    }

    function show()
    {
      clearTimeout(timer);
      if (!open)
      {
        open = true;
        panel.hidden = false;
        link.setAttribute("aria-expanded", "true");
        position();
        load();
      }
    }

    function scheduleClose()
    {
      clearTimeout(timer);
      timer = setTimeout(() =>
      {
        if (!panel.matches(":hover") && !link.matches(":hover") && !panel.contains(document.activeElement) && document.activeElement !== link)
        {
          close();
        }
      }, 180);
    }

    if (matchMedia("(hover: hover) and (pointer: fine)").matches)
    {
      link.addEventListener("mouseenter", show);
      link.addEventListener("mouseleave", scheduleClose);
      panel.addEventListener("mouseenter", () => clearTimeout(timer));
      panel.addEventListener("mouseleave", scheduleClose);
    }
    link.addEventListener("focus", show);
    link.addEventListener("blur", scheduleClose);
    panel.addEventListener("focusout", scheduleClose);
    closeControl.addEventListener("click", close);
    readAll.addEventListener("click", async () =>
    {
      readAll.disabled = true;
      try
      {
        await client.request(endpoint + "/read", { all: true, group, read: true });
        await load();
      }
      catch (error)
      {
        body.prepend(node("p", "notification-popover-state", error.message || "Perubahan belum tersimpan."));
        readAll.disabled = false;
      }
    });
    document.addEventListener("keydown", (event) =>
    {
      if (open && event.key === "Escape")
      {
        close();
      }
    });
    document.addEventListener("pointerdown", (event) =>
    {
      if (open && !panel.contains(event.target) && !link.contains(event.target))
      {
        close();
      }
    });
    window.addEventListener("resize", position);
    document.addEventListener("rylva-notification-count", (event) =>
    {
      if (event.detail.staff === staff)
      {
        refresh();
      }
    });
    function refresh()
    {
      client.request(endpoint + "?summary=1").then((result) =>
      {
        activeSession = true;
        link.href = physical(centerUrl("orders"));
        update(result.counts);
      }).catch((error) =>
      {
        if (error.status === 401 && !staff)
        {
          activeSession = false;
          badge.hidden = true;
          link.href = physical("/pages/auth/customer-login.html?returnTo=" + encodeURIComponent(centerUrl("orders")));
        }
      });
    }
    refresh();
    document.addEventListener("visibilitychange", () =>
    {
      if (!document.hidden && activeSession)
      {
        refresh();
      }
    });
  }

  document.addEventListener("DOMContentLoaded", () =>
  {
    if (staff)
    {
      window.RylvaStaffSession.ready.then((account) =>
      {
        if (account)
        {
          initialize();
        }
      });
    }
    else
    {
      initialize();
    }
  }, { once: true });
})();
