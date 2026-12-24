<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Catalog;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\CurlFactory;
use Scandiweb\Mcp\Model\Config;

/**
 * Downloads a product image from a URL the AI gave. The URL is untrusted (it may come from a page the AI read), so:
 * https only, host on the store's allowlist, every resolved address public (no SSRF to the store's own network),
 * the connection pinned to the checked address (no DNS rebinding), no redirects, at most 10 MB, and the bytes must
 * be a JPG, PNG or GIF image (what Magento's gallery API accepts) that is complete and decodes in full.
 */
class ImageFetcher
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    private const MAX_SIDE = 10000;
    private const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif'];

    public function __construct(
        private readonly Config $config,
        private readonly CurlFactory $curlFactory
    ) {
    }

    /**
     * @return array{host: string, ip: string}
     * @throws LocalizedException when the URL may not be fetched
     */
    public function check(string $url, array $extraHosts = []): array
    {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new LocalizedException(__('The image URL must be an https:// URL.'));
        }
        if (isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
            throw new LocalizedException(__('The image URL may not contain a user, password or port.'));
        }
        $host = strtolower(rtrim($parts['host'], '.'));
        $hosts = $this->config->getImageHosts();
        if (!$hosts && !$extraHosts) {
            throw new LocalizedException(__('Adding images from a URL is off on this store: no image hosts are allowed. An admin can allow hosts on Scandiweb > Scandiweb AI Connector for Magento > Connect AI.'));
        }
        $allowed = false;
        foreach (array_merge($hosts, $extraHosts) as $h) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            throw new LocalizedException(__('Host %1 is not on the image host allowlist (%2).', $host, implode(', ', $hosts)));
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            throw new LocalizedException(__('Use a host name, not an IP address.'));
        }
        $ips = $this->resolve($host);
        if (!$ips) {
            throw new LocalizedException(__('Host %1 does not resolve.', $host));
        }
        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                throw new LocalizedException(__('Host %1 resolves to a private or reserved address; refused.', $host));
            }
        }
        return ['host' => $host, 'ip' => $ips[0]];
    }

    /**
     * @return array{bytes: string, sha256: string, size: int, mime: string, extension: string, width: int, height: int}
     */
    /** @param string[] $extraHosts hosts allowed for this call only (video thumbnails from the video provider) */
    public function fetch(string $url, array $extraHosts = []): array
    {
        $target = $this->check($url, $extraHosts);
        $bytes = $this->download($url, $target['host'], $target['ip']);
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new LocalizedException(__('The image is larger than %1 MB.', self::MAX_BYTES / 1048576));
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !isset(self::TYPES[$info[2]])) {
            throw new LocalizedException(__('The URL did not return a JPG, PNG or GIF image.'));
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
            throw new LocalizedException(__('Image size %1x%2 is outside 1..%3 pixels.', $info[0], $info[1], self::MAX_SIDE));
        }
        self::assertComplete($bytes, (int)$info[2], (int)$info[0], (int)$info[1]);
        return [
            'bytes' => $bytes,
            'sha256' => hash('sha256', $bytes),
            'size' => strlen($bytes),
            'mime' => image_type_to_mime_type($info[2]),
            'extension' => self::TYPES[$info[2]],
            'width' => (int)$info[0],
            'height' => (int)$info[1],
        ];
    }

    /**
     * getimagesize() reads only the header, so a truncated or corrupt file passes it.
     *
     * @throws LocalizedException
     */
    public static function assertComplete(string $bytes, int $type, int $width, int $height): void
    {
        // GD accepts truncated JPEG and GIF data without an error, so their end markers are checked first.
        $tail = rtrim($bytes, "\0\r\n ");
        $complete = match ($type) {
            IMAGETYPE_JPEG => str_ends_with($tail, "\xFF\xD9"),
            IMAGETYPE_PNG => str_contains(substr($bytes, -512), "IEND\xAE\x42\x60\x82"),
            IMAGETYPE_GIF => str_ends_with($tail, ';'),
            default => false,
        };
        if (!$complete) {
            throw new LocalizedException(__('The image file is truncated or corrupt (it does not end like a complete %1); refused.', self::TYPES[$type] ?? 'image'));
        }
        if (!function_exists('imagecreatefromstring')) {
            return;
        }
        $limit = self::bytes((string)ini_get('memory_limit'));
        if ($limit > 0 && $width * $height * 6 > $limit - memory_get_usage()) {
            throw new LocalizedException(__('Image %1x%2 is too large to check within the PHP memory limit; use a smaller image.', $width, $height));
        }
        set_error_handler(fn(): bool => true);
        try {
            $image = imagecreatefromstring($bytes);
        } catch (\Throwable) {
            $image = false;
        } finally {
            restore_error_handler();
        }
        if ($image === false || imagesx($image) !== $width || imagesy($image) !== $height) {
            throw new LocalizedException(__('The image file is truncated or corrupt (it cannot be decoded); refused.'));
        }
        unset($image);
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $n = (int)$value;
        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * @return string[] IPv4 and IPv6 addresses of the host
     */
    protected function resolve(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($ips));
    }

    protected function download(string $url, string $host, string $ip): string
    {
        $curl = $this->curlFactory->create();
        $curl->setTimeout(20);
        $curl->setOption(CURLOPT_FOLLOWLOCATION, false);
        $curl->setOption(CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        $curl->setOption(CURLOPT_RESOLVE, [sprintf('%s:443:%s', $host, str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]);
        $curl->setOption(CURLOPT_MAXFILESIZE, self::MAX_BYTES);
        $curl->setOption(CURLOPT_NOPROGRESS, false);
        // not CURLOPT_XFERINFOFUNCTION: PHP 8.1 does not have it
        $curl->setOption(CURLOPT_PROGRESSFUNCTION, fn($ch, $total, $now) => $now > self::MAX_BYTES ? 1 : 0);
        try {
            $curl->get($url);
        } catch (\Exception $e) {
            throw new LocalizedException(__('The image could not be downloaded: %1', $e->getMessage()));
        }
        if ((int)$curl->getStatus() !== 200) {
            throw new LocalizedException(__('The image URL answered HTTP %1 (redirects are not followed).', $curl->getStatus()));
        }
        return (string)$curl->getBody();
    }
}
