<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Wikipedia;

final class WikitextParam
{
    /**
     * @param string|null $name null = parámetro posicional
     */
    public function __construct(
        public readonly ?string $name,
        public readonly string $value,
    ) {
    }
}
