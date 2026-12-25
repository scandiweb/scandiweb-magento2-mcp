<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Grid;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Locale\ResolverInterface as LocaleResolver;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProvider;
use Magento\Framework\View\Element\UiComponent\DataSourceInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Framework\View\Element\UiComponentInterface;
use Magento\Ui\Component\Filters\Type\AbstractFilter;
use Magento\Ui\Component\Filters\Type\Search;
use Magento\Ui\Component\Listing\Columns\Column;
use Magento\Ui\Component\MassAction\Columns\Column as MassActionColumn;
use Magento\Ui\DataProvider\AbstractDataProvider;

/**
 * Builds one grid as Magento's own grid request does (mui/index/render) and returns its rows and columns as plain data.
 * Create it inside AdminContext.
 */
class GridReader
{
    private const MAX_OPTIONS = 40;

    public function __construct(
        private readonly UiComponentFactory $factory,
        private readonly AuthorizationInterface $authorization,
        private readonly HttpRequest $request,
        private readonly LocaleResolver $locale,
        private readonly TimezoneInterface $timezone,
        private readonly GridScope $scope
    ) {
    }

    /**
     * @param callable(array): array $check gets the described grid before any row is read, returns the request parameters; throws to refuse
     * @return array{columns: array, filters: array, search: bool, total: int, rows: array<int, array<string, mixed>>}
     * @throws LocalizedException
     */
    public function read(string $name, callable $check): array
    {
        $this->scope->open($name);
        $component = $this->factory->create($name);
        $context = $component->getContext();
        $acl = $context->getDataProvider()->getConfigData()['aclResource'] ?? null;
        if ($acl && !$this->authorization->isAllowed($acl)) {
            throw new LocalizedException(__('Your admin role does not have %1.', $acl));
        }
        $grid = ['columns' => [], 'filters' => [], 'search' => false];
        $this->describe($component, $grid);
        foreach (['columns', 'filters'] as $part) {
            foreach ($grid[$part] as $column => $info) {
                $grid[$part][$column]['options'] = $this->scope->options((string)$column, $info['options']);
            }
        }
        $this->request->setParams($this->localDates($check($grid), $grid['filters']));

        $provider = $context->getDataProvider();
        if ($this->scope->isRestricted() && $provider instanceof DataProvider) {
            ScopedReporting::wrap($provider, $this->scope);
        }
        $this->prepare($component);
        if ($this->scope->isRestricted() && $provider instanceof AbstractDataProvider) {
            $this->scope->limit($provider->getCollection());
        }
        $source = array_values($context->getDataSourceData($component))[0]['config']['data'] ?? [];
        $this->scope->assertLimited();
        $rows = [];
        foreach ((array)($source['items'] ?? []) as $item) {
            $row = [];
            foreach ($grid['columns'] as $column => $info) {
                $row[$column] = $item[$column] ?? null;
            }
            $rows[] = $row;
        }
        return $grid + ['total' => (int)($source['totalRecords'] ?? count($rows)), 'rows' => $rows];
    }

    /** Magento reads filter dates in the admin's own format and drops the filter when it cannot. */
    private function localDates(array $params, array $filters): array
    {
        $formatter = new \IntlDateFormatter($this->locale->getLocale(), \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, $this->timezone->getDateFormat());
        foreach ($params['filters'] ?? [] as $name => $value) {
            if (is_array($value) && self::isDate($filters[$name]['type'] ?? '')) {
                $params['filters'][$name] = array_map(
                    static fn(string $date): string => (string)$formatter->format(new \DateTime($date, new \DateTimeZone('UTC'))),
                    $value
                );
            }
        }
        return $params;
    }

    public static function isDate(string $filterType): bool
    {
        return stripos($filterType, 'date') !== false;
    }

    private function prepare(UiComponentInterface $component): void
    {
        foreach ($component->getChildComponents() as $child) {
            $this->prepare($child);
        }
        $component->prepare();
    }

    private function describe(UiComponentInterface $component, array &$grid): void
    {
        foreach ($component->getChildComponents() as $name => $child) {
            $config = (array)$child->getData('config');
            if ($child instanceof Column) {
                $type = (string)($config['dataType'] ?? '');
                // Checkboxes and "Edit" links are controls, not data.
                if ($child instanceof MassActionColumn || $type === 'actions' || str_contains((string)($config['component'] ?? ''), 'columns/actions')
                    || preg_match('/Actions?$/', preg_replace('/\\\\Interceptor$/', '', get_class($child)))) {
                    continue;
                }
                $options = self::options($config['options'] ?? $child->getData('options'));
                $grid['columns'][$name] = [
                    'label' => (string)($config['label'] ?? $name),
                    'type' => $type,
                    'sortable' => ($config['sortable'] ?? true) !== false,
                    'options' => $options,
                ];
                if (!empty($config['filter'])) {
                    $filter = is_array($config['filter']) ? (string)($config['filter']['filterType'] ?? 'text') : (string)$config['filter'];
                    $grid['filters'][$name] = ['type' => $filter, 'options' => $options];
                }
            } elseif ($child instanceof Search || $name === 'fulltext') {
                $grid['search'] = true;
            } elseif ($child instanceof AbstractFilter) {
                $grid['filters'][$name] = [
                    'type' => strtolower(substr((string)strrchr(get_class($child), '\\'), 1)),
                    'options' => self::options($config['options'] ?? $child->getData('options')),
                ];
            }
            if (!$child instanceof DataSourceInterface) {
                $this->describe($child, $grid);
            }
        }
    }

    /** @return array<string, string> value => label, option groups flattened */
    public static function options(mixed $options): array
    {
        if ($options instanceof \Magento\Framework\Data\OptionSourceInterface) {
            $options = $options->toOptionArray();
        }
        $out = [];
        foreach (is_array($options) ? $options : [] as $option) {
            if (!is_array($option) || !array_key_exists('value', $option)) {
                continue;
            }
            if (is_array($option['value'])) {
                $out += self::options($option['value']);
            } elseif (is_scalar($option['value'])) {
                $out[(string)$option['value']] = trim((string)($option['label'] ?? ''), " \u{a0}");
            }
        }
        return $out;
    }

    /** @return array<string, string> short enough for an answer */
    public static function shortOptions(array $options): array
    {
        return count($options) > self::MAX_OPTIONS ? array_slice($options, 0, self::MAX_OPTIONS, true) + ['…' => sprintf('%d more', count($options) - self::MAX_OPTIONS)] : $options;
    }
}
