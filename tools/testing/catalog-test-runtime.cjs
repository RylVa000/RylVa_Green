"use strict";

const fs = require("node:fs");
const path = require("node:path");
const { spawnSync } = require("node:child_process");
const { runPhp } = require("./verify-auth-http.cjs");
const root = path.resolve(__dirname, "../..");
const php = process.env.RYLVA_PHP_BIN || (process.platform === "win32" ? path.join(root, "storage/cache/php-8.2.36/php.exe") : "php");
const environment = {};
if (process.platform === "win32" && spawnSync(php, ["-r", "exit(function_exists('imagewebp') ? 0 : 1);"],
  { stdio: "ignore", windowsHide: true }).status !== 0)
{
  const extension = path.join(path.dirname(php), "ext/php_gd.dll").replaceAll("\\", "/");
  if (!fs.existsSync(extension))
  {
    throw new Error("GD is required for isolated catalog image tests.");
  }
  const directory = path.join(root, "storage/cache/catalog-php");
  fs.mkdirSync(directory, { recursive: true });
  fs.writeFileSync(path.join(directory, "catalog-gd.ini"), 'extension="' + extension + '"\n');
  environment.PHP_INI_SCAN_DIR = directory;
}

module.exports = { php, environment,
  runPhp(file, args = [], additionalEnvironment = {})
  {
    return runPhp(file, args, { ...environment, ...additionalEnvironment });
  }
};
