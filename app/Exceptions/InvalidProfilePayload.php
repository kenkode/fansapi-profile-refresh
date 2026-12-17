<?php

namespace App\Exceptions;

use RuntimeException;

/** Upstream answered, but the body can't be trusted. Nothing gets written. */
class InvalidProfilePayload extends RuntimeException {}
