<?php
declare(strict_types=1);

http_response_code(503);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Retry-After: 600');
header('X-Robots-Tag: noindex, nofollow');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD')
{
  return;
}
?>
<!doctype html>
<html lang="id">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pemeliharaan | RylVa Green</title>
  </head>
  <body>
    <main>
      <h1>RylVa Green sedang diperbarui</h1>
      <p>Silakan kembali beberapa saat lagi.</p>
    </main>
  </body>
</html>
