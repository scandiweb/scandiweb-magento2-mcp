<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Test\Unit\Controller\Oauth;

use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * A JSON result double that records what the controller put into it.
 */
trait JsonResultTrait
{
    /** @var array<string,mixed> */
    private array $responseData = [];

    private int $responseCode = 200;

    /** @var array<string,string> */
    private array $responseHeaders = [];

    private function jsonFactory(): JsonFactory
    {
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnCallback(function ($data) use ($json) {
            $this->responseData = $data;

            return $json;
        });
        $json->method('setHttpResponseCode')->willReturnCallback(function ($code) use ($json) {
            $this->responseCode = (int)$code;

            return $json;
        });
        $json->method('setHeader')->willReturnCallback(function ($name, $value) use ($json) {
            $this->responseHeaders[(string)$name] = (string)$value;

            return $json;
        });

        $factory = $this->createMock(JsonFactory::class);
        $factory->method('create')->willReturn($json);

        return $factory;
    }
}
