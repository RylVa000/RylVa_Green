"use strict";

// Interactive design fixture. Never receives OAuth credentials or creates a server session.
(() =>
{
  const parameters = new URLSearchParams(location.search);
  const scenarios = ["new", "linked", "local", "pending", "cancelled", "unverified", "conflict", "expired", "providerError"];
  const scenario = parameters.get("googleFlow");
  if (document.documentElement.dataset.backendEnabled === "true"
    || !["localhost", "127.0.0.1", "[::1]"].includes(location.hostname)
    || parameters.get("preview") !== "auth" || !scenarios.includes(scenario))
  {
    return;
  }
  const root = document.getElementById("customer-auth-root");
  let stage = scenario;
  let busy = false;
  let failures = 0;
  let expiresAt = 0;
  let resendAt = 0;
  let sends = 0;
  let sendWindow = Date.now();
  let clock;

  function action(name, label, secondary = false)
  {
    return `
      <button
        type="button"
        class="${secondary ? "auth-text-action" : "auth-action"}"
        data-google-action="${name}"
      >
        ${label}
      </button>`;
  }

  function frame(title, description, body)
  {
    root.className = "auth-scene auth-forgot auth-google-flow";
    root.querySelector(".auth-form-area").innerHTML = `
      <h1 id="auth-title" tabindex="-1">${title}</h1>
      <p class="auth-introduction">${description}</p>
      ${body}
      <p id="google-feedback" class="auth-field-error" role="status" aria-live="polite" hidden></p>`;
    root.querySelector("h1").focus();
    root.setAttribute("aria-busy", "false");
    root.querySelectorAll("[data-google-action]").forEach((button) =>
      button.addEventListener("click", () => perform(button.dataset.googleAction)));
  }

  function identity()
  {
    return `<div class="auth-google-identity">
      <img src="/assets/images/auth/google-g.png" width="24" height="24" alt="">
      <span>nadia@pelanggan.example</span>
      <span>Email Google terverifikasi</span>
    </div>`;
  }

  function message(text)
  {
    const feedback = document.getElementById("google-feedback");
    feedback.textContent = text;
    feedback.hidden = !text;
  }

  function returnDestination()
  {
    const fallback = new URL("/pages/customer/account.html", location.origin);
    try
    {
      const destination = new URL(parameters.get("returnTo") || fallback.href, location.origin);
      return destination.origin === location.origin && !destination.username && !destination.password
        && /^\/pages\/customer\/(?:cart|checkout|account|my-orders|order-detail|payment|bouquet-customizer|wishlist)\.html$/.test(destination.pathname)
        ? destination : fallback;
    }
    catch
    {
      return fallback;
    }
  }

  function render()
  {
    clearInterval(clock);
    if (stage === "new")
    {
      frame("Buat Akun dengan Google", "Periksa akun yang akan digunakan untuk berbelanja.", `
        ${identity()}
        <label class="auth-google-consent">
          <input id="google-consent" type="checkbox">
          <span>Saya menyetujui <a href="/pages/public/terms-conditions.html" target="_blank" rel="noopener">Syarat dan Ketentuan</a>
            dan <a href="/pages/public/privacy-policy.html" target="_blank" rel="noopener">Kebijakan Privasi</a>.</span>
        </label>
        ${action("create", "Buat Akun Contoh")}
        ${action("cancel", "Batal", true)}`);
    }
    else if (stage === "local")
    {
      frame("Tautkan Akun Google", "Email ini digunakan akun RylVa yang sudah ada. Buktikan kepemilikan sebelum menautkan.", `
        ${identity()}
        <form id="google-proof" novalidate>
          <div class="auth-field">
            <label for="google-password">Kata Sandi Akun RylVa</label>
            <div class="auth-input-wrap">
              <input
                id="google-password"
                type="password"
                autocomplete="off"
                placeholder="Kata sandi akun RylVa"
                maxlength="128"
              >
              <button
                class="auth-password-toggle"
                type="button"
                data-google-action="toggle-password"
                aria-label="Tampilkan kata sandi akun RylVa"
                aria-pressed="false"
              >
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path>
                  <circle cx="12" cy="12" r="3"></circle>
                  <path data-google-eye-slash d="m3 3 18 18"></path>
                </svg>
              </button>
            </div>
            <p class="auth-helper">Pratinjau: gunakan ContohSandi2026, bukan kata sandi asli.</p>
          </div>
          <button type="submit" class="auth-action auth-submit">Buktikan dan Tautkan</button>
        </form>
        ${action("request-code", "Gunakan Kode Email", true)}
        ${action("cancel", "Batal", true)}`);
      document.getElementById("google-proof").addEventListener("submit", (event) =>
      {
        event.preventDefault();
        event.stopPropagation();
        const input = document.getElementById("google-password");
        if (input.value !== "ContohSandi2026")
        {
          message("Kata sandi contoh belum sesuai. Periksa kembali atau gunakan kode email.");
          input.setAttribute("aria-invalid", "true");
          input.focus();
          input.select();
          return;
        }
        finish();
      });
    }
    else if (stage === "code")
    {
      frame("Buktikan Kepemilikan Email", "Masukkan kode 6 digit untuk menautkan akun lokal. Akun belum ditautkan.", `
        <label for="google-code">Kode Verifikasi</label>
        <div class="auth-code">
          <div class="auth-code-slots" aria-hidden="true">${Array.from({ length: 6 }, () => "<span></span>").join("")}</div>
          <input
            id="google-code"
            type="text"
            inputmode="numeric"
            autocomplete="one-time-code"
            maxlength="6"
            aria-describedby="google-code-help google-feedback"
          >
        </div>
        <p class="auth-helper" id="google-code-help">Kode contoh: 123456. Diperiksa otomatis setelah enam digit.</p>
        <button type="button" class="auth-text-action" data-google-action="retry-code" hidden>Coba Periksa Lagi</button>
        ${action("resend", "Kirim Ulang Kode", true)}
        ${action("local", "Gunakan Kata Sandi", true)}
        ${action("cancel", "Batal", true)}`);
      const input = document.getElementById("google-code");
      const synchronize = () =>
      {
        root.querySelectorAll(".auth-code-slots span").forEach((slot, index) =>
        {
          slot.textContent = input.value[index] || "";
          slot.classList.toggle("is-active", index === Math.min(input.value.length, 5));
        });
      };
      input.addEventListener("input", () =>
      {
        input.value = input.value.replace(/\D/g, "").slice(0, 6);
        synchronize();
        message("");
        if (input.value.length === 6)
        {
          verifyCode(input);
        }
      });
      input.addEventListener("focus", () =>
      {
        synchronize();
        if (input.getAttribute("aria-invalid") === "true")
        {
          input.select();
        }
      });
      for (const eventName of ["pointerdown", "click"])
      {
        input.addEventListener(eventName, (event) =>
        {
          if (input.value.length === 6 && input.getAttribute("aria-invalid") === "true")
          {
            event.preventDefault();
            input.focus();
            input.select();
          }
        });
      }
      clock = setInterval(tick, 1000);
      tick();
      input.focus();
    }
    else if (["done", "linked"].includes(stage))
    {
      frame(stage === "linked" ? "Akun Google Sudah Tertaut" : "Pratinjau Akun Selesai",
        "Langkah contoh selesai. Belum ada akun, penautan, atau sesi login nyata yang dibuat.", `
        ${identity()}
        ${action("account", "Lihat Akun Contoh")}
        ${action("cancel", "Kembali ke Masuk", true)}`);
    }
    else if (stage === "pending")
    {
      frame("Menunggu Konfirmasi Google", "Selesaikan proses pada Google. Anda dapat membatalkan dan kembali ke formulir masuk.",
        '<p role="status">Menunggu respons penyedia…</p>' + action("cancel", "Batalkan Proses", true));
    }
    else
    {
      const content =
      {
        cancelled: ["Masuk Dibatalkan", "Tidak ada akun atau penautan yang dibuat. Anda dapat mencoba lagi atau memakai email dan kata sandi."],
        unverified: ["Email Google Belum Terverifikasi", "Gunakan akun Google dengan email terverifikasi, atau masuk menggunakan email dan kata sandi."],
        conflict: ["Akun Belum Dapat Ditautkan", "Identitas Google tidak dapat digunakan untuk penautan ini. Masuk dengan metode akun yang sudah tersedia."],
        expired: ["Proses Masuk Berakhir", "Konfirmasi sudah tidak berlaku. Mulai kembali proses masuk dengan Google."],
        providerError: ["Google Belum Dapat Dihubungi", "Periksa koneksi lalu coba lagi. Isian akun lokal tidak berubah."]
      }[stage];
      frame(content[0], content[1], action("retry", "Coba Lagi") + action("cancel", "Kembali ke Masuk", true));
    }
  }

  function tick()
  {
    const resend = root.querySelector('[data-google-action="resend"]');
    if (!resend)
    {
      return;
    }
    if (Date.now() - sendWindow >= 3600000)
    {
      sends = 0;
      sendWindow = Date.now();
    }
    const seconds = Math.max(0, Math.ceil((resendAt - Date.now()) / 1000));
    resend.disabled = busy || seconds > 0 || sends >= 5;
    resend.textContent = sends >= 5 ? "Batas Kirim Ulang Tercapai"
      : seconds ? "Kirim Ulang dalam " + seconds + " dtk" : "Kirim Ulang Kode";
    if (Date.now() >= expiresAt || failures >= 5)
    {
      document.getElementById("google-code").readOnly = true;
      message("Kode tidak dapat digunakan. Minta kode baru untuk melanjutkan.");
    }
  }

  async function finish()
  {
    if (busy)
    {
      return;
    }
    if (!navigator.onLine)
    {
      message("Koneksi terputus. Sambungkan kembali lalu coba lagi; isian tetap tersedia.");
      const retry = root.querySelector('[data-google-action="retry-code"]');
      if (retry)
      {
        retry.hidden = false;
      }
      return;
    }
    busy = true;
    root.setAttribute("aria-busy", "true");
    root.querySelectorAll("button, input").forEach((element) => element.disabled = true);
    await new Promise((resolve) => setTimeout(resolve, 250));
    busy = false;
    stage = "done";
    render();
  }

  function verifyCode(input)
  {
    if (busy || Date.now() >= expiresAt || failures >= 5)
    {
      tick();
      return;
    }
    if (input.value !== "123456")
    {
      failures++;
      input.setAttribute("aria-invalid", "true");
      message("Kode contoh belum sesuai. Perbaiki kode atau minta kode baru.");
      input.select();
      tick();
      return;
    }
    finish();
  }

  function perform(actionName)
  {
    if (busy)
    {
      return;
    }
    if (actionName === "toggle-password")
    {
      const input = document.getElementById("google-password");
      const visible = input.type === "password";
      input.type = visible ? "text" : "password";
      const toggle = root.querySelector('[data-google-action="toggle-password"]');
      toggle.setAttribute("aria-pressed", String(visible));
      toggle.setAttribute("aria-label", (visible ? "Sembunyikan" : "Tampilkan") + " kata sandi akun RylVa");
      toggle.querySelector("[data-google-eye-slash]").toggleAttribute("hidden", visible);
      return;
    }
    if (actionName === "cancel")
    {
      const destination = new URL("/pages/auth/customer-login.html", location.origin);
      destination.searchParams.set("googleResult", "cancelled");
      const back = returnDestination();
      destination.searchParams.set("returnTo", back.pathname + back.search);
      location.assign(destination.pathname + destination.search);
      return;
    }
    if (actionName === "create")
    {
      if (!document.getElementById("google-consent").checked)
      {
        message("Setujui ketentuan dan kebijakan privasi untuk melanjutkan.");
        document.getElementById("google-consent").focus();
        return;
      }
      finish();
      return;
    }
    if (actionName === "account")
    {
      const destination = returnDestination();
      if (destination.pathname === "/pages/customer/account.html")
      {
        destination.searchParams.set("state", scenario === "new" ? "googleOnly" : "linked");
        destination.searchParams.set("section", "security");
      }
      location.assign(destination.pathname + destination.search);
      return;
    }
    if (actionName === "retry-code")
    {
      verifyCode(document.getElementById("google-code"));
      return;
    }
    if (["request-code", "resend"].includes(actionName))
    {
      if (!navigator.onLine)
      {
        message("Koneksi terputus. Sambungkan kembali untuk meminta kode.");
        return;
      }
      if (Date.now() - sendWindow >= 3600000)
      {
        sends = 0;
        sendWindow = Date.now();
      }
      if (Date.now() < resendAt || sends >= 5)
      {
        message(sends >= 5 ? "Batas pengiriman kode tercapai. Coba lagi setelah satu jam." : "Tunggu sebelum meminta kode baru.");
        return;
      }
      sends++;
      expiresAt = Date.now() + 600000;
      resendAt = Date.now() + 60000;
      failures = 0;
      stage = "code";
    }
    else
    {
      stage = actionName === "local" ? "local" : "new";
    }
    render();
  }

  const observer = new MutationObserver(() =>
  {
    if (root.querySelector("#auth-form"))
    {
      observer.disconnect();
      const note = document.querySelector(".auth-preview-note");
      if (note)
      {
        note.textContent = "Pratinjau alur Google. Tidak menghubungi Google atau membuat akun dan sesi nyata.";
      }
      const area = root.querySelector(".auth-form-area");
      root.replaceChildren(area);
      root.insertAdjacentHTML("afterbegin", window.RylvaCustomerAuthMotion.artwork("forgot"));
      render();
      window.RylvaCustomerAuthMotion.mount(root);
    }
  });
  observer.observe(root, { childList: true, subtree: true });
  window.addEventListener("pagehide", () => clearInterval(clock));
})();
