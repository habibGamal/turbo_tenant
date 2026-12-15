<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Enums;

/**
 * What a POS link points at (`pos_links.linkable_type`). Composite lines other than
 * packages keep their own `line_type` string as the linkable type.
 */
enum PosLinkType: string
{
    case Product = 'product';
    case Variant = 'variant';
    case ExtraItem = 'extra_item';
    case Package = 'package';
}
