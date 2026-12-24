"use strict";

window.RylvaStaffSession = (() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true")
  {
    return null;
  }
  const client = window.RylvaBackend?.channel("/staff/auth/config");
  let account = null;
  let pending = null;
  let signingOut = false;
  let applyingIdentity = false;
  const shell = document.querySelector(".app-shell");
  let status = document.getElementById("staff-session-status");
  if (!status)
  {
    status = document.createElement("section");
    status.id = "staff-session-status";
    status.setAttribute("role", "status");
    const heading = document.createElement("h1");
    heading.textContent = "Memeriksa sesi staf";
    const message = document.createElement("p");
    message.id = "staff-session-message";
    const retry = document.createElement("button");
    retry.id = "staff-session-retry";
    retry.type = "button";
    retry.className = "queue-button queue-button--primary";
    retry.textContent = "Periksa kembali sesi";
    const login = document.createElement("a");
    login.href = "/pages/auth/staff-login.html";
    login.className = "queue-button";
    login.textContent = "Kembali ke masuk staf";
    status.append(heading, message, retry, login);
    shell.before(status);
  }
  status.classList.add("staff-context-status");
  const message = document.getElementById("staff-session-message");
  const retry = document.getElementById("staff-session-retry");
  const home = document.createElement("a");
  home.href = "/pages/staff/admin-dashboard.html";
  home.className = "queue-button";
  home.textContent = "Kembali ke dashboard";
  status.append(home);
  const currentRole = () => account?.role === "SUPERADMIN" ? "superadmin" : "admin";
  const sessionDrivenPages = new Set([
    "/pages/staff/admin-dashboard.html", "/pages/staff/staff-profile.html",
    "/pages/staff/staff-notifications.html", "/pages/staff/staff-help.html",
    "/pages/staff/staff-status.html", "/pages/staff/customers.html",
    "/pages/superadmin/audit-log.html", "/pages/superadmin/staff-accounts.html",
    "/pages/superadmin/system-parameters.html", "/pages/superadmin/payment-reconciliation.html",
    "/pages/superadmin/sensitive-approvals.html", "/pages/superadmin/financial-report.html"
  ]);

  function setText(element, text)
  {
    if (element && element.textContent !== text)
    {
      element.textContent = text;
    }
  }

  async function readSession()
  {
    try
    {
      return await client.request("/staff/auth/session");
    }
    catch (error)
    {
      if (error.code !== "service" || error.status !== undefined)
      {
        throw error;
      }
      // Retry only an interrupted read. Authentication, MFA and logout are never replayed here.
      return client.request("/staff/auth/session");
    }
  }

  function applyIdentity()
  {
    if (!account || applyingIdentity)
    {
      return;
    }
    applyingIdentity = true;
    try
    {
      setText(document.getElementById("profile-name"), account.name);
      setText(document.getElementById("preview-role"), account.role === "SUPERADMIN" ? "SuperAdmin" : "Admin");
      const initials = account.name.trim().split(/\s+/u).slice(0, 2)
        .map((part) => Array.from(part)[0]).join("").toLocaleUpperCase("id-ID");
      const avatars = new Set([
        ...document.querySelectorAll(".profile-avatar, .report-avatar, .profile-row > span:first-child, .topbar-account > span[aria-label]"),
        document.getElementById("profile-name")?.parentElement.previousElementSibling
      ]);
      avatars.forEach((avatar) =>
      {
        if (!avatar || avatar.querySelector("svg"))
        {
          return;
        }
        setText(avatar, initials);
        if (avatar.getAttribute("aria-label") !== account.name)
        {
          avatar.setAttribute("aria-label", account.name);
        }
      });
      document.querySelectorAll("[data-superadmin-only]").forEach((element) =>
      {
        const hidden = account.role !== "SUPERADMIN";
        if (element.hidden !== hidden)
        {
          element.hidden = hidden;
        }
        if (hidden && element.style.display !== "none")
        {
          element.style.display = "none";
        }
      });
      document.querySelectorAll('select[id$="-profile"]').forEach((select) =>
      {
        select.value = currentRole();
        select.disabled = true;
      });
      document.querySelectorAll("a[href]").forEach((link) =>
      {
        const href = link.getAttribute("href");
        if (!href || href.startsWith("#") || link.hasAttribute("download"))
        {
          return;
        }
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin || !/^\/pages\/(staff|superadmin)\//.test(url.pathname))
        {
          return;
        }
        const role = sessionDrivenPages.has(url.pathname) ? null : currentRole();
        if (url.searchParams.get("role") !== role || url.searchParams.has("actor"))
        {
          if (role === null)
          {
            url.searchParams.delete("role");
          }
          else
          {
            url.searchParams.set("role", role);
          }
          url.searchParams.delete("actor");
          link.href = url.href;
        }
      });
    }
    finally
    {
      applyingIdentity = false;
    }
  }

  async function checkSession()
  {
    if (pending)
    {
      return pending;
    }
    pending = (async () =>
    {
      retry.hidden = true;
      message.textContent = "Memeriksa akun dan akses staf Anda.";
      try
      {
        if (!client)
        {
          throw new Error("Layanan sesi belum dimuat. Muat ulang halaman untuk melanjutkan.");
        }
        const result = await readSession();
        if (!["ADMIN", "SUPERADMIN"].includes(result.account?.role))
        {
          throw new Error("Identitas staf belum dapat dipastikan. Masuk kembali untuk melanjutkan.");
        }
        const actor = Object.freeze({ ...result.account });
        const url = new URL(location.href);
        if (url.pathname.startsWith("/pages/superadmin/") && !url.pathname.endsWith("/audit-log.html")
          && actor.role !== "SUPERADMIN")
        {
          document.documentElement.dataset.staffSession = "denied";
          setText(status.querySelector("h1"), "Akses tidak diizinkan");
          message.textContent = "Halaman ini memerlukan akun SuperAdmin. Gunakan menu yang tersedia untuk akun Anda.";
          return null;
        }
        const role = actor.role === "SUPERADMIN" ? "superadmin" : "admin";
        const requiresPreviewRole = !sessionDrivenPages.has(url.pathname);
        const roleChanged = requiresPreviewRole && url.searchParams.get("role") !== role;
        const hasPreviewActor = url.searchParams.has("actor");
        if (roleChanged || hasPreviewActor || (!requiresPreviewRole && url.searchParams.has("role")))
        {
          if (requiresPreviewRole)
          {
            url.searchParams.set("role", role);
          }
          else
          {
            url.searchParams.delete("role");
          }
          url.searchParams.delete("actor");
          if (roleChanged)
          {
            location.replace(url.href);
            return null;
          }
          history.replaceState(history.state, "", url.href);
        }
        account = actor;
        document.documentElement.dataset.staffRole = actor.role;
        applyIdentity();
        const logout = document.getElementById("dashboard-staff-logout") || document.getElementById("staff-shell-logout");
        if (!logout)
        {
          const control = document.createElement("button");
          control.id = "staff-shell-logout";
          control.type = "button";
          control.className = "queue-button staff-context-logout";
          control.dataset.staffLogout = "true";
          control.textContent = "Keluar";
          document.querySelector(".topbar-account")?.prepend(control);
        }
        else
        {
          logout.dataset.staffLogout = "true";
          logout.hidden = false;
        }
        document.documentElement.dataset.staffSession = "ready";
        document.dispatchEvent(new CustomEvent("rylva-staff-session-ready", { detail: actor }));
        return actor;
      }
      catch (error)
      {
        if ([401, 403].includes(error.status))
        {
          account = null;
          delete document.documentElement.dataset.staffRole;
          document.documentElement.dataset.staffSession = "signed-out";
          location.replace("/pages/auth/staff-login.html");
          return null;
        }
        document.documentElement.dataset.staffSession = "unavailable";
        message.textContent = error.message;
        retry.hidden = false;
        return null;
      }
      finally
      {
        pending = null;
      }
    })();
    return pending;
  }

  async function logout()
  {
    if (signingOut)
    {
      return;
    }
    signingOut = true;
    document.querySelectorAll("[data-staff-logout]").forEach((control) => control.disabled = true);
    try
    {
      await client.loadConfiguration({ force: true });
      await client.request("/staff/auth/logout", {});
      account = null;
      document.documentElement.dataset.staffSession = "signed-out";
      delete document.documentElement.dataset.staffRole;
      location.replace("/pages/auth/staff-login.html");
    }
    catch
    {
      document.documentElement.dataset.staffSession = "unconfirmed";
      message.textContent = "Keluar belum dapat dikonfirmasi. Periksa kembali sesi sebelum melanjutkan.";
      retry.hidden = false;
      document.querySelectorAll("[data-staff-logout]").forEach((control) => control.disabled = false);
    }
    finally
    {
      signingOut = false;
    }
  }

  retry.addEventListener("click", () => client ? checkSession() : location.reload());
  document.addEventListener("click", (event) =>
  {
    if (event.target.closest("[data-staff-logout]"))
    {
      event.preventDefault();
      event.stopImmediatePropagation();
      logout();
    }
  }, true);
  document.addEventListener("change", (event) =>
  {
    if (event.target.matches('select[id$="-profile"]') && account)
    {
      event.target.value = currentRole();
      event.stopImmediatePropagation();
    }
  }, true);
  window.addEventListener("pageshow", (event) =>
  {
    if (event.persisted)
    {
      document.documentElement.dataset.staffSession = "checking";
      checkSession();
    }
  });
  window.addEventListener("popstate", () =>
  {
    if (!account)
    {
      return;
    }
    const url = new URL(location.href);
    if (sessionDrivenPages.has(url.pathname))
    {
      url.searchParams.delete("role");
    }
    else
    {
      url.searchParams.set("role", currentRole());
    }
    url.searchParams.delete("actor");
    history.replaceState(history.state, "", url.href);
  }, true);
  document.addEventListener("visibilitychange", () =>
  {
    if (!document.hidden && account && !signingOut)
    {
      checkSession();
    }
  });
  new MutationObserver(applyIdentity).observe(document.body,
  {
    childList: true, subtree: true, characterData: true, attributes: true,
    attributeFilter: ["href"]
  });
  const ready = checkSession();
  return Object.freeze(
  {
    ready, check: checkSession, logout, applyIdentity,
    get account()
    {
      return account;
    }
  });
})();
