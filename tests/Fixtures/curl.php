<?php

namespace GemaDigital\Logging;

use CurlHandle;

/**
 * Stands before PHP's own in this namespace and keeps what it was given, as a curl handle doesn't tell its options.
 */
function curl_setopt(CurlHandle $handle, int $option, mixed $value): bool
{
    $GLOBALS['curl_setopt'][$option] = $value;

    return \curl_setopt($handle, $option, $value);
}
