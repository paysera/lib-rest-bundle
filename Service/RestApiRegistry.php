<?php

declare(strict_types=1);

namespace Paysera\Bundle\RestBundle\Service;

use Paysera\Bundle\RestBundle\RestApi;

class RestApiRegistry
{
    private $apiByKey;
    private $apiByUriPattern;

    public function __construct()
    {
        $this->apiByKey = [];
        $this->apiByUriPattern = [];
    }

    public function addApiByKey(RestApi $restApi, string $apiKey)
    {
        $this->apiByKey[$apiKey] = $restApi;
    }

    public function addApiByUriPattern(RestApi $restApi, string $uriPattern)
    {
        $this->apiByUriPattern[$uriPattern] = $restApi;
    }

    /**
     * @param string $apiKey
     *
     * @return RestApi|null
     */
    public function getApiByKey(string $apiKey)
    {
        return $this->apiByKey[$apiKey] ?? null;
    }

    /**
     * @param string $path
     *
     * @return RestApi|null
     */
    public function getApiByUriPattern(string $path)
    {
        return $this->getApiByUriPatternForPaths([$path]);
    }

    /**
     * Returns the first registered API whose pattern matches any of the given forms of one path.
     *
     * @param string[] $paths
     *
     * @return RestApi|null
     */
    public function getApiByUriPatternForPaths(array $paths)
    {
        foreach ($this->apiByUriPattern as $pattern => $api) {
            foreach ($paths as $path) {
                if (preg_match($pattern, $path) === 1) {
                    return $api;
                }
            }
        }

        return null;
    }
}
