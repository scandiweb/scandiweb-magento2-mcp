<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

/**
 * The SKU and name a product copy should get. Product\Copier saves the copy once, under "<sku>-1" when nothing sets
 * the SKU before; renaming it afterwards leaves MSI source items under the temporary SKU. So the copy constructor
 * below sets them before that save. Shared (one instance), set just before the copy and cleared after.
 */
class DuplicateRequest
{
    private ?array $next = null;

    public function set(string $sku, ?string $name): void
    {
        $this->next = ['sku' => $sku, 'name' => $name];
    }

    public function get(): ?array
    {
        return $this->next;
    }

    public function clear(): void
    {
        $this->next = null;
    }
}
