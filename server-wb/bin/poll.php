<?php
declare(strict_types=1);

// Compatibility entry point for deployments with an old scheduled command.
// Monitoring now runs through the authenticated web endpoints.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
}
