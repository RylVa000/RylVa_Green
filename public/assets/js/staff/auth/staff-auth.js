"use strict";

(() =>
{
  const root = document.getElementById("auth-view");
  const helpToggle = document.getElementById("auth-help-toggle");
  const helpPanel = document.getElementById("auth-help");
  const helpClose = document.getElementById("auth-help-close");
  const layout = document.querySelector(".auth-layout");
  const parameters = new URLSearchParams(location.search);
  const isDevelopment = ["localhost", "127.0.0.1", "[::1]"].includes(location.hostname)
    && document.documentElement.dataset.backendEnabled !== "true";
  const superadminPreview = isDevelopment && parameters.get("role") === "superadmin";
  const backend = window.RylvaBackend?.channel("/staff/auth/config") || null;
  let liveSettings = null;
  let liveAccount = null;
  let checkingSession = false;
  let captchaWidget = null;
  let enrollmentSecret = "";
  let enrollmentRole = "";
  let realBackupCodes = [];
  let activationComplete = false;
  let activationToken = new URLSearchParams(location.hash.slice(1)).get("activation") || "";
  if (backend && activationToken)
  {
    history.replaceState(history.state, "", location.pathname + location.search);
  }
  let submitting = false;
  let submissionVersion = 0;
  const usedBackupCodes = new Set();
  const allowedViews =
  [
    "login", "mfa", "recovery", "recovery-sent", "help", "activation",
    "activation-mfa", "activation-done", "expired", "unavailable", "demo-done",
    "reset-password", "reset-done", "backup-code", "blocked", "session-expired", "network-error",
    "credentials-error", "mfa-error", "activation-backup", "backup-used", "mfa-reset-pending", "authenticated",
    "recovery-code", "recovery-request", "recovery-requested", "lost-access-request"
  ];
  const state =
  {
    view: backend && activationToken ? "activation" : parameters.get("view") || "login",
    helpReturn: "login",
    email: ""
  };

  if (!root || !helpToggle || !helpPanel || !helpClose || !layout)
  {
    return;
  }

  let closingTimer = null;
  helpToggle.disabled = false;
  document.querySelector(".auth-preview")?.toggleAttribute("hidden", !isDevelopment);
  if (backend)
  {
    document.querySelector(".auth-demo")?.setAttribute("hidden", "");
  }

  function closeHelp(immediate = false)
  {
    if (helpPanel.hidden)
    {
      return;
    }
    if (helpPanel.contains(document.activeElement))
    {
      helpToggle.focus({ preventScroll: true });
    }
    helpToggle.setAttribute("aria-expanded", "false");
    helpPanel.inert = true;
    helpPanel.classList.add("is-closing");
    window.clearTimeout(closingTimer);
    const finish = () =>
    {
      helpPanel.hidden = true;
      helpPanel.inert = false;
      helpPanel.classList.remove("is-closing");
      layout.classList.remove("is-help-open");
    };
    if (immediate || window.matchMedia("(prefers-reduced-motion: reduce)").matches)
    {
      finish();
    }
    else
    {
      closingTimer = window.setTimeout(finish, 180);
    }
  }

  helpToggle.addEventListener("click", () =>
  {
    if (helpToggle.getAttribute("aria-expanded") === "true")
    {
      closeHelp();
      return;
    }
    window.clearTimeout(closingTimer);
    helpPanel.inert = false;
    helpPanel.classList.remove("is-closing");
    helpPanel.hidden = false;
    layout.classList.add("is-help-open");
    helpToggle.setAttribute("aria-expanded", "true");
    if (window.matchMedia("(max-width: 767px)").matches)
    {
      helpClose.focus({ preventScroll: true });
    }
  });

  helpClose.addEventListener("click", () => closeHelp());

  document.addEventListener("keydown", (event) =>
  {
    if (event.key === "Escape" && helpToggle.getAttribute("aria-expanded") === "true")
    {
      closeHelp();
      helpToggle.focus({ preventScroll: true });
    }
  });

  function node(tagName, className, content)
  {
    const element = document.createElement(tagName);
    if (className)
    {
      element.className = className;
    }
    if (content !== undefined)
    {
      element.textContent = content;
    }
    return element;
  }

  function button(label, view, className = "queue-text-button auth-inline-link")
  {
    const element = node("button", className, label);
    element.type = "button";
    element.dataset.view = view;
    return element;
  }

  function icon(name)
  {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    const use = document.createElementNS("http://www.w3.org/2000/svg", "use");
    svg.setAttribute("class", "icon");
    svg.setAttribute("aria-hidden", "true");
    use.setAttribute("href", `#auth-${name}`);
    svg.append(use);
    return svg;
  }

  function heading(title, description, backView)
  {
    if (backView)
    {
      const back = button("Kembali", backView, "queue-text-button auth-back");
      back.prepend(icon("arrow"));
      root.append(back);
    }
    const titleElement = node("h1", "", title);
    titleElement.id = "auth-title";
    titleElement.tabIndex = -1;
    root.append(titleElement, node("p", "", description));
  }

  function field(id, label, type, helper, autocomplete)
  {
    const wrapper = node("div", "auth-field");
    const labelElement = node("label", "", label);
    labelElement.htmlFor = id;
    const input = document.createElement("input");
    input.id = id;
    input.name = id;
    input.type = type;
    input.autocomplete = autocomplete;
    input.required = true;
    input.placeholder = type === "email" ? "nama@contoh.com"
      : id === "code" ? "6 digit kode" : id === "backup-code" ? (backend ? "Kode cadangan 20 karakter" : "DEMO-0001")
        : id === "confirm-password" ? "Ulangi kata sandi" : "Masukkan kata sandi";
    if (id === "email")
    {
      input.value = state.email;
    }
    if (type === "password")
    {
      input.maxLength = 128;
    }
    if (id === "new-password")
    {
      input.dataset.passwordMinimum = "12";
      input.autocomplete = "new-password";
    }
    input.setAttribute("aria-describedby", `${id}-help ${id}-error`);
    if (id === "code")
    {
      input.inputMode = "numeric";
      input.maxLength = 6;
    }
    const help = node("small", "", helper);
    help.id = `${id}-help`;
    const error = node("small", "auth-field-error");
    error.id = `${id}-error`;
    error.setAttribute("aria-live", "polite");
    wrapper.append(labelElement);
    if (type === "password")
    {
      const group = node("div", "auth-password");
      const toggle = button("Tampilkan", "toggle-password", "queue-button");
      toggle.dataset.target = id;
      toggle.setAttribute("aria-label", `Tampilkan ${label.toLowerCase()}`);
      group.append(input, toggle);
      wrapper.append(group);
    }
    else
    {
      wrapper.append(input);
    }
    wrapper.append(help, error);
    return wrapper;
  }

  function form(action, label)
  {
    const element = node("form", "auth-form");
    element.noValidate = true;
    element.dataset.form = action;
    element.autocomplete = "off";
    const submit = node("button", "queue-button queue-button--primary", label);
    submit.type = "submit";
    return { element, submit };
  }

  function steps(current)
  {
    const superadmin = superadminPreview || enrollmentRole === "SUPERADMIN";
    const list = node("ol", "auth-steps" + (superadmin ? " auth-steps-four" : ""));
    list.setAttribute("aria-label", "Tahap aktivasi");
    const labels = superadmin
      ? ["Kata sandi", "MFA", "Kode cadangan", "Selesai"] : ["Kata sandi", "MFA", "Selesai"];
    labels.forEach((label, index) =>
    {
      const item = node("li", "", label);
      if (index === current)
      {
        item.setAttribute("aria-current", "step");
      }
      list.append(item);
    });
    root.append(list);
  }

  function notice(message)
  {
    const element = node("div", "auth-notice");
    element.append(icon("info"), node("p", "", message));
    root.append(element);
  }

  function renderLogin()
  {
    heading("Masuk sebagai staf", "Gunakan akun Admin atau SuperAdmin yang telah diaktifkan.");
    const login = form("login", "Lanjutkan ke verifikasi");
    login.element.append(
      field("email", "Email staf", "email", backend ? "Gunakan email akun staf yang telah diaktifkan." : "Masukkan email akun staf contoh.", backend ? "username" : "off"),
      field("password", "Kata sandi", "password", backend ? "Masukkan kata sandi akun staf Anda." : "Gunakan kata sandi contoh, bukan kata sandi asli.", backend ? "current-password" : "off"),
      button("Lupa kata sandi?", "recovery"),
      login.submit
    );
    root.append(login.element);
  }

  function renderMfa()
  {
    heading("Verifikasi keamanan", "Masukkan kode dari aplikasi autentikator yang terhubung ke akun Anda.", "login");
    const verification = form("mfa", "Verifikasi dan masuk");
    verification.element.append(
      field("code", "Kode autentikator", "text", backend ? "Masukkan 6 digit dari autentikator Anda." : "Masukkan 6 digit. Pada pratinjau, kode tidak diverifikasi.", "one-time-code"),
      verification.submit,
      ...(superadminPreview || liveSettings?.staffPendingRole === "SUPERADMIN"
        ? [button("Gunakan kode cadangan SuperAdmin", "backup-code")] : []),
      ...(backend && liveSettings?.staffPendingRole === "SUPERADMIN"
        ? [button("Ajukan pemulihan ke SuperAdmin lain", "recovery-code")] : []),
      button("Tidak dapat menggunakan autentikator?", "help")
    );
    root.append(verification.element);
  }

  function renderRecovery()
  {
    if (backend)
    {
      heading(
        "Banding pemulihan akses SuperAdmin",
        "Untuk SuperAdmin yang lupa kata sandi atau kehilangan kata sandi sekaligus autentikator. Pengajuan memerlukan kode email dan persetujuan SuperAdmin kedua.",
        "login"
      );
      const recovery = form("lost-access-code", "Kirim kode verifikasi email");
      recovery.element.append(
        field("email", "Email SuperAdmin", "email", "Masukkan email akun SuperAdmin yang kehilangan akses.", "username"),
        recovery.submit
      );
      const info = node("div", "auth-help-content");
      info.append(
        node("h2", "", "Untuk akun Admin"),
        node("p", "", "Akun Admin tidak menggunakan formulir ini. Hubungi SuperAdmin melalui kanal internal untuk reset kata sandi & MFA di menu Akun Staf."),
        node("h2", "", "Jika kedua SuperAdmin kehilangan akses"),
        node("p", "", "Pemilik dapat menjalankan pemulihan darurat melalui CLI server privat (bin/staff-recovery.php) agar tautan aktivasi 24 jam dikirim ke email terdaftar.")
      );
      root.append(recovery.element, info);
      return;
    }
    heading("Lupa kata sandi?", "Masukkan email staf untuk melihat alur permintaan pemulihan.", "login");
    const recovery = form("recovery", "Lanjutkan");
    recovery.element.append(field("email", "Email staf", "email", "Gunakan email contoh.", "off"), recovery.submit);
    root.append(recovery.element);
  }

  function renderLostAccessRequest()
  {
    heading(
      "Ajukan banding ke SuperAdmin lain",
      "Jika email terdaftar sebagai SuperAdmin aktif dan tersedia SuperAdmin cadangan, kode 6 digit (berlaku 5 menit) telah dikirim ke email Anda.",
      "recovery"
    );
    const recovery = form("lost-access-request", "Ajukan banding ke SuperAdmin lain");
    const reason = field(
      "recovery-reason",
      "Alasan pemulihan",
      "text",
      "Jelaskan kendala akses Anda (10–500 karakter). Jangan tuliskan kata sandi atau kunci autentikator.",
      "off"
    );
    reason.querySelector("input").maxLength = 500;
    reason.querySelector("input").placeholder = "Contoh: Lupa kata sandi dan perangkat autentikator hilang";
    recovery.element.append(
      field("code", "Kode konfirmasi email", "text", "Masukkan 6 digit kode dari email (berlaku 5 menit).", "one-time-code"),
      reason,
      recovery.submit,
      button("Kirim ulang kode verifikasi", "recovery")
    );
    root.append(recovery.element);
  }

  function renderSuperAdminRecovery()
  {
    heading("Pemulihan MFA SuperAdmin", "Kata sandi Anda telah diperiksa. Konfirmasikan email sebelum meminta persetujuan SuperAdmin lain.", "mfa");
    const recovery = form("recovery-code", "Kirim kode konfirmasi email");
    recovery.element.append(node("p", "", "Kode berlaku 5 menit. Pengiriman kode belum mereset MFA atau memberikan akses operasional."), recovery.submit);
    root.append(recovery.element);
  }

  function renderSuperAdminRecoveryRequest()
  {
    heading("Ajukan pemulihan akses", "Masukkan kode yang dikirim ke email akun dan jelaskan alasan pemulihan.", "mfa");
    const recovery = form("recovery-request", "Ajukan ke SuperAdmin lain");
    const reason = field("recovery-reason", "Alasan pemulihan", "text", "Gunakan 10–500 karakter. Jangan tuliskan sandi atau kunci autentikator.", "off");
    reason.querySelector("input").maxLength = 500;
    reason.querySelector("input").placeholder = "Jelaskan kendala akses Anda";
    recovery.element.append(field("code", "Kode konfirmasi email", "text", "Kode berlaku 5 menit dan hanya digunakan untuk permintaan ini.", "one-time-code"), reason, recovery.submit);
    root.append(recovery.element);
  }

  function renderHelp()
  {
    heading("Bantuan akses staf", "Pilih bantuan sesuai kendala yang Anda alami.", state.helpReturn);
    const section = node("div", "auth-help-content");
    section.append(
      node("h2", "", "Belum menerima undangan"),
      node("p", "", "Hubungi SuperAdmin untuk memeriksa atau mengirim ulang undangan."),
      node("h2", "", "Tidak dapat menggunakan autentikator"),
      node("p", "", "Admin dapat meminta bantuan SuperAdmin untuk verifikasi identitas dan reset MFA melalui menu Akun Staf."),
      node("h2", "", "Pemulihan SuperAdmin"),
      node("p", "", backend
        ? "Jika masih ingat kata sandi, gunakan kode cadangan 20 karakter atau ajukan pemulihan ke SuperAdmin kedua pada tahap MFA. Jika lupa kata sandi atau kehilangan kata sandi sekaligus autentikator, ajukan banding lewat menu Lupa kata sandi (verifikasi email + persetujuan SuperAdmin kedua), atau gunakan CLI server privat (bin/staff-recovery.php) jika kedua SuperAdmin terkunci."
        : "Gunakan kode cadangan. Jika tidak tersedia, hubungi SuperAdmin lain untuk prosedur pemulihan.")
    );
    if (backend)
    {
      const actions = node("div", "auth-form");
      actions.append(
        button("Ajukan banding hilang sandi / MFA SuperAdmin", "recovery"),
        button("Kembali ke masuk", "login", "queue-button queue-button--primary")
      );
      root.append(section, actions);
      return;
    }
    root.append(section, button("Lupa kata sandi", "recovery"), button("Lihat proses pemulihan MFA", "mfa-reset-pending"));
  }

  function renderActivation()
  {
    heading("Aktivasi akun staf", "Buat kata sandi, lalu daftarkan aplikasi autentikator.", "login");
    steps(0);
    if (!backend)
    {
      notice("Contoh tampilan undangan. Tidak ada tautan atau akun yang diverifikasi dalam pratinjau ini.");
    }
    else if (!activationToken)
    {
      notice("Buka tautan undangan dari email untuk memulai aktivasi.");
      return;
    }
    const activation = form("activation", "Lanjutkan ke MFA");
    activation.element.append(
      field("new-password", "Kata sandi baru", "password", "Gunakan kata sandi contoh.", "off"),
      field("confirm-password", "Konfirmasi kata sandi", "password", "Masukkan kembali kata sandi contoh.", "off"),
      activation.submit
    );
    root.append(activation.element);
  }

  function renderActivationMfa()
  {
    heading("Daftarkan autentikator", "Hubungkan aplikasi autentikator sebelum akun dapat digunakan.", "activation");
    steps(1);
    if (isDevelopment || (backend && enrollmentSecret))
    {
      const setup = node("section", "auth-enrollment");
      setup.setAttribute("aria-label", backend ? "Pendaftaran manual autentikator" : "Pendaftaran manual autentikator contoh");
      setup.append(node("h2", "", "Tambahkan akun di autentikator"),
        node("p", "", backend ? "Tambahkan akun RylVa Green dengan kunci manual dan jenis berbasis waktu (TOTP)."
          : "Pilih tambah akun dengan kunci manual. Gunakan nama RylVa Green — Contoh dan jenis berbasis waktu."));
      const key = node("code", "auth-enrollment-key", backend
        ? enrollmentSecret.match(/.{1,4}/g).join(" ") : "GEZD GNBV GY3T QOJQ GEZD GNBV GY3T QOJQ");
      key.id = "auth-enrollment-key";
      const copy = node("button", "queue-button", backend ? "Salin kunci" : "Salin kunci contoh");
      copy.type = "button";
      copy.dataset.authCommand = "copy-key";
      setup.append(key, copy, node("p", "", backend ? "Jangan bagikan kunci autentikator Anda."
        : "Untuk melanjutkan prototipe, gunakan kode contoh 123456."));
      root.append(setup);
    }
    else
    {
      notice("Pendaftaran autentikator belum tersedia. Hubungi SuperAdmin untuk melanjutkan aktivasi.");
      return;
    }
    const activation = form("activation-mfa", backend ? "Aktifkan Akun" : superadminPreview ? "Lanjutkan ke kode cadangan" : "Selesaikan pratinjau");
    activation.element.append(
      field("code", "Kode autentikator", "text", backend ? "Masukkan kode dari autentikator yang baru ditambahkan."
        : "Masukkan 6 digit contoh untuk melihat langkah berikutnya.", "one-time-code"),
      activation.submit,
      button("Butuh bantuan?", "help")
    );
    root.append(activation.element);
  }

  function renderActivationBackup()
  {
    heading("Simpan kode cadangan", "Simpan secara privat agar akses dapat dipulihkan saat autentikator tidak tersedia.", "activation-mfa");
    steps(2);
    if (!(isDevelopment && superadminPreview) && !(backend && realBackupCodes.length))
    {
      notice("Kode cadangan tersedia melalui prosedur pemulihan SuperAdmin. Tidak ada kode akun yang ditampilkan di sini.");
      root.append(button("Lihat bantuan akses", "help"));
      return;
    }
    root.append(node("p", "auth-helper", backend
      ? "Simpan kode ini di tempat aman. Kode hanya ditampilkan sekali dan masing-masing hanya dapat dipakai satu kali."
      : "Kode contoh berikut tidak berlaku untuk akun nyata."));
    const codes = node("ul", "auth-backup-list");
    for (const code of backend ? realBackupCodes : ["DEMO-0001", "DEMO-0002", "DEMO-0003", "DEMO-0004"])
    {
      const item = node("li");
      item.append(node("code", "", code));
      codes.append(item);
    }
    const download = node("button", "queue-button", backend ? "Unduh kode cadangan" : "Unduh kode contoh");
    download.type = "button";
    download.dataset.authCommand = "download-codes";
    const backup = form("activation-backup", backend ? "Kembali ke Masuk" : "Selesaikan pratinjau");
    const label = node("label", "auth-backup-confirm");
    const saved = node("input");
    saved.type = "checkbox";
    saved.id = "backup-saved";
    saved.required = true;
    backup.submit.disabled = true;
    saved.addEventListener("change", () => backup.submit.disabled = !saved.checked);
    label.append(saved, document.createTextNode(backend ? "Saya sudah menyimpan kode cadangan ini." : "Saya sudah menyimpan kode contoh ini."));
    backup.element.append(label, backup.submit);
    root.append(codes, download, backup.element);
  }

  function renderResetPassword()
  {
    heading("Buat kata sandi baru", "Gunakan tautan pemulihan yang masih berlaku.", "login");
    notice("Tampilan contoh. Tautan dan perubahan kata sandi belum terhubung ke layanan.");
    const reset = form("reset-password", "Simpan kata sandi");
    reset.element.append(
      field("new-password", "Kata sandi baru", "password", "Gunakan kata sandi contoh.", "off"),
      field("confirm-password", "Konfirmasi kata sandi", "password", "Masukkan kembali kata sandi contoh.", "off"),
      reset.submit
    );
    root.append(reset.element);
  }

  function renderBackupCode()
  {
    heading("Gunakan kode cadangan", "Kode cadangan digunakan untuk pemulihan akses SuperAdmin.", "mfa");
    if (!(isDevelopment && superadminPreview) && !(backend && liveSettings?.staffPendingRole === "SUPERADMIN"))
    {
      notice("Kode cadangan digunakan melalui prosedur SuperAdmin. Admin dapat meminta bantuan SuperAdmin untuk reset MFA.");
      root.append(button("Lihat bantuan akses", "help"));
      return;
    }
    const backup = form("backup-code", "Lanjutkan");
    backup.element.append(
      field("backup-code", "Kode cadangan", "text", backend ? "Masukkan satu kode cadangan yang belum digunakan." : "Gunakan kode contoh, bukan kode cadangan asli.", "off"),
      backup.submit,
      button("Tidak memiliki kode cadangan?", "help")
    );
    root.append(backup.element);
  }

  function renderMessage(title, description, message, actionLabel, action)
  {
    heading(title, description, "login");
    notice(message);
    root.append(button(actionLabel, action, "queue-button queue-button--primary"));
  }

  function render()
  {
    if (!allowedViews.includes(state.view) || (state.view === "authenticated" && !backend))
    {
      state.view = "login";
    }
    root.replaceChildren();
    const views =
    {
      login: renderLogin,
      mfa: renderMfa,
      recovery: renderRecovery,
      "recovery-code": renderSuperAdminRecovery,
      "recovery-request": renderSuperAdminRecoveryRequest,
      "lost-access-request": renderLostAccessRequest,
      "recovery-requested": () => renderMessage("Permintaan pemulihan tercatat", "Persetujuan SuperAdmin lain diperlukan.",
        "Hubungi pemegang akun SuperAdmin cadangan secara langsung untuk memverifikasi identitas Anda dan menyetujui permintaan pada menu Akun Staf atau Persetujuan Sensitif. Setelah disetujui, tautan aktivasi ulang 24 jam dikirim ke email terdaftar Anda.", "Kembali ke masuk", "login"),
      help: renderHelp,
      activation: renderActivation,
      "activation-mfa": renderActivationMfa,
      "activation-backup": renderActivationBackup,
      "reset-password": renderResetPassword,
      "backup-code": renderBackupCode,
      "backup-used": () => renderMessage("Kode cadangan tidak dapat digunakan", "Kode mungkin sudah digunakan atau tidak sesuai.",
        "Gunakan kode cadangan lainnya atau hubungi SuperAdmin lain untuk prosedur pemulihan.", "Gunakan kode lain", "backup-code"),
      "mfa-reset-pending": () => renderMessage("Menunggu pemulihan akses", "Reset MFA memerlukan pemeriksaan identitas.",
        superadminPreview ? "SuperAdmin lain dan penyetuju kedua yang berbeda perlu meninjau permintaan. Ini adalah pratinjau; belum ada reset dilakukan."
          : "Hubungi SuperAdmin untuk verifikasi identitas dan reset MFA. Ini adalah pratinjau; belum ada reset dilakukan.",
        "Kembali ke bantuan", "help"),
      "credentials-error": () => renderMessage(
        "Belum bisa masuk", "Email atau kata sandi tidak sesuai.",
        "Periksa kembali data yang dimasukkan dan coba lagi. Ini adalah contoh pesan kesalahan.",
        "Coba kembali", "login"
      ),
      "mfa-error": () => renderMessage(
        "Kode belum sesuai", "Kode autentikator tidak dapat digunakan.",
        "Periksa waktu perangkat dan coba kode terbaru. Ini adalah contoh pesan kesalahan.",
        "Coba kembali", "mfa"
      ),
      blocked: () => renderMessage(
        "Percobaan sementara ditunda", "Terlalu banyak percobaan masuk dilakukan.",
        "Coba kembali setelah waktu tunggu dari layanan berakhir, atau hubungi SuperAdmin.",
        "Kembali ke login", "login"
      ),
      "session-expired": () => renderMessage(
        "Sesi verifikasi berakhir", "Mulai kembali proses masuk untuk melanjutkan.",
        "Langkah verifikasi sebelumnya tidak lagi dapat dilanjutkan.", "Kembali ke login", "login"
      ),
      "network-error": () => renderMessage(
        "Belum dapat terhubung", "Permintaan belum dapat diproses saat ini.",
        "Periksa koneksi dan coba kembali. Hubungi SuperAdmin jika kendala berlanjut.",
        "Kembali ke login", "login"
      ),
      expired: () => renderMessage(
        "Undangan kedaluwarsa", "Tautan aktivasi tidak lagi dapat digunakan.",
        "Hubungi SuperAdmin untuk meminta undangan baru.", "Kembali ke login", "login"
      ),
      unavailable: () => renderMessage(
        "Undangan tidak tersedia", "Tautan mungkin tidak valid atau sudah digunakan.",
        "Hubungi SuperAdmin jika Anda memerlukan bantuan aktivasi.", "Kembali ke login", "login"
      ),
      "recovery-sent": () => renderMessage(
        "Permintaan pemulihan", "Jika akun memenuhi syarat, petunjuk pemulihan akan dikirim melalui kanal yang tersedia.",
        "Ini hanya pratinjau. Tidak ada email yang dikirim.", "Kembali ke login", "login"
      ),
      "activation-done": () => renderMessage(
        backend && activationComplete ? "Akun staf berhasil diaktifkan" : "Akhir pratinjau aktivasi",
        backend && activationComplete ? "Kata sandi dan autentikator Anda sudah terdaftar." : "Alur contoh telah selesai ditampilkan.",
        backend && activationComplete ? "Masuk menggunakan kata sandi dan kode autentikator Anda."
          : "Akun belum diaktifkan dan MFA belum didaftarkan. Integrasi server diperlukan.", "Kembali ke login", "login"
      ),
      "demo-done": () => renderMessage(
        "Akhir pratinjau login", "Alur contoh telah selesai ditampilkan.",
        "Anda belum masuk. Pemeriksaan kredensial dan MFA memerlukan layanan server.", "Kembali ke login", "login"
      ),
      "reset-done": () => renderMessage(
        "Akhir pratinjau pemulihan", "Alur contoh telah selesai ditampilkan.",
        "Kata sandi belum diubah. Integrasi server diperlukan.", "Kembali ke login", "login"
      )
    };
    if (state.view === "authenticated")
    {
      heading("Akses staf terverifikasi", liveAccount
        ? `${liveAccount.name} · ${liveAccount.role === "SUPERADMIN" ? "SuperAdmin" : "Admin"}`
        : "Memeriksa sesi akun staf Anda.");
      if (liveAccount)
      {
        root.append(node("p", "", "Sesi akun Anda aktif dan telah melewati verifikasi MFA."));
        const dashboard = node("a", "queue-button queue-button--primary", "Buka dashboard");
        dashboard.id = "staff-dashboard";
        dashboard.href = "/pages/staff/admin-dashboard.html";
        root.append(dashboard);
        const logout = node("button", "queue-button", "Keluar dari akun staf");
        logout.type = "button";
        logout.id = "staff-logout";
        logout.addEventListener("click", async () =>
        {
          logout.disabled = true;
          try
          {
            await backend.request("/staff/auth/logout", {});
            backend.recover();
            liveAccount = null;
            state.email = "";
            navigate("login");
          }
          catch (error)
          {
            liveFeedback(error.message);
            logout.disabled = false;
          }
        });
        root.append(logout);
      }
      else
      {
        const retry = node("button", "queue-button", "Periksa kembali sesi");
        retry.id = "staff-session-check";
        retry.type = "button";
        retry.disabled = checkingSession;
        retry.addEventListener("click", enterStaffDashboard);
        root.append(retry);
      }
    }
    else
    {
      views[state.view]();
    }
    if (state.view === "demo-done" && isDevelopment)
    {
      const link = node("a", "queue-button", "Lihat dashboard contoh");
      link.href = "/pages/staff/admin-dashboard.html" + (superadminPreview ? "?role=superadmin" : "");
      root.append(link);
    }
    document.title = `${root.querySelector("h1").textContent} | RylVa Green`;
    prepareLiveCaptcha();
  }

  function navigate(view)
  {
    if (realBackupCodes.length && view !== "activation-backup")
    {
      if (!window.confirm("Kode cadangan hanya ditampilkan sekali. Sudah menyimpan kode sebelum meninggalkan halaman ini?"))
      {
        return;
      }
      realBackupCodes = [];
    }
    captchaWidget?.remove();
    captchaWidget = null;
    submissionVersion++;
    submitting = false;
    closeHelp(true);
    if (view === "help" && state.view !== "help")
    {
      state.helpReturn = state.view;
    }
    state.view = view;
    const url = new URL(location.href);
    url.searchParams.set("view", view);
    history.pushState({ view }, "", url);
    render();
    root.querySelector("h1").focus({ preventScroll: true });
    window.scrollTo(0, 0);
  }

  function validate(input)
  {
    if (input.type === "checkbox")
    {
      return input.checked;
    }
    if (!root.contains(input))
    {
      return true;
    }
    let error = "";
    if (!input.value)
    {
      error = "Kolom ini wajib diisi.";
    }
    else if (input.type === "email" && !input.validity.valid)
    {
      error = "Masukkan alamat email dengan format yang benar.";
    }
    else if (input.id === "code" && !/^\d{6}$/.test(input.value))
    {
      error = "Masukkan 6 digit angka.";
    }
    else if (input.id === "new-password" && input.value.length < 12)
    {
      error = "Gunakan sedikitnya 12 karakter.";
    }
    else if (input.id === "confirm-password" && input.value !== document.getElementById("new-password").value)
    {
      error = "Konfirmasi belum sesuai dengan kata sandi baru.";
    }
    input.setAttribute("aria-invalid", String(Boolean(error)));
    document.getElementById(`${input.id}-error`).textContent = error;
    return !error;
  }

  document.addEventListener("click", (event) =>
  {
    const command = event.target.closest("[data-auth-command]");
    if (command && (isDevelopment || backend))
    {
      if (command.dataset.authCommand === "copy-key")
      {
        const key = document.getElementById("auth-enrollment-key").textContent.replace(/\s/g, "");
        if (navigator.clipboard)
        {
          navigator.clipboard.writeText(key).then(() => command.textContent = backend ? "Kunci disalin" : "Kunci contoh disalin")
            .catch(() => command.textContent = "Pilih dan salin kunci di atas");
        }
        else
        {
          command.textContent = "Pilih dan salin kunci di atas";
        }
      }
      else if (command.dataset.authCommand === "download-codes")
      {
        const content = backend ? "Kode cadangan SuperAdmin RylVa Green\nSimpan secara privat. Setiap kode hanya dapat dipakai sekali.\n\n" + realBackupCodes.join("\n")
          : "CONTOH — BUKAN KODE AKUN NYATA\nDEMO-0001\nDEMO-0002\nDEMO-0003\nDEMO-0004\n";
        const url = URL.createObjectURL(new Blob([content], { type: "text/plain" }));
        const link = node("a");
        link.href = url;
        link.download = backend ? "rylva-kode-cadangan.txt" : "rylva-kode-cadangan-contoh.txt";
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      }
      return;
    }
    const control = event.target.closest("[data-view]");
    if (!control)
    {
      return;
    }
    if (control.dataset.view === "toggle-password")
    {
      const input = document.getElementById(control.dataset.target);
      const show = input.type === "password";
      input.type = show ? "text" : "password";
      control.textContent = show ? "Sembunyikan" : "Tampilkan";
      const label = document.querySelector(`label[for="${input.id}"]`).textContent.toLowerCase();
      control.setAttribute("aria-label", `${show ? "Sembunyikan" : "Tampilkan"} ${label}`);
      return;
    }
    navigate(control.dataset.view);
  });

  root.addEventListener("focusout", (event) =>
  {
    if (event.target.matches("input"))
    {
      event.target.dataset.touched = "true";
      validate(event.target);
    }
  });

  root.addEventListener("input", (event) =>
  {
    if (event.target.id === "email")
    {
      state.email = event.target.value;
    }
    if (event.target.matches('input[data-touched="true"]'))
    {
      validate(event.target);
    }
  });

  function liveFeedback(message)
  {
    let feedback = document.getElementById("staff-auth-feedback");
    if (!feedback)
    {
      feedback = node("p", "auth-notice");
      feedback.id = "staff-auth-feedback";
      feedback.setAttribute("role", "alert");
      root.querySelector("form")?.prepend(feedback);
      if (!feedback.isConnected)
      {
        root.append(feedback);
      }
    }
    feedback.textContent = message;
  }

  function mountLiveCaptcha(form, action)
  {
    captchaWidget?.remove();
    document.getElementById("staff-captcha")?.remove();
    const area = node("div", "auth-field");
    area.id = "staff-captcha";
    const status = node("p");
    status.setAttribute("role", "status");
    const target = node("div");
    const retry = node("button", "queue-text-button", "Muat ulang pemeriksaan");
    retry.type = "button";
    retry.addEventListener("click", () => mountLiveCaptcha(form, action));
    area.append(node("p", "", "Pemeriksaan keamanan"), target, status, retry);
    const code = form.querySelector("#code, #backup-code");
    const submit = form.querySelector('[type="submit"]');
    if (code)
    {
      code.closest(".auth-field").before(area);
    }
    else
    {
      submit.before(area);
    }
    if (!window.RylvaTurnstile)
    {
      submit.disabled = true;
      status.textContent = "Pemeriksaan keamanan belum tersedia. Muat ulang halaman.";
      return;
    }
    captchaWidget = window.RylvaTurnstile.mount(target, liveSettings?.captcha, action,
      (result) =>
      {
        if (!form.isConnected)
        {
          return;
        }
        status.textContent = result.message;
        submit.disabled = submitting || !result.verified;
        if (code)
        {
          code.disabled = submitting || !result.verified;
          if (code.id === "code" && !result.verified && !submitting)
          {
            code.value = "";
          }
          const hint = document.getElementById(`${code.id}-help`);
          if (hint)
          {
            hint.textContent = !result.verified
              ? "Selesaikan pemeriksaan keamanan dahulu, lalu masukkan kode Anda."
              : code.id === "code" ? "Masukkan kode terbaru dari aplikasi autentikator Anda."
                : "Masukkan satu kode cadangan yang belum digunakan.";
          }
        }
      });
  }

  function prepareLiveCaptcha()
  {
    if (!backend)
    {
      return;
    }
    const form = root.querySelector('[data-form="login"], [data-form="mfa"], [data-form="backup-code"], [data-form="lost-access-code"]');
    if (!form)
    {
      return;
    }
    form.querySelector('[type="submit"]').disabled = true;
    const code = form.querySelector("#code, #backup-code");
    if (code)
    {
      code.disabled = true;
    }
    if (liveSettings)
    {
      const captchaAction = form.dataset.form === "login"
        ? "staff-login"
        : form.dataset.form === "lost-access-code"
          ? "staff-recovery"
          : "staff-mfa";
      mountLiveCaptcha(form, captchaAction);
    }
  }

  async function enterStaffDashboard()
  {
    if (checkingSession)
    {
      return;
    }
    checkingSession = true;
    if (state.view !== "authenticated")
    {
      navigate("authenticated");
    }
    else
    {
      render();
    }
    try
    {
      const result = await backend.request("/staff/auth/session");
      if (!["ADMIN", "SUPERADMIN"].includes(result.account?.role))
      {
        throw new Error("Sesi staf belum dapat dipastikan. Mulai kembali proses masuk.");
      }
      liveAccount = result.account;
      render();
      location.replace("/pages/staff/admin-dashboard.html");
    }
    catch (error)
    {
      if ([401, 403].includes(error.status))
      {
        liveAccount = null;
        navigate("login");
      }
      liveFeedback(error.message);
    }
    finally
    {
      checkingSession = false;
      const retry = document.getElementById("staff-session-check");
      if (retry)
      {
        retry.disabled = false;
      }
    }
  }

  async function submitLive(form)
  {
    const action = form.dataset.form;
    if (action === "activation-backup" && document.getElementById("backup-saved")?.checked)
    {
      realBackupCodes = [];
      navigate("activation-done");
      return;
    }
    if (!["login", "mfa", "backup-code", "activation", "activation-mfa", "recovery-code", "recovery-request", "lost-access-code", "lost-access-request"].includes(action))
    {
      liveFeedback("Alur ini belum tersedia. Hubungi SuperAdmin untuk bantuan akses.");
      return;
    }
    const requiresCaptcha = ["login", "mfa", "backup-code", "lost-access-code"].includes(action);
    if (requiresCaptcha && !captchaWidget?.getToken())
    {
      liveFeedback("Selesaikan pemeriksaan keamanan terlebih dahulu, lalu masukkan kode terbaru bila diminta.");
      return;
    }
    const inputs = [...form.querySelectorAll("input")];
    const invalid = inputs.filter((input) => !validate(input));
    if (invalid.length)
    {
      invalid[0].focus();
      return;
    }
    submitting = true;
    const version = ++submissionVersion;
    const submit = form.querySelector('[type="submit"]');
    const label = submit.textContent;
    submit.disabled = true;
    submit.textContent = "Memeriksa…";
    inputs.forEach((input) => input.readOnly = true);
    try
    {
      liveSettings = await backend.loadConfiguration({ force: true });
      const values = action === "recovery-code" ? {}
        : action === "lost-access-code" ? { email: document.getElementById("email").value }
        : (action === "recovery-request" || action === "lost-access-request") ? { code: document.getElementById("code").value,
          reason: document.getElementById("recovery-reason").value }
        : action === "activation"
        ? { token: activationToken, password: document.getElementById("new-password").value,
          confirmPassword: document.getElementById("confirm-password").value }
        : action === "login"
        ? { email: document.getElementById("email").value, password: document.getElementById("password").value }
        : { code: document.getElementById(action === "backup-code" ? "backup-code" : "code").value,
          method: action === "backup-code" ? "backup" : "totp" };
      values.captchaToken = captchaWidget?.getToken() || "";
      const endpoint = action === "activation" ? "enrollment-begin" : action === "activation-mfa"
        ? "enrollment-complete" : ["login", "recovery-code", "recovery-request", "lost-access-code", "lost-access-request"].includes(action) ? action : "mfa";
      const result = await backend.request("/staff/auth/" + endpoint, values);
      if (version !== submissionVersion)
      {
        return;
      }
      backend.recover();
      if (result.outcome === "authenticated")
      {
        await enterStaffDashboard();
        return;
      }
      liveSettings = await backend.loadConfiguration();
      if (result.outcome === "recoveryCodeQueued")
      {
        navigate("recovery-request");
      }
      else if (result.outcome === "lostAccessCodeSent")
      {
        navigate("lost-access-request");
      }
      else if (result.outcome === "mfaRecoveryRequested")
      {
        navigate("recovery-requested");
      }
      else if (result.outcome === "enrollmentRequired")
      {
        enrollmentSecret = result.secret;
        enrollmentRole = result.role;
        navigate("activation-mfa");
      }
      else if (result.outcome === "activated")
      {
        enrollmentSecret = "";
        activationToken = "";
        activationComplete = true;
        realBackupCodes = result.backupCodes;
        navigate(realBackupCodes.length ? "activation-backup" : "activation-done");
      }
      else if (result.outcome === "mfaRequired")
      {
        navigate("mfa");
      }
      else
      {
        throw new Error("Konfirmasi belum diterima. Periksa kembali sesi Anda.");
      }
    }
    catch (error)
    {
      if (version !== submissionVersion)
      {
        return;
      }
      liveFeedback(error.message);
      if (["login", "mfa", "backup-code", "lost-access-code"].includes(action)
        && !captchaWidget
        && ["INVALID_CREDENTIALS", "MFA_INVALID", "CAPTCHA_REQUIRED"].includes(error.code))
      {
        const retryAction = action === "login"
          ? "staff-login"
          : action === "lost-access-code"
            ? "staff-recovery"
            : "staff-mfa";
        mountLiveCaptcha(form, retryAction);
      }
      captchaWidget?.reset();
      const code = form.querySelector("#code, #backup-code");
      if (code?.id === "code")
      {
        code.value = "";
      }
      code?.focus();
      code?.select();
    }
    finally
    {
      if (version === submissionVersion)
      {
        submitting = false;
        submit.disabled = requiresCaptcha && !captchaWidget?.getToken();
        submit.textContent = label;
        inputs.forEach((input) => input.readOnly = false);
      }
    }
  }

  root.addEventListener("submit", async (event) =>
  {
    event.preventDefault();
    if (submitting)
    {
      return;
    }
    if (backend)
    {
      await submitLive(event.target);
      return;
    }
    if (!isDevelopment)
    {
      notice("Layanan akses staf belum terhubung pada tampilan ini. Tidak ada akun atau MFA yang diubah.");
      return;
    }
    if (event.target.dataset.form === "activation-backup")
    {
      if (document.getElementById("backup-saved")?.checked)
      {
        navigate("activation-done");
      }
      return;
    }
    const inputs = Array.from(event.target.querySelectorAll("input"));
    const invalid = inputs.filter((input) => !validate(input));
    if (invalid.length)
    {
      invalid[0].focus();
      return;
    }
    let backupCode = null;
    if (event.target.dataset.form === "backup-code")
    {
      const input = document.getElementById("backup-code");
      const code = input.value.trim().toUpperCase();
      if (usedBackupCodes.has(code))
      {
        navigate("backup-used");
        return;
      }
      if (!/^DEMO-000[1-4]$/.test(code))
      {
        document.getElementById("backup-code-error").textContent = "Gunakan salah satu kode contoh DEMO-0001 sampai DEMO-0004.";
        input.setAttribute("aria-invalid", "true");
        input.focus();
        input.select();
        return;
      }
      backupCode = code;
    }
    const code = event.target.querySelector("#code");
    if (code && code.value !== "123456")
    {
      document.getElementById("code-error").textContent = "Gunakan kode contoh 123456 untuk melanjutkan pratinjau.";
      code.setAttribute("aria-invalid", "true");
      code.focus();
      code.select();
      return;
    }
    submitting = true;
    const version = ++submissionVersion;
    const submitButton = event.target.querySelector('[type="submit"]');
    submitButton.disabled = true;
    submitButton.textContent = "Memeriksa…";
    await new Promise((resolve) => setTimeout(resolve, 200));
    if (version !== submissionVersion)
    {
      return;
    }
    if (backupCode)
    {
      usedBackupCodes.add(backupCode);
    }
    submitting = false;
    const next =
    {
      login: "mfa",
      mfa: "demo-done",
      recovery: "recovery-sent",
      activation: "activation-mfa",
      "activation-mfa": superadminPreview ? "activation-backup" : "activation-done",
      "reset-password": "reset-done",
      "backup-code": "demo-done"
    };
    navigate(next[event.target.dataset.form]);
  });

  function consumeActivationFragment()
  {
    const incoming = new URLSearchParams(location.hash.slice(1)).get("activation");
    if (!backend || !incoming)
    {
      return false;
    }
    activationToken = incoming;
    enrollmentSecret = "";
    enrollmentRole = "";
    history.replaceState(history.state, "", location.pathname + location.search);
    navigate("activation");
    return true;
  }

  window.addEventListener("hashchange", consumeActivationFragment);
  window.addEventListener("popstate", () =>
  {
    if (consumeActivationFragment())
    {
      return;
    }
    submissionVersion++;
    submitting = false;
    state.view = new URLSearchParams(location.search).get("view") || "login";
    render();
  });

  window.addEventListener("beforeunload", (event) =>
  {
    if (realBackupCodes.length)
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });

  render();
  if (backend)
  {
    backend.loadConfiguration().then(async (configuration) =>
    {
      liveSettings = configuration;
      if (state.view === "mfa" || state.view === "backup-code")
      {
        navigate(configuration.staffMfaPending ? state.view : "login");
      }
      else if (state.view === "authenticated")
      {
        await enterStaffDashboard();
      }
      else
      {
        prepareLiveCaptcha();
      }
    }).catch((error) =>
    {
      if (state.view === "authenticated")
      {
        navigate("login");
      }
      liveFeedback(error.message);
    });
  }
})();
