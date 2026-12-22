<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Tool;

use Magento\Framework\AuthorizationInterface;
use Scandiweb\Mcp\Model\Privacy\CustomerDataGuard;

/**
 * Customer data leaves the store only masked, unless the admin role explicitly has Scandiweb_Mcp::pii. When the store
 * keeps customer data away from the AI (CustomerDataGuard) it is removed for every role, not masked.
 */
class PiiMasker
{
    public const RESOURCE = 'Scandiweb_Mcp::pii';
    private ?bool $allowed = null;

    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly CustomerDataGuard $guard
    ) {
    }

    public function isHidden(): bool
    {
        return $this->guard->isHidden();
    }

    public function canSeePii(): bool
    {
        return !$this->isHidden() && ($this->allowed ??= $this->authorization->isAllowed(self::RESOURCE));
    }

    public function email(?string $email): ?string
    {
        if ($email === null || $email === '' || $this->canSeePii()) {
            return $email;
        }
        if ($this->isHidden()) {
            return CustomerDataGuard::HIDDEN;
        }
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($local, 0, 1) . '***@' . ($domain !== '' ? mb_substr($domain, 0, 1) . '***' . strrchr($domain, '.') : '***');
    }

    public function name(?string $name): ?string
    {
        if ($name === null || $name === '' || $this->canSeePii()) {
            return $name;
        }
        if ($this->isHidden()) {
            return CustomerDataGuard::HIDDEN;
        }
        return implode(' ', array_map(fn($p) => mb_substr($p, 0, 1) . '.', preg_split('/\s+/', trim($name)) ?: []));
    }

    public function phone(?string $phone): ?string
    {
        if ($phone === null || $phone === '' || $this->canSeePii()) {
            return $phone;
        }
        if ($this->isHidden()) {
            return CustomerDataGuard::HIDDEN;
        }
        $digits = preg_replace('/\D/', '', $phone);
        return '***' . substr((string)$digits, -2);
    }

    /**
     * Free text from the store (log lines, cron messages): secrets are always removed, e-mails are masked
     * unless the role may see PII.
     */
    public function text(string $text): string
    {
        $text = $this->withoutSecrets($text);
        if (!$this->canSeePii()) {
            $text = (string)preg_replace_callback('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', fn(array $m) => (string)$this->email($m[0]), $text);
        }
        return $this->isHidden() ? $this->withoutNumbers($text) : $text;
    }

    /**
     * Free text that leaves the store (sent to scandiweb): secrets, e-mails, phone numbers and other long
     * digit runs are always removed, whatever the role, and the length is capped.
     */
    public function anonymousText(string $text, int $maxLength = 500): string
    {
        $text = (string)preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $this->withoutSecrets($text));
        return mb_substr($this->withoutNumbers($text), 0, $maxLength);
    }

    /**
     * Free text people write about a customer (order comments): like text(), and phone numbers and other long
     * digit runs are hidden too unless the role may see PII. Names and streets in free text cannot be recognised.
     */
    public function comment(string $text): string
    {
        if ($this->isHidden() && trim($text) !== '') {
            return CustomerDataGuard::HIDDEN;
        }
        $text = $this->text($text);
        return $this->canSeePii() ? $text : $this->withoutNumbers($text);
    }

    private function withoutNumbers(string $text): string
    {
        return (string)preg_replace_callback('/\+?\d[\d ().\/-]{5,}\d/', static function (array $m): string {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $m[0]) || strlen((string)preg_replace('/\D/', '', $m[0])) < 7 ? $m[0] : '[number]';
        }, $text);
    }

    private function withoutSecrets(string $text): string
    {
        $text = (string)preg_replace([
            '#\b([a-z][a-z0-9+.-]*://)[^/\s:@]+:[^/\s@]+@#i',
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i',
            '/((?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|apikey|access[_-]?key|private[_-]?key|auth(?:orization)?|signature|session[_-]?id|cvv2?|cvc|card[_-]?number|cc[_-]?number)[\w-]*["\'\]]?\s*(?:=>|[:=])\s*["\']?)(?!\[redacted)([^"\'\s,;&}\])]+)/i',
            '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/',
            '/\b(?:(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{8,}|gh[pousr]_[A-Za-z0-9]{20,}|github_pat_\w{20,}|AKIA[0-9A-Z]{16}|ATATT[A-Za-z0-9_=-]{20,}|smcp_[A-Za-z0-9_-]{10,}|xox[abpr]-[A-Za-z0-9-]{10,})/',
        ], ['$1[redacted]@', '$1 [redacted]', '$1[redacted]', '[redacted-token]', '[redacted-token]'], $text);
        return (string)preg_replace_callback('/(?<![\w.-])\d(?:[ -]?\d){12,18}(?![\w-])/', static function (array $m): string {
            return self::luhn(preg_replace('/\D/', '', $m[0])) ? '[card]' : $m[0];
        }, $text);
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $i => $d) {
            $d = (int)$d * ($i % 2 ? 2 : 1);
            $sum += $d > 9 ? $d - 9 : $d;
        }
        return $sum % 10 === 0;
    }

    /**
     * Address: keep city and country (useful for analytics), hide the rest.
     */
    public function address(array $address): array
    {
        if ($this->canSeePii()) {
            return $address;
        }
        if ($this->isHidden()) {
            return ['country_id' => $address['country_id'] ?? null, 'hidden' => true];
        }
        return [
            'city' => $address['city'] ?? null,
            'region' => $address['region'] ?? null,
            'country_id' => $address['country_id'] ?? null,
            'masked' => true,
        ];
    }
}
