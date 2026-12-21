<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Agent\Resources;

use RuntimeException;

/**
 * A name given to a filter matched no record, or more than one. The message is
 * for the model: it says what matched, so it can pick an id or ask.
 */
final class FilterLookupException extends RuntimeException {}
