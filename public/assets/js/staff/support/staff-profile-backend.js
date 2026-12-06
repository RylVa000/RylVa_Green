"use strict";

(() =>
{
  const root = document.getElementById("support-root");
  const session = window.RylvaStaffSession;
  if (!root || !session)
  {
    return;
  }
  const client = window.RylvaBackend.channel("/staff/auth/config");
  const actionLabels = {
    STAFF_LOGIN_SUCCEEDED: "Login staf berhasil", STAFF_BACKUP_LOGIN_SUCCEEDED: "Login dengan kode cadangan",
    STAFF_MFA_FAILED: "Verifikasi MFA gagal", STAFF_LOGOUT: "Keluar dari akun",
    STAFF_PROFILE_UPDATED: "Profil diperbarui", STAFF_PASSWORD_CHANGED: "Kata sandi diubah", STAFF_SESSION_REVOKED: "Sesi perangkat diakhiri"
  };
  let snapshot = null;
  let tab = "profile";
  let busy = false;
  let editing = null;
  let needsRecheck = false;
  let lastRead = 0;
  let lastInteraction = Date.now();
  let started = false;
  const heading = node("div", "", "report-heading");
  const copy = node("div");
  copy.append(node("h1", "Profil & Keamanan"), node("p", "Kelola identitas, kata sandi dan perangkat akun staf Anda."));
  heading.append(copy);
  const feedback = node("div", "", "support-banner");
  feedback.id = "staff-profile-feedback";
  feedback.hidden = true;
  const tabs = node("nav", "", "product-detail-tabs report-tabs");
  tabs.setAttribute("aria-label", "Pengaturan akun staf");
  const body = node("div", "", "staff-profile-live-body");
  root.replaceChildren(heading, feedback, tabs, body);
  body.append(panel("Memuat informasi akun", "Memeriksa sesi staf Anda…"));

  function node(tag, text = "", className = "")
  {
    const element = document.createElement(tag);
    element.className = className;
    element.textContent = text;
    return element;
  }

  function button(label, action, id = "")
  {
    const control = node("button", label, "queue-button");
    control.type = "button";
    control.dataset.profileAction = action;
    control.dataset.id = id;
    return control;
  }

  function panel(title, description = "")
  {
    const section = node("section", "", "product-panel staff-profile-live-panel");
    section.append(node("h2", title));
    if (description)
    {
      section.append(node("p", description, "support-meta"));
    }
    return section;
  }

  function notify(message, error = false)
  {
    feedback.textContent = message;
    feedback.hidden = !message;
    feedback.dataset.state = error ? "error" : "status";
    feedback.setAttribute("role", error ? "alert" : "status");
  }

  function date(value)
  {
    return new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short", timeZone: "Asia/Jakarta" })
      .format(new Date(value)) + " WIB";
  }

  function deviceLabel(device)
  {
    const agent = device.device;
    if (!agent.startsWith("Mozilla/"))
    {
      return agent;
    }
    const browser = [[/Edg\//, "Edge"], [/OPR\//, "Opera"], [/Firefox\/|FxiOS\//, "Firefox"],
      [/Chrome\/|CriOS\//, "Chrome"], [/Safari\//, "Safari"]].find(([pattern]) => pattern.test(agent))?.[1] || "Browser";
    const platform = [[/Android/, "Android"], [/iPhone|iPad/, "iOS"], [/Windows/, "Windows"],
      [/CrOS/, "ChromeOS"], [/Macintosh/, "macOS"], [/Linux/, "Linux"]].find(([pattern]) => pattern.test(agent))?.[1];
    return platform ? `${browser} di ${platform}` : browser;
  }

  function definition(entries)
  {
    const list = node("dl", "", "support-definition");
    for (const [label, value] of entries)
    {
      const row = node("div");
      row.append(node("dt", label), node("dd", value));
      list.append(row);
    }
    return list;
  }

  function render()
  {
    if (!snapshot || editing)
    {
      return;
    }
    tabs.inert = false;
    tabs.replaceChildren();
    for (const [name, label] of [["profile", "Profil"], ["security", "Keamanan"], ["sessions", "Perangkat & sesi"], ["activity", "Aktivitas"]])
    {
      const control = button(label, "tab", name);
      control.className = "";
      if (tab === name)
      {
        control.setAttribute("aria-current", "page");
      }
      tabs.append(control);
    }
    body.replaceChildren();
    if (tab === "profile")
    {
      const section = panel("Informasi akun", "Profil ini milik akun staf yang sedang Anda gunakan.");
      section.append(definition([["Nama", snapshot.name], ["Email staf", snapshot.email],
        ["Nomor HP", snapshot.phone || "Belum diisi"], ["Peran", snapshot.role === "SUPERADMIN" ? "SuperAdmin" : "Admin"]]),
      node("p", "Email dan peran dikelola melalui prosedur akun staf.", "support-meta"), button("Edit profil", "edit-profile"));
      body.append(section);
    }
    else if (tab === "security")
    {
      const section = panel("Kata sandi & autentikator", "Gunakan kata sandi khusus akun ini dengan panjang 12–128 karakter.");
      section.append(node("p", "Perubahan sandi mengakhiri sesi perangkat lain. Sesi ini tetap aktif dan pemberitahuan keamanan dikirim melalui email."));
      const change = button("Ubah kata sandi", "change-password");
      change.disabled = !snapshot.capabilities.password;
      section.append(change);
      if (!snapshot.capabilities.password)
      {
        section.append(node("p", "Pemberitahuan keamanan belum tersedia. Perubahan kata sandi dapat dicoba kembali nanti.", "support-meta"));
      }
      const help = node("a", "Bantuan perangkat MFA", "queue-button");
      help.href = "/pages/staff/staff-help.html?article=mfa";
      section.append(node("h3", "MFA aktif"), node("p", "Autentikator wajib bagi Admin dan SuperAdmin. Gunakan prosedur bantuan bila kehilangan perangkat."), help);
      body.append(section);
    }
    else if (tab === "sessions")
    {
      const section = panel("Perangkat & sesi", "Akhiri sesi perangkat yang tidak Anda kenali. Konfirmasi kata sandi diperlukan.");
      for (const device of snapshot.sessions)
      {
        const entry = node("article", "", "staff-profile-live-device");
        entry.append(node("h3", deviceLabel(device)), node("p", device.current ? "Perangkat ini · Sedang aktif" : "Perangkat lain"),
          node("p", `Jaringan ${device.ip} · Aktivitas terakhir ${date(device.lastActiveAt)}`, "support-meta"));
        if (!device.current)
        {
          entry.append(button("Akhiri sesi", "revoke-session", device.id));
        }
        section.append(entry);
      }
      body.append(section);
    }
    else
    {
      const section = panel("Aktivitas akun", "Hingga 30 peristiwa akun Anda yang dicatat server. Waktu ditampilkan dalam WIB.");
      for (const entry of snapshot.activity)
      {
        const row = node("article", "", "staff-profile-live-device");
        row.append(node("h3", actionLabels[entry.action] || "Aktivitas akun"),
          node("p", date(entry.at) + " · " + ({ BERHASIL: "Berhasil", DITOLAK: "Ditolak", GAGAL: "Gagal" }[entry.result] || entry.result), "support-meta"));
        section.append(row);
      }
      if (!snapshot.activity.length)
      {
        section.append(node("p", "Belum ada aktivitas akun yang tercatat."));
      }
      body.append(section);
    }
  }

  function field(form, name, label, type, value = "")
  {
    const wrapper = node("div", "", "report-field");
    const caption = node("label", label);
    const input = document.createElement("input");
    input.name = name;
    input.id = "staff-profile-field-" + name;
    caption.htmlFor = input.id;
    input.type = type;
    input.value = value;
    input.required = name !== "phone";
    input.maxLength = name === "name" ? 100 : name === "phone" ? 24 : 128;
    input.minLength = name === "name" ? 2 : name === "newPassword" ? 12 : 0;
    input.autocomplete = name === "currentPassword" ? "current-password"
      : type === "password" ? "new-password" : name === "name" ? "name" : "tel";
    if (name === "newPassword")
    {
      input.dataset.passwordMinimum = "12";
    }
    wrapper.append(caption, input);
    if (type === "password")
    {
      const show = button("Tampilkan kata sandi", "toggle-password", name);
      show.setAttribute("aria-pressed", "false");
      wrapper.append(show);
    }
    form.append(wrapper);
  }

  function openEditor(kind, id = "")
  {
    editing = { kind, id, version: snapshot.version };
    needsRecheck = false;
    const section = panel(kind === "profile" ? "Edit profil" : kind === "password" ? "Ubah kata sandi" : "Akhiri sesi perangkat",
      kind === "revokeSession" ? "Perangkat yang dipilih akan diminta masuk kembali. Perangkat ini tetap aktif." : "Perubahan disimpan setelah Anda menekan tombol Simpan.");
    const form = node("form", "", "support-form staff-profile-live-form");
    form.id = "staff-profile-form";
    if (kind === "profile")
    {
      field(form, "name", "Nama", "text", snapshot.name);
      field(form, "phone", "Nomor HP", "tel", snapshot.phone);
    }
    else
    {
      field(form, "currentPassword", "Kata sandi saat ini", "password");
      if (kind === "password")
      {
        field(form, "newPassword", "Kata sandi baru", "password");
        field(form, "confirmPassword", "Ulangi kata sandi baru", "password");
      }
    }
    const submit = button(kind === "revokeSession" ? "Konfirmasi akhiri sesi" : "Simpan", "save");
    submit.type = "submit";
    submit.classList.add("queue-button--primary");
    const actions = node("div", "", "support-actions");
    actions.append(submit, button("Batal", "cancel"));
    form.append(actions);
    editing.initial = JSON.stringify(Object.fromEntries(new FormData(form)));
    section.append(form);
    body.replaceChildren(section);
    tabs.inert = true;
    form.querySelector("input").focus();
  }

  async function read(manual = false)
  {
    if (busy || (!manual && (editing || Date.now() - lastRead < 5000)))
    {
      return;
    }
    busy = true;
    body.setAttribute("aria-busy", "true");
    try
    {
      await client.loadConfiguration({ force: true });
      snapshot = (await client.request("/staff/me")).account;
      lastRead = Date.now();
      if (editing)
      {
        const form = document.getElementById("staff-profile-form");
        const savedProfile = editing.kind === "profile" && snapshot.name === form.elements.name.value.trim()
          && snapshot.phone === window.RylvaFormGuidance.normalizePhone(form.elements.phone.value);
        const endedSession = editing.kind === "revokeSession" && !snapshot.sessions.some((item) => item.id === editing.id);
        if (savedProfile || endedSession)
        {
          editing = null;
          needsRecheck = false;
          render();
          notify(savedProfile ? "Profil terbaru sudah sesuai dengan isian Anda." : "Sesi tersebut sudah tidak aktif.");
        }
        else
        {
          needsRecheck = true;
          document.getElementById("staff-profile-rebase")?.remove();
          const review = node("div", "", "support-banner");
          review.id = "staff-profile-rebase";
          review.append(node("p", editing.kind === "profile"
            ? `Profil terbaru: ${snapshot.name} · ${snapshot.phone || "Nomor HP belum diisi"}. Tinjau isian Anda sebelum menyimpan.`
            : "Periksa aktivitas akun dan isi ulang konfirmasi keamanan sebelum mencoba lagi."), button("Gunakan versi terbaru", "rebase"));
          form.before(review);
        }
      }
      else
      {
        render();
      }
    }
    catch (error)
    {
      notify(error.message, true);
      if ([401, 403].includes(error.status))
      {
        session.check();
      }
      if (!snapshot)
      {
        const section = panel("Informasi akun belum tersedia", "Periksa kembali layanan tanpa mengubah akun.");
        section.append(button("Coba lagi", "reload"));
        body.replaceChildren(section);
      }
    }
    finally
    {
      busy = false;
      body.setAttribute("aria-busy", "false");
    }
  }

  async function save(form)
  {
    if (busy || needsRecheck || !editing)
    {
      return;
    }
    const values = { ...Object.fromEntries(new FormData(form)), expectedVersion: editing.version };
    const action = editing.kind;
    if (action === "revokeSession")
    {
      values.id = editing.id;
    }
    const endpoint = action === "profile" ? "/staff/me" : action === "password" ? "/staff/me/password" : "/staff/me/sessions/revoke";
    busy = true;
    form.inert = true;
    const submit = form.querySelector('[type="submit"]');
    const label = submit.textContent;
    submit.disabled = true;
    submit.textContent = "Menyimpan…";
    try
    {
      const result = await client.request(endpoint, values, { method: action === "profile" ? "PATCH" : "POST" });
      snapshot = result.account;
      editing = null;
      needsRecheck = false;
      render();
      notify(action === "password" ? "Kata sandi diubah. Sesi lain diakhiri dan pemberitahuan keamanan diantrekan."
        : action === "profile" ? "Profil tersimpan." : "Sesi perangkat telah diakhiri.");
      await session.check();
    }
    catch (error)
    {
      needsRecheck = ["ACCOUNT_CONFLICT", "CSRF_EXPIRED", "timeout", "service"].includes(error.code) || error.status === 503;
      notify(error.message + (needsRecheck ? " Periksa data terbaru sebelum mengirim lagi." : ""), true);
      if (needsRecheck && !form.querySelector('[data-profile-action="reload"]'))
      {
        form.append(button("Periksa data terbaru", "reload"));
      }
      if (error.code === "AUTHENTICATION_REQUIRED" || error.code === "ACCESS_DENIED")
      {
        session.check();
      }
    }
    finally
    {
      busy = false;
      form.inert = false;
      form.querySelectorAll('input[type="password"], input[data-secret="true"]').forEach((input) => input.value = "");
      submit.disabled = needsRecheck;
      submit.textContent = label;
    }
  }

  root.addEventListener("submit", (event) =>
  {
    if (event.target.id === "staff-profile-form")
    {
      event.preventDefault();
      save(event.target);
    }
  });
  root.addEventListener("click", (event) =>
  {
    const control = event.target.closest("[data-profile-action]");
    if (!control || control.disabled || busy)
    {
      return;
    }
    const action = control.dataset.profileAction;
    if (action === "tab" && !editing)
    {
      tab = control.dataset.id;
      render();
    }
    else if (action === "edit-profile" || action === "change-password" || action === "revoke-session")
    {
      openEditor(action === "edit-profile" ? "profile" : action === "change-password" ? "password" : "revokeSession", control.dataset.id);
    }
    else if (action === "cancel")
    {
      const form = document.getElementById("staff-profile-form");
      if (JSON.stringify(Object.fromEntries(new FormData(form))) === editing.initial)
      {
        editing = null;
        needsRecheck = false;
        render();
        return;
      }
      if (!body.querySelector("#staff-profile-discard"))
      {
        const warning = node("div", "", "support-banner");
        warning.id = "staff-profile-discard";
        warning.append(node("p", "Buang isian dan kembali?"), button("Lanjut mengedit", "keep"), button("Buang isian", "discard"));
        body.append(warning);
      }
    }
    else if (action === "keep")
    {
      document.getElementById("staff-profile-discard")?.remove();
    }
    else if (action === "discard")
    {
      editing = null;
      needsRecheck = false;
      render();
    }
    else if (action === "reload")
    {
      read(true);
    }
    else if (action === "rebase")
    {
      editing.version = snapshot.version;
      needsRecheck = false;
      document.querySelector('#staff-profile-form [type="submit"]').disabled = false;
      document.getElementById("staff-profile-rebase").remove();
    }
    else if (action === "toggle-password")
    {
      const input = document.getElementById("staff-profile-form").elements.namedItem(control.dataset.id);
      input.dataset.secret = "true";
      input.type = input.type === "password" ? "text" : "password";
      control.textContent = input.type === "text" ? "Sembunyikan kata sandi" : "Tampilkan kata sandi";
      control.setAttribute("aria-pressed", String(input.type === "text"));
    }
  });
  window.addEventListener("beforeunload", (event) =>
  {
    const form = document.getElementById("staff-profile-form");
    if (editing && form && JSON.stringify(Object.fromEntries(new FormData(form))) !== editing.initial)
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  const refresh = () =>
  {
    if (!document.hidden && navigator.onLine && !editing && Date.now() - lastInteraction < 60000
      && !root.contains(document.activeElement))
    {
      read();
    }
  };
  for (const name of ["pointerdown", "keydown"])
  {
    window.addEventListener(name, () => lastInteraction = Date.now(), { passive: true });
  }
  setInterval(refresh, 60000);
  document.addEventListener("visibilitychange", () =>
  {
    if (!document.hidden)
    {
      lastInteraction = Date.now();
      refresh();
    }
  });
  const begin = (account) =>
  {
    if (!account)
    {
      return;
    }
    if (!started)
    {
      started = true;
      read();
    }
    else if (snapshot && !editing && !busy && (snapshot.name !== account.name || snapshot.phone !== account.phone))
    {
      read();
    }
  };
  session.ready.then(begin);
  document.addEventListener("rylva-staff-session-ready", (event) => begin(event.detail));
})();
