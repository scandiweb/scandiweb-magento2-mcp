<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Grid;

use Magento\Framework\Api\Search\ReportingInterface;
use Magento\Framework\Api\Search\SearchCriteriaInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProvider;

/** Most grids make their query in a reporting object; this one stands around it and limits the query to the role's websites. */
class ScopedReporting implements ReportingInterface
{
    public function __construct(private readonly ReportingInterface $reporting, private readonly GridScope $gridScope)
    {
    }

    /** Magento gives no other way in: each grid may have a reporting object of its own. */
    public static function wrap(DataProvider $provider, GridScope $gridScope): void
    {
        $property = new \ReflectionProperty(DataProvider::class, 'reporting');
        $property->setAccessible(true);
        $reporting = $property->getValue($provider);
        if (!$reporting instanceof self) {
            $property->setValue($provider, new self($reporting, $gridScope));
        }
    }

    /** @inheritdoc */
    public function search(SearchCriteriaInterface $searchCriteria)
    {
        $collection = $this->reporting->search($searchCriteria);
        $this->gridScope->limit($collection);
        return $collection;
    }
}
