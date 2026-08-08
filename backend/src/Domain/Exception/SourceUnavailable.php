<?php

declare(strict_types=1);

namespace Tomizer\Domain\Exception;

/**
 * Una dependencia externa (Suwayomi, MangaDex, Wikipedia) no ha respondido o
 * ha respondido mal. La capa HTTP la traduce a 502.
 */
final class SourceUnavailable extends \RuntimeException
{
}
