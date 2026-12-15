<?php

declare(strict_types=1);

namespace Paysera\Bundle\RestBundle\Service;

use RuntimeException;
use Paysera\Bundle\RestBundle\RestApi;
use Symfony\Component\HttpFoundation\Request;

class RequestApiResolver
{
    private $registry;
    private $resolver;
    private $globalApiUriPattern;

    public function __construct(
        RestApiRegistry $registry,
        RequestApiKeyResolver $resolver
    ) {
        $this->registry = $registry;
        $this->resolver = $resolver;
    }

    public function setGlobalApiUriPattern(string $globalApiUriPattern)
    {
        $this->globalApiUriPattern = $globalApiUriPattern;
    }

    /**
     * @param Request $request
     * @return RestApi|null
     *
     * @throws RuntimeException
     */
    public function getApiForRequest(Request $request)
    {
        $apiKey = $this->resolver->getApiKeyForRequest($request);
        if ($apiKey !== null) {
            $api = $this->registry->getApiByKey($apiKey);
            if ($api === null) {
                throw new RuntimeException('Api not registered with such key: ' . $apiKey);
            }

            return $api;
        }
        if ($this->globalApiUriPattern === null) {
            return null;
        }

        $paths = $this->getPathForms($request->getPathInfo());
        foreach ($paths as $path) {
            if (preg_match($this->globalApiUriPattern, $path) === 1) {
                return $this->registry->getApiByUriPatternForPaths($paths);
            }
        }
        return null;
    }

    public function getApiKeyForRequest(Request $request)
    {
        return $this->resolver->getApiKeyForRequest($request);
    }

    /**
     * @return string[]
     */
    private function getPathForms(string $path): array
    {
        return [
            // The router matches the path decoded once.
            rawurldecode($path),
            // "." in a pattern does not match a decoded newline.
            rawurldecode(str_ireplace('%0A', '%250A', $path)),
            // A pattern may contain a percent-encoded character.
            $path,
        ];
    }
}
