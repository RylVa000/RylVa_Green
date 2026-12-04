"use strict";

const fs = require("node:fs");
const path = require("node:path");
const net = require("node:net");
const { spawn } = require("node:child_process");
const { php, environment } = require("../testing/catalog-test-runtime.cjs");
const root = path.resolve(__dirname, "../..");
const runtimeFile = path.join(root, "storage/cache/local-review/runtime.json");

function readFixture()
{
  if (!fs.existsSync(runtimeFile))
  {
    throw new Error("Metadata fixture lokal belum tersedia. Ikuti docs/runbook/local-catalog-review.md; database tidak dibuat ulang.");
  }
  const runtime = JSON.parse(fs.readFileSync(runtimeFile, "utf8"));
  const fixtureFile = fs.realpathSync(runtime.fixtureFile);
  const relative = path.relative(root, fixtureFile).replaceAll("\\", "/");
  if (!/^storage\/cache\/auth-[a-f0-9]{16}\/settings\.json$/.test(relative))
  {
    throw new Error("Fixture harus berada di cache lokal proyek.");
  }
  const fixture = JSON.parse(fs.readFileSync(fixtureFile, "utf8"));
  if (!/^rylva_green_schema_mariadb_[a-f0-9]{8}_test$/.test(fixture.database)
    || fixture.connection.host !== "127.0.0.1" || Number(fixture.connection.port) !== 13368
    || path.resolve(fixture.directory) !== path.dirname(fixtureFile)
    || path.resolve(fixture.root).toLowerCase() !== root.toLowerCase())
  {
    throw new Error("Hanya database fixture MariaDB proyek di 127.0.0.1:13368 yang diperbolehkan.");
  }
  return { fixture, fixtureFile };
}

function portOpen(port)
{
  return new Promise((resolve) =>
  {
    const socket = net.createConnection({ host: "127.0.0.1", port });
    let finished = false;
    const finish = (open) =>
    {
      if (!finished)
      {
        finished = true;
        socket.destroy();
        resolve(open);
      }
    };
    socket.setTimeout(1000);
    socket.on("connect", () => finish(true));
    socket.on("error", () => finish(false));
    socket.on("timeout", () => finish(false));
  });
}

async function healthy(service)
{
  try
  {
    const response = await fetch(service.origin + service.probe, { signal: AbortSignal.timeout(2500) });
    return response.ok && service.matches(await response.text());
  }
  catch
  {
    return false;
  }
}

async function ensureService(service)
{
  if (await portOpen(service.port))
  {
    if (!await healthy(service))
    {
      throw new Error("Port " + service.port + " dipakai server yang tidak siap atau bukan review proyek. Tidak ada proses yang dihentikan.");
    }
    console.log(service.name + ": sudah aktif");
    return;
  }
  const child = spawn(service.command, service.args,
  {
    cwd: root, detached: true, windowsHide: true, stdio: "ignore",
    env: { ...process.env, ...service.environment }
  });
  let startupError = null;
  child.once("error", () => startupError = new Error(service.name + " gagal dimulai."));
  child.unref();
  const deadline = Date.now() + 20000;
  while (Date.now() < deadline)
  {
    if (startupError)
    {
      throw startupError;
    }
    if (await healthy(service))
    {
      if (service.port === 4186)
      {
        const reportDirectory = path.join(root, "storage/reports");
        fs.mkdirSync(reportDirectory, { recursive: true });
        fs.writeFileSync(path.join(reportDirectory, "local-catalog-preview.json"), JSON.stringify({
          origin: service.origin, processId: child.pid, databasePort: 13368,
          data: "isolated test fixture", directRouting: true,
          startedAtUtc: new Date().toISOString(), hostingOperations: 0
        }, null, 2) + "\n");
      }
      console.log(service.name + ": aktif");
      return;
    }
    if (child.exitCode !== null)
    {
      break;
    }
    await new Promise((resolve) => setTimeout(resolve, 250));
  }
  throw new Error(service.name + " belum siap. Data tidak dihapus; jalankan ulang setelah penyebabnya diperiksa.");
}

async function start()
{
  const { fixture, fixtureFile } = readFixture();
  await ensureService({ name: "Prototipe 4178", port: 4178, origin: "http://127.0.0.1:4178",
    command: process.execPath, args: ["tools/preview/serve-dashboard.cjs"],
    environment: { RYLVA_PREVIEW_PORT: "4178" }, probe: "/pages/staff/products.html",
    matches: (html) => html.includes('id="catalog-view"') && !html.includes('data-backend-enabled="true"') });
  await ensureService({ name: "PHP 4186", port: 4186, origin: "http://127.0.0.1:4186",
    command: php, args: ["-d", "display_errors=0", "-d", "expose_php=0", "-S", "127.0.0.1:4186", "tools/preview/catalog-review-router.php"],
    environment: { ...environment, RYLVA_AUTH_FIXTURE_FILE: fixtureFile,
      RYLVA_AUTH_FIXTURE_ORIGIN: "http://127.0.0.1:4186", RYLVA_AUTH_QUERY_MODE: "false",
      RYLVA_LOCAL_CATALOG_REVIEW: "1", BACKEND_ENABLED: "true",
      DB_HOST: "127.0.0.1", DB_PORT: "13368", DB_NAME: fixture.database,
      DB_USER: fixture.connection.user, DB_PASSWORD: fixture.connection.password },
    probe: "/__local/catalog-admin", matches: (html) => html.includes('action="/__local/catalog-admin"') });
  const response = await fetch("http://127.0.0.1:4186/api/catalog?limit=1", { signal: AbortSignal.timeout(5000) });
  const catalog = await response.json();
  if (!response.ok || !Array.isArray(catalog.products))
  {
    throw new Error("PHP aktif, tetapi database katalog belum dapat dibaca. Database tidak dibuat ulang.");
  }
  console.log("\nLogin Admin lokal: http://127.0.0.1:4186/__local/catalog-admin");
  console.log("Tekan Buka Admin lokal; tidak perlu Cloudflare atau sandi hosting.");
  console.log("Katalog: http://127.0.0.1:4186/pages/public/catalog.html");
  console.log("Acuan desain: http://127.0.0.1:4178/");
  console.log("Server berjalan di latar belakang. Data lokal yang ada dipakai kembali.");
}

start().catch((error) =>
{
  console.error(error instanceof SyntaxError ? "Metadata lokal tidak valid." : error.message);
  process.exitCode = 1;
});
