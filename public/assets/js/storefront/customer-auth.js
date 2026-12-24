"use strict";

(() =>
{
  if (window.RylvaGoogleAuth?.isActive)
  {
    return;
  }
  const root = document.getElementById("customer-auth-root");
  const notice = document.getElementById("auth-announcement");
  const dialog = document.getElementById("auth-dialog");
  const backendEnabled = document.documentElement.dataset.backendEnabled === "true";
  const unavailableBackend =
  {
    isPreview: false,
    async load()
    {
      throw new Error("Layanan akun belum dapat dimuat. Muat ulang halaman untuk mencoba kembali.");
    },
    recover: () => location.reload()
  };
  const repository = backendEnabled ? (window.RylvaCustomerAuthAdapter || unavailableBackend)
    : window.RylvaCustomerAuthPreview;
  if (backendEnabled)
  {
    document.querySelector(".auth-preview-note")?.setAttribute("hidden", "");
  }
  const query = new URLSearchParams(location.search);
  let view = document.body.dataset.authView;
  const routes = { login: "customer-login.html", register: "customer-register.html", verify: "verify-email.html",
    forgot: "forgot-password.html", reset: "reset-password.html" };
  const titles = { login: "Masuk", register: "Buat Akun", verify: "Verifikasi Email", forgot: "Lupa Kata Sandi", reset: "Buat Kata Sandi Baru" };
  let configuration = null;
  let busy = false;
  let completed = false;
  let bypassLeave = false;
  let retryAt = 0;
  let resendRetryAt = 0;
  let timer = null;
  let dialogTrigger = null;
  let pendingDestination = null;
  let retainedEmail = "";
  let reloadRequired = false;
  let policyReloadRequired = false;
  let navigating = false;
  let captchaWidget = null;
  let lastVerificationCode = "";
  let verificationRetryAvailable = false;
  let activeAction = "";

  function requiresCaptcha()
  {
    return configuration?.isPreview === false && ["login", "register"].includes(view);
  }

  function submissionBlocked()
  {
    return reloadRequired || Date.now() < retryAt
      || (configuration?.isPreview === false && view === "register" && configuration.registrationAvailable === false)
      || (requiresCaptcha() && !captchaWidget?.getToken());
  }

  function mountCaptcha()
  {
    captchaWidget?.remove();
    captchaWidget = null;
    const existing = document.getElementById("auth-captcha-area");
    existing?.remove();
    if (!requiresCaptcha() || (view === "register" && configuration.registrationAvailable === false))
    {
      return;
    }
    const submit = document.getElementById("auth-submit");
    if (!submit)
    {
      return;
    }
    submit.insertAdjacentHTML("beforebegin", `
      <div class="auth-captcha" id="auth-captcha-area" aria-labelledby="auth-captcha-label">
        <p class="auth-helper" id="auth-captcha-label">Pemeriksaan keamanan</p>
        <div id="auth-captcha-widget"></div>
        <p class="auth-helper" id="auth-captcha-state" role="status"></p>
        ${actionButton("captcha-retry", "Muat Ulang Pemeriksaan", true, "hidden")}
      </div>`);
    captchaWidget = window.RylvaTurnstile.mount(document.getElementById("auth-captcha-widget"),
      configuration.captcha, view, (state) =>
      {
        const status = document.getElementById("auth-captcha-state");
        const retry = document.querySelector('[data-auth-action="captcha-retry"]');
        if (status)
        {
          status.textContent = state.errorCode ? `${state.message} Kode Turnstile ${state.errorCode}.` : state.message;
          retry.hidden = !state.failed;
          tick();
        }
      });
  }

  function needsChallenge()
  {
    const challenge = configuration?.challenge;
    return view === "verify" && (!challenge || challenge.purpose !== "verify" || challenge.used);
  }

  function escapeHtml(value)
  {
    return String(value ?? "").replace(/[&<>"']/g, (character) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[character]);
  }

  function safeDestination(candidate)
  {
    const fallback = "/pages/customer/account.html";
    try
    {
      const target = new URL(candidate || fallback, location.origin);
      const paths = ["cart", "checkout", "account", "my-orders", "order-detail", "payment", "bouquet-customizer", "buket-kustom", "wishlist"];
      const allowed = paths.some((name) => target.pathname === "/pages/customer/" + name + ".html" || target.pathname === "/" + name + ".html");
      return target.origin === location.origin && !target.username && !target.password && allowed
        ? target.pathname + target.search : fallback;
    }
    catch
    {
      return fallback;
    }
  }

  const returnTo = safeDestination(query.get("returnTo"));

  function route(nextView)
  {
    const target = new URL(routes[nextView], location.href);
    target.searchParams.set("returnTo", returnTo);
    if (query.get("preview") === "auth")
    {
      target.searchParams.set("preview", "auth");
      target.searchParams.set("state", repository.state || "normal");
    }
    return target.pathname + target.search;
  }

  function actionButton(action, label, secondary = false, extra = "")
  {
    return `<button class="auth-action ${secondary ? "auth-action-secondary" : ""}" type="button"
      data-auth-action="${action}" ${extra}>${label}</button>`;
  }

  function field(name, label, options = {})
  {
    const password = options.type === "password";
    const placeholders =
    {
      name: "Nama lengkap Anda",
      phone: "81234567890",
      email: "Contoh: nama@contoh.com",
      password: view === "login" ? "Masukkan kata sandi Anda" : "8–128 karakter",
      confirmPassword: "Ulangi kata sandi"
    };
    return `
      <div class="auth-field ${options.full ? "auth-field-full" : ""}">
        <label for="auth-${name}">${label}</label>
        <div class="auth-input-wrap">
          <input id="auth-${name}" name="${name}" type="${options.type || "text"}"
            placeholder="${escapeHtml(placeholders[name] || label)}"
            autocomplete="${options.autocomplete || "off"}" ${options.inputmode ? `inputmode="${options.inputmode}"` : ""}
            ${options.maximum ? `maxlength="${options.maximum}"` : ""}
            ${name === "password" && options.autocomplete === "new-password" ? 'data-password-minimum="8"' : ""}
            aria-describedby="auth-${name}-error${options.help ? " auth-" + name + "-help" : ""}"
            aria-invalid="false" ${options.optional ? "" : "required"}>
          ${password ? `<button class="auth-password-toggle" type="button" data-auth-action="password"
            data-input="auth-${name}" aria-label="Tampilkan ${label.toLowerCase()}" aria-pressed="false">
            <svg data-password-icon="hidden" width="24" height="24" viewBox="0 0 24 24"
              fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"
              stroke-linejoin="round" aria-hidden="true" focusable="false">
              <path d="M3 3l18 18M10.6 10.6a2 2 0 0 0 2.8 2.8M9.9 5.2A11 11 0 0 1 12 5c5 0 9 7 9 7a17 17 0 0 1-3.1 3.8M6.1 6.1A18 18 0 0 0 3 10c-.6.8-1 2-1 2s4 7 10 7a10 10 0 0 0 5-1.4"></path>
            </svg>
            <svg data-password-icon="visible" width="24" height="24" viewBox="0 0 24 24"
              fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"
              stroke-linejoin="round" aria-hidden="true" focusable="false" hidden>
              <path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12Z"></path>
              <circle cx="12" cy="12" r="3"></circle>
            </svg>
          </button>` : ""}
        </div>
        ${options.help ? `<p class="auth-helper" id="auth-${name}-help">${options.help}</p>` : ""}
        <p class="auth-field-error" id="auth-${name}-error" hidden></p>
      </div>`;
  }

  function googleButton()
  {
    if (configuration?.isPreview === false && !configuration.googleAvailable)
    {
      return "";
    }
    return `
      <button class="auth-google" type="button" data-auth-action="google">
        <img src="../../assets/images/auth/google-g.png" alt="" width="200" height="204">
        <span>Masuk dengan Google</span>
      </button>
      <div class="auth-divider">
        <span>atau</span>
      </div>`;
  }

  function codeField()
  {
    return `
      <div class="auth-field">
        <label for="auth-code">Kode verifikasi</label>
        <div class="auth-code" id="auth-code-group">
          <input id="auth-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
            maxlength="6" pattern="[0-9]{6}" placeholder="6 digit kode dari email"
            aria-describedby="auth-code-expiry auth-code-error auth-code-status" aria-invalid="false" required>
          <div class="auth-code-slots" aria-hidden="true">${Array.from({ length: 6 }, () => "<span></span>").join("\n")}</div>
        </div>
        <div class="auth-code-feedback" aria-live="polite" aria-atomic="true">
          <p class="auth-helper" id="auth-code-expiry"></p>
          <p class="auth-helper" id="auth-code-status" hidden></p>
          <p class="auth-field-error" id="auth-code-error" hidden></p>
          <button type="button" class="auth-text-action" data-auth-action="verify-retry" id="auth-verify-retry" hidden>Coba Lagi</button>
        </div>
      </div>`;
  }

  function art()
  {
    const artwork = window.RylvaCustomerAuthMotion.artwork(view);
    if (view === "login" || view === "register")
    {
      return `
        ${artwork}
        <a class="auth-brand" href="${escapeHtml(returnTo)}" aria-label="RylVa Green — kembali ke halaman sebelumnya">
          <img src="../../assets/images/storefront/logo-navbar.svg" alt="RylVa Green" width="162" height="36.7138">
        </a>`;
    }
    return artwork;
  }

  function render()
  {
    lastVerificationCode = "";
    verificationRetryAvailable = false;
    captchaWidget?.remove();
    captchaWidget = null;
    let fields = "";
    let introduction = "";
    let before = "";
    let after = "";
    if (view === "login")
    {
      introduction = `
        <h1 id="auth-title" tabindex="-1">Halo!</h1>
        <p class="auth-welcome">Selamat datang kembali :)</p>`;
      before = googleButton();
      fields = field("email", "Alamat Email", { type: "email", autocomplete: "username", maximum: 254 })
        + field("password", "Kata Sandi", { type: "password", autocomplete: "current-password", maximum: 128 });
      after = configuration?.isPreview === false ? `
        <div class="auth-login-options">
          <label class="auth-remember-option" for="auth-remember">
            <input id="auth-remember" name="remember" type="checkbox">
            <span>Ingat saya (14 hari)</span>
          </label>
          <a class="auth-forgot-link" href="${route("forgot")}">Lupa kata sandi?</a>
        </div>` : `<a class="auth-forgot-link" href="${route("forgot")}">Lupa kata sandi?</a>`;
    }
    else if (view === "register")
    {
      introduction = `
        <h1 id="auth-title" tabindex="-1">Halo!</h1>
        <p class="auth-welcome">Senang bertemu dengan Anda :)</p>`;
      before = googleButton();
      fields = field("name", "Nama Lengkap", { autocomplete: "name", maximum: 100 })
        + field("phone", "Nomor HP", { type: "tel", autocomplete: "tel", inputmode: "tel", maximum: 24 })
        + field("email", "Alamat Email", { type: "email", autocomplete: "email", maximum: 254, full: true })
        + field("password", "Kata Sandi", { type: "password", autocomplete: "new-password", maximum: 128 })
        + field("confirmPassword", "Konfirmasi Kata Sandi", { type: "password", autocomplete: "new-password", maximum: 128 });
      after = `
        <div class="auth-consent">
          <input id="auth-consent" name="consent" type="checkbox" aria-describedby="auth-consent-error" required>
          <div>
            <label for="auth-consent">Saya menyetujui</label>
            <button type="button" class="auth-policy-link" data-auth-action="policy" data-policy="Syarat dan Ketentuan">Syarat dan Ketentuan</button>
            <span>dan</span>
            <button type="button" class="auth-policy-link" data-auth-action="policy" data-policy="Kebijakan Privasi">Kebijakan Privasi</button>
          </div>
        </div>
        ${configuration?.isPreview === false && configuration.policyVersion
          ? `<p class="auth-helper" id="auth-policy-version">Versi kebijakan: ${escapeHtml(configuration.policyVersion)}</p>` : ""}
        <p class="auth-field-error" id="auth-consent-error" hidden></p>`;
    }
    else if (view === "verify")
    {
      introduction = needsChallenge()
        ? `<h1 id="auth-title" tabindex="-1">Verifikasi Email</h1>
          <p class="auth-introduction">Masukkan email Anda untuk meminta kode verifikasi.</p>`
        : `<h1 id="auth-title" tabindex="-1">Periksa Email Anda</h1>
        <p class="auth-introduction">Masukkan kode 6 digit dari email
          <strong>${escapeHtml(configuration.challenge?.email || "Anda")}</strong>.</p>`;
      fields = needsChallenge() ? field("email", "Alamat Email", { type: "email", autocomplete: "email", maximum: 254 }) : codeField();
    }
    else if (view === "forgot")
    {
      introduction = `
        <h1 id="auth-title" tabindex="-1">Lupa Kata Sandi?</h1>
        <p class="auth-introduction">Masukkan email akun Anda untuk meminta tautan pemulihan.</p>`;
      fields = field("email", "Alamat Email", { type: "email", autocomplete: "email", maximum: 254 });
    }
    else
    {
      introduction = `
        <h1 id="auth-title" tabindex="-1">Buat Kata Sandi Baru</h1>
        <p class="auth-introduction">Gunakan kata sandi yang berbeda dan tidak mudah ditebak.</p>`;
      fields = field("password", "Kata Sandi Baru", { type: "password", autocomplete: "new-password", maximum: 128 })
        + field("confirmPassword", "Konfirmasi Kata Sandi", { type: "password", autocomplete: "new-password", maximum: 128 });
    }
    root.className = "auth-scene auth-" + view;
    root.innerHTML = `
      ${art()}
      <section class="auth-form-area" aria-labelledby="auth-title">
        ${!["login", "register"].includes(view) ? `<a class="auth-back" href="${route("login")}">Kembali ke Masuk</a>` : ""}
        ${introduction}
        ${before}
        <div class="auth-notice" id="auth-notice" role="status" hidden></div>
        <form id="auth-form" novalidate autocomplete="on">
          <div class="auth-fields ${view === "register" ? "auth-fields-grid" : ""}">
            ${fields}
          </div>
          ${after}
          ${view === "verify" && !needsChallenge() ? "" : `<button class="auth-action auth-submit" type="submit" id="auth-submit">${
            needsChallenge() ? "Kirim Kode Verifikasi"
              : view === "verify" ? "Verifikasi Email"
                : view === "forgot" ? "Kirim Tautan Pemulihan"
                  : view === "reset" ? "Simpan Kata Sandi" : titles[view]
          }</button>`}
        </form>
        ${view === "login" ? `<p class="auth-switch">Belum punya akun? <a href="${route("register")}">Daftar</a></p>
          <a class="auth-verification-link" href="${route("verify")}">Verifikasi email</a>` : view === "register" ? `<p class="auth-switch">Sudah punya akun? <a href="${route("login")}">Masuk</a></p>` : ""}
        ${view === "verify" && !needsChallenge() ? `
          <div class="auth-verification-actions">
            <p class="auth-helper">Belum menerima kode? Periksa folder Spam.</p>
            <button type="button" class="auth-text-action" data-auth-action="resend" id="auth-resend">Kirim Ulang Kode</button>
            <button type="button" class="auth-text-action" data-auth-action="restart">Gunakan Email Lain</button>
          </div>` : ""}
      </section>`;
    root.setAttribute("aria-busy", "false");
    if (configuration.isPreview === false)
    {
      document.querySelector(".auth-preview-note")?.setAttribute("hidden", "");
    }
    mountCaptcha();
    if (configuration.isPreview === false && view === "register" && configuration.registrationAvailable === false)
    {
      showNotice("Registrasi belum tersedia. Silakan coba lagi nanti.", true);
    }
    tick();
    window.RylvaCustomerAuthMotion.mount(root);
    if (view === "verify")
    {
      updateCode();
      tick();
    }
    if (repository.state === "brokenImage")
    {
      root.querySelectorAll(".auth-photo image").forEach((image) =>
      {
        image.setAttribute("href", "../../assets/images/auth/missing-fixture.png");
      });
    }
    if (repository.state === "longContent")
    {
      document.getElementById("auth-name").value = "Pelanggan dengan nama lengkap panjang untuk pemeriksaan keterbacaan formulir";
      document.getElementById("auth-email").value = "pelanggan.dengan.alamat.email.panjang@contoh-pengujian.example.test";
    }
  }

  function showNotice(message, danger = false)
  {
    const element = document.getElementById("auth-notice");
    if (element)
    {
      element.hidden = !message;
      element.dataset.danger = String(danger);
      element.textContent = message;
    }
    notice.textContent = message;
  }

  function showErrors(errors)
  {
    root.querySelectorAll(".auth-field-error").forEach((element) =>
    {
      element.hidden = true;
      element.textContent = "";
    });
    root.querySelectorAll("[aria-invalid]").forEach((element) => element.setAttribute("aria-invalid", "false"));
    Object.entries(errors).forEach(([name, message]) =>
    {
      const element = document.getElementById("auth-" + name + "-error");
      if (element)
      {
        element.hidden = false;
        element.textContent = message;
        document.getElementById("auth-" + name)?.setAttribute("aria-invalid", "true");
      }
    });
    const first = Object.keys(errors)[0];
    if (first)
    {
      document.getElementById("auth-" + first)?.focus();
      notice.textContent = "Periksa isian formulir. " + errors[first];
    }
    return Boolean(first);
  }

  function validate(values)
  {
    const errors = {};
    if ((["login", "register", "forgot"].includes(view) || needsChallenge())
      && (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(values.email || "") || values.email.length > 254))
    {
      errors.email = "Masukkan alamat email yang valid.";
    }
    if (["login", "register", "reset"].includes(view) && !values.password)
    {
      errors.password = "Masukkan kata sandi Anda.";
    }
    if (view === "register")
    {
      Object.assign(errors, window.RylvaAccountValidation.validate("profile", values));
      if (!values.phone?.trim())
      {
        errors.phone = "Masukkan nomor HP Anda.";
      }
      if (!values.consent)
      {
        errors.consent = "Persetujuan diperlukan untuk melanjutkan registrasi.";
      }
    }
    if (["register", "reset"].includes(view))
    {
      const length = Array.from(values.password || "").length;
      if (length < 8 || length > 128)
      {
        errors.password = "Gunakan kata sandi 8–128 karakter.";
      }
      if (!values.confirmPassword || values.password !== values.confirmPassword)
      {
        errors.confirmPassword = "Konfirmasi harus sama dengan kata sandi Anda.";
      }
    }
    if (view === "verify" && !needsChallenge() && !/^[0-9]{6}$/.test(values.code || ""))
    {
      errors.code = "Masukkan 6 digit kode verifikasi.";
    }
    return errors;
  }

  function setBusy(value)
  {
    busy = value;
    root.setAttribute("aria-busy", String(value));
    root.querySelectorAll("button, input").forEach((element) => element.disabled = value);
    const submit = document.getElementById("auth-submit");
    if (submit)
    {
      submit.textContent = value ? "Memproses..." : needsChallenge() ? "Kirim Kode Verifikasi" : view === "verify" ? "Verifikasi Email"
        : view === "forgot" ? "Kirim Tautan Pemulihan" : view === "reset" ? "Simpan Kata Sandi" : titles[view];
      submit.disabled = value || submissionBlocked();
    }
    tick();
    window.RylvaCustomerAuthMotion.sync();
  }

  function result(outcome, isPreview = true)
  {
    const supported = isPreview
      ? ["previewLogin", "previewVerified", "previewReset", "recoveryRequested", "emailNotRegistered"]
      : ["authenticated", "emailVerified", "passwordReset", "recoveryRequested", "emailNotRegistered"];
    if (!supported.includes(outcome))
    {
      throw new Error("Hasil belum dapat dikonfirmasi. Coba kembali tanpa menutup formulir.");
    }
    completed = true;
    const formArea = root.querySelector(".auth-form-area");
    const content = outcome === "previewReset"
      ? ["Pratinjau Kata Sandi Selesai", "Tidak ada kata sandi akun nyata yang diubah.", "Masuk"]
      : outcome === "recoveryRequested"
        ? ["Permintaan Diterima", "Jika email terdaftar dan akunnya aktif, tautan pemulihan akan dikirim. Pada pratinjau ini tidak ada email nyata yang dikirim.", "Kembali ke Masuk"]
        : [outcome === "previewVerified" ? "Pratinjau Verifikasi Selesai" : "Pratinjau Masuk Selesai",
          "Halaman selanjutnya memakai data akun contoh. Tidak ada sesi autentikasi produksi yang dibuat.", "Lanjutkan Pratinjau"];
    if (!isPreview && ["authenticated", "emailVerified"].includes(outcome))
    {
      bypassLeave = true;
      const finish = () => location.assign(window.RylvaQueryRouting?.physicalUrl(returnTo) || returnTo);
      if (window.RylvaCartLiveRepository)
      {
        window.RylvaCartLiveRepository.mergeAfterLogin().then(finish, finish);
      }
      else
      {
        finish();
      }
      return;
    }
    if (!isPreview)
    {
      content[0] = outcome === "passwordReset" ? "Kata Sandi Berhasil Diubah" : "Permintaan Diterima";
      content[1] = outcome === "passwordReset" ? "Masuk kembali menggunakan kata sandi baru Anda."
        : "Jika email terdaftar dan akunnya aktif, tautan pemulihan akan dikirim.";
      content[2] = "Kembali ke Masuk";
    }
    const emailNotRegistered = outcome === "emailNotRegistered";
    if (emailNotRegistered)
    {
      content[0] = "Email Belum Terdaftar";
      content[1] = "Email ini belum terdaftar sebagai akun pelanggan. Periksa kembali alamat email Anda.";
      content[2] = "Kembali ke Formulir";
    }
    const resultAction = emailNotRegistered ? "edit-email"
      : (["previewReset", "passwordReset", "recoveryRequested"].includes(outcome) ? "login" : "continue");
    root.classList.add("auth-has-result");
    formArea.innerHTML = `
      <div class="auth-result">
        ${emailNotRegistered ? "" : `<span class="auth-result-check" aria-hidden="true">
          <svg width="28" height="28" viewBox="0 0 24 24">
            <use href="#auth-check"></use>
          </svg>
        </span>`}
        <h1 id="auth-title" tabindex="-1">${content[0]}</h1>
        <p>${content[1]}</p>
        ${actionButton(resultAction, content[2])}
        ${outcome === "recoveryRequested" ? actionButton("edit-email", "Ubah Email", true) : ""}
      </div>`;
    document.getElementById("auth-title").focus();
  }

  async function submit(action, values = {})
  {
    if (busy || reloadRequired || Date.now() < retryAt || (action === "resend" && Date.now() < resendRetryAt))
    {
      return;
    }
    activeAction = action;
    setBusy(true);
    showNotice("");
    try
    {
      if (action !== "google" && requiresCaptcha())
      {
        values.captchaToken = captchaWidget?.getToken() || "";
        if (!values.captchaToken)
        {
          throw Object.assign(new Error("Selesaikan pemeriksaan keamanan sebelum melanjutkan."), { code: "captcha" });
        }
      }
      const response = await repository.request(action, values);
      if (action === "google" && response.isPreview === false && typeof response.authorizationUrl === "string")
      {
        const authorization = new URL(response.authorizationUrl);
        if (authorization.origin !== "https://accounts.google.com" || authorization.pathname !== "/o/oauth2/v2/auth")
        {
          throw new Error("Tujuan masuk Google tidak valid. Mulai kembali.");
        }
        bypassLeave = true;
        location.assign(authorization.href);
        return;
      }
      if (response.challenge)
      {
        configuration.challenge = response.challenge;
      }
      if (action === "register" || action === "requestVerification")
      {
        completed = false;
        view = "verify";
        document.body.dataset.authView = view;
        document.title = "Verifikasi Email | RylVa Green";
        // Keep a blocked-storage challenge in memory instead of losing it in a navigation.
        if (response.storageAvailable !== false)
        {
          history.replaceState(null, "", route("verify"));
        }
        render();
        document.getElementById("auth-title").focus();
      }
      else if (action === "resend")
      {
        lastVerificationCode = "";
        verificationRetryAvailable = false;
        document.getElementById("auth-code").value = "";
        updateCode();
        showErrors({});
        notice.textContent = repository.isPreview ? "Periksa email untuk kode terbaru."
          : "Permintaan kode baru diterima. Periksa email Anda sesaat lagi.";
      }
      else
      {
        result(response.outcome, response.isPreview);
      }
    }
    catch (error)
    {
      if (action === "forgot" && error.code === "emailNotRegistered")
      {
        result("emailNotRegistered", configuration?.isPreview !== false);
        return;
      }
      if (action === "verify")
      {
        verificationRetryAvailable = !["verifyLocked", "lockedCode", "INVALID_CODE", "invalidCode", "wrongCode", "expiredCode"].includes(error.code);
      }
      if (repository.isPreview)
      {
        configuration.challenge = repository.read();
      }
      const messages =
      {
        credentials: "Email atau kata sandi salah. Periksa kembali atau gunakan pemulihan akun.",
        accountBlocked: "Akun Anda diblokir atau dinonaktifkan sementara. Hubungi RylVa Green untuk informasi lebih lanjut.",
        serviceError: "Layanan belum dapat dihubungi. Coba lagi; isian formulir tetap tersedia.",
        timeout: "Konfirmasi belum diterima. Periksa email Anda sebelum mencoba lagi.",
        maintenance: "Layanan sedang dalam pemeliharaan. Silakan coba kembali nanti.",
        csrfExpired: "Sesi formulir sudah berakhir. Muat ulang halaman sebelum mencoba kembali.",
        rateLimited: "Terlalu banyak percobaan. Tunggu hingga percobaan berikutnya tersedia.",
        captcha: configuration?.isPreview === false ? "Selesaikan pemeriksaan keamanan lalu coba lagi."
          : "Pemeriksaan keamanan diperlukan. Layanan verifikasi belum tersedia pada pratinjau ini.",
        googleCancelled: "Proses masuk dengan Google dibatalkan. Anda dapat menggunakan email dan kata sandi.",
        googleUnavailable: "Masuk dengan Google belum tersedia. Gunakan email dan kata sandi.",
        googleLinkRequired: "Akun lokal perlu diverifikasi sebelum ditautkan ke Google. Masuk dengan kata sandi atau gunakan verifikasi email. Tidak ada penautan otomatis."
      };
      if (error.retryAt)
      {
        if (action === "resend")
        {
          resendRetryAt = error.retryAt;
        }
        else
        {
          retryAt = error.retryAt;
        }
      }
      if (["csrfExpired", "policyChanged"].includes(error.code))
      {
        reloadRequired = true;
        policyReloadRequired = error.code === "policyChanged";
      }
      if (error.code === "verifyLocked" && configuration?.challenge)
      {
        configuration.challenge.errors = 5;
      }
      const codeError = action === "verify" && !reloadRequired;
      let message = messages[error.code] || error.message || "Permintaan belum berhasil. Silakan coba lagi.";
      if (reloadRequired)
      {
        showNotice(message, true);
      }
      else if (codeError)
      {
        message = verificationRetryAvailable ? "Kode belum dapat diperiksa."
          : configuration.challenge?.errors >= 5 ? "Batas percobaan tercapai. Kirim ulang kode."
            : "Kode tidak cocok atau kedaluwarsa. Coba lagi atau kirim ulang.";
        showNotice("");
        showErrors({ code: message });
      }
      else if (error.field)
      {
        showErrors({ [error.field]: message });
      }
      else
      {
        showNotice(message, true);
      }
      if (reloadRequired)
      {
        document.getElementById("auth-notice").insertAdjacentHTML("beforeend", actionButton("reload", "Muat Ulang Formulir", true));
      }
    }
    finally
    {
      captchaWidget?.reset();
      activeAction = "";
      setBusy(false);
      if (action === "verify" && !completed)
      {
        const codeInput = document.getElementById("auth-code");
        codeInput?.focus();
        if (!verificationRetryAvailable)
        {
          codeInput?.select();
        }
      }
      else if (action === "resend")
      {
        document.getElementById("auth-code")?.focus();
      }
    }
  }

  function updateCode()
  {
    const input = document.getElementById("auth-code");
    if (!input)
    {
      return;
    }
    const value = input.value.replace(/[^0-9]/g, "").slice(0, 6);
    if (input.value !== value)
    {
      input.value = value;
    }
    if (value.length < 6)
    {
      lastVerificationCode = "";
      verificationRetryAvailable = false;
    }
    document.querySelectorAll(".auth-code-slots span").forEach((element, index) =>
    {
      element.textContent = value[index] || "";
      element.classList.toggle("is-active", index === Math.min(input.selectionStart ?? value.length, 5));
    });
  }

  function verifyCompletedCode(explicitRetry = false)
  {
    const input = document.getElementById("auth-code");
    const current = configuration?.challenge;
    if (!input || busy || completed || reloadRequired || Date.now() < retryAt
      || !current || current.used || current.errors >= 5 || Date.now() >= current.expiresAt
      || !/^[0-9]{6}$/.test(input.value)
      || (!explicitRetry && input.value === lastVerificationCode))
    {
      return;
    }
    if (!navigator.onLine)
    {
      verificationRetryAvailable = true;
      showErrors({ code: "Koneksi terputus. Sambungkan kembali." });
      tick();
      return;
    }
    lastVerificationCode = input.value;
    verificationRetryAvailable = false;
    showErrors({});
    submit("verify", { code: input.value });
  }

  function positionCodeSelection(event)
  {
    const input = event.target;
    if (input.id !== "auth-code" || input.disabled || input.readOnly)
    {
      return;
    }
    event.preventDefault();
    input.focus({ preventScroll: true });
    const slots = [...root.querySelectorAll(".auth-code-slots span")];
    const selectedSlot = slots.findIndex((slot) => event.clientX <= slot.getBoundingClientRect().right);
    const index = Math.min(selectedSlot < 0 ? 5 : selectedSlot, input.value.length);
    if (input.getAttribute("aria-invalid") === "true" && input.value.length === 6)
    {
      input.select();
    }
    else
    {
      input.setSelectionRange(index, Math.min(index + 1, input.value.length));
    }
    updateCode();
  }

  function tick()
  {
    const submit = document.getElementById("auth-submit");
    if (submit && view !== "verify")
    {
      submit.disabled = busy || submissionBlocked();
      if (!busy && Date.now() < retryAt)
      {
        submit.textContent = "Coba Lagi dalam " + Math.ceil((retryAt - Date.now()) / 1000) + " detik";
      }
    }
    const current = configuration?.challenge;
    const resend = document.getElementById("auth-resend");
    if (!resend)
    {
      return;
    }
    const seconds = current ? Math.max(0, Math.ceil((Math.max(current.resendAt, resendRetryAt) - Date.now()) / 1000)) : 0;
    resend.disabled = busy || completed || reloadRequired || !navigator.onLine || !current || current.purpose !== "verify" || current.used || seconds > 0;
    resend.textContent = busy && activeAction === "resend" ? "Meminta kode baru…"
      : seconds ? "Kirim Ulang Kode (" + seconds + " dtk)" : "Kirim Ulang Kode";
    const expired = current && (Date.now() >= current.expiresAt || current.errors >= 5 || current.used);
    const codeInput = document.getElementById("auth-code");
    if (codeInput)
    {
      codeInput.readOnly = busy || completed || reloadRequired || Boolean(expired) || Date.now() < retryAt;
    }
    const retryVerification = document.getElementById("auth-verify-retry");
    if (retryVerification)
    {
      retryVerification.hidden = !verificationRetryAvailable || Boolean(expired);
      retryVerification.disabled = busy || reloadRequired || Date.now() < retryAt || !navigator.onLine;
    }
    if (submit)
    {
      submit.disabled = busy || reloadRequired || !current || current.purpose !== "verify" || Boolean(expired) || Date.now() < retryAt;
    }
    const codeExpiry = document.getElementById("auth-code-expiry");
    const codeError = document.getElementById("auth-code-error");
    const hasError = Boolean(codeError?.textContent);
    const waiting = Date.now() < retryAt;
    if (codeError)
    {
      codeError.hidden = !hasError || busy || completed || reloadRequired || waiting;
    }
    codeExpiry.textContent = !current ? ""
      : current.errors >= 5 ? "Kode tidak dapat digunakan lagi. Kirim ulang kode."
        : Date.now() >= current.expiresAt ? "Kode kedaluwarsa. Kirim ulang kode."
          : "Kode berlaku 10 menit.";
    const codeStatus = document.getElementById("auth-code-status");
    if (codeStatus)
    {
      const statusText = completed ? "Email terverifikasi. Membuka akun…"
        : busy ? activeAction === "resend" ? "Mengirim ulang kode…" : "Memeriksa kode…"
          : Date.now() < retryAt ? "Coba lagi dalam " + Math.ceil((retryAt - Date.now()) / 1000) + " detik."
            : "";
      if (codeStatus.textContent !== statusText)
      {
        codeStatus.textContent = statusText;
      }
      codeStatus.hidden = !statusText || (hasError && !waiting && !busy && !completed) || reloadRequired;
      codeExpiry.hidden = hasError || !codeStatus.hidden || reloadRequired;
    }
  }

  function dirty()
  {
    return !completed && ["register", "reset"].includes(view)
      && [...root.querySelectorAll("#auth-form input:not([type=checkbox])")].some((input) => input.value);
  }

  function openDialog(title, message, confirm = null)
  {
    dialogTrigger = document.activeElement;
    document.getElementById("auth-dialog-title").textContent = title;
    document.getElementById("auth-dialog-content").innerHTML = `
      <p>${escapeHtml(message)}</p>
      <div class="auth-dialog-actions">
        ${actionButton("close", confirm ? "Tetap Mengisi" : "Kembali", true)}
        ${confirm ? actionButton("leave", "Tinggalkan Formulir") : ""}
      </div>`;
    dialog.showModal();
    document.getElementById("auth-dialog-title").focus();
  }

  async function depart(destination)
  {
    if (navigating)
    {
      return;
    }
    navigating = true;
    bypassLeave = true;
    await window.RylvaCustomerAuthTransition?.leave(destination);
    location.assign(destination);
  }

  function navigate(destination)
  {
    if (dirty())
    {
      pendingDestination = destination;
      openDialog("Tinggalkan Formulir?", "Perubahan yang belum disimpan akan hilang.", true);
      return;
    }
    depart(destination);
  }

  async function load()
  {
    if (busy)
    {
      return;
    }
    setBusy(true);
    try
    {
      configuration = await repository.load(view, { token: query.get("token") });
      render();
      if (query.get("googleResult") === "cancelled")
      {
        showNotice("Proses masuk dengan Google dibatalkan. Anda dapat menggunakan email dan kata sandi.");
      }
      else if (configuration.isPreview === false && ["failed", "expired", "unverified", "blocked"].includes(query.get("googleResult")))
      {
        const googleResult = query.get("googleResult");
        showNotice(
          googleResult === "blocked"
            ? "Akun Anda diblokir atau dinonaktifkan sementara. Hubungi RylVa Green untuk informasi lebih lanjut."
            : googleResult === "unverified"
              ? "Gunakan akun Google dengan email yang sudah terverifikasi."
              : "Masuk dengan Google belum selesai. Silakan mulai kembali atau gunakan email dan kata sandi.",
          googleResult === "blocked"
        );
      }
      clearInterval(timer);
      timer = setInterval(tick, 1000);
    }
    catch (error)
    {
      root.className = "auth-scene auth-recovery";
      root.innerHTML = `<section class="auth-form-area auth-error-page">
        <h1 id="auth-title" tabindex="-1">${error.code === "invalidReset" ? "Tautan Tidak Dapat Digunakan" : "Formulir Belum Tersedia"}</h1>
        <p>${escapeHtml(error.message)}</p>
        ${actionButton(error.code === "invalidReset" ? "forgot" : "retry", error.code === "invalidReset" ? "Minta Tautan Baru" : "Coba Lagi")}
        <a class="auth-back" href="${route("login")}">Kembali ke Masuk</a>
      </section>`;
      root.setAttribute("aria-busy", "false");
    }
    finally
    {
      setBusy(false);
      await window.RylvaCustomerAuthTransition?.arrive();
    }
  }

  async function refreshForm()
  {
    setBusy(true);
    try
    {
      repository.recover?.();
      const previousVersion = configuration?.policyVersion;
      configuration = await repository.load(view, { token: query.get("token") });
      reloadRequired = false;
      mountCaptcha();
      const policyLabel = document.getElementById("auth-policy-version");
      if (policyLabel)
      {
        policyLabel.textContent = "Versi kebijakan: " + configuration.policyVersion;
      }
      if (configuration.isPreview === false && view === "register"
        && (policyReloadRequired || previousVersion !== configuration.policyVersion))
      {
        document.getElementById("auth-consent").checked = false;
        showNotice("Ketentuan terbaru sudah dimuat. Baca kembali dokumen dan berikan persetujuan ulang. Isian Anda tetap tersedia.");
      }
      else
      {
        showNotice("Formulir siap digunakan kembali. Periksa isian Anda sebelum mengirim.");
      }
      policyReloadRequired = false;
    }
    catch (error)
    {
      showNotice(error.message || "Formulir belum dapat diperbarui. Coba lagi.", true);
    }
    finally
    {
      setBusy(false);
    }
  }

  root.addEventListener("submit", (event) =>
  {
    if (event.target.id !== "auth-form")
    {
      return;
    }
    event.preventDefault();
    if (busy)
    {
      return;
    }
    const values = Object.fromEntries(new FormData(event.target));
    if (view === "verify" && !needsChallenge())
    {
      verifyCompletedCode(true);
      return;
    }
    values.email = values.email?.trim();
    values.name = values.name?.trim();
    values.consent = values.consent === "on";
    if (view === "login")
    {
      values.remember = values.remember === "on";
    }
    if (!showErrors(validate(values)))
    {
      retainedEmail = values.email || retainedEmail;
      submit(needsChallenge() ? "requestVerification" : view, values);
    }
  });
  root.addEventListener("input", (event) =>
  {
    if (event.target.name === "code")
    {
      if (event.target.getAttribute("aria-invalid") === "true" && event.target.value !== lastVerificationCode)
      {
        showErrors({});
      }
      updateCode();
      verifyCompletedCode();
      tick();
    }
  });
  root.addEventListener("focusin", updateCode);
  root.addEventListener("keyup", updateCode);
  root.addEventListener("pointerdown", positionCodeSelection);
  root.addEventListener("click", positionCodeSelection);
  root.addEventListener("change", (event) =>
  {
    if (event.target.name === "code")
    {
      updateCode();
      verifyCompletedCode();
    }
  });
  document.addEventListener("click", (event) =>
  {
    const target = event.target.closest("[data-auth-action]");
    if (!target || target.disabled)
    {
      return;
    }
    const action = target.dataset.authAction;
    if (action === "password")
    {
      const input = document.getElementById(target.dataset.input);
      const visible = input.type === "password";
      input.type = visible ? "text" : "password";
      target.setAttribute("aria-pressed", String(visible));
      target.setAttribute("aria-label", (visible ? "Sembunyikan " : "Tampilkan ") + input.labels[0].textContent.toLowerCase());
      target.querySelector('[data-password-icon="hidden"]').toggleAttribute("hidden", visible);
      target.querySelector('[data-password-icon="visible"]').toggleAttribute("hidden", !visible);
    }
    else if (action === "google" || action === "resend")
    {
      if (action === "google" && configuration?.isPreview !== false
        && ["localhost", "127.0.0.1", "[::1]"].includes(location.hostname)
        && !["googleCancelled", "googleError", "googleLinkRequired"].includes(repository.state))
      {
        const destination = new URL(route("login"), location.origin);
        destination.searchParams.set("preview", "auth");
        destination.searchParams.set("googleFlow", "new");
        navigate(destination.pathname + destination.search);
        return;
      }
      submit(action, action === "google" ? { remember: !!document.getElementById("auth-remember")?.checked } : {});
    }
    else if (action === "verify-retry")
    {
      verifyCompletedCode(true);
    }
    else if (action === "policy")
    {
      const policyPaths =
      {
        "Syarat dan Ketentuan": "/pages/public/terms-conditions.html",
        "Kebijakan Privasi": "/pages/public/privacy-policy.html"
      };
      const policyTitle = target.dataset.policy;
      if (!Object.hasOwn(policyPaths, policyTitle))
      {
        return;
      }
      openDialog(policyTitle,
        "Baca dokumen di tab baru agar isian formulir tetap tersedia. Membuka dokumen tidak mencentang persetujuan."
        + (configuration?.isPreview === false ? "" : " Alur ini masih berupa pratinjau."));
      const paragraph = document.createElement("p");
      const policyLink = document.createElement("a");
      policyLink.className = "auth-policy-link";
      policyLink.href = policyPaths[policyTitle];
      policyLink.target = "_blank";
      policyLink.rel = "noopener";
      policyLink.textContent = "Baca dokumen (tab baru)";
      policyLink.setAttribute("aria-label", "Baca " + policyTitle + " (tab baru)");
      paragraph.append(policyLink);
      dialog.querySelector(".auth-dialog-actions").before(paragraph);
    }
    else if (action === "close")
    {
      dialog.close();
    }
    else if (action === "captcha-retry")
    {
      mountCaptcha();
    }
    else if (action === "leave")
    {
      dialog.close();
      depart(pendingDestination);
    }
    else if (action === "continue")
    {
      try
      {
        sessionStorage.removeItem("rylva-account-preview-access-v1");
        sessionStorage.setItem("rylva-bouquet-preview-access-v1", "customer-example");
        if (repository === window.RylvaCustomerAuthPreview)
        {
          sessionStorage.setItem("rylva-wishlist-preview-owner-v1", "customer-example");
        }
      }
      catch
      {
        // The example destination remains available when storage is restricted.
      }
      navigate(returnTo);
    }
    else if (action === "retry")
    {
      repository.recover?.();
      load();
    }
    else if (action === "edit-email")
    {
      completed = false;
      render();
      document.getElementById("auth-email").value = retainedEmail;
      document.getElementById("auth-email").focus();
    }
    else if (action === "reload")
    {
      // Reload configuration without navigating, retaining entered values in this document.
      refreshForm();
    }
    else if (action === "restart")
    {
      configuration.challenge = null;
      render();
      document.getElementById("auth-email").focus();
    }
    else if (["login", "forgot"].includes(action))
    {
      navigate(route(action === "restart" ? "register" : action));
    }
  });
  root.addEventListener("click", (event) =>
  {
    const link = event.target.closest("a[href]");
    const ordinaryClick = event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
    if (link && ordinaryClick && !link.target && !link.hasAttribute("download")
      && (dirty() || window.RylvaCustomerAuthTransition?.isSwitch(link.href)))
    {
      event.preventDefault();
      if (busy || navigating)
      {
        return;
      }
      navigate(link.href);
    }
  });
  root.addEventListener("error", (event) =>
  {
    if (["img", "image"].includes(event.target.tagName.toLowerCase()))
    {
      if (event.target.tagName.toLowerCase() === "image")
      {
        event.target.closest("svg").style.visibility = "hidden";
      }
      else
      {
        event.target.hidden = true;
      }
      root.classList.add("auth-asset-unavailable");
    }
  }, true);
  dialog.addEventListener("close", () => dialogTrigger?.focus({ preventScroll: true }));
  dialog.addEventListener("keydown", (event) =>
  {
    if (event.key !== "Tab")
    {
      return;
    }
    const controls = [...dialog.querySelectorAll("button:not(:disabled), a[href], input:not(:disabled)")];
    const first = controls[0];
    const last = controls.at(-1);
    if (!controls.includes(document.activeElement) || (!event.shiftKey && document.activeElement === last)
      || (event.shiftKey && document.activeElement === first))
    {
      event.preventDefault();
      (event.shiftKey ? last : first)?.focus();
    }
  });
  window.addEventListener("beforeunload", (event) =>
  {
    if (!bypassLeave && dirty())
    {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  window.addEventListener("offline", () =>
  {
    const codeInput = document.getElementById("auth-code");
    if (codeInput)
    {
      verificationRetryAvailable = codeInput.value.length === 6;
      showNotice("");
      showErrors({ code: "Koneksi terputus. Sambungkan kembali." });
      tick();
      return;
    }
    showNotice("Koneksi terputus. Sambungkan kembali untuk melanjutkan.", true);
  });
  window.addEventListener("online", tick);
  window.addEventListener("pagehide", () =>
  {
    clearInterval(timer);
    captchaWidget?.remove();
    captchaWidget = null;
  });
  window.addEventListener("pageshow", (event) =>
  {
    if (event.persisted)
    {
      navigating = false;
      bypassLeave = false;
      clearInterval(timer);
      timer = setInterval(tick, 1000);
      mountCaptcha();
    }
  });
  load();
})();
