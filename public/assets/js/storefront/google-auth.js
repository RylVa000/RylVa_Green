"use strict";

(() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true"
    || new URLSearchParams(location.search).get("google") !== "continue")
  {
    return;
  }
  window.RylvaGoogleAuth = { isActive: true };
  const root = document.getElementById("customer-auth-root");
  const client = window.RylvaBackend;
  let configuration;
  let context;
  let stage = "loading";
  let busy = false;
  let retryAt = 0;
  let captchaWidget;
  let lastCode = "";
  let activeAction = "";
  const escape = (value) => String(value ?? "").replace(/[&<>"']/g,
    (character) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[character]);
  const physical = (path) => window.RylvaQueryRouting?.physicalUrl(path) || path;
  const button = (name, label, secondary = false) => `
    <button type="button" class="${secondary ? "auth-text-action" : "auth-action"}"
      data-google-live="${name}">${label}</button>`;
  root.className = "auth-scene auth-forgot auth-google-flow";
  root.innerHTML = `
    ${window.RylvaCustomerAuthMotion.artwork("forgot")}
    <a class="auth-brand" href="/pages/public/home.html" aria-label="RylVa Green — beranda">
      <img src="/assets/images/storefront/logo-navbar.svg" alt="RylVa Green" width="162" height="37">
    </a>
    <section class="auth-form-area" aria-labelledby="auth-title">
      <h1 id="auth-title">Menyiapkan Akun Google</h1>
      <p class="auth-introduction">Mohon tunggu sebentar.</p>
    </section>`;
  window.RylvaCustomerAuthMotion.mount(root);

  function message(text)
  {
    const feedback = document.getElementById("google-feedback");
    feedback.textContent = text;
    feedback.hidden = !text;
    const helper = document.getElementById("google-code-help");
    if (helper)
    {
      helper.hidden = Boolean(text);
    }
  }

  function identity()
  {
    return `<div class="auth-google-identity">
      <img src="/assets/images/auth/google-g.png" width="24" height="24" alt="">
      <span>${escape(context.email)}</span>
      <span>Email Google terverifikasi</span>
    </div>`;
  }

  function frame(title, description, body)
  {
    captchaWidget?.remove();
    captchaWidget = null;
    root.className = "auth-scene auth-forgot auth-google-flow";
    root.querySelector(".auth-form-area").innerHTML = `
      <h1 id="auth-title" tabindex="-1">${title}</h1>
      <p class="auth-introduction">${description}</p>
      ${body}
      <p id="google-progress" class="auth-helper" role="status" hidden></p>
      <p id="google-feedback" class="auth-field-error" role="status" aria-live="polite" hidden></p>`;
    root.querySelector("[data-google-feedback-anchor]")?.after(document.getElementById("google-feedback"));
    root.setAttribute("aria-busy", "false");
    document.title = title + " | RylVa Green";
    document.getElementById("auth-title").focus();
    root.querySelectorAll("a[href^='/pages/']").forEach((link) => link.href = physical(link.getAttribute("href")));
    root.querySelectorAll("[data-google-live]").forEach((element) =>
    {
      element.addEventListener("click", () => perform(element.dataset.googleLive));
    });
    tick();
  }

  function mountCaptcha()
  {
    if (captchaWidget || !document.getElementById("google-form"))
    {
      return;
    }
    const submit = document.querySelector("#google-form [type='submit']");
    submit.insertAdjacentHTML("beforebegin", `
      <div class="auth-captcha" id="google-captcha-area">
        <p class="auth-helper">Pemeriksaan keamanan</p>
        <div id="google-captcha"></div>
        <p class="auth-helper" id="google-captcha-status" role="status"></p>
        ${button("captcha-retry", "Muat Ulang Pemeriksaan", true)}
      </div>`);
    const retry = root.querySelector('[data-google-live="captcha-retry"]');
    retry.hidden = true;
    retry.addEventListener("click", () => perform("captcha-retry"));
    captchaWidget = window.RylvaTurnstile.mount(document.getElementById("google-captcha"), configuration.captcha,
      stage === "new" ? "register" : "google-link", (state) =>
      {
        document.getElementById("google-captcha-status").textContent = state.message;
        retry.hidden = !state.failed;
        tick();
      });
  }

  function render()
  {
    if (stage === "new")
    {
      frame("Buat Akun dengan Google", "Periksa identitas dan persetujuan Anda sebelum membuat akun.", `
        ${identity()}
        <form id="google-form">
          <div class="auth-field" data-google-feedback-anchor>
            <label for="google-name">Nama Lengkap</label>
            <div class="auth-input-wrap">
              <input id="google-name" name="name" type="text" maxlength="100" minlength="2" required
                autocomplete="name" placeholder="Nama lengkap Anda" value="${escape(context.name)}">
            </div>
          </div>
          <label class="auth-google-consent">
            <input id="google-consent" type="checkbox" required>
            <span>Saya menyetujui <a href="/pages/public/terms-conditions.html" target="_blank" rel="noopener">Syarat dan Ketentuan</a>
              dan <a href="/pages/public/privacy-policy.html" target="_blank" rel="noopener">Kebijakan Privasi</a>.</span>
          </label>
          <button type="submit" class="auth-action">Buat Akun</button>
        </form>
        ${button("cancel", "Batal", true)}`);
      mountCaptcha();
    }
    else if (stage === "link")
    {
      frame("Tautkan Akun Google", "Email ini sudah digunakan akun RylVa. Buktikan kepemilikan sebelum menautkan.", `
        ${identity()}
        ${context.passwordAvailable ? `<form id="google-form">
          <div class="auth-field" data-google-feedback-anchor>
            <label for="google-password">Kata Sandi Akun RylVa</label>
            <div class="auth-input-wrap">
              <input id="google-password" type="password" maxlength="128" required
                autocomplete="current-password" placeholder="Kata sandi akun RylVa">
              <button type="button" class="auth-password-toggle" data-google-live="password"
                aria-label="Tampilkan kata sandi" aria-pressed="false">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path>
                  <circle cx="12" cy="12" r="3"></circle>
                  <path data-google-slash d="m3 3 18 18"></path>
                </svg>
              </button>
            </div>
          </div>
          <button type="submit" class="auth-action">Buktikan dan Tautkan</button>
        </form>` : ""}
        ${context.emailCodeAvailable ? button("request-code", "Gunakan Kode Email", true) : ""}
        ${button("cancel", "Batal", true)}`);
      mountCaptcha();
    }
    else if (stage === "code")
    {
      frame("Buktikan Kepemilikan Email", "Masukkan kode dari email untuk menautkan akun Anda.", `
        <label for="google-code">Kode Verifikasi</label>
        <div class="auth-code" data-google-feedback-anchor>
          <div class="auth-code-slots" aria-hidden="true">${Array.from({ length: 6 }, () => "<span></span>").join("")}</div>
          <input id="google-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6"
            aria-describedby="google-code-help google-feedback">
        </div>
        <p id="google-code-help" class="auth-helper">Kode diperiksa otomatis setelah 6 digit terisi.</p>
        ${button("retry-code", "Coba Periksa Lagi", true)}
        ${button("request-code", "Kirim Ulang Kode", true)}
        ${context.passwordAvailable ? button("use-password", "Gunakan Kata Sandi", true) : ""}
        ${button("cancel", "Batal", true)}`);
      root.querySelector('[data-google-live="retry-code"]').hidden = true;
      const input = document.getElementById("google-code");
      input.addEventListener("input", () =>
      {
        input.value = input.value.replace(/\D/g, "").slice(0, 6);
        input.removeAttribute("aria-invalid");
        message("");
        syncCode();
        verifyCode();
      });
      input.addEventListener("focus", syncCode);
      input.addEventListener("select", syncCode);
      input.addEventListener("keydown", (event) =>
      {
        if (event.key === "Enter")
        {
          event.preventDefault();
          verifyCode(true);
        }
      });
      input.focus();
    }
    else if (stage === "pending")
    {
      frame("Verifikasi Akun RylVa", "Akun RylVa dengan email ini belum aktif. Selesaikan verifikasi email sebelum menautkan Google.", `
        ${identity()}
        <a class="auth-action" href="/pages/auth/verify-email.html">Verifikasi Email RylVa</a>
        ${button("cancel", "Kembali ke Masuk", true)}`);
    }
    else
    {
      frame("Mulai Kembali Masuk", "Sesi penautan berakhir atau identitas sudah digunakan akun lain. Tidak ada akun yang ditautkan otomatis.",
        button("cancel", "Kembali ke Masuk"));
    }
    document.getElementById("google-form")?.addEventListener("submit", (event) =>
    {
      event.preventDefault();
      perform(stage === "new" ? "create" : "link");
    });
  }

  function syncCode()
  {
    const input = document.getElementById("google-code");
    if (!input)
    {
      return;
    }
    root.querySelectorAll(".auth-code-slots span").forEach((slot, index) =>
    {
      slot.textContent = input.value[index] || "";
      slot.classList.toggle("is-active", index === Math.min(input.selectionStart ?? input.value.length, 5));
    });
  }

  function verifyCode(force = false)
  {
    const value = document.getElementById("google-code")?.value;
    if (value?.length === 6 && (force || value !== lastCode))
    {
      lastCode = value;
      perform("verify-code");
    }
  }

  function tick()
  {
    const expired = context && Date.now() >= context.expiresAt;
    const waiting = Date.now() < retryAt;
    root.querySelectorAll("button").forEach((element) =>
    {
      const action = element.dataset.googleLive;
      element.disabled = busy || ((waiting || expired) && !["cancel", "password", "captcha-retry"].includes(action));
    });
    const submit = document.querySelector("#google-form [type='submit']");
    if (submit)
    {
      submit.disabled ||= !captchaWidget?.getToken();
      submit.textContent = busy ? activeAction === "link" ? "Memeriksa kata sandi…" : "Memproses…"
        : stage === "new" ? "Buat Akun" : "Buktikan dan Tautkan";
    }
    root.setAttribute("aria-busy", String(busy));
    const progress = document.getElementById("google-progress");
    if (progress)
    {
      progress.hidden = !busy;
      progress.textContent = activeAction === "link" ? "Memeriksa kata sandi akun RylVa Anda."
        : activeAction === "verify-code" ? "Memeriksa kode email…" : "Memproses permintaan…";
    }
    const resend = root.querySelector('[data-google-live="request-code"]');
    if (resend && stage === "code")
    {
      const seconds = Math.max(0, Math.ceil(((context.challenge?.resendAt || 0) - Date.now()) / 1000));
      resend.disabled ||= seconds > 0;
      resend.textContent = seconds > 0 ? `Kirim Ulang Kode (${seconds} dtk)` : "Kirim Ulang Kode";
    }
    const code = document.getElementById("google-code");
    if (code)
    {
      code.readOnly = busy || waiting || Boolean(expired) || Date.now() >= (context.challenge?.expiresAt || 0);
    }
  }

  async function perform(action)
  {
    if (busy)
    {
      return;
    }
    if (action === "password")
    {
      const input = document.getElementById("google-password");
      const visible = input.type === "password";
      input.type = visible ? "text" : "password";
      const toggle = root.querySelector('[data-google-live="password"]');
      toggle.setAttribute("aria-pressed", String(visible));
      toggle.setAttribute("aria-label", visible ? "Sembunyikan kata sandi" : "Tampilkan kata sandi");
      toggle.querySelector("[data-google-slash]").toggleAttribute("hidden", visible);
      return;
    }
    if (action === "captcha-retry")
    {
      captchaWidget?.remove();
      captchaWidget = null;
      document.getElementById("google-captcha-area")?.remove();
      mountCaptcha();
      return;
    }
    if (action === "use-password")
    {
      stage = "link";
      render();
      return;
    }
    if (action === "retry-code")
    {
      verifyCode(true);
      return;
    }
    if (Date.now() < retryAt && action !== "cancel")
    {
      return;
    }
    if (["create", "link"].includes(action) && !captchaWidget?.getToken())
    {
      message("Selesaikan pemeriksaan keamanan sebelum melanjutkan.");
      return;
    }
    busy = true;
    activeAction = action;
    message("");
    tick();
    try
    {
      const values = action === "create" ? { name: document.getElementById("google-name").value,
        consent: document.getElementById("google-consent").checked, policyVersion: context.policyVersion,
        captchaToken: captchaWidget?.getToken() || "" }
        : action === "link" ? { method: "password", password: document.getElementById("google-password").value,
          captchaToken: captchaWidget?.getToken() || "" }
          : action === "verify-code" ? { method: "code", code: document.getElementById("google-code").value } : {};
      const endpoint = ["link", "verify-code"].includes(action) ? "link" : action;
      const response = await client.request("/auth/google/" + endpoint, values);
      if (action === "cancel")
      {
        location.assign(physical("/pages/auth/customer-login.html"));
      }
      else if (response.outcome === "authenticated")
      {
        const destination = response.returnTo || "/pages/customer/account.html";
        const target = new URL(destination, location.origin);
        location.assign(target.origin === location.origin ? physical(target.pathname + target.search)
          : physical("/pages/customer/account.html"));
      }
      else if (action === "request-code")
      {
        context.challenge = response.challenge;
        stage = "code";
        lastCode = "";
        render();
      }
    }
    catch (error)
    {
      retryAt = error.retryAt || 0;
      if (error.code === "INVALID_CREDENTIALS" || error.code === "CAPTCHA_REQUIRED")
      {
        mountCaptcha();
      }
      if (error.code === "INVALID_CREDENTIALS")
      {
        document.getElementById("google-password")?.setAttribute("aria-invalid", "true");
      }
      if (["GOOGLE_CONTEXT_EXPIRED", "GOOGLE_IDENTITY_CONFLICT"].includes(error.code))
      {
        stage = "expired";
        render();
      }
      message(error.message);
      if (["CODE_LOCKED", "CODE_EXPIRED"].includes(error.code) && context.challenge)
      {
        context.challenge.expiresAt = 0;
      }
      if (action === "verify-code" && document.getElementById("google-code"))
      {
        const input = document.getElementById("google-code");
        input.setAttribute("aria-invalid", "true");
        input.readOnly = false;
        input.focus();
        input.select();
        root.querySelector('[data-google-live="retry-code"]').hidden = !["timeout", "service", "offline"].includes(error.code);
      }
      captchaWidget?.reset();
    }
    finally
    {
      busy = false;
      activeAction = "";
      tick();
    }
  }

  async function load()
  {
    try
    {
      configuration = await client.loadConfiguration({ force: true });
      context = await client.request("/auth/google/context");
      stage = context.challenge && context.state === "link" ? "code" : context.state;
      render();
    }
    catch
    {
      frame("Mulai Kembali Masuk", "Sesi Google belum tersedia atau sudah berakhir. Silakan masuk kembali.",
        `<a class="auth-action" href="/pages/auth/customer-login.html">Kembali ke Masuk</a>`);
    }
  }
  document.querySelector(".auth-preview-note")?.setAttribute("hidden", "");
  load();
  let clock = setInterval(tick, 1000);
  window.addEventListener("pageshow", (event) =>
  {
    if (event.persisted)
    {
      clearInterval(clock);
      clock = setInterval(tick, 1000);
      load();
    }
  });
  window.addEventListener("pagehide", () =>
  {
    clearInterval(clock);
    captchaWidget?.remove();
  });
})();
