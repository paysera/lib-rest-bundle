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

        // The router matches the path decoded once; the raw path still matches patterns that a decoded byte would break.
        $path = $request->getPathInfo();
        foreach ([rawurldecode($path), $path] as $candidate) {
            if (preg_match($this->globalApiUriPattern, $candidate) === 1) {
                $api = $this->registry->getApiByUriPattern($candidate);
                if ($api !== null) {
                    return $api;
                }
            }
        }
        return null;
    }

    public function getApiKeyForRequest(Request $request)
    {
        return $this->resolver->getApiKeyForRequest($request);
    }
}
