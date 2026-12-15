<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\CopyConstructorInterface;

class DuplicateCopyConstructor implements CopyConstructorInterface
{
    public function __construct(private readonly DuplicateRequest $request)
    {
    }

    public function build(Product $product, Product $duplicate)
    {
        if ($next = $this->request->get()) {
            $duplicate->setSku($next['sku']);
            if ($next['name'] !== null) {
                $duplicate->setName($next['name']);
            }
        }
    }
}
