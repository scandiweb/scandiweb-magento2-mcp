<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Promo\Promo;

/**
 * Generates coupon codes for a cart price rule through CouponManagementInterface::generate().
 * Revert deletes exactly the generated codes, and only while none of them has been used.
 */
class CouponGenerateTarget implements RevertibleActionTargetInterface
{
    public const TYPE = 'cart_rule_coupons';
    public const MAX_QTY = 1000;
    private const FORMATS = ['alphanum', 'alpha', 'num'];

    public function __construct(private readonly Promo $promo)
    {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return Promo::CART_ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'rule_id' => 'number', 'params' => 'text', 'what_happens' => 'text', 'undo' => 'text'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return [Promo::CART_ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [Promo::CART_ACL];
    }

    /**
     * @return array{ref: string, label: string, payload: array}
     */
    public function prepare(array $in): array
    {
        $id = (int)$in['rule_id'];
        $rule = $this->promo->cartRule($id);
        $this->assertGenerates($rule);
        $qty = (int)$in['quantity'];
        if ($qty < 1 || $qty > self::MAX_QTY) {
            throw new LocalizedException(__('quantity must be 1 to %1 per proposal.', self::MAX_QTY));
        }
        $format = (string)($in['format'] ?? 'alphanum');
        if (!in_array($format, self::FORMATS, true)) {
            throw new LocalizedException(__('format must be one of %1.', implode(', ', self::FORMATS)));
        }
        $params = [
            'quantity' => $qty,
            'length' => (int)($in['length'] ?? 12),
            'format' => $format,
            'prefix' => (string)($in['prefix'] ?? ''),
            'suffix' => (string)($in['suffix'] ?? ''),
            'dash_every' => (int)($in['dash_every'] ?? 0),
        ];
        if ($params['length'] < 4 || $params['length'] > 32) {
            throw new LocalizedException(__('length must be 4 to 32.'));
        }
        $stats = $this->promo->couponStats($id);
        $example = $params['prefix'] . str_repeat($format === 'num' ? '9' : 'X', $params['length']) . $params['suffix'];
        $lines = [
            sprintf('Generates %d new coupon codes for cart price rule #%d "%s" (it has %d coupons now).', $qty, $id, $rule->getName(), $stats['count']),
            sprintf('Code format: %s, %d characters%s, e.g. %s.', $format, $params['length'],
                $params['dash_every'] ? sprintf(', a dash every %d', $params['dash_every']) : '', $example),
            sprintf('Each code can be used %s, %s per customer (from the rule).',
                (int)$rule->getUsesPerCoupon() ? $rule->getUsesPerCoupon() . ' times' : 'without limit',
                (int)$rule->getUsesPerCustomer() ? $rule->getUsesPerCustomer() . ' times' : 'without limit'),
            $rule->getIsActive() ? 'The rule is ON: the codes work at checkout as soon as they exist.' : 'The rule is OFF: the codes work only after it is switched on.',
            'The codes are listed in the result; promo_coupon_list shows them too.',
            'Revert deletes exactly these codes, as long as none of them has been used.',
        ];
        return [
            'ref' => (string)$id,
            'label' => sprintf('Generate %d coupons for cart price rule #%d "%s"', $qty, $id, mb_substr((string)$rule->getName(), 0, 150)),
            'payload' => [
                'action' => 'generate',
                'rule_id' => $id,
                'params' => $params,
                'what_happens' => $lines,
                'undo' => 'deletes these generated codes if none was used',
            ],
        ];
    }

    public function execute(array $payload): mixed
    {
        $id = (int)$payload['rule_id'];
        $p = (array)$payload['params'];
        $this->assertGenerates($this->promo->cartRule($id));
        $spec = $this->promo->createObject(\Magento\SalesRule\Api\Data\CouponGenerationSpecInterface::class);
        $spec->setRuleId($id)
            ->setQuantity((int)$p['quantity'])
            ->setLength((int)$p['length'])
            ->setFormat((string)$p['format'])
            ->setPrefix((string)$p['prefix'])
            ->setSuffix((string)$p['suffix'])
            ->setDelimiterAtEvery((int)$p['dash_every']);
        $codes = array_values((array)$this->promo->couponManagement()->generate($spec));
        if (count($codes) !== (int)$p['quantity']) {
            // Generated part-way: report what exists so Revert can remove it.
            return ['rule_id' => $id, 'count' => count($codes), 'codes' => $codes, 'warning' => sprintf('Only %d of %d codes were generated.', count($codes), $p['quantity'])];
        }
        return ['rule_id' => $id, 'count' => count($codes), 'codes' => $codes];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $codes = array_values(array_map('strval', (array)($result['codes'] ?? [])));
        $id = (int)$payload['rule_id'];
        if (!$codes) {
            throw new LocalizedException(__('The generated codes are not recorded; delete them in admin if needed.'));
        }
        $found = [];
        $used = [];
        foreach (array_chunk($codes, 500) as $chunk) {
            foreach ($this->promo->coupons([['code', $chunk, 'in']], 1, count($chunk))['items'] as $coupon) {
                if ((int)$coupon->getRuleId() !== $id) {
                    continue;
                }
                $found[] = (string)$coupon->getCode();
                if ((int)$coupon->getTimesUsed() > 0) {
                    $used[] = (string)$coupon->getCode();
                }
            }
        }
        if ($used) {
            throw new LocalizedException(__('%1 of the generated codes have been used (%2); nothing was deleted. Delete the unused ones in admin if needed.',
                count($used), implode(', ', array_slice($used, 0, 20))));
        }
        if (!$found) {
            return ['note' => 'The generated codes were already deleted.'];
        }
        $failed = [];
        foreach (array_chunk($found, 500) as $chunk) {
            $res = $this->promo->couponManagement()->deleteByCodes($chunk, true);
            $failed = array_merge($failed, (array)$res->getFailedItems());
        }
        if ($failed) {
            throw new LocalizedException(__('%1 codes could not be deleted: %2', count($failed), implode(', ', array_slice($failed, 0, 20))));
        }
        $missing = count($codes) - count($found);
        return ['note' => sprintf('%d generated codes deleted%s.', count($found), $missing ? sprintf(' (%d were already gone)', $missing) : '')];
    }

    private function assertGenerates(object $rule): void
    {
        if (!$rule->getUseAutoGeneration() && $rule->getCouponType() !== \Magento\SalesRule\Api\Data\RuleInterface::COUPON_TYPE_AUTO) {
            throw new LocalizedException(__('Cart price rule #%1 does not use generated coupons (coupon type: %2). Codes can only be generated for a rule with coupon type "auto".',
                $rule->getRuleId(), $rule->getCouponType()));
        }
    }
}
