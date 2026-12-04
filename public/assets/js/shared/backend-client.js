"use strict";

window.RylvaBackend = (() =>
{
  if (document.documentElement.dataset.backendEnabled !== "true")
  {
    return null;
  }
  let configuration = null;

  function failure(code, message, extra = {})
  {
    return Object.assign(new Error(message), { code, ...extra });
  }

  async function send(path, values = null, options = {})
  {
    if (typeof path !== "string" || !path.startsWith("/") || path.startsWith("//") || /[\\\r\n]/.test(path))
    {
      throw failure("service", "Alamat layanan akun tidak valid. Muat ulang halaman.");
    }
    if (!navigator.onLine)
    {
      throw failure("offline", "Koneksi terputus. Sambungkan kembali; isian Anda tetap tersedia.");
    }
    const controller = new AbortController();
    const cancel = () => controller.abort();
    options.signal?.addEventListener("abort", cancel, { once: true });
    if (options.signal?.aborted)
    {
      controller.abort();
    }
    const timer = setTimeout(cancel, values === null ? 15000 : 35000);
    try
    {
      const url = window.RylvaQueryRouting?.physicalUrl(path) || path;
      const response = await fetch(url,
      {
        method: options.method || (values === null ? "GET" : "POST"),
        credentials: "same-origin",
        cache: "no-store",
        headers:
        {
          Accept: "application/json",
          ...(values === null ? {} : { "Content-Type": "application/json", "X-CSRF-Token": options.csrf || "" }),
          ...(options.idempotencyKey ? { "Idempotency-Key": options.idempotencyKey } : {})
        },
        body: values === null ? undefined : JSON.stringify(values),
        signal: controller.signal
      });
      let payload;
      try
      {
        payload = await response.json();
      }
      catch
      {
        throw failure("service", "Respons layanan belum dapat dibaca. Coba lagi tanpa menutup formulir.");
      }
      if (!response.ok)
      {
        const error = payload.error || {};
        const seconds = Number(response.headers.get("retry-after"));
        throw failure(error.code || "HTTP_" + response.status,
          typeof error.message === "string" ? error.message : "Permintaan belum berhasil. Coba lagi.",
          { status: response.status, field: error.field,
            retryAt: Number.isFinite(seconds) && seconds > 0 ? Date.now() + seconds * 1000 : 0 });
      }
      if (!payload || typeof payload !== "object" || Array.isArray(payload))
      {
        throw failure("service", "Data layanan tidak lengkap. Coba lagi.");
      }
      return payload;
    }
    catch (error)
    {
      if (controller.signal.aborted)
      {
        throw failure(options.signal?.aborted ? "aborted" : "timeout",
          "Konfirmasi belum diterima. Periksa hasil terbaru sebelum mengirim kembali.");
      }
      if (error instanceof TypeError)
      {
        throw failure(navigator.onLine ? "service" : "offline", "Layanan belum dapat dihubungi. Isian Anda tetap tersedia.");
      }
      throw error;
    }
    finally
    {
      clearTimeout(timer);
      options.signal?.removeEventListener("abort", cancel);
    }
  }

  async function loadConfiguration(options = {})
  {
    if (!configuration || options.force)
    {
      configuration = await send("/auth/config", null, { ...options, method: "GET" });
    }
    return configuration;
  }

  async function request(path, values = null, options = {})
  {
    if (values === null)
    {
      return send(path, null, options);
    }
    const settings = await loadConfiguration(options);
    return send(path, values, { ...options, csrf: settings.csrfToken });
  }

  function channel(configurationPath)
  {
    let settings = null;
    let pending = null;
    let version = 0;
    const load = async (options = {}) =>
    {
      if (settings && !options.force)
      {
        return settings;
      }
      if (pending && !options.force)
      {
        return pending;
      }
      const requestedVersion = version;
      const promise = send(configurationPath, null, { ...options, method: "GET" }).then((result) =>
      {
        if (requestedVersion === version)
        {
          settings = result;
        }
        return result;
      }).finally(() =>
      {
        if (pending === promise)
        {
          pending = null;
        }
      });
      pending = promise;
      return promise;
    };
    const request = async (path, values = null, options = {}) =>
    {
      if (values === null)
      {
        return send(path, null, options);
      }
      const configuration = await load(options);
      const result = await send(path, values, { ...options, csrf: configuration.csrfToken });
      if (result.csrfToken)
      {
        settings = { ...(settings || configuration), csrfToken: result.csrfToken };
      }
      return result;
    };
    return {
      loadConfiguration: load,
      request,
      recover()
      {
        settings = null;
        pending = null;
        version++;
      }
    };
  }

  return { request, loadConfiguration, channel, recover: () => configuration = null };
})();
