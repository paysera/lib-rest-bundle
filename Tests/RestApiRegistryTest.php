<?php

namespace Paysera\Bundle\RestBundle\Tests;

use Mockery;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\RestApiRegistry;
use PHPUnit\Framework\TestCase;

class RestApiRegistryTest extends TestCase
{
    public function testGetApiByUriPattern()
    {
        $restApi = Mockery::mock(RestApi::class);

        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern($restApi, '#^\/foo\/bar$#');

        $this->assertSame($restApi, $registry->getApiByUriPattern('/foo/bar'));
        $this->assertNull($registry->getApiByUriPattern('/foo/bar/baz'));
        $this->assertNull($registry->getApiByUriPattern(''));
    }

    public function testGetApiByUriPatternForPaths()
    {
        $firstApi = Mockery::mock(RestApi::class);
        $secondApi = Mockery::mock(RestApi::class);

        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern($firstApi, '#^/foo/bar$#');
        $registry->addApiByUriPattern($secondApi, '#^/foo/#');

        $this->assertSame($firstApi, $registry->getApiByUriPatternForPaths(['/foo/baz', '/foo/bar']));
        $this->assertSame($secondApi, $registry->getApiByUriPatternForPaths(['/baz', '/foo/baz']));
        $this->assertNull($registry->getApiByUriPatternForPaths(['/baz', '/bar']));
        $this->assertNull($registry->getApiByUriPatternForPaths([]));
    }

    public function testGetApiByKey()
    {
        $restApi = Mockery::mock(RestApi::class);

        $registry = new RestApiRegistry();
        $registry->addApiByKey($restApi, 'key');

        $this->assertSame($restApi, $registry->getApiByKey('key'));
        $this->assertNull($registry->getApiByKey('unregistered_key'));
    }
}
