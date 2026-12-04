<?php
declare(strict_types=1);

namespace RylvaGreen\Http\Controllers\PublicStore;

use RylvaGreen\Http\Request;
use RylvaGreen\Http\Response;

final class ProductDetailController
{
  public function __invoke(Request $request): Response
  {
    return CatalogController::create()->handle($request, true);
  }
}
