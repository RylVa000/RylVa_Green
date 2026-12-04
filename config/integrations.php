<?php
declare(strict_types=1);

use RylvaGreen\Config\IntegrationConfiguration;

// Server-only settings. Never serialize this array into an HTTP response.
return IntegrationConfiguration::fromEnvironment();
