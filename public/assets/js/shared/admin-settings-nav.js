"use strict";

(() =>
{
  const navigationIcons = {
    "admin-dashboard.html": "M3 10 12 3l9 7v11H3ZM9 21v-7h6v7",
    "orders-queue.html": "M8 3h8v4H8ZM8 5H5v16h14V5h-3M8 12h8M8 16h5",
    "products.html": "m3 7 9-5 9 5v10l-9 5-9-5ZM3 7l9 5 9-5M12 12v10",
    "categories-attributes.html": "M3 3h6v6H3ZM15 3h6v6h-6ZM3 15h6v6H3ZM15 15h6v6h-6M6 9v6M9 6h6M18 9v6M9 18h6",
    "production-materials.html": "M9 3h6M10 3v6L4 19c-.5 1 .2 2 1.5 2h13c1.3 0 2-1 1.5-2L14 9V3M7 15h10M10 18h.1",
    "bouquet-production.html": "M12 13C6 12 5 6 7 4c3 0 5 3 5 6 0-3 2-6 5-6 2 2 1 8-5 9ZM5 12l4 9h6l4-9M9 16h6",
    "customers.html": "M8 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM2 21v-3a6 6 0 0 1 12 0v3ZM17 4a3 3 0 0 1 0 6M17 14a5 5 0 0 1 5 5v2h-5",
    "closure-calendar.html": "M3 5h18v16H3ZM7 2v6M17 2v6M3 10h18M9 14l6 5M15 14l-6 5",
    "operational-report.html": "M3 3v18h18M7 17v-5M12 17V8M17 17V4",
    "payment-reconciliation.html": "M3 7h15l-4-4M21 17H6l4 4M4 11a8 8 0 0 0 1 7M20 13a8 8 0 0 0-1-7",
    "sensitive-approvals.html": "m12 2 8 3v6c0 5-4 9-8 11-4-2-8-6-8-11V5ZM8 12l3 3 5-6",
    "financial-report.html": "M3 6h17v15H3ZM3 6V3h14v3M15 11h6v5h-6ZM17 13h.1",
    "audit-log.html": "M5 3h11v5h5v13H5ZM16 3l5 5M8 11h6M8 15h4M15 15a3 3 0 1 0 6 0 3 3 0 0 0-6 0M20 18l2 3",
    "system-parameters.html": "M4 6h16M4 12h16M4 18h16M8 3v6M16 9v6M10 15v6",
    "staff-accounts.html": "M8 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM2 21v-2a6 6 0 0 1 10-4M17 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6M17 11v10M17 16h4M17 20h3",
    "staff-profile.html": "M3 4h18v16H3ZM8 12a2 2 0 1 0 0-4 2 2 0 0 0 0 4M5 17a3 3 0 0 1 6 0M15 9h3M15 13h3M15 17h3",
    "staff-notifications.html": "M6 9a6 6 0 0 1 12 0v6l3 3H3l3-3ZM10 21h4",
    "staff-help.html": "M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20ZM9 9a3 3 0 1 1 5 2c-2 1-2 2-2 3M12 17h.1"
  };

  function updateBrandAndIcons(navigation)
  {
    const brand = document.querySelector(".brand-lockup");
    if (brand && !brand.dataset.rylvaBrand)
    {
      brand.dataset.rylvaBrand = "true";
      const full = document.createElement("img");
      full.src = new URL("../../assets/images/storefront/logo-staff.svg", location.href).href;
      full.alt = "RylVa Green";
      full.width = 161;
      full.height = 60;
      full.className = "staff-brand-full";
      const symbol = document.createElement("img");
      symbol.src = new URL("../../assets/images/storefront/logo-botanical-figma.svg", location.href).href;
      symbol.alt = "";
      symbol.width = 36;
      symbol.height = 44;
      symbol.className = "staff-brand-symbol";
      brand.replaceChildren(full, symbol);
    }
    navigation?.querySelectorAll("a.nav-item").forEach((link) =>
    {
      const url = new URL(link.href, location.href);
      const file = (url.searchParams.get("route") || url.pathname).split("/").pop();
      const path = navigationIcons[file];
      if (!path || link.dataset.staffIcon === file)
      {
        return;
      }
      const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
      const drawing = document.createElementNS(svg.namespaceURI, "path");
      svg.setAttribute("viewBox", "0 0 24 24");
      svg.setAttribute("class", "icon");
      svg.setAttribute("aria-hidden", "true");
      drawing.setAttribute("d", path);
      svg.append(drawing);
      link.querySelector("svg")?.replaceWith(svg);
      link.dataset.staffIcon = file;
    });
  }

  function updateSettingsNavigation()
  {
    const params = new URLSearchParams(location.search);
    const backendEnabled = document.documentElement.dataset.backendEnabled === "true";
    const serverRole = document.documentElement.dataset.staffRole;
    const superadmin = backendEnabled && serverRole ? serverRole === "SUPERADMIN"
      : params.get("role") === "superadmin"
      || location.pathname.endsWith("financial-report.html")
      || (location.pathname.endsWith("system-parameters.html") && params.get("role") !== "admin");

    document.querySelectorAll('a[title="Pengaturan Sistem"]').forEach((link) =>
    {
      link.href = "../superadmin/system-parameters.html?role=superadmin";
      link.hidden = !superadmin;
      link.style.display = superadmin ? "" : "none";
    });

    const navigation = document.getElementById("sidebar-nav");
    let taxonomyLink = navigation?.querySelector("[data-taxonomy-link]");

    if (navigation && !taxonomyLink)
    {
      taxonomyLink = document.createElement("a");
      const taxonomyIcon = document.createElementNS("http://www.w3.org/2000/svg", "svg");
      const taxonomyUse = document.createElementNS("http://www.w3.org/2000/svg", "use");
      const taxonomyLabel = document.createElement("span");
      const productLink = navigation.querySelector('a[title="Produk & Varian"]');
      const exampleLink = productLink || navigation.querySelector("a.nav-item");
      taxonomyLink.className = exampleLink?.className || "nav-item";
      taxonomyLink.removeAttribute("aria-current");
      taxonomyLink.title = "Kategori & Atribut";
      taxonomyLink.dataset.taxonomyLink = "true";
      taxonomyLink.dataset.roleLink = "true";
      taxonomyIcon.setAttribute("class", exampleLink?.querySelector("svg")?.getAttribute("class") || "icon");
      taxonomyIcon.setAttribute("aria-hidden", "true");
      taxonomyUse.setAttribute("href", "#i-box");
      taxonomyLabel.className = exampleLink?.querySelector(".sidebar-label")?.className || "sidebar-label";
      taxonomyLabel.textContent = "Kategori & Atribut";
      taxonomyIcon.append(taxonomyUse);
      taxonomyLink.append(taxonomyIcon, taxonomyLabel);
      navigation.insertBefore(taxonomyLink, productLink?.nextSibling || null);
    }

    if (taxonomyLink)
    {
      taxonomyLink.href = `../staff/categories-attributes.html?role=${superadmin ? "superadmin" : "admin"}`;
    }

    let reportLink = navigation?.querySelector("[data-report-link]");

    if (navigation && !reportLink)
    {
      reportLink = document.createElement("a");
      const reportIcon = document.createElementNS("http://www.w3.org/2000/svg", "svg");
      const reportUse = document.createElementNS("http://www.w3.org/2000/svg", "use");
      const reportLabel = document.createElement("span");
      const exampleLink = navigation.querySelector("a.nav-item");
      reportLink.className = exampleLink?.className || "nav-item";
      reportLink.title = "Laporan Operasional";
      reportLink.dataset.reportLink = "true";
      reportLink.dataset.roleLink = "true";
      reportIcon.setAttribute("class", exampleLink?.querySelector("svg")?.getAttribute("class") || "icon");
      reportIcon.setAttribute("aria-hidden", "true");
      reportUse.setAttribute("href", "#i-audit");
      reportLabel.className = exampleLink?.querySelector(".sidebar-label")?.className || "sidebar-label";
      reportLabel.textContent = "Laporan Operasional";
      reportIcon.append(reportUse);
      reportLink.append(reportIcon, reportLabel);
      const nextLink = navigation.querySelector('a[title="Laporan Keuangan"]')
        || navigation.querySelector('a[title="Audit Log"]');
      navigation.insertBefore(reportLink, nextLink || null);
    }

    if (reportLink)
    {
      reportLink.href = `../staff/operational-report.html?role=${superadmin ? "superadmin" : "admin"}`;
    }

    const existingStaffLink = navigation?.querySelector("[data-staff-accounts-link]");

    if (navigation && superadmin && !existingStaffLink)
    {
      const link = document.createElement("a");
      const icon = document.createElementNS("http://www.w3.org/2000/svg", "svg");
      const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
      const label = document.createElement("span");
      const example = navigation.querySelector("a.nav-item");
      link.href = "../superadmin/staff-accounts.html?role=superadmin";
      link.className = example?.className || "nav-item";
      link.title = "Akun Staf";
      link.dataset.staffAccountsLink = "true";
      link.dataset.superadminOnly = "true";
      icon.setAttribute("class", example?.querySelector("svg")?.getAttribute("class") || "icon");
      icon.setAttribute("aria-hidden", "true");
      use.setAttribute("href", "#i-users");
      label.className = example?.querySelector(".sidebar-label")?.className || "sidebar-label";
      label.textContent = "Akun Staf";
      icon.append(use);
      link.append(icon, label);
      navigation.append(link);
    }

    navigation?.querySelectorAll("[data-staff-accounts-link]").forEach((link) =>
    {
      link.hidden = !superadmin;
      link.style.display = superadmin ? "" : "none";
      link.href = "../superadmin/staff-accounts.html?role=superadmin";
    });

    const reviewPages =
    [
      ["../superadmin/payment-reconciliation.html", "Rekonsiliasi Pembayaran", "audit"],
      ["../superadmin/sensitive-approvals.html", "Persetujuan Sensitif", "check"]
    ];
    reviewPages.forEach(([file, title, symbol]) =>
    {
      const pageName = file.split("/").pop();
      let link = navigation?.querySelector(`[data-review-page="${pageName}"]`);
      if (navigation && !link)
      {
        link = document.createElement("a");
        const icon = document.createElementNS("http://www.w3.org/2000/svg", "svg");
        const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
        const label = document.createElement("span");
        const example = navigation.querySelector("a.nav-item");
        link.className = example?.className || "nav-item";
        link.title = title;
        link.dataset.reviewPage = pageName;
        link.dataset.superadminOnly = "true";
        icon.setAttribute("class", example?.querySelector("svg")?.getAttribute("class") || "icon");
        icon.setAttribute("aria-hidden", "true");
        use.setAttribute("href", `#i-${symbol}`);
        label.className = example?.querySelector(".sidebar-label")?.className || "sidebar-label";
        label.textContent = pageName === "payment-reconciliation.html" ? "Rekonsiliasi" : title;
        icon.append(use);
        link.append(icon, label);
        navigation.insertBefore(link, navigation.querySelector('a[title="Laporan Keuangan"]'));
      }
      if (link)
      {
        const actor = params.get("actor") === "sa-02" ? "sa-02" : "sa-01";
        link.href = `${file}?role=superadmin&actor=${actor}`;
        link.hidden = !superadmin;
        link.style.display = superadmin ? "" : "none";
        if (location.pathname.endsWith(pageName) && superadmin)
        {
          link.setAttribute("aria-current", "page");
          const selected = link.getBoundingClientRect();
          const bounds = navigation.getBoundingClientRect();
          if (selected.bottom > bounds.bottom)
          {
            navigation.scrollTop += selected.bottom - bounds.bottom;
          }
        }
        else
        {
          link.removeAttribute("aria-current");
        }
      }
    });

    const supportPages =
    [
      ["../staff/staff-profile.html", "Profil & Keamanan", "users"],
      ["../staff/staff-notifications.html", "Pusat Notifikasi", "info"],
      ["../staff/staff-help.html", "Pusat Bantuan", "help"]
    ];
    supportPages.forEach(([file, title, symbol]) =>
    {
      const pageName = file.split("/").pop();
      let link = navigation?.querySelector(`[data-support-page="${pageName}"]`);
      if (navigation && !link)
      {
        link = document.createElement("a");
        const icon = document.createElementNS("http://www.w3.org/2000/svg", "svg");
        const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
        const label = document.createElement("span");
        const example = navigation.querySelector("a.nav-item");
        link.className = example?.className || "nav-item";
        link.title = title;
        link.dataset.supportPage = pageName;
        link.dataset.roleLink = "true";
        icon.setAttribute("class", example?.querySelector("svg")?.getAttribute("class") || "icon");
        icon.setAttribute("aria-hidden", "true");
        use.setAttribute("href", `#i-${symbol}`);
        label.className = example?.querySelector(".sidebar-label")?.className || "sidebar-label";
        label.textContent = title;
        icon.append(use);
        link.append(icon, label);
        navigation.append(link);
      }
      if (link)
      {
        link.href = `${file}?role=${superadmin ? "superadmin" : "admin"}`;
        if (location.pathname.endsWith(pageName))
        {
          link.setAttribute("aria-current", "page");
          const selectedBounds = link.getBoundingClientRect();
          const navigationBounds = navigation.getBoundingClientRect();
          if (selectedBounds.bottom > navigationBounds.bottom)
          {
            navigation.scrollTop += selectedBounds.bottom - navigationBounds.bottom;
          }
          else if (selectedBounds.top < navigationBounds.top)
          {
            navigation.scrollTop -= navigationBounds.top - selectedBounds.top;
          }
        }
      }
    });

    const ownProfile = document.querySelector(".profile-row");
    if (ownProfile && ownProfile.tagName !== "A")
    {
      const link = document.createElement("a");
      Array.from(ownProfile.attributes).forEach((attribute) => link.setAttribute(attribute.name, attribute.value));
      link.dataset.supportShortcut = "profile";
      link.setAttribute("aria-label", "Buka Profil & Keamanan saya");
      link.append(...ownProfile.childNodes);
      ownProfile.replaceWith(link);
    }

    const helpBlock = document.querySelector(".help-block");
    if (helpBlock && helpBlock.tagName !== "A")
    {
      const link = document.createElement("a");
      link.className = helpBlock.className;
      link.dataset.supportShortcut = "help";
      link.append(...helpBlock.childNodes);
      helpBlock.replaceWith(link);
    }

    const avatar = document.querySelector(".topbar-account .profile-avatar");
    if (avatar && !avatar.closest("a"))
    {
      const link = document.createElement("a");
      link.className = "icon-button";
      link.dataset.supportShortcut = "profile";
      link.setAttribute("aria-label", "Buka Profil & Keamanan saya");
      avatar.replaceWith(link);
      link.append(avatar);
    }

    document.querySelectorAll("[data-support-shortcut]").forEach((link) =>
    {
      const file = link.dataset.supportShortcut === "help" ? "../staff/staff-help.html" : "../staff/staff-profile.html";
      link.href = `${file}?role=${superadmin ? "superadmin" : "admin"}`;
    });
    updateBrandAndIcons(navigation);
  }

  updateSettingsNavigation();
  function updateNotificationCount(unread)
  {
    const label = document.querySelector('[data-support-page="staff-notifications.html"] .sidebar-label');
    if (label)
    {
      label.textContent = unread > 0 ? `Pusat Notifikasi (${unread})` : "Pusat Notifikasi";
    }
  }

  if (window.RylvaStaffSession)
  {
    document.addEventListener("rylva-notification-count", (event) =>
    {
      if (event.detail.staff)
      {
        updateNotificationCount(event.detail.unread);
      }
    });
    window.RylvaStaffSession.ready.then(() => window.RylvaBackend.request("/api/staff/notifications?summary=1"))
      .then(({ counts }) => updateNotificationCount(counts.unread)).catch(() => {});
  }
  window.addEventListener("popstate", updateSettingsNavigation);
  document.addEventListener("change", () => queueMicrotask(updateSettingsNavigation));
  const caption = document.getElementById("preview-role");

  if (caption)
  {
    new MutationObserver(updateSettingsNavigation).observe(caption, { childList: true, subtree: true });
  }
})();
