<?php

declare(strict_types=1);

namespace Bivrotha;

/**
 * One entry of the `sizes` preference (PF-72): a size in one garment domain. At most 100 entries,
 * none twice. `domain` is shoes (or footwear), tops, bottoms, dresses or outerwear; `value` is the
 * size as written in its system (1 to 32 characters); `system` is us, uk, eu, fr, it, jp, au, intl,
 * alpha, cm, in or mondopoint (null: the catalog's or org's system is assumed); `scale` is mens,
 * womens, kids or unisex. `width` and `length` are kept, not compared.
 */
final class SizeEntry
{
    public function __construct(
        public readonly string $domain,
        public readonly string $value,
        public readonly ?string $system = null,
        public readonly ?string $scale = null,
        public readonly ?string $width = null,
        public readonly ?string $length = null,
    ) {
    }

    /** The wire form of the entry; unset parts are left out. */
    public function toArray(): array
    {
        return array_filter([
            'domain' => $this->domain,
            'value' => $this->value,
            'system' => $this->system,
            'scale' => $this->scale,
            'width' => $this->width,
            'length' => $this->length,
        ], static fn ($v) => $v !== null);
    }
}
