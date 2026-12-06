"use strict";

window.RylvaTurnstile = (() =>
{
  let loading = null;

  function loadScript()
  {
    if (window.turnstile?.render)
    {
      return Promise.resolve(window.turnstile);
    }
    if (!loading)
    {
      loading = new Promise((resolve, reject) =>
      {
        const script = document.createElement("script");
        const timer = setTimeout(() => failed(), 12000);
        function failed()
        {
          clearTimeout(timer);
          script.remove();
          loading = null;
          reject(new Error("Pemeriksaan keamanan belum dapat dimuat. Coba lagi."));
        }
        script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
        script.async = true;
        script.addEventListener("load", () =>
        {
          clearTimeout(timer);
          if (window.turnstile?.render)
          {
            resolve(window.turnstile);
          }
          else
          {
            failed();
          }
        }, { once: true });
        script.addEventListener("error", failed, { once: true });
        document.head.append(script);
      });
    }
    return loading;
  }

  function mount(container, settings, action, onChange)
  {
    let widgetId = null;
    let removed = false;
    let token = "";
    let generatedAt = 0;
    const update = (message, failed = false, errorCode = "") =>
    {
      if (!removed)
      {
        onChange({ message, failed, verified: Boolean(token), errorCode });
      }
    };
    update("Menyiapkan pemeriksaan keamanan…");
    if (settings?.provider !== "turnstile" || !settings.siteKey)
    {
      update("Pemeriksaan keamanan belum tersedia. Silakan coba lagi nanti.", true);
    }
    else
    {
      loadScript().then((turnstile) =>
      {
        if (removed || !container.isConnected)
        {
          return;
        }
        widgetId = turnstile.render(container,
        {
          sitekey: settings.siteKey,
          action,
          theme: "light",
          size: container.clientWidth < 300 ? "compact" : "flexible",
          language: "id",
          "response-field": false,
          callback: (value) =>
          {
            token = value;
            generatedAt = Date.now();
            update("Pemeriksaan keamanan selesai.");
          },
          "expired-callback": () =>
          {
            token = "";
            update("Pemeriksaan kedaluwarsa. Selesaikan pemeriksaan kembali.");
          },
          "error-callback": (providerCode) =>
          {
            token = "";
            const code = String(providerCode ?? "");
            update("Pemeriksaan belum berhasil. Coba muat ulang pemeriksaan.", true, /^\d{6}$/.test(code) ? code : "");
          }
        });
      }).catch((error) => update(error.message, true));
    }
    return {
      getToken: () => Date.now() - generatedAt < 290000 ? token : "",
      reset()
      {
        token = "";
        if (widgetId !== null && !removed)
        {
          window.turnstile.reset(widgetId);
          update("Selesaikan pemeriksaan keamanan kembali.");
        }
      },
      remove()
      {
        removed = true;
        token = "";
        if (widgetId !== null)
        {
          window.turnstile.remove(widgetId);
        }
      }
    };
  }

  return { mount };
})();
